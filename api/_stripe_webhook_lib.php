<?php
/**
 * 💳 STRIPE WEBHOOK — zpracování zaplacené platby (logika pro api/stripe_webhook.php).
 *
 * v3.0.651 — dvě cesty platby přes Stripe, JEDEN tok vystavení:
 *   • Checkout Session (přesměrování na Stripe, api/stripe_init.php):
 *       checkout.session.completed / checkout.session.async_payment_succeeded
 *   • PaymentIntent z Payment Request Button na checkout.html (Apple Pay / Google Pay bez přesměrování,
 *     api/stripe_payment_intent.php): payment_intent.succeeded s metadata.order_no.
 *     Dřív webhook tuhle událost ignoroval → zákazník zaplatil, objednávka zůstala „pending", licence nepřišla.
 * Obě cesty ověří, že platba patří k objednávce a sedí částka + měna (stripe_session_mismatch /
 * stripe_intent_mismatch), a pak jdou stejným tokem stripe_webhook_fulfil(): atomické zabrání objednávky →
 * prodloužení (vendor_apply_renewal) / vystavení licence (shop_issue_licence) → e-mail, audit, notifikace.
 *
 * Endpoint je jen tenký obal (čte tělo + Stripe-Signature, vypíše odpověď), takže se celý tok dá testovat
 * podepsanými falešnými eventy (scripts/tests/test_licence_navzdy_650.php, sekce I).
 *
 * Volající musí mít načtené: vendor/_lib.php (vendor_audit, license_generate_with_packages),
 * vendor/_mail.php (vendor_mail_template_license, vendor_send_mail, vendor_send_admin_*) a
 * vendor/_stripe.php (stripe_verify_signature, stripe_session_mismatch, stripe_intent_mismatch).
 */

require_once __DIR__ . '/_shop_pricing_lib.php';   // shop_claim_paid, shop_issue_licence

/**
 * Z události vytáhne zaplacenou platbu, nebo řekne, proč ji přeskočit (odpověď 200 → Stripe neopakuje).
 * Vrací ['skip' => text] | ['kind' => 'session'|'intent', 'object' => …, 'order_no' => …, 'payment_id' => …, 'via' => …].
 */
function stripe_webhook_payment(array $event): array {
    $type = (string) ($event['type'] ?? '');
    $obj  = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];

    // Checkout Session dokončena (karta) nebo dozaplacena později (odložené metody)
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

    // 🆕 v3.0.651 — Apple Pay / Google Pay z checkout.html: PaymentIntent bez Checkout Session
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
 * Zpracuje jedno doručení: podpis → událost → objednávka → ověření platby → stripe_webhook_fulfil().
 * Vrací [HTTP kód, text odpovědi]: 4xx = Stripe doručení zopakuje, 200 = vyřízeno (i „není co dělat").
 * Výjimky (např. výpadek DB) propouští — endpoint z nich udělá 500, aby to Stripe zkusil znovu.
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
    if ($order['payment_status'] === 'paid') return [200, 'already paid'];   // idempotence

    // 🔒 v3.0.650 — platba patří k objednávce a sedí ČÁSTKA + měna (jako GoPay callback)
    $mismatch = $pay['kind'] === 'intent'
        ? stripe_intent_mismatch($pay['object'], $order)
        : stripe_session_mismatch($pay['object'], $order);
    if ($mismatch !== null) {
        error_log("stripe_webhook: $mismatch · order=$orderNo — NEoznačeno paid");
        try {
            vendor_send_admin_alert('APPEK — Stripe platba nesedí s objednávkou ' . $orderNo,
                "$mismatch.\nObjednávka NEbyla označena jako zaplacená a licence se nevystavila. Zkontroluj platbu ve Stripe.");
        } catch (Throwable $e) { error_log('stripe_webhook alert: ' . $e->getMessage()); }
        return [200, 'amount mismatch — not processed'];   // 200 = Stripe event neopakuje; dořeší dodavatel ručně
    }

    return [200, stripe_webhook_fulfil($pdo, $order, $pay['payment_id'], $pay['via'])['text']];
}

