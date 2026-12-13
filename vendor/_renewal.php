<?php
/**
 * 🗓️ v3.0.597 — PRODLOUŽENÍ licence (my.appek.cz) — sdílené pro platbu kartou i převodem.
 *
 *   • api/gopay_callback.php  → po PAID (karta / Apple Pay / Google Pay)
 *   • api/stripe_webhook.php, api/stripe_session_verify.php → po zaplacení přes Stripe (v3.0.650)
 *   • vendor/shop.php         → „Označit zaplaceno" (bankovní převod) / „Provést prodloužení"
 *
 * Objednávka s renew_license_id posune expiraci STÁVAJÍCÍ licence o rental_months měsíců
 * (žádný nový klíč) — od pozdějšího z (dnes, stávající expirace), zbytek nepropadne.
 * Typ licence se NEMĚNÍ: pronájem zůstane pronájmem, koupená s datem zůstane s datem.
 * Licence bez data (koupená = navždy), odvolaná nebo smazaná se NEprodlužuje (v3.0.650, viz níže).
 * Idempotentní: objednávka, která už má license_id, se nepřičte podruhé.
 *
 * Vyžaduje vendor/_lib.php (vendor_audit) a vendor/_mail.php (vendor_send_mail).
 */

/**
 * 🔒 v3.0.650 — proč prodloužení NEJDE provést (null = jde). Stejné pravidlo drží portál my.appek.cz
 *   (my_can_renew / my_renewal_unneeded) i platební brány (shop_order_unpayable).
 *   'missing' = licence neexistuje, 'revoked' = odvolaná (platba ji nesmí tiše znovu zapnout),
 *   'perpetual' = bez data = koupená navždy (DATE_ADD(COALESCE(NULL → dnes)) by jí datum VRÁTILO).
 */
function vendor_renewal_skip_reason($lic): ?string {
    if (!$lic) return 'missing';
    if (($lic['status'] ?? '') === 'revoked') return 'revoked';
    if (($lic['expires_at'] ?? null) === null) return 'perpetual';
    return null;
}

/** Krátké vysvětlení důvodu pro dodavatele (hláška ve vendoru, poznámka u objednávky). */
function vendor_renewal_skip_text(string $reason): string {
    return match ($reason) {
        'perpetual' => 'licence platí navždy, nebylo co prodlužovat',
        'revoked'   => 'licence je odvolaná, platba ji znovu nezapne',
        'missing'   => 'licence už neexistuje',
        default     => 'prodloužení nejde provést',
    };
}

/** Čitelná značka v poznámce objednávky. 🔒 v3.0.659 — „vyřešit platbu" ve vendoru rozhoduje sloupec renewal_skipped. */
const VENDOR_RENEWAL_SKIP_MARK = '⚠️ PRODLOUŽENÍ NEPROVEDENO';

/** Kudy vrátit platbu — podle toho, kdo platbu potvrdil (brána) nebo jak se platilo. */
function vendor_renewal_refund_how(string $actor, array $order): string {
    if (str_starts_with($actor, 'stripe')) return 'v administraci Stripe';
    if (str_starts_with($actor, 'gopay'))  return 'v administraci GoPay';
    return ($order['payment_method'] ?? '') === 'card' ? 'v administraci platební brány' : 'převodem zpět na účet zákazníka';
}

/**
 * Provede prodloužení. Vrací ['months','expires_at','license'] nebo null (není renewal / už provedeno).
 * 🔒 v3.0.650 — licenci, kterou prodloužit nejde (vendor_renewal_skip_reason), NEZMĚNÍ a vrátí
 *   ['skipped' => důvod, …]: objednávka se jen sváže (idempotence), zákazník nedostane „Prodlouženo do …"
 *   a dodavateli přijde upozornění vrátit platbu.
 * 🔒 v3.0.654 — $claim = ['payment_id' => …] (platební brány přes shop_fulfil_order): objednávku zároveň označí
 *   jako zaplacenou, a to ve STEJNÉ transakci; 'claimed' ve výsledku = tohle volání ji zabralo (GA4 jen jednou).
 *   Vrácenou objednávku nechá být (null). Bez $claim (vendor „zaplaceno") beze změny.
 */
