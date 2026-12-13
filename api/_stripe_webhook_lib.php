<?php
/**
 * 💳 STRIPE WEBHOOK — zpracování zaplacené platby (logika pro api/stripe_webhook.php).
 *
 * Platba z eshopu jde přes Stripe Checkout (checkout.html → api/stripe_init.php → hostovaná stránka Stripe),
 * a to i Apple Pay a Google Pay, které Stripe nabízí přímo v Checkout:
 *   checkout.session.completed / checkout.session.async_payment_succeeded.
 * v3.0.651 — umí i payment_intent.succeeded s metadata.order_no (PaymentIntent bez Checkout Session).
 *   Zakládal ho jen Payment Request Button (api/stripe_payment_intent.php), který UI nikdy nevolalo;
 *   v3.0.654 je vypnutý → větev zůstává jen obranná. Ve Stripe Dashboardu tuhle událost odebírat NENÍ potřeba.
 *   PaymentIntent vzniklý z Checkout Session naši metadata nemá → ignoruje se (platbu vyřídí checkout.session.*).
 *
 * Tok: podpis → událost → objednávka → (hotová objednávka + JINÁ platba = upozornit dodavatele) → částka + měna
 *   → shop_fulfil_order(): v3.0.654 zabrání i vystavení ATOMICKY, dokončí i „zaplaceno bez licence"
 *   → shop_fulfil_notify() po COMMITu (GA4, e-mail, notifikace, audit).
 * Selže-li vystavení, nezapíše se nic, dodavatel dostane upozornění (shop_fulfil_failure) a endpoint vrátí 500,
 *   takže Stripe doručení zopakuje a objednávku dokončí. Dřív zůstala „paid" bez licence a opakování ji přeskočilo.
 *
 * Endpoint je jen tenký obal (čte tělo + Stripe-Signature, vypíše odpověď), takže se celý tok dá testovat
 * podepsanými falešnými eventy (scripts/tests/test_licence_navzdy_650.php, sekce I a J).
 *
 * Volající musí mít načtené: vendor/_lib.php (vendor_audit, license_generate_with_packages),
 * vendor/_mail.php (vendor_mail_template_license, vendor_send_mail, vendor_send_admin_*) a
 * vendor/_stripe.php (stripe_verify_signature, stripe_session_mismatch, stripe_intent_mismatch).
 */

require_once __DIR__ . '/_shop_pricing_lib.php';   // shop_fulfil_order, shop_fulfil_notify, shop_payment_problem

/**
 * Z události vytáhne zaplacenou platbu, nebo řekne, proč ji přeskočit (odpověď 200 → Stripe neopakuje).
 * Vrací ['skip' => text] | ['kind' => 'session'|'intent', 'object' => …, 'order_no' => …, 'payment_id' => …, 'via' => …].
 *   payment_id = id, pod kterým platbu eviduje objednávka po zaplacení (PaymentIntent; u session za 0 Kč id session).
 */
