<?php
/**
 * 🛒 SHOP STATUS — vrátí status objednávky.
 *
 * GET /api/shop_status.php?order=APPEK-ORD-...   (koupě z e-shopu)
 * GET /api/shop_status.php?order=APPEK-REN-...   (v3.0.656 — obnova z portálu my.appek.cz; dřív 400 → děkovná
 *                                                  stránka po obnově vždy „čeká na platbu" a konverze se nespustila)
 *
 * Vrátí: { order_no, payment_status, has_license, total_kc, renewal, [renewal_not_applied] } — viz shop_status_payload().
 *   has_license = zákazník dostal, co zaplatil (zaplaceno + licence, u obnovy provedené prodloužení).
 *   Zaplacená obnova, která se NEprovedla (licence navždy / odvolaná), má renewal_not_applied a has_license false.
 * Bezpečnost: vrací jen základní stav (žádné platební údaje ani licenční klíč).
 */

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');

require_once __DIR__ . '/_shop_pricing_lib.php';   // shop_order_no_valid, shop_status_payload

$orderNo = trim($_GET['order'] ?? '');
if (!shop_order_no_valid($orderNo)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_order']);
    exit;
}

$vendorRoot = realpath(__DIR__ . '/..') . '/vendor';
if (!is_dir($vendorRoot)) {
    http_response_code(503);
    echo json_encode(['error' => 'vendor_not_available']);
    exit;
}
require_once $vendorRoot . '/_lib.php';

try {
    $pdo = vendor_db();
    $stmt = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE order_no = :no LIMIT 1");
    $stmt->execute(['no' => $orderNo]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        http_response_code(404);
        echo json_encode(['error' => 'order_not_found']);
        exit;
    }

    echo json_encode(shop_status_payload($row));
} catch (Throwable $e) {
    error_log('shop_status: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'server_error']);
}