function vendor_apply_renewal(PDO $pdo, array $order, string $actor = 'system', ?array $claim = null): ?array {
    $renewId = (int) ($order['renew_license_id'] ?? 0);
    if ($renewId <= 0) return null;
    if (!empty($order['license_id'])) return null;           // už prodlouženo (idempotence)
    $months = max(1, (int) ($order['rental_months'] ?? 1));
    // 🔒 v3.0.659 (F1) — sloupec renewal_skipped (zapisuje se v transakci níže) → migrace PŘED BEGIN (DDL = implicitní commit)
    if (!function_exists('shop_order_flags_ensure_cols')) require_once dirname(__DIR__) . '/api/_shop_pricing_lib.php';
    $flags = shop_order_flags_ensure_cols($pdo);   // 🔒 v3.0.663 (F-2) — false = sloupec chybí a ALTER nejde (viz níže)

    $skip = null;
    $claimed = false;
    $pdo->beginTransaction();
    try {
        // zámek objednávky — souběh callbacku a ručního „zaplaceno" nesmí prodloužit dvakrát
        $st = $pdo->prepare("SELECT license_id, payment_status FROM vendor_shop_orders WHERE id = :id FOR UPDATE");
        $st->execute(['id' => $order['id']]);
        $cur = $st->fetch(PDO::FETCH_ASSOC);
        if (!$cur || (int) $cur['license_id'] > 0) { $pdo->commit(); return null; }
        // 🔒 v3.0.654 — $claim (platební brána, viz shop_fulfil_order): zabrání objednávky ve STEJNÉ transakci
        //   jako prodloužení → nikdy „zaplaceno, ale neprodlouženo" (dřív zabrání commitnulo samo a když prodloužení
        //   spadlo, další pokusy brány objednávku přeskočily). Zabere nevyřízenou; zaplacenou bez prodloužení
        //   (starší výpadek) dokončí; vrácenou nechá být.
        if ($claim !== null) {
            $claimed = in_array($cur['payment_status'], ['pending', 'failed', 'cancelled'], true);
            if (!$claimed && $cur['payment_status'] !== 'paid') { $pdo->commit(); return null; }
        }
        $lk = $pdo->prepare("SELECT expires_at, status FROM vendor_licenses WHERE id = :id FOR UPDATE");
        $lk->execute(['id' => $renewId]);
        $skip = vendor_renewal_skip_reason($lk->fetch() ?: null);
        if ($skip === null) {
            $pdo->prepare("UPDATE vendor_licenses
                SET expires_at = DATE_ADD(GREATEST(CURDATE(), expires_at), INTERVAL :m MONTH),
                    status = 'active'
                WHERE id = :id AND expires_at IS NOT NULL AND status <> 'revoked'")->execute(['m' => $months, 'id' => $renewId]);
        }
        $paidSql = '';
        $paidPar = [];
        if ($claimed) {
            $paidSql = ", payment_status = 'paid', paid_at = NOW()";
            if (isset($claim['payment_id'])) { $paidSql .= ', payment_id = :pid'; $paidPar['pid'] = (string) $claim['payment_id']; }
        }
        if ($skip === null) {
            $pdo->prepare("UPDATE vendor_shop_orders SET license_id = :lid$paidSql WHERE id = :oid")
                ->execute(['lid' => $renewId, 'oid' => $order['id']] + $paidPar);
        } else {
            // v3.0.650 — trvalá stopa u objednávky (vendor ji vidí v seznamu i detailu, i když e-mail neodejde)
            // 🔒 v3.0.659 (F1) — stav ve sloupci renewal_skipped (důvod); poznámka je jen čitelná kopie
            // 🔒 v3.0.663 (F-2) — sloupec chybí (ALTER selhal) → jen poznámka jako před 3.0.659 (jen zápis, nikdy čtení).
            //   Dřív UPDATE spadl → rollback → Stripe 500 a opakování donekonečna; upozornění níže odejde i tak.
            $pdo->prepare("UPDATE vendor_shop_orders SET license_id = :lid" . ($flags ? ', renewal_skipped = :skip' : '')
                        . ", notes = CONCAT_WS(:sep, NULLIF(notes, ''), :mark)$paidSql WHERE id = :oid")
                ->execute(['lid' => $renewId, 'oid' => $order['id'], 'sep' => "\n",
                           'mark' => VENDOR_RENEWAL_SKIP_MARK . ': ' . vendor_renewal_skip_text($skip) . '. Vyřešit platbu (vrátit).']
                          + ($flags ? ['skip' => $skip] : []) + $paidPar);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    $lic = $pdo->prepare("SELECT * FROM vendor_licenses WHERE id = :id LIMIT 1");
    $lic->execute(['id' => $renewId]);
    $licRow = $lic->fetch() ?: [];

    if ($skip !== null) {
        // Zákazníkovi NEposíláme „Prodlouženo do …" (nic se neprodloužilo) — vrácení platby řeší dodavatel.
        error_log("vendor_apply_renewal: prodloužení NEprovedeno ($skip) · order={$order['order_no']} · licence #$renewId");
        $how  = vendor_renewal_refund_how($actor, $order);
        $who  = (($order['customer_email'] ?? '') ?: ($licRow['customer_email'] ?? '')) ?: '—';
        $head = 'Objednávka ' . $order['order_no'] . ' (' . number_format((float) ($order['total_kc'] ?? 0), 0, ',', ' ') . ' Kč) '
              . 'je zaplacené prodloužení licence #' . $renewId . ($licRow ? ' (' . ($licRow['license_key'] ?? '—') . ')' : '') . ".\n\n";
        $body = match (true) {
            $skip === 'perpetual'
                => "Licence je koupená a platí navždy — nebylo co prodlužovat, zůstala beze změny.\n\nVrať zákazníkovi platbu ($how) a dej mu vědět ($who).",
            $skip === 'revoked' && !empty($licRow['expires_at'])
                => "Licence je odvolaná — platba ji znovu nezapnula, zůstala beze změny.\n\nBuď licenci obnov a prodluž ručně (platbu si nech), nebo zákazníkovi platbu vrať ($how). Zákazník: $who.",
            $skip === 'revoked'
                => "Licence je odvolaná a nemá datum (po obnovení by platila navždy) — nic neprodlužuj.\n\nVrať zákazníkovi platbu ($how) a dej mu vědět ($who).",
            default
                => "Licence #$renewId už neexistuje — nebylo co prodlužovat.\n\nVrať zákazníkovi platbu ($how) a dej mu vědět ($who).",
        };
        try {
            $sent = function_exists('vendor_send_admin_alert')
                && vendor_send_admin_alert('APPEK — zaplacené prodloužení se neprovedlo (' . $order['order_no'] . ')', $head . $body);
            if (!$sent) error_log('vendor_apply_renewal: upozornění dodavateli se NEodeslalo · order=' . $order['order_no']);
        } catch (Throwable $e) { error_log('vendor_apply_renewal skip alert: ' . $e->getMessage()); }
        if (function_exists('vendor_audit')) {
            vendor_audit($pdo, ['username' => $actor], 'shop_renew_skipped', ['id' => $renewId, 'months' => 0],
                         (string) $order['order_no'] . ' · ' . $skip);
        }
        return ['months' => 0, 'expires_at' => $licRow['expires_at'] ?? null, 'license' => $licRow, 'skipped' => $skip, 'claimed' => $claimed];
    }
    $newExp = !empty($licRow['expires_at']) ? date('j. n. Y', strtotime($licRow['expires_at'])) : '';
    $isRental = !empty($licRow['rental']);
    $obdobi = $isRental ? ($months . ' ' . ($months === 1 ? 'měsíc' : ($months < 5 ? 'měsíce' : 'měsíců')))
                        : ($months % 12 === 0 ? ($months / 12 === 1 ? '1 rok' : ($months / 12) . ' roky') : $months . ' měs.');
    // v3.0.650 — gramatika: „Váš pronájem … je prodloužen" (dřív „Vaše pronájem … je prodloužena")
    $veta = $isRental ? 'Váš pronájem APPEK je prodloužen' : 'Vaše licence APPEK je prodloužena';

    try {
        $to = $order['customer_email'] ?: ($licRow['customer_email'] ?? '');
        if ($to && function_exists('vendor_send_mail')) {
            $html = '<div style="font-family:-apple-system,Segoe UI,Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#1d1d1f">'
                . '<h2 style="margin:0 0 10px">Prodlouženo do ' . htmlspecialchars($newExp) . '</h2>'
                . '<p style="color:#3a3a3c;line-height:1.6">Děkujeme, platba za objednávku <strong>' . htmlspecialchars((string) $order['order_no']) . '</strong> je přijata. '
                . $veta . ' o <strong>' . htmlspecialchars($obdobi) . '</strong>.</p>'
                . '<p style="color:#3a3a3c">Nově platí do <strong>' . htmlspecialchars($newExp) . '</strong>. Aplikace si novou platnost načte sama do pár minut.</p>'
                . '<p style="font-size:13px;color:#86868b">Stav a historii plateb najdete na <a href="https://my.appek.cz" style="color:#BA7517">my.appek.cz</a>.</p></div>';
            vendor_send_mail($to, 'APPEK — prodlouženo do ' . $newExp, $html,
                "Platba přijata. {$veta} o {$obdobi}, platí do {$newExp}. Stav: https://my.appek.cz");
        }
    } catch (Throwable $e) { error_log('vendor_apply_renewal mail: ' . $e->getMessage()); }
    try {
        if (function_exists('vendor_send_admin_notification')) {
            vendor_send_admin_notification($order, ['license_key' => $licRow['license_key'] ?? '—'], 'payment');
        }
    } catch (Throwable $e) { error_log('vendor_apply_renewal admin-notif: ' . $e->getMessage()); }
    if (function_exists('vendor_audit')) {
        vendor_audit($pdo, ['username' => $actor], 'shop_renew_paid', ['id' => $renewId, 'months' => $months], (string) $order['order_no']);
    }
    return ['months' => $months, 'expires_at' => $licRow['expires_at'] ?? null, 'license' => $licRow, 'claimed' => $claimed];
}