function stripe_webhook_payment(array $event): array {
    $type = (string) ($event['type'] ?? '');
    $obj  = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];

    // Checkout Session dokončena (karta, Apple Pay, Google Pay) nebo dozaplacena později (odložené metody)
    if ($type === 'checkout.session.completed' || $type === 'checkout.session.async_payment_succeeded') {
        // 🔒 v3.0.650 — „completed" u odložené platby ještě NENÍ zaplaceno (payment_status=unpaid) → počkej na
        //   async_payment_succeeded. 'no_payment_required' = objednávka za 0 Kč (kupon) — 0 = 0 ověří stripe_session_mismatch.
        if (!in_array($obj['payment_status'] ?? '', ['paid', 'no_payment_required'], true)) {
            return ['skip' => 'not paid yet: ' . ($obj['payment_status'] ?? '—')];
        }
        return ['kind' => 'session', 'object' => $obj, 'via' => 'Stripe',
                'order_no'   => (string) ($obj['client_reference_id'] ?? ($obj['metadata']['order_no'] ?? '')),
                'payment_id' => (string) (($obj['payment_intent'] ?? '') ?: ($obj['id'] ?? ''))];
    }

    // v3.0.651 — PaymentIntent s naší metadata.order_no (obranně; zakládání vypnuté v3.0.654, viz hlavička)
    if ($type === 'payment_intent.succeeded') {
        $orderNo = (string) ($obj['metadata']['order_no'] ?? '');
        // PaymentIntent vzniklý z Checkout Session naši metadata nemá (ta je na session) → vyřídí ho
        //   checkout.session.* výše; zpracovat ho i tady = dvakrát tatáž platba
        if ($orderNo === '') return ['skip' => 'event ignored: payment_intent without order_no'];
        if (($obj['status'] ?? '') !== 'succeeded') return ['skip' => 'not paid yet: ' . ($obj['status'] ?? '—')];
        return ['kind' => 'intent', 'object' => $obj, 'via' => 'Stripe (Apple Pay / Google Pay)',
                'order_no' => $orderNo, 'payment_id' => (string) ($obj['id'] ?? '')];
    }

    return ['skip' => 'event ignored: ' . $type];
}

/**
 * Eviduje objednávka právě TUHLE platbu? Opakované doručení, souběh webhook ∥ ověření = ano.
 *   Jiná platba (druhá záložka Checkout, zaplaceno i převodem / přes GoPay, ruční „zaplaceno") = ne.
 *   Zabrání ukládá PaymentIntent (stripe_init před platbou ukládá id session → to ještě „tahle platba" není).
 */
function stripe_webhook_same_payment(array $order, array $pay): bool {
    $pid = (string) ($order['payment_id'] ?? '');
    return $pid !== '' && $pid === (string) ($pay['payment_id'] ?? '');
}

/**
 * 🔒 v3.0.663 (F-1, kontrola 659) — platba k pokusu, který odpojilo ruční „zaplaceno"? stripe_init ukládá id Checkout Session
 *   (cs_…), událost nese session i PaymentIntent → porovná obě. Jen u zaplacené objednávky (ruční „zaplaceno").
 */
function stripe_webhook_detached_match(array $order, array $pay): bool {
    return ($order['payment_status'] ?? '') === 'paid'
        && shop_detached_attempt_match($order, (string) ($pay['object']['id'] ?? ''), (string) ($pay['payment_id'] ?? ''));
}

/** Částka platby z události pro dodavatele, např. „15 980,00 CZK". */
function stripe_webhook_amount_text(array $pay): string {
    $o = $pay['object'] ?? [];
    $cents = ($pay['kind'] ?? '') === 'intent' ? ($o['amount_received'] ?? null) : ($o['amount_total'] ?? null);
    if ($cents === null) return 'částka neuvedena';
    return number_format(((int) $cents) / 100, 2, ',', ' ') . ' ' . strtoupper((string) ($o['currency'] ?? ''));
}

/** Proč je objednávka pro další platbu „hotová" — podle stavu: 'refunded' | 'paid' | 'license_exists' (zrušená s licencí). */
function stripe_webhook_done_reason(array $order): string {
    return match ((string) ($order['payment_status'] ?? '')) {
        'refunded' => 'refunded',
        'paid'     => 'paid',
        default    => 'license_exists',
    };
}

/**
 * 🔔 v3.0.654 (S5) — platba, kterou objednávka nepotřebovala (dřív tiché 200 „already paid“): poznámka + audit
 *   k objednávce a upozornění dodavateli k vrácení — jednou na objednávku a platbu (shop_payment_problem).
 *   $why: 'paid' | 'refunded' | 'repaired' (zaplacená jinak bez licence, teď dokončená)
 *   v3.0.656 — texty jsou společné se GoPay (shop_extra_payment_report); 'license_exists' hlásí shop_fulfil_notify.
 */
