<?php
/**
 * 💳 STRIPE SESSION VERIFY — po návratu ze Stripe Checkout ověří platbu hned, bez čekání na webhook.
 *
 * Volá payment-done.html (return URL ze stripe_init: payment-done.html?order=…&session_id=cs_…).
 * Zaplacenou objednávku dokončí stejně jako webhook (atomicky, idempotentně, souběh s webhookem nevadí).
 *
 * GET nebo POST /api/stripe_session_verify.php?session_id=cs_…&order=APPEK-ORD-…   (oba parametry povinné)
 * Vrátí { ok, status: paid|pending|failed|refunded, order_no, total_kc (u paid), note? } — bez klíče a e-mailu.
 *
 * v3.0.654 — celá logika v api/_stripe_verify_lib.php (stripe_verify_handle): ?order= povinný a objednávka se
 *   dohledá dřív než se volá Stripe, limit dotazů na IP, total_kc u každého „paid", „paid" jen s licencí,
 *   odpověď bez licenčního klíče, e-mailu a textu chyby. Tady jen request a odpověď.
 */

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');

require_once __DIR__ . '/_stripe_verify_lib.php';

$sessionId = trim((string) ($_GET['session_id'] ?? $_POST['session_id'] ?? ''));
$orderNo   = trim((string) ($_GET['order'] ?? $_POST['order'] ?? ''));

// špatný vstup → 400 hned (bez DB a bez Stripe)
$bad = stripe_verify_input_error($sessionId, $orderNo);
if ($bad !== null) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $bad]);
    exit;
}

$vendorRoot = realpath(__DIR__ . '/..') . '/vendor';
if (!is_dir($vendorRoot)) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'vendor_not_configured']);
    exit;
}
require_once $vendorRoot . '/_lib.php';      // + vendor/_license.php (license_generate_with_packages)
require_once $vendorRoot . '/_mail.php';
require_once $vendorRoot . '/_stripe.php';

try {
    [$code, $out] = stripe_verify_handle(vendor_db(), $sessionId, $orderNo, stripe_verify_client_ip($_SERVER), 'stripe_get_session');
} catch (Throwable $e) {
    error_log('stripe_session_verify: ' . $e->getMessage());
    [$code, $out] = [500, ['ok' => false, 'error' => 'server_error']];
}
http_response_code($code);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
