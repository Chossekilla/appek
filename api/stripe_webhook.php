<?php
/**
 * 💳 STRIPE WEBHOOK — Stripe sem POSTuje události; pravost ověřuje Stripe-Signature (HMAC SHA-256).
 *
 * URL: /api/stripe_webhook.php — ve Stripe (Developers → Webhooks) musí endpoint odebírat:
 *   checkout.session.completed, checkout.session.async_payment_succeeded
 *   Platba jde vždy přes Stripe Checkout — i Apple Pay a Google Pay (Stripe je nabízí přímo v Checkout).
 *   payment_intent.succeeded odebírat NENÍ potřeba (v3.0.654 — obsluha zůstává jen obranná, viz knihovna).
 *
 * Zaplaceno → označit objednávku + vystavit licenci (nebo prodloužit stávající) + e-mail.
 * Celá logika je v api/_stripe_webhook_lib.php (stripe_webhook_handle) — tady jen request a odpověď.
 *
 * v3.0.650 — jen ZAPLACENÁ session (payment_status=paid; odložené metody přes async_payment_succeeded),
 *   ověření částky/měny/objednávky (stripe_session_mismatch), atomické zabrání objednávky,
 *   prodloužení přes vendor_apply_renewal a sdílené vystavení (koupě navždy, pronájem rental=1).
 * v3.0.651 — i payment_intent.succeeded s metadata.order_no (PaymentIntent z Payment Request Buttonu, který
 *   UI nikdy nevolalo — v3.0.654 vypnutý). Ověření stripe_intent_mismatch, pak stejný tok.
 * v3.0.654 — zabrání + vystavení atomicky (selhání = 500 a Stripe zopakuje, dodavatel dostane upozornění),
 *   dokončí i „zaplaceno bez licence"; jiná platba k hotové objednávce = upozornění dodavateli k vrácení.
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
require_once __DIR__ . '/_stripe_webhook_lib.php';

try {
    [$code, $body] = stripe_webhook_handle(vendor_db(), (string) file_get_contents('php://input'),
                                           (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''));
} catch (Throwable $e) {
    error_log('stripe_webhook: ' . $e->getMessage());
    [$code, $body] = [500, 'server error'];   // Stripe doručení zopakuje
}
http_response_code($code);
echo $body;
