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

// Zaktualizuj payment_id v order
$pdo->prepare("UPDATE vendor_shop_orders SET payment_id = :pid WHERE id = :id")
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

// Stav PAID → označit zaplaceno + vygenerovat licenci + odeslat e-mail
if ($status['state'] === 'PAID' && $order['payment_status'] !== 'paid') {
    // 🔒 v3.0.650 — objednávku zabere jen JEDNA notifikace (souběh dřív = 2 licence, od v648 obě navždy)
    require_once __DIR__ . '/_shop_pricing_lib.php';
    if (!shop_claim_paid($pdo, (int) $order['id'])) {
        echo "OK · already paid\n";
        exit;
    }
    $order['payment_status'] = 'paid';

    // 📈 Serverové GA4 měření (nezávislé na souhlasu/prohlížeči) — každý prodej se započítá (i pronájem)
    require_once __DIR__ . '/_ga4_mp.php';
    ga4_mp_purchase($order);

    // 🆕 PRODLOUŽENÍ (my.appek.cz): objednávka s renew_license_id → posuň expiraci STÁVAJÍCÍ licence.
    //   v3.0.597 — sdílená vendor_apply_renewal() (i pro převod přes vendor „zaplaceno"); typ licence
    //   se NEMĚNÍ (dřív natvrdo rental=1 → roční licence by se prodloužením změnila na pronájem).
    //   v3.0.650 — licence navždy / odvolaná / smazaná se neprodlouží (skipped) → dodavatel dostane upozornění vrátit platbu.
    if ((int) ($order['renew_license_id'] ?? 0) > 0) {
        require_once $vendorRoot . '/_renewal.php';
        $res = vendor_apply_renewal($pdo, $order, 'gopay_callback');
        echo 'OK · paid · renewal ' . (!$res ? 'already applied'
            : (!empty($res['skipped']) ? 'NOT applied (' . $res['skipped'] . ' — refund)' : 'extended ' . $res['months'] . 'm')) . "\n";
        exit;
    }

    // Auto-generate licence (jen pokud ještě není) — v3.0.650 sdílené vystavení: koupě navždy, pronájem s datem
    if (empty($order['license_id'])) {
        $lic = shop_issue_licence($pdo, $order, "Auto-generated z GoPay · order {$order['order_no']}");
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
        } catch (Throwable $e) { error_log('gopay_callback mail: ' . $e->getMessage()); }

        // 🆕 Admin notifikace o PŘIJATÉ PLATBĚ (dřív se nikde nevolala → adminovi maily nechodily)
        try { vendor_send_admin_notification($order, ['license_key' => $key], 'payment'); }
        catch (Throwable $e) { error_log('gopay_callback admin-notif: ' . $e->getMessage()); }

        vendor_audit($pdo, ['username' => 'gopay_callback'], 'shop_auto_paid', ['id' => $licenseId, 'license_key' => $key], $order['order_no']);
    }
    echo "OK · paid · license generated\n";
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
