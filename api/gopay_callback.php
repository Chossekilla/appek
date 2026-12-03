<?php
/**
 * 💳 GOPAY CALLBACK — notification handler.
 *
 * GoPay posílá POST/GET sem po stavu platby. My ověříme přes API
 * (anti-spoofing) a aktualizujeme objednávku + případně vygenerujeme licenci.
 *
 * URL: /api/gopay_callback.php?id=PAYMENT_ID
 */

header('Content-Type: text/plain; charset=UTF-8');

// 🐛 v3.0.466 — NEnačítat api/_license.php: tento endpoint běží jen na master serveru
//   (kde existuje vendor/), a vendor/_lib.php níže natáhne vendor/_license.php se
//   stejnými (identickými) funkcemi. Načíst obě = „Cannot redeclare" fatal (500 →
//   zákazník zaplatí, licence se nevystaví). license_generate_with_packages() bereme
//   z vendor/_license.php. Bez vendor/ endpoint stejně 503 dřív, než ji potřebuje.

// 🆕 v3.0.355 — bez payment id neloaduj vendor knihovny (na not-configured instalaci fatalují) → čistý 400 místo 500
$paymentId = trim($_GET['id'] ?? $_POST['id'] ?? '');
if ($paymentId === '') {
    http_response_code(400);
    echo "missing payment id\n";
    exit;
}

// Načti vendor knihovny
$vendorRoot = realpath(__DIR__ . '/..') . '/vendor';
if (!is_dir($vendorRoot)) {
    http_response_code(503);
    echo "vendor not available\n";
    exit;
}
require_once $vendorRoot . '/_lib.php';
require_once $vendorRoot . '/_mail.php';
require_once $vendorRoot . '/_gopay.php';

// ─── Ověř stav přes GoPay API ───────────────────────────────────
$status = gopay_verify_status($paymentId);
if (!$status['ok']) {
    error_log("gopay_callback verify failed: " . ($status['error'] ?? 'unknown') . " · payment_id=$paymentId");
    http_response_code(502);
    echo "verify failed\n";
    exit;
}

$pdo = vendor_db();

// Najdi objednávku podle order_number
$orderNo = $status['order_number'];
$stmt = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE order_no = :no LIMIT 1");
$stmt->execute(['no' => $orderNo]);
$order = $stmt->fetch();

if (!$order) {
    error_log("gopay_callback: order $orderNo not found");
    http_response_code(404);
    echo "order not found\n";
    exit;
}

// Zaktualizuj payment_id v NEvyřízené objednávce. 🔒 v3.0.654 — zaplacenou / vrácenou nepřepisovat: payment_id
//   je platba, která ji zaplatila (podle něj Stripe ověření i webhook poznají „tutéž platbu" a jinou nahlásí).
$pdo->prepare("UPDATE vendor_shop_orders SET payment_id = :pid WHERE id = :id AND payment_status IN ('pending', 'failed', 'cancelled')")
    ->execute(['pid' => $paymentId, 'id' => $order['id']]);

// 🔒 v3.0.353 — ověř ČÁSTKU (jinak: zaplatit míň, dostat licenci na drahý balíček)
$_paidKc = (float) ($status['amount_kc'] ?? 0);
$_dueKc  = (float) ($order['total_kc'] ?? 0);
if ($status['state'] === 'PAID' && $_paidKc > 0 && abs($_paidKc - $_dueKc) > 0.01) {
    error_log("gopay_callback: amount mismatch order=$orderNo paid=$_paidKc due=$_dueKc — NEoznačeno paid");
    http_response_code(409);
    echo "amount mismatch\n";
    exit;
}
// 🔒 v3.0.650 — ověř i MĚNU: stejné číslo v HUF ≠ v Kč (objednávky jsou v CZK, viz shop_buy)
$_paidCur = strtoupper((string) ($status['raw']['currency'] ?? ''));
if ($status['state'] === 'PAID' && $_paidCur !== '' && $_paidCur !== 'CZK') {
    error_log("gopay_callback: currency mismatch order=$orderNo paid_currency=$_paidCur — NEoznačeno paid");
    try {
        vendor_send_admin_alert('APPEK — GoPay platba v jiné měně: ' . $orderNo,
            "Platba objednávky $orderNo přišla v měně $_paidCur (objednávka je v Kč).\n"
            . 'Objednávka NEbyla označena jako zaplacená a licence se nevystavila. Zkontroluj platbu v GoPay a vrať ji.');
    } catch (Throwable $e) { error_log('gopay_callback alert: ' . $e->getMessage()); }
    http_response_code(409);
    echo "currency mismatch\n";
    exit;
}

// Stav PAID → zaplaceno + licence (nebo prodloužení) + e-mail
//   🔒 v3.0.654 — zabrání i vystavení ATOMICKY přes shop_fulfil_order() (dřív shop_claim_paid zapsal „paid" sám
//   a když vystavení spadlo, další notifikace objednávku přeskočily → zaplaceno bez licence). Dokončí i starší
//   „zaplaceno bez licence". Prodloužení (my.appek.cz) jde přes vendor_apply_renewal() ve stejné transakci —
//   typ licence se NEMĚNÍ; licence navždy / odvolaná / smazaná se neprodlouží → dodavatel vrátí platbu.
if ($status['state'] === 'PAID' && !($order['payment_status'] === 'paid' && !empty($order['license_id']))) {
    require_once __DIR__ . '/_shop_pricing_lib.php';
    try {
        $res = shop_fulfil_order($pdo, (int) $order['id'], $paymentId, "Auto-generated z GoPay · order {$order['order_no']}", 'gopay_callback');
    } catch (Throwable $e) {
        shop_fulfil_failure($pdo, $order, 'gopay_callback', $e);   // upozornění dodavateli (max 1× za 6 h)
        http_response_code(500);                                    // nic se nezapsalo → další notifikace dokončí
        echo "server error\n";
        exit;
    }
    shop_fulfil_notify($pdo, $res, 'gopay_callback');               // GA4 (jen při zabrání), e-mail, notifikace, audit
    echo match ($res['status']) {
        'issued'          => 'OK · paid · license generated',
        'license_exists'  => 'OK · paid · license already issued',
        'renewed'         => 'OK · paid · renewal extended ' . (int) ($res['renewal']['months'] ?? 0) . 'm',
        'renewal_skipped' => 'OK · paid · renewal NOT applied (' . ($res['renewal']['skipped'] ?? '?') . ' — refund)',
        default           => 'OK · already paid',
    } . "\n";
    exit;
}

// Stav CANCELED → označit zrušeno
if (in_array($status['state'], ['CANCELED', 'TIMEOUTED'], true) && $order['payment_status'] === 'pending') {
    $pdo->prepare("UPDATE vendor_shop_orders SET payment_status = 'cancelled' WHERE id = :id")
        ->execute(['id' => $order['id']]);
    echo "OK · cancelled\n";
    exit;
}

// Stav PAYMENT_METHOD_CHOSEN / AUTHORIZED → ještě čekáme
echo "OK · state={$status['state']}\n";
