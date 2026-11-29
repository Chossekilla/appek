<?php
/**
 * 💳 STRIPE SESSION VERIFY — server-side ověření zda Stripe Checkout Session byla zaplacena.
 *
 * Volá payment-done.html PO redirectu z Stripe, aby NEČEKAL na webhook
 * (který může selhat / není nakonfigurován). Endpoint dělá to samé co webhook:
 *   1. Načte session ze Stripe API
 *   2. Pokud paid → mark order paid, generate license, send email (idempotentní)
 *   3. Vrátí { ok, status, license_key?, email? }
 *
 * GET nebo POST /api/stripe_session_verify.php?session_id=cs_xxx[&order=APPEK-ORD-...]
 *
 * Bezpečnost: session_id obsahuje cs_live_ / cs_test_ + cca 60 znaků náhody;
 * útočník by ji musel uhodnout. Endpoint je veřejný (po platbě se na něj
 * dotazuje payment-done.html bez auth).
 */

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');

$sessionId = trim($_GET['session_id'] ?? $_POST['session_id'] ?? '');
$orderNoIn = trim($_GET['order'] ?? $_POST['order'] ?? '');

if (!$sessionId || !preg_match('/^cs_(test|live)_[A-Za-z0-9]{20,}$/', $sessionId)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_session_id']);
    exit;
}

$vendorRoot = realpath(__DIR__ . '/..') . '/vendor';
if (!is_dir($vendorRoot)) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'vendor_not_configured']);
    exit;
}

require_once $vendorRoot . '/_lib.php';
require_once $vendorRoot . '/_mail.php';
require_once $vendorRoot . '/_stripe.php';
require_once $vendorRoot . '/_license.php';

