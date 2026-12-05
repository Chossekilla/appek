<?php
/**
 * 💳 GOPAY CALLBACK — notification handler.
 *
 * GoPay posílá POST/GET sem po stavu platby. My ověříme přes API
 * (anti-spoofing) a aktualizujeme objednávku + případně vygenerujeme licenci.
 * v3.0.656 — tenký obal: zpracování je v api/_gopay_callback_lib.php (gopay_callback_handle, testy
 *   scripts/tests/test_licence_navzdy_650.php sekce K).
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
require_once __DIR__ . '/_gopay_callback_lib.php';

// ─── Ověř stav přes GoPay API ───────────────────────────────────
$status = gopay_verify_status($paymentId);
if (!$status['ok']) {
    error_log("gopay_callback verify failed: " . ($status['error'] ?? 'unknown') . " · payment_id=$paymentId");
    http_response_code(502);
    echo "verify failed\n";
    exit;
}

try {
    [$code, $text] = gopay_callback_handle(vendor_db(), $paymentId, $status);
} catch (Throwable $e) {
    // výpadek DB apod. → 500, GoPay notifikaci zopakuje (vystavení je atomické, nic se nezapsalo napůl)
    error_log('gopay_callback: ' . $e->getMessage() . " · payment_id=$paymentId");
    [$code, $text] = [500, 'server error'];
}
http_response_code($code);
echo $text . "\n";