function stripe_webhook_report(PDO $pdo, array $order, array $pay, string $why): string {
    return shop_extra_payment_report($pdo, $order, (string) ($pay['payment_id'] ?? ''), stripe_webhook_amount_text($pay),
                                     'Stripe', $why, 'stripe_webhook');
}

/**
 * Zpracuje jedno doručení: podpis → událost → objednávka → ověření platby → stripe_webhook_fulfil().
 * Vrací [HTTP kód, text odpovědi]: 4xx = Stripe doručení zopakuje, 200 = vyřízeno (i „není co dělat").
 * Výjimky (výpadek DB, selhané vystavení) propouští — endpoint z nich udělá 500 a Stripe to zkusí znovu;
 * od v3.0.654 je to bezpečné (zabrání + vystavení jsou jedna transakce, nic se nezapsalo).
 */
function stripe_webhook_handle(PDO $pdo, string $payload, string $sigHeader): array {
    if (!stripe_verify_signature($payload, $sigHeader)) {
        error_log('stripe_webhook: invalid signature');
        return [400, 'invalid signature'];
    }
    $event = json_decode($payload, true);
    if (!is_array($event) || empty($event['type'])) return [400, 'invalid payload'];

    $pay = stripe_webhook_payment($event);
    if (isset($pay['skip'])) return [200, $pay['skip']];
    $orderNo = $pay['order_no'];
    if ($orderNo === '') return [400, 'no order reference'];

    $st = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE order_no = :no LIMIT 1");
    $st->execute(['no' => $orderNo]);
    $order = $st->fetch(PDO::FETCH_ASSOC);
    if (!$order) return [404, 'order not found'];

    $status = (string) $order['payment_status'];
    $same   = stripe_webhook_same_payment($order, $pay);

    // Hotová objednávka (zaplacená s licencí / vrácená): nic nevystavovat. Opakované doručení téže platby = OK;
    //   🔔 v3.0.654 JINÁ platba = zákazník zaplatil znovu → dodavatel ji vrátí (dřív tiché „already paid").
    if ($status === 'refunded' || ($status === 'paid' && !empty($order['license_id']))) {
        if ($same) return [200, 'already paid'];
        // 🔒 v3.0.663 (F-1) — session, kterou odpojilo ruční „zaplaceno": nejspíš TÁŽ platba, jen pozdě → „zkontrolovat" + pi do payment_id
        if (stripe_webhook_detached_match($order, $pay)) {
            shop_detached_payment_report($pdo, $order, (string) $pay['payment_id'], stripe_webhook_amount_text($pay), 'Stripe', false, 'stripe_webhook');
            return [200, 'already paid · manual attempt reported'];
        }
        stripe_webhook_report($pdo, $order, $pay, stripe_webhook_done_reason($order));
        return [200, 'already paid · other payment reported'];
    }

    // 🔒 v3.0.650 — platba patří k objednávce a sedí ČÁSTKA + měna (jako GoPay callback)
    $mismatch = $pay['kind'] === 'intent'
        ? stripe_intent_mismatch($pay['object'], $order)
        : stripe_session_mismatch($pay['object'], $order);
    if ($mismatch !== null) {
        error_log("stripe_webhook: $mismatch · order=$orderNo — NEoznačeno paid");
        // v3.0.654 — poznámka + audit u objednávky; upozornění jen jednou na platbu (Stripe event opakuje)
        shop_payment_problem($pdo, $order, $pay['payment_id'], 'stripe_webhook',
            "Stripe: $mismatch. Objednávka NEoznačena jako zaplacená — zkontroluj platbu ve Stripe, případně ji vrať.",
            'APPEK — Stripe platba nesedí s objednávkou ' . $orderNo,
            "$mismatch.\nObjednávka NEbyla označena jako zaplacená a licence se nevystavila. Zkontroluj platbu ve Stripe.");
        return [200, 'amount mismatch — not processed'];   // 200 = Stripe event neopakuje; dořeší dodavatel ručně
    }

    $res = stripe_webhook_fulfil($pdo, $order, $pay['payment_id'], $pay['via']);

    // 🔔 v3.0.654 — jiná platba, než kterou objednávka eviduje:
    if ($res['status'] === 'already_paid') {
        // souběh: objednávku mezitím vyřídila jiná cesta — téže platby (webhook ∥ ověření) = OK, jiné = vrátit
        if ($res['order'] && !stripe_webhook_same_payment($res['order'], $pay)) {
            if (stripe_webhook_detached_match($res['order'], $pay)) {   // F-1
                shop_detached_payment_report($pdo, $res['order'], (string) $pay['payment_id'], stripe_webhook_amount_text($pay), 'Stripe', false, 'stripe_webhook');
            } else {
                stripe_webhook_report($pdo, $res['order'], $pay, stripe_webhook_done_reason($res['order']));
            }
        }
    } elseif (!$same && $status === 'paid' && !empty($res['repaired'])) {
        if (stripe_webhook_detached_match($order, $pay)) {   // F-1: zaplaceno ručně bez licence + platba k odpojené session
            shop_detached_payment_report($pdo, $res['order'] ?? $order, (string) $pay['payment_id'], stripe_webhook_amount_text($pay), 'Stripe', true, 'stripe_webhook');
        } else {
            stripe_webhook_report($pdo, $res['order'] ?? $order, $pay, 'repaired');   // zaplacená jinak, licence chyběla
        }
    }
    // zrušená objednávka s licencí, znovu zaplacená ('license_exists'): hlásí shop_fulfil_notify — v3.0.656 pro KAŽDOU cestu
    //   (dřív jen tady, a jen když webhook předběhl ověření po návratu)
    return [200, $res['text']];
}

