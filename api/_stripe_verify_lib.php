<?php
/**
 * 💳 STRIPE OVĚŘENÍ PO NÁVRATU z Checkout — logika pro api/stripe_session_verify.php (tenký obal).
 *
 * payment-done.html se po návratu ze Stripe zeptá, jestli je zaplaceno, a nečeká na webhook. Zaplacenou
 * objednávku dokončí stejně jako webhook: shop_fulfil_order() — zabrání + vystavení atomicky, souběh
 * s webhookem nevadí (zámek objednávky), selhání = nic se nezapsalo + upozornění dodavateli.
 *
 * 🔒 v3.0.654 — endpoint je na apexu veřejný (whitelist v api/.htaccess):
 *   • S4: ?order= je POVINNÝ a objednávka se dohledá DŘÍV, než se volá Stripe; session musí být ta, kterou jí
 *     uložil stripe_init (payment_id = cs_…). Zaplacená objednávka s licencí se vrací rovnou z DB — po zaplacení
 *     je v payment_id už PaymentIntent (pi_…), takže obnovení děkovné stránky funguje a Stripe se nevolá.
 *     Limit dotazů na IP (vendor_verify_hits). Odpověď nevrací licenční klíč, e-mail ani text chyby;
 *     upozornění na nesedící částku jen jednou na objednávku a platbu (shop_payment_problem).
 *   • S2: total_kc ve VŠECH odpovědích „paid" (konverze Google Ads / GA4 v payment-done měly hodnotu 1 Kč).
 *   • S1: „paid" jen s vystavenou licencí (license_id) — jinak 'pending' a payment-done čeká dál.
 * 🔒 v3.0.663 (F-1, kontrola 659): session, kterou odpojilo ruční „zaplaceno" (detached_payment_id), se u zaplacené
 *   objednávky bez licence přijme (3.0.659 vracelo 409) a dokončení se nahlásí jako „zkontrolovat" (shop_detached_payment_report).
 *
 * Volající musí mít načtené vendor/_lib.php, vendor/_mail.php a vendor/_stripe.php (stripe_session_mismatch).
 */

require_once __DIR__ . '/_shop_pricing_lib.php';   // shop_fulfil_order, shop_fulfil_notify, shop_payment_problem

/** Limit dotazů na IP — děkovná stránka se ptá jednou na načtení; 20 za 10 minut pokryje i opakované obnovení. */
const STRIPE_VERIFY_MAX_HITS   = 20;
const STRIPE_VERIFY_WINDOW_MIN = 10;

/** Chyba vstupu (→ 400) nebo null. Kontroluje se dřív, než se cokoli čte z DB nebo ze Stripe. */
function stripe_verify_input_error(string $sessionId, string $orderNo): ?string {
    if (!preg_match('/^cs_(test|live)_[A-Za-z0-9]{20,}$/', $sessionId)) return 'invalid_session_id';
    if (!preg_match('/^[A-Za-z0-9-]{6,64}$/', $orderNo)) return 'missing_order';
    return null;
}

/** IP klienta stejně jako shop_buy.php (první adresa z X-Forwarded-For, jinak REMOTE_ADDR). */
function stripe_verify_client_ip(array $server): string {
    $raw = (string) ($server['HTTP_X_FORWARDED_FOR'] ?? $server['REMOTE_ADDR'] ?? '0.0.0.0');
    return substr(trim(explode(',', $raw)[0]), 0, 64);
}