/**
 * 🔑 Ověřená platba → licence. JEDEN tok pro Checkout Session i PaymentIntent (Apple Pay / Google Pay).
 *   Volat AŽ po ověření podpisu, objednávky, částky a měny. $via jde do poznámky licence (kudy se platilo).
 * Vrací ['status' => already_paid|renewal_done|renewal_skipped|renewed|license_exists|issued, 'text' => odpověď webhooku, …].
 */
function stripe_webhook_fulfil(PDO $pdo, array $order, string $paymentId, string $via): array {
    $orderNo = (string) $order['order_no'];

    // 🔒 v3.0.650 — zabere jen JEDNA notifikace (Stripe smí event doručit víckrát i souběžně → jinak 2 licence)
    if (!shop_claim_paid($pdo, (int) $order['id'], $paymentId)) {
        return ['status' => 'already_paid', 'text' => 'already paid'];
    }
    $order['payment_status'] = 'paid';

    // 📈 Serverové GA4 měření (nezávislé na souhlasu/prohlížeči) — každý prodej se započítá
    if (!function_exists('ga4_mp_purchase')) require_once __DIR__ . '/_ga4_mp.php';
    ga4_mp_purchase($order);

    // 🆕 v3.0.650 — PRODLOUŽENÍ (renew_license_id) se nevystavuje jako nová licence, ale prodlouží stávající
    if ((int) ($order['renew_license_id'] ?? 0) > 0) {
        if (!function_exists('vendor_apply_renewal')) require_once dirname(__DIR__) . '/vendor/_renewal.php';
        $res = vendor_apply_renewal($pdo, $order, 'stripe_webhook');
        if (!$res) return ['status' => 'renewal_done', 'text' => 'OK · renewal already applied'];
        if (!empty($res['skipped'])) {
            return ['status' => 'renewal_skipped', 'renewal' => $res, 'text' => 'OK · renewal NOT applied (' . $res['skipped'] . ' — refund)'];
        }
        return ['status' => 'renewed', 'renewal' => $res, 'text' => 'OK · renewal extended ' . $res['months'] . 'm'];
    }

    // v3.0.650 — objednávka už licenci má (např. zrušená po vystavení a znovu zaplacená) → druhou nevystavuj
    if (!empty($order['license_id'])) {
        return ['status' => 'license_exists', 'text' => 'OK · paid · license already issued'];
    }

    // v3.0.650 — sdílené vystavení (koupě navždy, PRONÁJEM s datem a rental=1)
    $lic = shop_issue_licence($pdo, $order, "Auto-generated z $via · order $orderNo");

    $emailOk = false;
    try {
        $tpl = vendor_mail_template_license([
            'customer_name'  => $order['customer_name'],
            'customer_email' => $order['customer_email'],
            'license_key'    => $lic['key'],
        ], $order);
        $emailOk = (bool) vendor_send_mail($order['customer_email'], '🔑 Vaše APPEK licence je připravená', $tpl['html'], $tpl['text']);
    } catch (Throwable $e) { error_log('stripe_webhook mail: ' . $e->getMessage()); }

    vendor_audit($pdo, ['username' => 'stripe_webhook'], 'shop_auto_paid', ['id' => $lic['id'], 'license_key' => $lic['key']], $orderNo);

    // 🆕 v2.9.208 — admin notifikace (best-effort)
    try {
        if (function_exists('vendor_send_admin_notification')) {
            vendor_send_admin_notification($order, ['license_key' => $lic['key']]);
        }
    } catch (Throwable $e) { error_log('stripe_webhook admin notification: ' . $e->getMessage()); }

    return ['status' => 'issued', 'license_id' => $lic['id'], 'license_key' => $lic['key'], 'email_sent' => $emailOk, 'text' => 'OK'];
}
