<?php
/**
 * 💳 STRIPE PAYMENT INTENT — VYPNUTO (v3.0.654).
 *
 * Endpoint zakládal PaymentIntent pro Payment Request Button (Apple Pay / Google Pay přímo na checkout.html).
 * UI ho nikdy nevolalo — initStripePaymentRequest() v checkout.html byla mrtvá od 74160fe (teď odstraněná):
 * Apple Pay i Google Pay nabízí Stripe přímo v Checkout (api/stripe_init.php → payByStripe).
 * Endpoint byl přitom na apexu veřejný a šel navázat na libovolné order_no (přepsal payment_id a payment_method),
 * proto je vypnutý a vyřazený z whitelistu v api/.htaccess. Soubor zůstává jako stub, aby self-update
 * přepsal starou verzi na všech instalacích. Obsluha payment_intent.succeeded ve webhooku zůstává
 * jen obranná (api/_stripe_webhook_lib.php).
 */
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
http_response_code(410);
echo json_encode(['ok' => false, 'error' => 'gone']);