/** Zapíše dotaz a řekne, jestli IP překročila limit. Best-effort: chyba DB limit nevynutí (zákazníka nezablokuje). */
function stripe_verify_rate_limited(PDO $pdo, string $ip): bool {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_verify_hits (id INT AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(64) NOT NULL,
                    ts DATETIME NOT NULL, INDEX idx_ip_ts (ip, ts)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->prepare("INSERT INTO vendor_verify_hits (ip, ts) VALUES (:ip, NOW())")->execute(['ip' => $ip]);
        $pdo->exec("DELETE FROM vendor_verify_hits WHERE ts < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
        $c = $pdo->prepare("SELECT COUNT(*) FROM vendor_verify_hits WHERE ip = :ip
                             AND ts > DATE_SUB(NOW(), INTERVAL " . STRIPE_VERIFY_WINDOW_MIN . " MINUTE)");
        $c->execute(['ip' => $ip]);
        return (int) $c->fetchColumn() > STRIPE_VERIFY_MAX_HITS;
    } catch (Throwable $e) {
        error_log('stripe_session_verify rate limit: ' . $e->getMessage());
        return false;
    }
}

/** Odpověď „zaplaceno" — vždy s total_kc (hodnota konverze), nikdy s licenčním klíčem ani e-mailem. */
function stripe_verify_paid(array $order, string $note = ''): array {
    $out = ['ok' => true, 'status' => 'paid', 'order_no' => (string) $order['order_no'],
            'total_kc' => (float) ($order['total_kc'] ?? 0)];
    if ($note !== '') $out['note'] = $note;
    return [200, $out];
}

/** v3.0.656 — zaplacená obnova, která se NEprovedla: ok, ale ne 'paid' → payment-done neukáže úspěch ani nespustí konverzi. */
function stripe_verify_renewal_not_applied(array $order): array {
    return [200, ['ok' => true, 'status' => 'renewal_not_applied', 'order_no' => (string) $order['order_no']]];
}

/**
 * Ověří návrat z Checkout a zaplacenou objednávku dokončí. Vrací [HTTP kód, odpověď (pole pro JSON)].
 * $fetchSession(string $sessionId): array — Checkout Session ve tvaru stripe_get_session()
 *   (['ok' => true] + data | ['ok' => false, 'error' => …]); v testech podvržená.
 */
function stripe_verify_handle(PDO $pdo, string $sessionId, string $orderNo, string $ip, callable $fetchSession): array {
    $bad = stripe_verify_input_error($sessionId, $orderNo);
    if ($bad !== null) return [400, ['ok' => false, 'error' => $bad]];
    if (stripe_verify_rate_limited($pdo, $ip)) return [429, ['ok' => false, 'error' => 'rate_limited']];

    $rd = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE order_no = :no LIMIT 1");
    $rd->execute(['no' => $orderNo]);
    $order = $rd->fetch(PDO::FETCH_ASSOC);
    if (!$order) return [404, ['ok' => false, 'error' => 'order_not_found']];

    $status = (string) $order['payment_status'];
    // hotová objednávka → rovnou z DB (obnovení stránky po zaplacení; payment_id už je PaymentIntent)
    if ($status === 'paid' && !empty($order['license_id'])) {
        // v3.0.656 — zaplacená obnova, která se NEprovedla, není úspěch (konverze se nespustí, dodavatel platbu vrátí)
        if (shop_renewal_not_applied($order)) return stripe_verify_renewal_not_applied($order);
        return stripe_verify_paid($order, 'already_processed');
    }
    if ($status === 'refunded') return [200, ['ok' => true, 'status' => 'refunded', 'order_no' => $orderNo]];

    // session musí patřit objednávce: stripe_init ji uložil do payment_id. Výjimka: zaplacená BEZ licence
    //   (výpadek před 3.0.654) má v payment_id PaymentIntent → session se ověří podle odpovědi Stripe níže.
    $pid    = (string) ($order['payment_id'] ?? '');
    // 🔒 v3.0.663 (F-1, kontrola 659) — ruční „zaplaceno" session odpojilo (detached_payment_id) a licence ještě není: zákazník
    //   se vrací z platby, kterou Stripe potvrdí až teď → ověřit a dokončit (3.0.659 vracelo 409, dokončil až webhook)
    $detached = $status === 'paid' && shop_detached_attempt_match($order, $sessionId);
    $byPi   = !hash_equals($pid, $sessionId) && !$detached;
    if ($byPi && !($status === 'paid' && str_starts_with($pid, 'pi_'))) {
        return [409, ['ok' => false, 'error' => 'unknown_session']];
    }

    $session = $fetchSession($sessionId);
    if (!($session['ok'] ?? false)) {
        error_log('stripe_session_verify: Stripe API ' . ($session['error'] ?? '?') . " · order=$orderNo");
        return [502, ['ok' => false, 'error' => 'stripe_api_failed']];
    }
    $sessPi = (string) ($session['payment_intent'] ?? '');
    if ($byPi && !hash_equals($pid, $sessPi)) return [409, ['ok' => false, 'error' => 'unknown_session']];
    $ref = (string) ($session['client_reference_id'] ?? ($session['metadata']['order_no'] ?? ''));
    if ($ref === '' || !hash_equals((string) $order['order_no'], $ref)) return [400, ['ok' => false, 'error' => 'order_mismatch']];

    // 'paid' | 'unpaid' | 'no_payment_required' (objednávka za 0 Kč — kupon; 0 = 0 ověří stripe_session_mismatch)
    $stripePaymentStatus = (string) ($session['payment_status'] ?? 'unpaid');
    if (!in_array($stripePaymentStatus, ['paid', 'no_payment_required'], true)) {
        $st = (($session['status'] ?? 'open') === 'expired') ? 'failed' : 'pending';
        return [200, ['ok' => true, 'status' => $st, 'order_no' => $orderNo]];
    }

    $payId = $sessPi !== '' ? $sessPi : $sessionId;   // stejné id jako u webhooku → tatáž platba, jedna stopa
    $mismatch = stripe_session_mismatch($session, $order);
    if ($mismatch !== null) {
        error_log("stripe_session_verify: $mismatch · order=$orderNo — NEoznačeno paid");
        shop_payment_problem($pdo, $order, $payId, 'stripe_session_verify',
            "Stripe: $mismatch. Objednávka NEoznačena jako zaplacená — zkontroluj platbu ve Stripe, případně ji vrať.",
            'APPEK — Stripe platba nesedí s objednávkou ' . $orderNo,
            "$mismatch.\nObjednávka NEbyla označena jako zaplacená a licence se nevystavila. Zkontroluj platbu ve Stripe.");
        return [409, ['ok' => false, 'error' => 'amount_mismatch', 'order_no' => $orderNo]];
    }

    try {
        $res = shop_fulfil_order($pdo, (int) $order['id'], $payId,
                                 "Auto-generated z stripe_session_verify (Stripe) · order $orderNo", 'stripe_session_verify');
    } catch (Throwable $e) {
        shop_fulfil_failure($pdo, $order, 'stripe_session_verify', $e, $payId);   // poznámka + upozornění dodavateli (max 1× za 6 h)
        return [500, ['ok' => false, 'error' => 'server_error']];
    }
    shop_fulfil_notify($pdo, $res, 'stripe_session_verify', 'shop_auto_paid_verify');
    if ($detached && !empty($res['repaired']) && !hash_equals($pid, $payId)) {   // ≠ uložená platba (N2: pi už je v payment_id)
        // F-1: zaplaceno ručně bez licence, platba k odpojené session ji teď dokončila → „zkontrolovat" (ne „vrátit?")
        //   a PaymentIntent do payment_id (vrácení platby; webhook téže platby pak = „tatáž platba", bez dalšího upozornění)
        $amt = isset($session['amount_total'])
             ? number_format(((int) $session['amount_total']) / 100, 2, ',', ' ') . ' ' . strtoupper((string) ($session['currency'] ?? ''))
             : 'částka neuvedena';
        shop_detached_payment_report($pdo, $res['order'] ?? $order, $payId, $amt, 'Stripe', true, 'stripe_session_verify');
    }

    $now = $res['order'] ?? null;
    if (!$now) { $rd->execute(['no' => $orderNo]); $now = $rd->fetch(PDO::FETCH_ASSOC) ?: $order; }
    if (($now['payment_status'] ?? '') === 'refunded') return [200, ['ok' => true, 'status' => 'refunded', 'order_no' => $orderNo]];
    // S1 — úspěch JEN s vystavenou licencí (u prodloužení je license_id prodlužovaná licence)
    if (($now['payment_status'] ?? '') !== 'paid' || empty($now['license_id'])) {
        return [200, ['ok' => true, 'status' => 'pending', 'order_no' => $orderNo]];
    }
    // v3.0.656 — zaplacená obnova, která se NEprovedla (licence navždy / odvolaná / smazaná): dřív „paid" + note → děkovná
    //   stránka hlásila úspěch a spustila konverzi. Teď vlastní stav; poznámka u objednávky platí i pro pozdější dotazy.
    if ($res['status'] === 'renewal_skipped' || shop_renewal_not_applied($now)) return stripe_verify_renewal_not_applied($now);
    $note = match ($res['status']) {
        'renewed'         => 'renewed',
        'issued'          => !empty($res['repaired']) ? 'completed' : '',
        default           => 'already_processed',
    };
    return stripe_verify_paid($now, $note);
}
