<?php
/**
 * 💳 STRIPE WEBHOOK — handle checkout.session.completed event.
 *
 * URL: /api/stripe_webhook.php
 * Stripe POST sem JSON event. Validujeme přes Stripe-Signature header (HMAC SHA-256).
 *
 * Při checkout.session.completed → označit zaplaceno + vygenerovat licenci + e-mail.
 *
 * v3.0.650 — jen ZAPLACENÁ session (payment_status=paid; odložené metody přes async_payment_succeeded),
 *   ověření částky/měny/objednávky (stripe_session_mismatch), atomické zabrání objednávky,
 *   prodloužení přes vendor_apply_renewal a sdílené vystavení (koupě navždy, pronájem rental=1).
 */

// 🐛 v3.0.466 — NEnačítat api/_license.php: běží jen na master serveru (kde je vendor/),
//   a vendor/_lib.php níže natáhne vendor/_license.php se stejnými funkcemi. Načíst obě =
//   „Cannot redeclare" fatal (500 → zákazník zaplatí, licence se nevystaví).
//   license_generate_with_packages() bereme z vendor/_license.php.

// 🆕 v3.0.355 — webhook je POST-only; jiná metoda neloaduj vendor (na not-configured instalaci fataluje) → čistý 405 místo 500
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    exit('method not allowed');
}

$vendorRoot = realpath(__DIR__ . '/..') . '/vendor';
if (!is_dir($vendorRoot)) {
    http_response_code(503);
    exit;
}
require_once $vendorRoot . '/_lib.php';
require_once $vendorRoot . '/_mail.php';
require_once $vendorRoot . '/_stripe.php';

$payload   = file_get_contents('php://input');
$sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';

if (!stripe_verify_signature($payload, $sigHeader)) {
    http_response_code(400);
    error_log('stripe_webhook: invalid signature');
    echo 'invalid signature';
    exit;
}

$event = json_decode($payload, true);
if (!is_array($event) || empty($event['type'])) {
    http_response_code(400);
    echo 'invalid payload';
    exit;
}

// Checkout Session dokončena (karta) nebo dozaplacena později (odložené metody) — nic jiného
if (!in_array($event['type'], ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
    http_response_code(200);
    echo 'event ignored: ' . $event['type'];
    exit;
}

$session = $event['data']['object'] ?? [];
// 🔒 v3.0.650 — „completed" u odložené platby ještě NENÍ zaplaceno (payment_status=unpaid) → počkej na async_payment_succeeded.
//   'no_payment_required' = objednávka za 0 Kč (kupon) — částku 0 = 0 stejně ověří stripe_session_mismatch níže.
if (!in_array($session['payment_status'] ?? '', ['paid', 'no_payment_required'], true)) {
    http_response_code(200);
    echo 'not paid yet: ' . ($session['payment_status'] ?? '—');
    exit;
}
$orderNo = $session['client_reference_id'] ?? ($session['metadata']['order_no'] ?? '');

if (!$orderNo) {
    http_response_code(400);
    echo 'no order reference';
    exit;
}

try {
    $pdo = vendor_db();
    $stmt = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE order_no = :no LIMIT 1");
    $stmt->execute(['no' => $orderNo]);
    $order = $stmt->fetch();
    if (!$order) {
        http_response_code(404);
        echo 'order not found';
        exit;
    }

    // Idempotence — pokud už paid, jen OK
    if ($order['payment_status'] === 'paid') {
        echo 'already paid';
        exit;
    }

    // 🔒 v3.0.650 — ověř, že platba patří k objednávce a sedí ČÁSTKA + měna (jako GoPay callback)
    $mismatch = stripe_session_mismatch($session, $order);
    if ($mismatch !== null) {
        error_log("stripe_webhook: $mismatch · order=$orderNo — NEoznačeno paid");
        try {
            vendor_send_admin_alert('APPEK — Stripe platba nesedí s objednávkou ' . $orderNo,
                "$mismatch.\nObjednávka NEbyla označena jako zaplacená a licence se nevystavila. Zkontroluj platbu ve Stripe.");
        } catch (Throwable $e) { error_log('stripe_webhook alert: ' . $e->getMessage()); }
        http_response_code(200);  // 200 = Stripe event neopakuje; dořeší dodavatel ručně
        echo 'amount mismatch — not processed';
        exit;
    }

    // 🔒 v3.0.650 — zabere jen JEDNA notifikace (Stripe smí event doručit víckrát → jinak 2 licence)
    require_once __DIR__ . '/_shop_pricing_lib.php';
    if (!shop_claim_paid($pdo, (int) $order['id'], (string) (($session['payment_intent'] ?? '') ?: ($session['id'] ?? '')))) {
        echo 'already paid';
        exit;
    }
    $order['payment_status'] = 'paid';

    // 📈 Serverové GA4 měření (nezávislé na souhlasu/prohlížeči) — každý prodej se započítá
    require_once __DIR__ . '/_ga4_mp.php';
    ga4_mp_purchase($order);

    // 🆕 v3.0.650 — PRODLOUŽENÍ (renew_license_id) se nevystavuje jako nová licence, ale prodlouží stávající
    if ((int) ($order['renew_license_id'] ?? 0) > 0) {
        require_once $vendorRoot . '/_renewal.php';
        $res = vendor_apply_renewal($pdo, $order, 'stripe_webhook');
        echo 'OK · renewal ' . (!$res ? 'already applied'
            : (!empty($res['skipped']) ? 'NOT applied (' . $res['skipped'] . ' — refund)' : 'extended ' . $res['months'] . 'm'));
        exit;
    }

    // v3.0.650 — objednávka už licenci má (např. zrušená po vystavení a znovu zaplacená) → druhou nevystavuj
    if (!empty($order['license_id'])) {
        echo 'OK · paid · license already issued';
        exit;
    }

    // Auto-generate licence — v3.0.650 sdílené vystavení (koupě navždy, PRONÁJEM s datem a rental=1)
    $lic = shop_issue_licence($pdo, $order, "Auto-generated z Stripe · order $orderNo");
    $licenseId = $lic['id'];
    $key = $lic['key'];

    // Auto-email
    try {
        $tpl = vendor_mail_template_license([
            'customer_name'  => $order['customer_name'],
            'customer_email' => $order['customer_email'],
            'license_key'    => $key,
        ], $order);
        vendor_send_mail(
            $order['customer_email'],
            '🔑 Vaše APPEK licence je připravená',
            $tpl['html'], $tpl['text']
        );
    } catch (Throwable $e) { error_log('stripe_webhook mail: ' . $e->getMessage()); }

    vendor_audit($pdo, ['username' => 'stripe_webhook'], 'shop_auto_paid', ['id' => $licenseId, 'license_key' => $key], $orderNo);

    // 🆕 v2.9.208 — admin notifikace (best-effort)
    try {
        if (function_exists('vendor_send_admin_notification')) {
            vendor_send_admin_notification($order, ['license_key' => $key]);
        }
    } catch (Throwable $e) {
        error_log('stripe_webhook admin notification: ' . $e->getMessage());
    }

    http_response_code(200);
    echo 'OK';
} catch (Throwable $e) {
    error_log('stripe_webhook: ' . $e->getMessage());
    http_response_code(500);
    echo 'server error';
}