/**
 * 🔑 Ověřená platba → licence (nebo prodloužení). JEDEN tok pro Checkout Session i PaymentIntent.
 *   Volat AŽ po ověření podpisu, objednávky, částky a měny. $via jde do poznámky licence (kudy se platilo).
 * Vrací ['status' => already_paid|issued|license_exists|renewed|renewal_skipped, 'text' => odpověď webhooku,
 *        'order' => objednávka po zpracování (nebo null), 'repaired' => dokončeno „zaplaceno bez licence", …].
 * Výjimku z vystavení propustí (→ 500, Stripe zopakuje) až po upozornění dodavatele.
 */
function stripe_webhook_fulfil(PDO $pdo, array $order, string $paymentId, string $via): array {
    $orderNo = (string) $order['order_no'];
    try {
        $res = shop_fulfil_order($pdo, (int) $order['id'], $paymentId !== '' ? $paymentId : null,
                                 "Auto-generated z $via · order $orderNo", 'stripe_webhook');
    } catch (Throwable $e) {
        shop_fulfil_failure($pdo, $order, 'stripe_webhook', $e, $paymentId);   // poznámka + upozornění dodavateli (max 1× za 6 h)
        throw $e;
    }
    $emailOk = shop_fulfil_notify($pdo, $res, 'stripe_webhook');

    $text = match ($res['status']) {
        'issued'          => !empty($res['repaired']) ? 'OK · completed (order was paid without licence)' : 'OK',
        'license_exists'  => 'OK · paid · license already issued',
        'renewed'         => 'OK · renewal extended ' . (int) ($res['renewal']['months'] ?? 0) . 'm',
        'renewal_skipped' => 'OK · renewal NOT applied (' . ($res['renewal']['skipped'] ?? '?') . ' — refund)',
        default           => 'already paid',      // done / missing — vyřízeno jinou cestou (souběh) nebo vrácená
    };
    $out = ['status' => in_array($res['status'], ['done', 'missing'], true) ? 'already_paid' : $res['status'],
            'text' => $text, 'order' => $res['order'] ?? null, 'repaired' => !empty($res['repaired']), 'email_sent' => $emailOk];
    foreach (['license_id', 'license_key', 'renewal'] as $k) {
        if (array_key_exists($k, $res)) $out[$k] = $res[$k];
    }
    return $out;
}