try {
    // 1) Načti session ze Stripe API
    $session = stripe_request('GET', '/checkout/sessions/' . $sessionId);
    if (!($session['ok'] ?? false)) {
        http_response_code(502);
        echo json_encode(['ok' => false, 'error' => 'stripe_api_failed', 'detail' => $session['error'] ?? 'unknown']);
        exit;
    }

    $stripePaymentStatus = $session['payment_status'] ?? 'unpaid';  // 'paid' | 'unpaid' | 'no_payment_required'
    $stripeStatus = $session['status'] ?? 'open';                    // 'open' | 'complete' | 'expired'
    // 🔒 v3.0.650 — objednávku určuje SESSION (client_reference_id), ne parametr ?order= z prohlížeče
    //   (dřív: jedna zaplacená session + cizí ?order= → „zaplatila" libovolnou objednávku).
    $orderNo = (string) ($session['client_reference_id'] ?? ($session['metadata']['order_no'] ?? ''));

    if (!$orderNo) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'missing_order_no']);
        exit;
    }
    if ($orderNoIn !== '' && !hash_equals($orderNo, $orderNoIn)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'order_mismatch']);
        exit;
    }

    // 2) Najdi order v DB
    $pdo = vendor_db();
    $stmt = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE order_no = :no LIMIT 1");
    $stmt->execute(['no' => $orderNo]);
    $order = $stmt->fetch();

    if (!$order) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'order_not_found']);
        exit;
    }

    // 3) Pokud už paid → idempotent return
    if ($order['payment_status'] === 'paid') {
        echo json_encode([
            'ok' => true,
            'status' => 'paid',
            'order_no' => $orderNo,
            'license_key' => $order['license_key'] ?? null,
            'email' => $order['customer_email'],
            'note' => 'already_processed',
        ]);
        exit;
    }

    // 4) Pokud Stripe říká NOT paid → vrátit pending/failed bez akce
    // v3.0.650 — 'no_payment_required' = objednávka za 0 Kč (kupon); částku 0 = 0 ověří stripe_session_mismatch
    if (!in_array($stripePaymentStatus, ['paid', 'no_payment_required'], true)) {
        $st = ($stripeStatus === 'expired') ? 'failed' : 'pending';
        echo json_encode([
            'ok' => true,
            'status' => $st,
            'order_no' => $orderNo,
            'stripe_payment_status' => $stripePaymentStatus,
            'stripe_status' => $stripeStatus,
        ]);
        exit;
    }

    // 5) Stripe říká PAID — provedeme stejný workflow jako webhook
    // 🔒 v3.0.650 — sedí částka + měna s objednávkou? (jinak NEoznačit, dořeší dodavatel)
    $mismatch = stripe_session_mismatch($session, $order);
    if ($mismatch !== null) {
        error_log("stripe_session_verify: $mismatch · order=$orderNo — NEoznačeno paid");
        try {
            vendor_send_admin_alert('APPEK — Stripe platba nesedí s objednávkou ' . $orderNo,
                "$mismatch.\nObjednávka NEbyla označena jako zaplacená a licence se nevystavila. Zkontroluj platbu ve Stripe.");
        } catch (Throwable $e) { error_log('stripe_session_verify alert: ' . $e->getMessage()); }
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => 'amount_mismatch', 'order_no' => $orderNo]);
        exit;
    }

    // 🔒 v3.0.650 — zabere jen jedna cesta (tahle často běží souběžně s webhookem → jinak 2 licence)
    require_once __DIR__ . '/_shop_pricing_lib.php';
    if (!shop_claim_paid($pdo, (int) $order['id'], (string) (($session['payment_intent'] ?? '') ?: $session['id']))) {
        $again = $pdo->prepare("SELECT license_key, customer_email FROM vendor_shop_orders WHERE id = :id");
        $again->execute(['id' => $order['id']]);
        $o2 = $again->fetch() ?: [];
        echo json_encode(['ok' => true, 'status' => 'paid', 'order_no' => $orderNo,
                          'license_key' => $o2['license_key'] ?? null, 'email' => $o2['customer_email'] ?? $order['customer_email'],
                          'note' => 'already_processed']);
        exit;
    }
    $order['payment_status'] = 'paid';

    // 📈 Serverové GA4 měření (nezávislé na souhlasu/prohlížeči) — každý prodej se započítá
    require_once __DIR__ . '/_ga4_mp.php';
    ga4_mp_purchase($order);

    // 🆕 v3.0.650 — PRODLOUŽENÍ (renew_license_id) → prodlouží stávající licenci, žádný nový klíč
    if ((int) ($order['renew_license_id'] ?? 0) > 0) {
        require_once $vendorRoot . '/_renewal.php';
        $res = vendor_apply_renewal($pdo, $order, 'stripe_session_verify');
        echo json_encode(['ok' => true, 'status' => 'paid', 'order_no' => $orderNo, 'email' => $order['customer_email'],
                          'note' => !$res ? 'already_processed' : (!empty($res['skipped']) ? 'renewal_not_applied' : 'renewed')]);
        exit;
    }

    // v3.0.650 — objednávka už licenci má (zrušená po vystavení a znovu zaplacená) → druhou nevystavuj
    if (!empty($order['license_id'])) {
        echo json_encode(['ok' => true, 'status' => 'paid', 'order_no' => $orderNo, 'license_key' => $order['license_key'] ?? null,
                          'email' => $order['customer_email'], 'note' => 'already_processed']);
        exit;
    }

    // Generate license — v3.0.650 sdílené vystavení (koupě navždy, PRONÁJEM s datem a rental=1)
    $lic = shop_issue_licence($pdo, $order, "Auto-generated z stripe_session_verify (Stripe) · order $orderNo");
    $licenseId = $lic['id'];
    $key = $lic['key'];

    // Send license email
    $emailOk = false;
    try {
        $tpl = vendor_mail_template_license([
            'customer_name'  => $order['customer_name'],
            'customer_email' => $order['customer_email'],
            'license_key'    => $key,
        ], $order);
        $emailOk = vendor_send_mail(
            $order['customer_email'],
            '🔑 Vaše APPEK licence — ' . $key,
            $tpl['html'], $tpl['text']
        );
    } catch (Throwable $e) {
        error_log('stripe_session_verify mail: ' . $e->getMessage());
    }

    vendor_audit($pdo, ['username' => 'stripe_session_verify'], 'shop_auto_paid_verify',
        ['id' => $licenseId, 'license_key' => $key], $orderNo);

    // 🆕 v2.9.208 — admin notifikace (besta-effort, neblokuje response)
    try {
        if (function_exists('vendor_send_admin_notification')) {
            vendor_send_admin_notification($order, ['license_key' => $key]);
        }
    } catch (Throwable $e) {
        error_log('stripe_session_verify admin notification: ' . $e->getMessage());
    }

    echo json_encode([
        'ok' => true,
        'status' => 'paid',
        'order_no' => $orderNo,
        'license_key' => $key,
        'email' => $order['customer_email'],
        'email_sent' => $emailOk,
    ]);
} catch (Throwable $e) {
    error_log('stripe_session_verify: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'server_error', 'detail' => $e->getMessage()]);
}
