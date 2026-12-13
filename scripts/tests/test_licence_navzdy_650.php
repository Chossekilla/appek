<?php
/**
 * CLI test v3.0.650 (LOKÁLNĚ, nikdy na produkci):  php scripts/tests/test_licence_navzdy_650.php
 *
 * Koupená licence = NAVŽDY. Ověřuje:
 *   A) vystavení licence po platbě (shop_issue_licence): koupě → bez data, pronájem → rental=1 + datum,
 *      balíček zdarma na licenci, objednávka svázaná; prodloužení se jako nová licence NEvystaví
 *   B) atomické zabrání objednávky (shop_claim_paid) — druhá notifikace téže platby nic nevystaví
 *   C) košík bez core (has_core)
 *   D) prodloužení (vendor_apply_renewal): licence navždy zůstane navždy (+ upozornění dodavateli),
 *      licence s datem / pronájem se prodlouží, druhé volání nic neudělá
 *   E) heartbeat vendor_hb_expires + SIMULACE KLIENTŮ v3.0.301–HEAD (license_validity z git tagů):
 *      po převodu na „navždy" nesmí žádná verze nechat staré datum
 *   F) portál my.appek.cz: my_can_renew / my_renewal_unneeded
 *   I) v3.0.651 Stripe webhook s PODEPSANÝMI falešnými eventy: Checkout Session (i Apple Pay / Google Pay)
 *      a obranná větev payment_intent.succeeded s naší metadata — licence / prodloužení, částka + měna,
 *      PaymentIntent z Checkout Session ignoruje
 *   J) v3.0.654: S1 zabrání + vystavení atomicky (trigger shodí vystavení → nic se nezapíše, retry dokončí,
 *      upozornění jednou), dokončení „zaplaceno bez licence", SOUBĚH procesů (webhook ∥ webhook ∥ ověření)
 *      → právě jedna licence; S2 total_kc v každém „paid"; S3 víc podpisů v1; S4 ověření po návratu
 *      (?order= povinný, cizí session, limit na IP, bez klíče); S5 platba navíc → poznámka + audit + upozornění
 *      jednou; S6/S7 Payment Request Button pryč (stub 410, mimo whitelist apexu)
 *   K) v3.0.656 (kontrola 654): obnova APPEK-REN v shop_status + neprovedená obnova není úspěch (shop_status, ověření,
 *      payment-done v node), GoPay callback (gopay_callback_handle): nesoulad částky / měny a druhá platba → upozornění
 *      jednou, N1 v obou pořadích + GoPay, N2 poznámka „PLATBA PŘIJATA – LICENCE NEVYSTAVENA" + ruční dokončení
 *   L) v3.0.659 (kontrola 656): F1 stavy plateb ve sloupcích, ne v poznámce (podvržená značka → žádný box ani tlačítko,
 *      vykresleno přes vendor/shop.php), F2 ruční „zaplaceno" zahodí pokus o platbu, F3 „Zrušit" jen čekající /
 *      neúspěšnou, NF1 tatáž platba = no-op, GoPay jiný stav nepřepíše payment_id u objednávky s licencí, migrace
 *      sloupců na čisté DB (tabulka z vendor/_schema.sql), hledání ve vendoru s EMULATE_PREPARES=false
 *   M) v3.0.663 (kontrola 659): F-1 ruční „zaplaceno" pokus o platbu odpojí (detached_payment_id) → pozdní potvrzení
 *      téhož pokusu = „zkontrolovat" + platba zpět v payment_id (GoPay koupě i obnova z portálu, Stripe webhook,
 *      ověření po návratu; N2 bez falešného upozornění), JINÁ platba dál „platba navíc"; F-2 starší DB bez práva
 *      ALTER (podvržené PDO) → zápis jen do poznámky, 200 místo 500, upozornění jednou; F-4 záznam systému jen
 *      potvrzený sloupcem (sekce L); F-5 sloupce rovnou ve vendor/_schema.sql (sekce L 1)
 *
 * Pracuje ve SCRATCH databázi appek_t650 (tabulky zkopírované z lokální vendor DB) — lokální vendor
 * data ani produkci nemění. E-maily jsou podvržené (nic se neodesílá), GA4 taky, Stripe se nevolá
 * (ověření po návratu dostává podvrženou session). Webhook secret je testovací a leží jen ve scratch
 * vendor_settings. Sekce J spouští souběžné procesy tohoto souboru (--worker) proti téže scratch DB.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$repo = realpath(__DIR__ . '/../..');
chdir($repo);

// ── podvržené e-maily (definované DŘÍV než cokoli z vendoru) ──
$GLOBALS['MAILS'] = [];
function vendor_send_mail($to, $subj, $html, $text = null, $reply = null, &$err = null) { $GLOBALS['MAILS'][] = ['to' => $to, 'subj' => $subj, 'html' => $html, 'text' => $text]; return true; }
// $GLOBALS['ALERT_FAIL'] = true → upozornění „neodejde" (chybí adresa dodavatele / SMTP) a vrátí false
function vendor_send_admin_alert($subj, $text) {
    if (!empty($GLOBALS['ALERT_FAIL'])) return false;
    $GLOBALS['MAILS'][] = ['to' => 'ADMIN-ALERT', 'subj' => $subj, 'text' => $text];
    return true;
}
function vendor_send_admin_notification($o, $l, $k = 'payment') { $GLOBALS['MAILS'][] = ['to' => 'ADMIN-NOTIF', 'kind' => $k]; return true; }
function vendor_mail_template_license(array $l, array $o = []): array { return ['html' => 'KLÍČ ' . $l['license_key'], 'text' => 'KLÍČ ' . $l['license_key']]; }
// GA4 Measurement Protocol — nic neodesílat, jen zapsat (api/_ga4_mp.php by navíc natáhl skutečný _mail.php)
$GLOBALS['GA4'] = [];
function ga4_mp_purchase(array $order, bool $debug = false): string { $GLOBALS['GA4'][] = $order['order_no'] ?? ''; return ''; }
// Stripe nastavení ze SCRATCH DB (vendor/_stripe.php čte totéž z vendor DB) → testovací webhook secret
function stripe_settings(): array {
    $rows = $GLOBALS['pdo']->query("SELECT `key`, `value` FROM vendor_settings WHERE `key` LIKE 'stripe_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
    return $rows + ['stripe_enabled' => '0', 'stripe_webhook_secret' => ''];
}

require $repo . '/vendor/_lib.php';          // vendor_audit, license_generate_with_packages, license_packages
require $repo . '/vendor/_renewal.php';
require $repo . '/api/_shop_pricing_lib.php';

$fails = 0; $oks = 0;
function ok($cond, string $msg) { global $fails, $oks; if ($cond) { $oks++; } else { $fails++; echo "  ✗ $msg\n"; } }
function section(string $t) { echo "\n── $t\n"; }

// ── scratch DB ──
$SCR = 'appek_t650';
if (VENDOR_DB_NAME === $SCR) { echo "STOP: scratch DB = vendor DB\n"; exit(2); }

// ── WORKER pro souběh (sekce J): php test_licence_navzdy_650.php --worker wh|verify START < vstup.json
//    Jeden proces = jedno doručení webhooku (wh) nebo jedno ověření po návratu (verify) proti SCRATCH DB,
//    bez přípravy (nic nemaže). START = microtime, kdy všechny procesy vyrazí najednou. Výsledek JSON na stdout.
if (($argv[1] ?? '') === '--worker') {
    ini_set('display_errors', 'stderr');
    $pdo = new PDO('mysql:host=' . VENDOR_DB_HOST . ";dbname=$SCR;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS,
                   [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $src = file_get_contents($repo . '/vendor/_stripe.php');
    if (preg_match('/function stripe_shop_currency\(\): string \{[^\n]*\}/', $src, $mf)) eval($mf[0]);
    foreach (['stripe_session_mismatch', 'stripe_intent_mismatch', 'stripe_verify_signature'] as $f) {
        if (preg_match('/function ' . $f . '\(.*?\n\}/s', $src, $mf)) eval($mf[0]);
    }
    require $repo . '/api/_stripe_webhook_lib.php';
    require $repo . '/api/_stripe_verify_lib.php';
    $in = json_decode((string) stream_get_contents(STDIN), true) ?: [];
    $start = (float) ($argv[3] ?? 0);
    if ($start > microtime(true)) time_sleep_until($start);
    $t0 = microtime(true);
    try {
        if (($argv[2] ?? '') === 'verify') {
            [$code, $body] = stripe_verify_handle($pdo, (string) $in['session_id'], (string) $in['order_no'], (string) $in['ip'],
                                                  fn(string $sid) => (array) $in['session']);
        } else {
            $secret = (string) $pdo->query("SELECT `value` FROM vendor_settings WHERE `key` = 'stripe_webhook_secret'")->fetchColumn();
            $t = time();
            [$code, $body] = stripe_webhook_handle($pdo, (string) $in['payload'], "t=$t,v1=" . hash_hmac('sha256', $t . '.' . $in['payload'], $secret));
        }
    } catch (Throwable $e) { [$code, $body] = [500, 'EXCEPTION ' . $e->getMessage()]; }
    echo json_encode(['code' => $code, 'body' => $body, 'mails' => $GLOBALS['MAILS'], 'ga4' => $GLOBALS['GA4'],
                      't0' => $t0, 't1' => microtime(true)], JSON_UNESCAPED_UNICODE);
    exit(0);
}

$srv = new PDO('mysql:host=' . VENDOR_DB_HOST . ';charset=utf8mb4', VENDOR_DB_USER, VENDOR_DB_PASS,
               [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$srv->exec("CREATE DATABASE IF NOT EXISTS `$SCR` CHARACTER SET utf8mb4");
foreach (['vendor_licenses', 'vendor_shop_orders', 'vendor_packages', 'vendor_audit_log', 'vendor_settings'] as $t) {
    $srv->exec("DROP TABLE IF EXISTS `$SCR`.`$t`");
    $srv->exec("CREATE TABLE `$SCR`.`$t` LIKE `" . VENDOR_DB_NAME . "`.`$t`");
}
$srv->exec("INSERT INTO `$SCR`.vendor_packages SELECT * FROM `" . VENDOR_DB_NAME . "`.vendor_packages");
$srv->exec("DROP TABLE IF EXISTS `$SCR`.vendor_verify_hits");   // limit dotazů ověření (sekce J) vždy od nuly
// v3.0.659 — ATTR_EMULATE_PREPARES false jako vendor_db() na produkci: s emulací by prošel i SQL se zopakovaným
//   pojmenovaným parametrem, který na produkci spadne („Invalid parameter number")
$pdo = new PDO('mysql:host=' . VENDOR_DB_HOST . ";dbname=$SCR;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS,
               [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
shop_pricing_ensure_cols($pdo);
shop_order_flags_ensure_cols($pdo);

function mkorder(PDO $pdo, array $o): array {
    $o += ['order_no' => 'T650-' . bin2hex(random_bytes(3)), 'customer_name' => 'Test', 'customer_email' => 't650@example.invalid',
           'tier' => 'custom', 'packages_json' => '["core","restaurace","cukrarna"]', 'total_kc' => 15980,
           'currency' => 'CZK', 'payment_method' => 'card', 'payment_status' => 'pending',
           'rental_months' => 0, 'renew_license_id' => null, 'free_package' => null];
    $cols = array_keys($o);
    $pdo->prepare('INSERT INTO vendor_shop_orders (' . implode(',', $cols) . ', created_at) VALUES (:' . implode(',:', $cols) . ', NOW())')->execute($o);
    $o['id'] = (int) $pdo->lastInsertId();
    $o['license_id'] = null;
    return $o;
}
function lic(PDO $pdo, int $id): array { $s = $pdo->prepare('SELECT * FROM vendor_licenses WHERE id = :id'); $s->execute(['id' => $id]); return $s->fetch() ?: []; }
function orow(PDO $pdo, int $id): array { $s = $pdo->prepare('SELECT * FROM vendor_shop_orders WHERE id = :id'); $s->execute(['id' => $id]); return $s->fetch() ?: []; }
function mklic(PDO $pdo, array $l): int {
    $l += ['license_key' => license_generate_with_packages(['restaurace']), 'customer_name' => 'Test', 'customer_email' => 't650@example.invalid',
           'status' => 'active', 'paid' => 1, 'rental' => 0, 'expires_at' => null, 'note' => 'TEST v650'];
    $cols = array_keys($l);
    $pdo->prepare('INSERT INTO vendor_licenses (' . implode(',', $cols) . ') VALUES (:' . implode(',:', $cols) . ')')->execute($l);
    return (int) $pdo->lastInsertId();
}

// ═════ A) vystavení licence ═════
section('A) shop_issue_licence');
$o = mkorder($pdo, ['free_package' => 'restaurace']);
ok(shop_claim_paid($pdo, $o['id']), 'claim nové objednávky');
$r = shop_issue_licence($pdo, $o, 'Test koupě');
$L = lic($pdo, $r['id']);
ok($L['expires_at'] === null, 'koupě → expires_at NULL (navždy), je: ' . var_export($L['expires_at'], true));
ok((int) $L['rental'] === 0, 'koupě → rental 0');
ok($L['free_package'] === 'restaurace', 'balíček zdarma uložen na licenci');
ok(in_array('restaurace', array_map('strtolower', license_packages($L['license_key'])), true), 'klíč obsahuje restaurace');
ok(in_array('core', array_map('strtolower', license_packages($L['license_key'])), true), 'klíč obsahuje core');
ok((int) orow($pdo, $o['id'])['license_id'] === $r['id'] && orow($pdo, $o['id'])['license_key'] === $r['key'], 'objednávka svázaná s licencí');
ok($L['note'] === 'Test koupě', 'poznámka koupě bez prefixu pronájmu');

$o2 = mkorder($pdo, ['rental_months' => 3, 'total_kc' => 2970]);
$r2 = shop_issue_licence($pdo, $o2, 'Test pronájem', 7);
$L2 = lic($pdo, $r2['id']);
ok((int) $L2['rental'] === 1, 'pronájem → rental 1');
ok($L2['expires_at'] === date('Y-m-d', strtotime('+3 months')), 'pronájem → platí do +3 měsíce, je: ' . $L2['expires_at']);
ok(str_starts_with((string) $L2['note'], 'Pronájem 3 měs. · '), 'pronájem → poznámka s prefixem');
ok((int) $L2['issued_by_id'] === 7, 'issued_by_id předáno');

$o3 = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $r['id'], 'rental_months' => 12]);
$threw = false;
try { shop_issue_licence($pdo, $o3, 'x'); } catch (RuntimeException $e) { $threw = true; }
ok($threw, 'prodloužení přes shop_issue_licence → výjimka (žádný nový klíč)');

// ═════ B) atomické zabrání ═════
section('B) shop_claim_paid');
$o4 = mkorder($pdo, []);
ok(shop_claim_paid($pdo, $o4['id'], 'pi_test_1'), 'první notifikace zabere');
ok(!shop_claim_paid($pdo, $o4['id'], 'pi_test_1'), 'druhá notifikace téže platby NE');
$O4 = orow($pdo, $o4['id']);
ok($O4['payment_status'] === 'paid' && $O4['payment_id'] === 'pi_test_1' && $O4['paid_at'] !== null, 'stav paid + payment_id + paid_at');
$o5 = mkorder($pdo, ['payment_status' => 'cancelled']);
ok(shop_claim_paid($pdo, $o5['id']), 'zrušená objednávka zaplacená později → zabere (jako dřív)');
$o6 = mkorder($pdo, ['payment_status' => 'refunded']);
ok(!shop_claim_paid($pdo, $o6['id']), 'vrácená objednávka se znovu NEzabere');
ok(orow($pdo, $o6['id'])['payment_status'] === 'refunded', 'vrácená zůstala vrácená');
// jedna objednávka = jedna licence i se zastaralou kopií řádku
$o7 = mkorder($pdo, []);
shop_issue_licence($pdo, $o7, 'první');
$threw = false;
try { shop_issue_licence($pdo, $o7, 'druhá'); } catch (RuntimeException $e) { $threw = true; }
ok($threw, 'druhé vystavení pro tutéž objednávku → výjimka');

// shop_order_unpayable — co brána odmítne založit
$linDated   = mklic($pdo, ['expires_at' => '2027-06-01']);
$linForever = mklic($pdo, ['expires_at' => null]);
$linRevoked = mklic($pdo, ['expires_at' => '2027-06-01', 'status' => 'revoked']);
ok(shop_order_unpayable($pdo, ['payment_status' => 'pending']) === null, 'nová nezaplacená → lze platit');
ok(shop_order_unpayable($pdo, ['payment_status' => 'cancelled']) === null, 'zrušená → lze platit (zákazník to zkusí znovu)');
ok(shop_order_unpayable($pdo, ['payment_status' => 'cancelled', 'license_id' => 5]) === 'license_exists', 'v3.0.656 N1: zrušená, která už licenci má → license_exists');
ok(shop_order_unpayable($pdo, ['payment_status' => 'paid']) === 'already_paid', 'zaplacená → already_paid');
ok(shop_order_unpayable($pdo, ['payment_status' => 'refunded']) === 'refunded', 'vrácená → refunded');
ok(shop_order_unpayable($pdo, ['payment_status' => 'pending', 'renew_license_id' => $linDated]) === null, 'prodloužení licence s datem → lze');
ok(shop_order_unpayable($pdo, ['payment_status' => 'pending', 'renew_license_id' => $linForever]) === 'renewal_not_needed', 'prodloužení licence navždy → ne');
ok(shop_order_unpayable($pdo, ['payment_status' => 'pending', 'renew_license_id' => $linRevoked]) === 'renewal_not_needed', 'prodloužení odvolané → ne');
ok(shop_order_unpayable($pdo, ['payment_status' => 'pending', 'renew_license_id' => 999999]) === 'renewal_not_needed', 'prodloužení neexistující → ne');

// ═════ C) košík bez core ═════
section('C) has_core');
$cart = shop_price_cart($pdo, ['restaurace'], 0);
ok($cart['has_core'] === false && $cart['packages'] === ['restaurace'], 'košík bez core → has_core false');
$cart = shop_price_cart($pdo, ['core', 'restaurace'], 0);
ok($cart['has_core'] === true, 'košík s core → has_core true');
$cart = shop_price_cart($pdo, [], 0);
ok($cart['has_core'] === false && $cart['total'] == 0, 'prázdný košík');
$x = shop_apply_free_package([['key' => 'core', 'is_core' => true, 'price' => 12990], ['key' => 'a', 'is_core' => false, 'price' => 2990]]);
ok($x['total'] == 12990 && $x['free_key'] === 'a' && $x['has_core'] === true, 'pravidlo zdarma beze změny');

// ═════ D) prodloužení ═════
section('D) vendor_apply_renewal');
$GLOBALS['MAILS'] = [];
$forever = mklic($pdo, ['expires_at' => null]);
$oR = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $forever, 'rental_months' => 12, 'total_kc' => 3490, 'payment_status' => 'paid']);
$res = vendor_apply_renewal($pdo, $oR, 'test');
ok(is_array($res) && ($res['skipped'] ?? '') === 'perpetual', 'licence navždy → skipped=perpetual');
ok(lic($pdo, $forever)['expires_at'] === null, 'licence navždy ZŮSTALA bez data');
ok((int) orow($pdo, $oR['id'])['license_id'] === $forever, 'objednávka svázaná (idempotence)');
$alerts = array_values(array_filter($GLOBALS['MAILS'], fn($m) => $m['to'] === 'ADMIN-ALERT'));
ok(count($alerts) === 1 && str_contains($alerts[0]['subj'], $oR['order_no']) && str_contains($alerts[0]['text'], 'platí navždy')
   && str_contains($alerts[0]['text'], 'Vrať zákazníkovi platbu'), 'dodavatel dostal upozornění vrátit platbu');
ok(str_contains((string) orow($pdo, $oR['id'])['notes'], 'PRODLOUŽENÍ NEPROVEDENO'), 'navždy: poznámka u objednávky (vidět ve vendoru)');
ok(!array_filter($GLOBALS['MAILS'], fn($m) => ($m['to'] ?? '') === 't650@example.invalid'), 'zákazník NEdostal „Prodlouženo do …"');
$aud = $pdo->query("SELECT COUNT(*) FROM vendor_audit_log WHERE action = 'shop_renew_skipped'")->fetchColumn();
ok((int) $aud === 1, 'audit shop_renew_skipped');
$oR['license_id'] = null;   // simuluj zastaralou kopii objednávky (souběh) — zámek v DB to musí chytit
ok(vendor_apply_renewal($pdo, $oR, 'test') === null, 'druhé volání nic neudělá (zámek objednávky)');

// odvolaná licence: platba ji NESMÍ znovu zapnout
$GLOBALS['MAILS'] = [];
$revoked = mklic($pdo, ['expires_at' => '2027-03-09', 'rental' => 1, 'status' => 'revoked']);
$oV = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $revoked, 'rental_months' => 3, 'payment_status' => 'paid']);
$res = vendor_apply_renewal($pdo, $oV, 'test');
ok(($res['skipped'] ?? '') === 'revoked', 'odvolaná → skipped=revoked');
ok(lic($pdo, $revoked)['status'] === 'revoked' && lic($pdo, $revoked)['expires_at'] === '2027-03-09', 'odvolaná zůstala odvolaná a s původním datem');
$al = array_values(array_filter($GLOBALS['MAILS'], fn($m) => $m['to'] === 'ADMIN-ALERT'));
ok(count($al) === 1 && str_contains($al[0]['text'], 'Buď licenci obnov a prodluž ručně (platbu si nech)'), 'odvolaná s datem: upozornění nabízí obnovit, nebo vrátit');
ok(!array_filter($GLOBALS['MAILS'], fn($m) => ($m['to'] ?? '') === 't650@example.invalid'), 'odvolaná: zákazník NEdostal „Prodlouženo"');
ok(str_contains((string) orow($pdo, $oV['id'])['notes'], 'PRODLOUŽENÍ NEPROVEDENO'), 'odvolaná: poznámka u objednávky');
// odvolaná BEZ data: po obnovení by platila navždy → nic neprodlužovat, jen vrátit
$GLOBALS['MAILS'] = [];
$revokedNoDate = mklic($pdo, ['expires_at' => null, 'status' => 'revoked']);
$oV2 = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $revokedNoDate, 'rental_months' => 12, 'payment_status' => 'paid', 'notes' => 'Poznámka zákazníka']);
vendor_apply_renewal($pdo, $oV2, 'stripe_webhook');
$al = array_values(array_filter($GLOBALS['MAILS'], fn($m) => $m['to'] === 'ADMIN-ALERT'));
ok(count($al) === 1 && str_contains($al[0]['text'], 'nic neprodlužuj') && !str_contains($al[0]['text'], 'prodluž ručně') && str_contains($al[0]['text'], 'v administraci Stripe'),
   'odvolaná bez data: jen vrátit, správná brána (Stripe)');
$n2 = (string) orow($pdo, $oV2['id'])['notes'];
ok(str_starts_with($n2, "Poznámka zákazníka\n⚠️ PRODLOUŽENÍ NEPROVEDENO"), 'poznámka zákazníka zůstala, značka připojena na nový řádek');
// navždy přes GoPay: brána v textu
ok(str_contains(vendor_renewal_refund_how('gopay_callback', []), 'GoPay') && str_contains(vendor_renewal_refund_how('admin', ['payment_method' => 'bank']), 'převodem'),
   'kudy vrátit: GoPay / převodem');
// neexistující licence: žádný e-mail „prodlouženo do " s prázdným datem
$GLOBALS['MAILS'] = [];
$oM = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => 999999, 'rental_months' => 12, 'payment_status' => 'paid']);
$res = vendor_apply_renewal($pdo, $oM, 'test');
ok(($res['skipped'] ?? '') === 'missing', 'neexistující → skipped=missing');
ok(!array_filter($GLOBALS['MAILS'], fn($m) => ($m['to'] ?? '') === 't650@example.invalid'), 'neexistující: zákazník nic nedostal');
$al = array_values(array_filter($GLOBALS['MAILS'], fn($m) => $m['to'] === 'ADMIN-ALERT'));
ok(count($al) === 1 && str_contains($al[0]['text'], 'už neexistuje') && !str_contains($al[0]['text'], 'zůstala beze změny'), 'neexistující: upozornění bez protimluvu');

$GLOBALS['MAILS'] = [];
$dated = mklic($pdo, ['expires_at' => '2027-05-23']);
$oD = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $dated, 'rental_months' => 12, 'payment_status' => 'paid']);
$res = vendor_apply_renewal($pdo, $oD, 'test');
ok(is_array($res) && empty($res['skipped']) && $res['months'] === 12, 'licence s datem → prodloužena');
ok(lic($pdo, $dated)['expires_at'] === '2028-05-23', 'od konce období: 2027-05-23 + 12 m = 2028-05-23, je ' . lic($pdo, $dated)['expires_at']);
$cm = array_values(array_filter($GLOBALS['MAILS'], fn($m) => ($m['to'] ?? '') === 't650@example.invalid'));
ok(count($cm) === 1 && str_contains($cm[0]['html'], 'Vaše licence APPEK je prodloužena'), 'zákazník dostal potvrzení (licence)');

$GLOBALS['MAILS'] = [];
$expiredRental = mklic($pdo, ['expires_at' => date('Y-m-d', strtotime('-40 days')), 'rental' => 1, 'status' => 'expired']);
$oE = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $expiredRental, 'rental_months' => 1, 'payment_status' => 'paid']);
vendor_apply_renewal($pdo, $oE, 'test');
$LE = lic($pdo, $expiredRental);
ok($LE['expires_at'] === date('Y-m-d', strtotime('+1 month', strtotime(date('Y-m-d')))) && $LE['status'] === 'active', 'vypršelý pronájem → od dneška +1 m, active (je ' . $LE['expires_at'] . ')');
$cm = array_values(array_filter($GLOBALS['MAILS'], fn($m) => ($m['to'] ?? '') === 't650@example.invalid'));
ok(count($cm) === 1 && str_contains($cm[0]['html'], 'Váš pronájem APPEK je prodloužen o') && str_contains($cm[0]['text'], 'Váš pronájem APPEK je prodloužen o'),
   'pronájem: e-mail česky správně („Váš pronájem … je prodloužen")');

// ═════ E) heartbeat + simulace starých klientů ═════
section('E) heartbeat expires_at + klienti v3.0.301…HEAD');
$hbSrc = file_get_contents($repo . '/vendor/heartbeat.php');
preg_match('/function vendor_hb_expires\(\$licenseRow\) \{.*?\n\}/s', $hbSrc, $m);
ok(!empty($m[0]), 'vendor_hb_expires nalezena');
eval($m[0]);
ok(vendor_hb_expires(['expires_at' => null]) === '', 'licence bez data → ""');
ok(vendor_hb_expires(['expires_at' => '2027-05-23']) === '2027-05-23', 'licence s datem → datum');
ok(vendor_hb_expires(null) === null && vendor_hb_expires(false) === null, 'licence neexistuje → null');
ok(preg_match_all("/'expires_at'\s*=>\s*vendor_hb_expires\(\\\$licenseRow\)/", $hbSrc) === 2, 'obě větve odpovědi (ok + pirate) používají vendor_hb_expires');

if (!defined('LICENSE_GRACE_DAYS')) define('LICENSE_GRACE_DAYS', 14);
if (!defined('LICENSE_WARN_DAYS'))  define('LICENSE_WARN_DAYS', 30);
$tags = ['v3.0.301', 'v3.0.411', 'v3.0.413', 'v3.0.468', 'v3.0.471', 'v3.0.547', 'v3.0.600', 'v3.0.621', 'v3.0.643', 'v3.0.644', 'v3.0.649', 'HEAD'];
foreach ($tags as $i => $tag) {
    $ref = $tag === 'HEAD' ? '' : $tag;
    $enf = $ref === '' ? file_get_contents($repo . '/api/_license_enforce.php') : shell_exec('git show ' . escapeshellarg("$ref:api/_license_enforce.php") . ' 2>/dev/null');
    $hbc = $ref === '' ? file_get_contents($repo . '/api/license_heartbeat.php') : shell_exec('git show ' . escapeshellarg("$ref:api/license_heartbeat.php") . ' 2>/dev/null');
    // v3.0.657: tělo heartbeatu je v api/_license_recheck.php (license_heartbeat_run) → hledej v obou souborech
    if ($hbc) $hbc .= (string) ($ref === '' ? @file_get_contents($repo . '/api/_license_recheck.php') : shell_exec('git show ' . escapeshellarg("$ref:api/_license_recheck.php") . ' 2>/dev/null'));
    if (!$enf || !$hbc) { ok(false, "$tag: nelze načíst zdroj"); continue; }
    // license_validity z dané verze (stav podstrčený místo souboru)
    if (!preg_match('/function license_validity\(\): array \{.*?\n\}/s', $enf, $mv)) { ok(false, "$tag: license_validity nenalezena"); continue; }
    $fn = 'lv_' . $i;
    // v3.0.657 (N1): license_validity volá license_is_dev_host() → tady produkční host (stav bez grace_from, výsledek stejný)
    eval(str_replace(['function license_validity(): array', 'license_state_load()', 'license_is_dev_host()'], ["function $fn(): array", '$GLOBALS[\'__state\']', 'false'], $mv[0]));
    // přiřazení valid_until z dané verze (výraz za 'valid_until' => až po čárku na konci výrazu)
    if (!preg_match("/'valid_until'\s*=>\s*(.*?),\s*\n\s*(?:\/\/[^\n]*\n\s*)*'/s", $hbc, $mx)) { ok(false, "$tag: výraz valid_until nenalezen"); continue; }
    $expr = $mx[1];
    $calc = function (array $vendorReply, array $prevState) use ($expr) { return eval("return $expr;"); };
    // instalace měla z dřívějška datum 2027-05-23; vendor teď posílá licenci bez data
    $prev = ['valid_until' => '2027-05-23', 'rental' => 0];
    $vu = $calc(['status' => 'ok', 'expires_at' => vendor_hb_expires(['expires_at' => null]), 'rental' => 0], $prev);
    $GLOBALS['__state'] = ['valid_until' => $vu, 'rental' => 0];
    $v = $fn();
    ok($v['packages_active'] === true && $v['valid_until'] === null && $v['expiry_state'] === 'active',
       "$tag: po převodu bez expirace (uloženo " . var_export($vu, true) . ', stav ' . $v['expiry_state'] . ')');
    // regresní: licence s datem se pořád uloží a funguje
    $vu2 = $calc(['status' => 'ok', 'expires_at' => vendor_hb_expires(['expires_at' => '2030-01-31']), 'rental' => 0], $prev);
    $GLOBALS['__state'] = ['valid_until' => $vu2, 'rental' => 0];
    ok($vu2 === '2030-01-31' && $fn()['valid_until'] === '2030-01-31', "$tag: datum licence se dál přenáší");
    // důkaz, proč '' a ne null: staré verze by s null nechaly staré datum
    if (in_array($tag, ['v3.0.301', 'v3.0.643'], true)) {
        $vuNull = $calc(['status' => 'ok', 'expires_at' => null, 'rental' => 0], $prev);
        ok($vuNull === '2027-05-23', "$tag: (kontrola předpokladu) s null by zůstalo staré datum");
    }
}

// ═════ F) portál my.appek.cz ═════
section('F) portál: my_can_renew / my_renewal_unneeded');
$mySrc = file_get_contents($repo . '/my/index.php');
if (!defined('MY_GRACE_DAYS')) define('MY_GRACE_DAYS', 14);
foreach (['my_status', 'my_can_renew', 'my_no_renew_msg', 'my_renewal_unneeded', 'my_unneeded_msg', 'my_unneeded_pill'] as $f) {
    if (!preg_match('/function ' . $f . '\(.*?\n\}/s', $mySrc, $mf)) { ok(false, "$f nenalezena"); continue; }
    eval($mf[0]);
}
if (preg_match('/function dni\(int \$n\): string \{[^\n]*?\}/', $mySrc, $md)) eval($md[0]); else ok(false, 'dni nenalezena');
if (preg_match('/function zbyva\(int \$n\): string \{[^\n]*?\}/', $mySrc, $mz)) eval($mz[0]); else ok(false, 'zbyva nenalezena');
ok(dni(0) === 'dní' && dni(1) === 'den' && dni(2) === 'dny' && dni(4) === 'dny' && dni(5) === 'dní' && dni(14) === 'dní', 'dni(): 0 dní, 1 den, 2–4 dny, 5+ dní');
ok(zbyva(1) === 'zbývá' && zbyva(3) === 'zbývají' && zbyva(5) === 'zbývá' && zbyva(0) === 'zbývá', 'zbyva(): 1 den zbývá, 3 dny zbývají, 5 dní zbývá');
ok(str_contains($mySrc, '<?= dni((int) $s[\'days\']) ?> <?= zbyva((int) $s[\'days\']) ?>'), 'karta používá zbyva()');
ok(str_contains(my_unneeded_msg('missing'), 'nelze zaplatit') && my_unneeded_pill('missing') === '<span class="pill mute">Nelze zaplatit</span>', 'neexistující: hláška i štítek „nelze zaplatit"');
foreach (['refunded' => 'Vráceno', 'failed' => 'Neúspěšná platba'] as $st => $txt) {
    ok(str_contains($mySrc, "'$st'") && str_contains($mySrc, $txt), "štítek stavu $st česky ($txt)");
}
ok(my_can_renew(['status' => 'active', 'rental' => 0, 'expires_at' => null]) === false, 'koupená navždy → prodloužit NEjde');
ok(my_can_renew(['status' => 'active', 'rental' => 0, 'expires_at' => '2027-05-23']) === true, 'koupená s datem → jde');
ok(my_can_renew(['status' => 'active', 'rental' => 1, 'expires_at' => date('Y-m-d', strtotime('+5 days'))]) === true, 'pronájem → jde');
ok(my_can_renew(['status' => 'expired', 'rental' => 1, 'expires_at' => '2026-01-01']) === true, 'vypršelý pronájem → jde');
ok(my_can_renew(['status' => 'revoked', 'rental' => 0, 'expires_at' => '2027-05-23']) === false, 'odvolaná → NEjde');
ok(str_contains(my_no_renew_msg(['status' => 'active', 'rental' => 0, 'expires_at' => null]), 'napořád'), 'hláška: platí napořád');
ok(str_contains(my_no_renew_msg(['status' => 'revoked', 'rental' => 0, 'expires_at' => '2027-01-01']), 'odvolaná'), 'hláška: odvolaná');
$pendForever = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $forever, 'rental_months' => 12]);
$pendDated   = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $dated, 'rental_months' => 12]);
$pendNew     = mkorder($pdo, []);
$pendRevoked = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $revoked, 'rental_months' => 3]);
ok(my_renewal_unneeded($pdo, orow($pdo, $pendForever['id'])) === 'perpetual', 'nezaplacené prodloužení licence navždy → perpetual');
ok(my_renewal_unneeded($pdo, orow($pdo, $pendDated['id'])) === null, 'nezaplacené prodloužení licence s datem → platit');
ok(my_renewal_unneeded($pdo, orow($pdo, $pendNew['id'])) === null, 'běžná nová objednávka → platit');
ok(my_renewal_unneeded($pdo, orow($pdo, $pendRevoked['id'])) === 'revoked', 'prodloužení odvolané → revoked');
ok(my_renewal_unneeded($pdo, ['renew_license_id' => 999999, 'payment_status' => 'pending']) === 'missing', 'prodloužení neexistující licence → missing');
ok(my_renewal_unneeded($pdo, ['renew_license_id' => $forever, 'payment_status' => 'paid']) === null, 'zaplacená objednávka se netýká');
ok(str_contains(my_unneeded_msg('perpetual'), 'napořád') && str_contains(my_unneeded_msg('revoked'), 'odvolaná')
   && str_contains(my_unneeded_msg('missing'), 'neexistuje'), 'hláška zákazníkovi podle důvodu');
ok(!str_contains(my_unneeded_msg('revoked'), 'napořád') && !str_contains(my_unneeded_msg('missing'), 'napořád'), 'odvolaná/neexistující NEtvrdí „napořád"');
// stejné pravidlo portál ↔ vendor ↔ brány
foreach ([[null, 'missing'], [['status' => 'revoked', 'expires_at' => null, 'rental' => 0], 'revoked'],
          [['status' => 'active', 'expires_at' => null, 'rental' => 0], 'perpetual'], [['status' => 'active', 'expires_at' => '2027-01-01', 'rental' => 0], null]] as [$row, $want]) {
    ok(vendor_renewal_skip_reason($row) === $want, 'vendor_renewal_skip_reason → ' . var_export($want, true));
}

// ═════ G) Stripe: platba musí sedět s objednávkou ═════
section('G) stripe_session_mismatch + webhook jen zaplacené');
// vendor/_stripe.php natahuje _mail.php (kolize s podvrženými e-maily) → funkce vyjmi ze zdroje
$stripeSrc = file_get_contents($repo . '/vendor/_stripe.php');
preg_match('/function stripe_session_mismatch\(.*?\n\}/s', $stripeSrc, $ms);
preg_match('/function stripe_shop_currency\(\): string \{[^\n]*\}/', $stripeSrc, $mc2);
ok(!empty($ms[0]) && !empty($mc2[0]), 'stripe_session_mismatch + stripe_shop_currency nalezeny');
eval($mc2[0]);
eval($ms[0]);
$cur = 'czk';
ok(stripe_shop_currency() === 'czk', 'Stripe účtuje vždy CZK');
// v3.0.654 — payment intent (Payment Request Button) odstraněn → zbývá jen Checkout
ok(substr_count($stripeSrc, '$currency = stripe_shop_currency();') === 1 && !str_contains($stripeSrc, "\$cfg['stripe_currency'] ?: 'czk'"),
   'checkout účtuje v CZK (ne podle nastavení)');
ok(!str_contains(file_get_contents($repo . '/vendor/settings.php'), '<option value="eur"'), 'nastavení už nenabízí EUR');
// Adaptive Pricing: zákazník platí v EUR, původní Kč v currency_conversion
ok(stripe_session_mismatch(['client_reference_id' => 'APPEK-ORD-T650', 'amount_total' => 65400, 'currency' => 'eur',
     'currency_conversion' => ['source_currency' => 'czk', 'amount_total' => 1598000]], ['order_no' => 'APPEK-ORD-T650', 'total_kc' => 15980.00]) === null,
   'Adaptive Pricing (EUR) s původní částkou v Kč → sedí');
ok(stripe_session_mismatch(['client_reference_id' => 'APPEK-ORD-T650', 'amount_total' => 65400, 'currency' => 'eur',
     'currency_conversion' => ['source_currency' => 'czk', 'amount_total' => 100000]], ['order_no' => 'APPEK-ORD-T650', 'total_kc' => 15980.00]) !== null,
   'Adaptive Pricing s menší původní částkou → nesedí');
// objednávka za 0 Kč (kupon 100 %)
ok(stripe_session_mismatch(['client_reference_id' => 'APPEK-ORD-T650', 'amount_total' => 0, 'currency' => 'czk'], ['order_no' => 'APPEK-ORD-T650', 'total_kc' => 0]) === null, 'objednávka 0 Kč → sedí');
$ord = ['order_no' => 'APPEK-ORD-T650', 'total_kc' => 15980.00];
ok(stripe_session_mismatch(['client_reference_id' => 'APPEK-ORD-T650', 'amount_total' => 1598000, 'currency' => $cur], $ord) === null, 'sedí → null');
ok(stripe_session_mismatch(['metadata' => ['order_no' => 'APPEK-ORD-T650'], 'amount_total' => 1598000, 'currency' => $cur], $ord) === null, 'reference z metadata');
ok(stripe_session_mismatch(['client_reference_id' => 'APPEK-ORD-JINA', 'amount_total' => 1598000, 'currency' => $cur], $ord) !== null, 'cizí objednávka → nesedí');
ok(stripe_session_mismatch(['client_reference_id' => 'APPEK-ORD-T650', 'amount_total' => 99900, 'currency' => $cur], $ord) !== null, 'menší částka → nesedí');
ok(stripe_session_mismatch(['client_reference_id' => 'APPEK-ORD-T650', 'amount_total' => 1598000, 'currency' => 'eur'], $ord) !== null || $cur === 'eur', 'jiná měna → nesedí');
ok(stripe_session_mismatch(['client_reference_id' => 'APPEK-ORD-T650', 'currency' => $cur], $ord) !== null, 'chybí částka → nesedí');
$wh = file_get_contents($repo . '/api/_stripe_webhook_lib.php');   // v3.0.651 — logika webhooku je v knihovně (chování: sekce I)
ok(str_contains($wh, "in_array(\$obj['payment_status'] ?? '', ['paid', 'no_payment_required'], true)"), 'webhook zpracuje jen zaplacenou session (+ 0 Kč)');
// v3.0.654 — logika ověření je v knihovně (chování: sekce J)
ok(str_contains(file_get_contents($repo . '/api/_stripe_verify_lib.php'), "in_array(\$stripePaymentStatus, ['paid', 'no_payment_required'], true)"), 'session_verify: zaplaceno nebo 0 Kč');
ok(str_contains(file_get_contents($repo . '/vendor/_stripe.php'), "'allow_promotion_codes'      => 'false'"), 'slevové kódy Stripe vypnuté');
$sv = file_get_contents($repo . '/api/stripe_session_verify.php');
ok(!str_contains($sv, '$orderNoIn ?:'), 'session_verify už nevěří ?order=');
// v3.0.654 — zabrání + vystavení jen přes shop_fulfil_order() (jedna transakce); samostatné shop_claim_paid nikde
foreach (['api/_gopay_callback_lib.php', 'api/_stripe_webhook_lib.php', 'api/_stripe_verify_lib.php', 'vendor/shop.php'] as $f) {
    $src = file_get_contents($repo . '/' . $f);
    ok(str_contains($src, 'shop_fulfil_order(') && !str_contains($src, 'shop_claim_paid(') && !str_contains($src, 'shop_issue_licence(')
       && !str_contains($src, 'INSERT INTO vendor_licenses'), "$f vystavuje jen přes shop_fulfil_order (atomicky)");
    ok(!str_contains($src, "'perpetual'"), "$f používá výsledek 'skipped' (ne starý 'perpetual')");
}
foreach (['api/gopay_init.php', 'api/stripe_init.php'] as $f) {
    ok(str_contains(file_get_contents($repo . '/' . $f), 'shop_order_unpayable('), "$f odmítá nezaplatitelné objednávky");
}
// S6/S7 — Payment Request Button (Apple/Google Pay mimo Checkout) UI nikdy nevolalo → pryč, endpoint jen stub 410
$piSrc = file_get_contents($repo . '/api/stripe_payment_intent.php');
ok(str_contains($piSrc, 'http_response_code(410)') && !str_contains($piSrc, 'vendor_db(') && !str_contains($piSrc, 'require'),
   'api/stripe_payment_intent.php je vypnutý stub (410, nic nenačítá, objednávky nemění)');
ok(!str_contains($stripeSrc, 'function stripe_create_payment_intent('), 'stripe_create_payment_intent() odstraněna');
$wl = '';
foreach (explode("\n", file_get_contents($repo . '/api/.htaccess')) as $line) { if (str_contains($line, 'RewriteCond %{REQUEST_URI}')) $wl = $line; }
ok($wl !== '' && !str_contains($wl, 'stripe_payment_intent') && str_contains($wl, '|stripe_session_verify|') && str_contains($wl, '|stripe_webhook|')
   && str_contains($wl, '|stripe_init|'), 'whitelist apexu: bez stripe_payment_intent (→ 302), Checkout / ověření / webhook zůstávají');
$coSrc = file_get_contents($repo . '/checkout.html');
ok(!str_contains($coSrc, 'function initStripePaymentRequest') && !str_contains($coSrc, 'payment-request-button')
   && !str_contains($coSrc, 'stripe_payment_intent.php') && !str_contains($coSrc, 'js.stripe.com'), 'checkout.html: mrtvý Payment Request Button odstraněn');
ok(str_contains($coSrc, 'async function payByStripe()') && str_contains($coSrc, 'onclick="payByStripe()"'), 'checkout.html: karta / Apple Pay / Google Pay dál přes Stripe Checkout');
$gc = file_get_contents($repo . '/api/_gopay_callback_lib.php');   // v3.0.656 — logika callbacku v knihovně
ok(str_contains($gc, "\$status['raw']['currency']") && str_contains($gc, 'currency mismatch'), 'GoPay callback ověřuje měnu');
ok(str_contains(file_get_contents($repo . '/api/shop_buy.php'), "'curr' => 'CZK'"), 'shop_buy: měna vždy CZK');
ok(str_contains(file_get_contents($repo . '/api/gopay_init.php'), "'currency'         => 'CZK'"), 'gopay_init: měna vždy CZK');
ok(substr_count(file_get_contents($repo . '/vendor/app.js'), 'name="price_kc" min="0" step="any"') === 2, 'vendor: cena licence jde uložit i mimo násobky 100');

// ═════ H) vendor/api.php update: změna data přepočítá stav ═════
section('H) vendor update → přepočet status');
$apiSrc = file_get_contents($repo . '/vendor/api.php');
ok((bool) preg_match('/\$set\[\] = "(status = CASE.*?END)";/s', $apiSrc, $mc), 'CASE ve vendor/api.php nalezen');
$case = $mc[1] ?? "status = status";
$upd = fn(int $id, $exp) => $pdo->prepare("UPDATE vendor_licenses SET expires_at = :e, $case WHERE id = :id")->execute(['e' => $exp, 'id' => $id]);
$h1 = mklic($pdo, ['expires_at' => '2025-01-01', 'status' => 'expired']);
$upd($h1, null);
ok(lic($pdo, $h1)['status'] === 'active' && lic($pdo, $h1)['expires_at'] === null, 'vypršelá → ∞ = active');
$h2 = mklic($pdo, ['expires_at' => null, 'status' => 'active']);
$upd($h2, '2020-02-02');
ok(lic($pdo, $h2)['status'] === 'expired', 'minulé datum → expired');
$h3 = mklic($pdo, ['expires_at' => '2025-01-01', 'status' => 'expired']);
$upd($h3, '2031-01-01');
ok(lic($pdo, $h3)['status'] === 'active', 'budoucí datum → active');
$h4 = mklic($pdo, ['expires_at' => '2027-01-01', 'status' => 'revoked']);
$upd($h4, null);
ok(lic($pdo, $h4)['status'] === 'revoked', 'odvolaná zůstává odvolaná');

// ═════ I) Stripe webhook — PODEPSANÉ falešné eventy (v3.0.651) ═════
section('I) webhook: Checkout Session + obranná větev payment_intent.succeeded');
// skutečné funkce z vendor/_stripe.php (celý soubor by natáhl _mail.php → kolize s podvrženými e-maily)
foreach (['stripe_verify_signature', 'stripe_intent_mismatch'] as $f) {
    if (function_exists($f)) continue;
    if (preg_match('/function ' . $f . '\(.*?\n\}/s', $stripeSrc, $mf)) eval($mf[0]); else ok(false, "$f nenalezena ve vendor/_stripe.php");
}
require_once $repo . '/api/_stripe_webhook_lib.php';
// testovací webhook secret — jen ve scratch vendor_settings; stripe_verify_signature ho čte přes stripe_settings()
$WHSEC = 'whsec_t651_' . bin2hex(random_bytes(12));
$pdo->prepare("INSERT INTO vendor_settings (`key`, `value`) VALUES ('stripe_webhook_secret', :v)")->execute(['v' => $WHSEC]);
function wh_sign(string $payload, string $secret, ?int $t = null): string { $t ??= time(); return "t=$t,v1=" . hash_hmac('sha256', "$t.$payload", $secret); }
function wh_send(array $event): array {
    $payload = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return stripe_webhook_handle($GLOBALS['pdo'], $payload, wh_sign($payload, $GLOBALS['WHSEC']));
}
/** payment_intent.succeeded s naší metadata.order_no — obranná větev webhooku (Payment Request Button odstraněn v3.0.654). */
function pi_event(string $orderNo, int $amount, array $over = []): array {
    return ['id' => 'evt_t651_' . bin2hex(random_bytes(4)), 'object' => 'event', 'type' => 'payment_intent.succeeded',
            'data' => ['object' => $over + ['id' => 'pi_t651_' . bin2hex(random_bytes(6)), 'object' => 'payment_intent',
                'amount' => $amount, 'amount_received' => $amount, 'currency' => 'czk', 'status' => 'succeeded',
                'metadata' => $orderNo === '' ? [] : ['order_no' => $orderNo]]]];
}
function cs_event(string $type, array $over): array {
    return ['id' => 'evt_t651_' . bin2hex(random_bytes(4)), 'object' => 'event', 'type' => $type,
            'data' => ['object' => $over + ['id' => 'cs_test_t651' . bin2hex(random_bytes(10)), 'object' => 'checkout.session',
                'payment_status' => 'paid', 'currency' => 'czk', 'payment_intent' => 'pi_t651_cs_' . bin2hex(random_bytes(4))]]];
}
$mails = fn(string $to) => array_values(array_filter($GLOBALS['MAILS'], fn($m) => ($m['to'] ?? '') === $to));
$licCount = fn() => (int) $pdo->query("SELECT COUNT(*) FROM vendor_licenses")->fetchColumn();

// 1) koupě zaplacená Apple Pay / Google Pay → licence navždy, e-mail, audit, notifikace
$GLOBALS['MAILS'] = []; $GLOBALS['GA4'] = [];
$oP  = mkorder($pdo, ['free_package' => 'restaurace']);
$evP = pi_event($oP['order_no'], 1598000);
$piId = $evP['data']['object']['id'];
[$code, $body] = wh_send($evP);
ok($code === 200 && $body === 'OK', "PI zaplacený → 200 OK (je $code $body)");
$OP = orow($pdo, $oP['id']);
ok($OP['payment_status'] === 'paid' && $OP['payment_id'] === $piId && $OP['paid_at'] !== null, 'objednávka paid, payment_id = id PaymentIntentu');
ok((int) $OP['license_id'] > 0 && (string) $OP['license_key'] !== '', 'licence vystavená a svázaná s objednávkou');
$LP = lic($pdo, (int) $OP['license_id']);
ok(array_key_exists('expires_at', $LP) && $LP['expires_at'] === null && (int) ($LP['rental'] ?? 9) === 0 && ($LP['free_package'] ?? '') === 'restaurace',
   'koupě → navždy (expires_at NULL), balíček zdarma na licenci');
ok(str_contains((string) ($LP['note'] ?? ''), 'Apple Pay / Google Pay') && str_contains((string) ($LP['note'] ?? ''), $oP['order_no']), 'poznámka licence: Apple Pay / Google Pay + číslo objednávky');
$cm = $mails('t650@example.invalid');
ok(count($cm) === 1 && str_contains($cm[0]['html'], (string) $OP['license_key']) && str_contains($cm[0]['subj'], 'licence'), 'zákazník dostal e-mail s klíčem');
ok(count($mails('ADMIN-NOTIF')) === 1 && !$mails('ADMIN-ALERT'), 'dodavatel dostal notifikaci o prodeji, žádné upozornění');
ok($GLOBALS['GA4'] === [$oP['order_no']], 'GA4 purchase právě jednou');
$au = $pdo->prepare("SELECT COUNT(*) FROM vendor_audit_log WHERE action = 'shop_auto_paid' AND username = 'stripe_webhook' AND target_license_id = :l AND details = :d");
$au->execute(['l' => $OP['license_id'], 'd' => $oP['order_no']]);
ok((int) $au->fetchColumn() === 1, 'audit shop_auto_paid');

// 2) Stripe smí event doručit znovu / souběžně → nic dalšího
$GLOBALS['MAILS'] = []; $GLOBALS['GA4'] = [];
$nLic = $licCount();
[$code, $body] = wh_send($evP);
ok($code === 200 && $body === 'already paid', "opakované doručení → already paid (je $code $body)");
ok(stripe_webhook_fulfil($pdo, $oP, $piId, 'Stripe')['status'] === 'already_paid', 'souběh (zastaralá kopie objednávky „pending") → zabrání nepustí');
ok($licCount() === $nLic && !$GLOBALS['MAILS'] && !$GLOBALS['GA4'], 'druhá licence, e-mail ani GA4 NEvznikly');

// 3) částka / měna nesedí → NEoznačit zaplaceno, upozornit dodavatele
$GLOBALS['MAILS'] = [];
$oM = mkorder($pdo, []);
[$code, $body] = wh_send(pi_event($oM['order_no'], 99900));
ok($code === 200 && $body === 'amount mismatch — not processed', "menší částka → not processed (je $code $body)");
$OM = orow($pdo, $oM['id']);
ok($OM['payment_status'] === 'pending' && $OM['license_id'] === null, 'objednávka zůstala pending, bez licence');
$al = $mails('ADMIN-ALERT');
ok(count($al) === 1 && str_contains($al[0]['subj'], $oM['order_no']) && str_contains($al[0]['text'], '99900 czk') && str_contains($al[0]['text'], '1598000 czk'),
   'dodavatel dostal upozornění s oběma částkami');
[, $body] = wh_send(pi_event($oM['order_no'], 1598000, ['amount_received' => 1500]));
ok($body === 'amount mismatch — not processed' && orow($pdo, $oM['id'])['payment_status'] === 'pending', 'rozhoduje skutečně přijatá částka (amount_received), ne amount');
[, $body] = wh_send(pi_event($oM['order_no'], 1598000, ['currency' => 'eur']));
ok($body === 'amount mismatch — not processed' && orow($pdo, $oM['id'])['payment_status'] === 'pending', 'jiná měna (EUR) → not processed');
$noRecv = pi_event($oM['order_no'], 1598000);
unset($noRecv['data']['object']['amount_received']);
[, $body] = wh_send($noRecv);
ok($body === 'amount mismatch — not processed', 'chybí amount_received → not processed');
ok(stripe_intent_mismatch(['metadata' => ['order_no' => 'APPEK-ORD-JINA'], 'amount_received' => 1598000, 'currency' => 'czk'], ['order_no' => 'APPEK-ORD-T651', 'total_kc' => 15980]) !== null,
   'PaymentIntent cizí objednávky → nesedí');
ok(stripe_intent_mismatch(['metadata' => ['order_no' => 'APPEK-ORD-T651'], 'amount_received' => 1598000, 'currency' => 'CZK'], ['order_no' => 'APPEK-ORD-T651', 'total_kc' => '15980.00']) === null,
   'sedí (DECIMAL z DB, měna velkými písmeny)');

// 4) PaymentIntent vzniklý z Checkout Session nemá naši metadata → ignorovat (vyřídí ho checkout.session.*)
[$code, $body] = wh_send(pi_event('', 1598000));
ok($code === 200 && str_starts_with($body, 'event ignored'), "PI bez metadata.order_no → ignorován (je $code $body)");

// 5) podpis — bez platného podpisu testovacím secretem se nic nestane
$oS   = mkorder($pdo, []);
$payS = json_encode(pi_event($oS['order_no'], 1598000));
foreach (['cizí secret'           => [$payS, wh_sign($payS, 'whsec_cizi_' . bin2hex(random_bytes(8)))],
          'starý podpis (10 min)' => [$payS, wh_sign($payS, $WHSEC, time() - 600)],
          'změněné tělo'          => [str_replace('1598000', '1598001', $payS), wh_sign($payS, $WHSEC)],
          'bez podpisu'           => [$payS, '']] as $label => [$pl, $sg]) {
    [$code, $body] = stripe_webhook_handle($pdo, $pl, $sg);
    ok($code === 400 && $body === 'invalid signature', "$label → 400 (je $code $body)");
}
ok(orow($pdo, $oS['id'])['payment_status'] === 'pending', 'po neplatných podpisech objednávka pořád pending');
[$code] = stripe_webhook_handle($pdo, $payS, wh_sign($payS, $WHSEC));
ok($code === 200 && orow($pdo, $oS['id'])['payment_status'] === 'paid', 'tentýž event s platným podpisem → zaplaceno');

// 6) prodloužení zaplacené Apple Pay — licence s datem se prodlouží, navždy zůstane navždy
$GLOBALS['MAILS'] = [];
$datedP = mklic($pdo, ['expires_at' => '2027-08-15']);
$oRP = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $datedP, 'rental_months' => 12, 'total_kc' => 3490]);
$nLic = $licCount();
[$code, $body] = wh_send(pi_event($oRP['order_no'], 349000));
ok($code === 200 && $body === 'OK · renewal extended 12m', "prodloužení → extended 12m (je $code $body)");
ok(lic($pdo, $datedP)['expires_at'] === '2028-08-15' && (int) orow($pdo, $oRP['id'])['license_id'] === $datedP && $licCount() === $nLic,
   'licence prodloužena o rok, objednávka svázaná, žádný nový klíč');
ok(count($mails('t650@example.invalid')) === 1, 'zákazník dostal „Prodlouženo do …"');
$GLOBALS['MAILS'] = [];
$foreverP = mklic($pdo, ['expires_at' => null]);
$oRF = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $foreverP, 'rental_months' => 12, 'total_kc' => 3490]);
[, $body] = wh_send(pi_event($oRF['order_no'], 349000));
ok($body === 'OK · renewal NOT applied (perpetual — refund)' && lic($pdo, $foreverP)['expires_at'] === null, "prodloužení licence navždy → neprovedeno, zůstala navždy (je $body)");
$al = $mails('ADMIN-ALERT');
ok(count($al) === 1 && str_contains($al[0]['text'], 'v administraci Stripe') && !$mails('t650@example.invalid'), 'dodavatel: vrátit platbu ve Stripe; zákazník nic');

// 7) pronájem zaplacený Apple Pay → rental=1, platí +N měsíců
$oRent = mkorder($pdo, ['rental_months' => 3, 'total_kc' => 2970]);
[, $body] = wh_send(pi_event($oRent['order_no'], 297000));
$LR = lic($pdo, (int) orow($pdo, $oRent['id'])['license_id']);
ok($body === 'OK' && (int) ($LR['rental'] ?? 0) === 1 && ($LR['expires_at'] ?? '') === date('Y-m-d', strtotime('+3 months')), 'pronájem → rental=1, platí +3 měsíce');

// 8) objednávka už licenci má (zrušená po vystavení a znovu zaplacená) → druhou nevystavit
//    v3.0.654 (S5): platbu přijme, ale dodavatel dostane upozornění licenci zkontrolovat / platbu vrátit
$GLOBALS['MAILS'] = [];
$oC = mkorder($pdo, ['payment_status' => 'cancelled']);
shop_issue_licence($pdo, $oC, 'vystaveno dřív');
$nLic = $licCount();
[, $body] = wh_send(pi_event($oC['order_no'], 1598000));
ok($body === 'OK · paid · license already issued' && $licCount() === $nLic, "už vystavená licence → druhá nevznikne (je $body)");
$al = $mails('ADMIN-ALERT');
ok(count($al) === 1 && str_contains($al[0]['text'], 'Druhou licenci nevystavuji') && str_contains((string) orow($pdo, $oC['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK),
   'zrušená s licencí + platba → dodavatel to ví (upozornění + poznámka u objednávky)');

// 9) neznámá objednávka → 404 (Stripe to zkusí znovu, dodavatel chybu uvidí ve Stripe)
[$code, $body] = wh_send(pi_event('T651-NEEXISTUJE-' . bin2hex(random_bytes(3)), 1598000));
ok($code === 404 && $body === 'order not found', 'neznámá objednávka → 404');

// 10) Checkout Session (přesměrování na Stripe) — chování beze změny
$GLOBALS['MAILS'] = [];
$oCS = mkorder($pdo, []);
[, $body] = wh_send(cs_event('checkout.session.completed', ['client_reference_id' => $oCS['order_no'], 'amount_total' => 1598000, 'payment_status' => 'unpaid']));
ok($body === 'not paid yet: unpaid' && orow($pdo, $oCS['id'])['payment_status'] === 'pending', 'odložená platba (unpaid) → čeká na async_payment_succeeded');
$evCS = cs_event('checkout.session.async_payment_succeeded', ['client_reference_id' => $oCS['order_no'], 'amount_total' => 1598000]);
[$code, $body] = wh_send($evCS);
$OCS = orow($pdo, $oCS['id']);
ok($code === 200 && $body === 'OK' && $OCS['payment_status'] === 'paid' && (int) $OCS['license_id'] > 0, "Checkout Session → licence (je $code $body)");
ok($OCS['payment_id'] === $evCS['data']['object']['payment_intent'], 'Checkout Session: payment_id = její PaymentIntent');
ok(str_starts_with((string) (lic($pdo, (int) $OCS['license_id'])['note'] ?? ''), 'Auto-generated z Stripe · order '), 'Checkout Session: poznámka licence beze změny');
ok(count($mails('t650@example.invalid')) === 1 && count($mails('ADMIN-NOTIF')) === 1, 'Checkout Session: e-mail zákazníkovi + notifikace dodavateli');
$nLic = $licCount();
[, $body] = wh_send(pi_event('', 1598000, ['id' => $OCS['payment_id']]));
ok(str_starts_with($body, 'event ignored') && $licCount() === $nLic, 'její payment_intent.succeeded (bez naší metadata) → ignorován, druhá licence nevznikne');
[$code, $body] = wh_send(cs_event('checkout.session.completed', ['amount_total' => 100]));
ok($code === 400 && $body === 'no order reference', 'session bez reference → 400');
$oCS2 = mkorder($pdo, []);
[, $body] = wh_send(cs_event('checkout.session.completed', ['client_reference_id' => $oCS2['order_no'], 'amount_total' => 100]));
ok($body === 'amount mismatch — not processed' && orow($pdo, $oCS2['id'])['payment_status'] === 'pending', 'session s jinou částkou → not processed');
[$code, $body] = wh_send(['type' => 'payment_intent.payment_failed', 'data' => ['object' => ['status' => 'requires_payment_method', 'metadata' => ['order_no' => $oCS2['order_no']]]]]);
ok($code === 200 && str_starts_with($body, 'event ignored') && orow($pdo, $oCS2['id'])['payment_status'] === 'pending', 'neodebíraná událost → ignorována');
[$code] = stripe_webhook_handle($pdo, 'neni json', wh_sign('neni json', $WHSEC));
ok($code === 400, 'nevalidní JSON → 400');

// endpoint je tenký obal; nápověda Stripe ve vendoru říká, co má webhook odebírat
$whSrc = file_get_contents($repo . '/api/stripe_webhook.php');
ok(str_contains($whSrc, 'stripe_webhook_handle(') && !str_contains($whSrc, 'shop_issue_licence(') && !str_contains($whSrc, 'INSERT INTO vendor_licenses'),
   'api/stripe_webhook.php jen volá stripe_webhook_handle');
// v3.0.654 — oprava nápovědy z v3.0.651: Apple/Google Pay jde přes Checkout → payment_intent.succeeded potřeba není
$setSrc = file_get_contents($repo . '/vendor/settings.php');
ok(str_contains($setSrc, 'checkout.session.completed') && str_contains($setSrc, 'checkout.session.async_payment_succeeded')
   && str_contains($setSrc, 'přidávat není potřeba') && !str_contains($setSrc, 'všechny tři'),
   'nápověda Stripe ve vendoru: stačí události Checkout Session, payment_intent.succeeded potřeba není');

// ═════ J) v3.0.654 — atomické vystavení, souběh, ověření po návratu, podpisy, platba navíc ═════
section('J) v3.0.654: S1 atomicky + retry + souběh · S2 total_kc · S3 víc v1 · S4 ověření · S5 platba navíc');
require_once $repo . '/api/_stripe_verify_lib.php';
$audits = function (string $action, string $detailsLike) use ($pdo): int {
    $s = $pdo->prepare("SELECT COUNT(*) FROM vendor_audit_log WHERE action = :a AND details LIKE :d");
    $s->execute(['a' => $action, 'd' => $detailsLike]);
    return (int) $s->fetchColumn();
};
$licsFor = function (string $orderNo) use ($pdo): int {
    $s = $pdo->prepare("SELECT COUNT(*) FROM vendor_licenses WHERE note LIKE :n");
    $s->execute(['n' => '%' . $orderNo . '%']);
    return (int) $s->fetchColumn();
};
function j_cs(): string { return 'cs_test_t654' . bin2hex(random_bytes(12)); }
function j_pi(): string { return 'pi_t654_' . bin2hex(random_bytes(6)); }
/** Checkout Session ve tvaru stripe_get_session() (['ok' => true] + data od Stripe). */
function j_session(string $id, string $orderNo, int $amount, array $over = []): array {
    return $over + ['ok' => true, 'id' => $id, 'object' => 'checkout.session', 'client_reference_id' => $orderNo,
                    'amount_total' => $amount, 'currency' => 'czk', 'payment_status' => 'paid', 'status' => 'complete',
                    'payment_intent' => j_pi()];
}
/** Ověření po návratu s podvrženou session ($session null = Stripe API selže). Bez $ip každé volání z jiné IP (limit). */
$GLOBALS['STRIPE_CALLS'] = 0;
$GLOBALS['IPN'] = 0;
function j_verify(string $sessionId, string $orderNo, ?array $session, ?string $ip = null): array {
    $ip ??= '10.65.' . intdiv(++$GLOBALS['IPN'], 250) . '.' . ($GLOBALS['IPN'] % 250 + 1);
    return stripe_verify_handle($GLOBALS['pdo'], $sessionId, $orderNo, $ip, function (string $sid) use ($session): array {
        $GLOBALS['STRIPE_CALLS']++;
        return $session ?? ['ok' => false, 'error' => 'HTTP 500: test'];
    });
}
/** BEFORE trigger ve scratch DB, který shodí zápis = výpadek uprostřed vystavení. */
function j_trigger(PDO $pdo, string $name, string $sql): void {
    try { $pdo->exec("DROP TRIGGER IF EXISTS $name"); $pdo->exec($sql); }
    catch (Throwable $e) { ok(false, "trigger $name nejde vytvořit: " . $e->getMessage()); }
}
/** Úlohy v samostatných procesech (--worker), které vyrazí NAJEDNOU → skutečný souběh přes zámky v DB. */
function j_race(array $jobs): array {
    $start = sprintf('%.6F', microtime(true) + 2.0);
    $procs = [];
    foreach ($jobs as $i => [$mode, $in]) {
        $p = proc_open([PHP_BINARY, __FILE__, '--worker', $mode, $start], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) { $procs[$i] = null; continue; }
        fwrite($pipes[0], json_encode($in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fclose($pipes[0]);
        $procs[$i] = [$p, $pipes];
    }
    $out = [];
    foreach ($procs as $i => $pp) {
        if ($pp === null) { $out[$i] = ['code' => -1, 'body' => 'proc_open selhal', 'mails' => [], 'ga4' => []]; continue; }
        [$p, $pipes] = $pp;
        $o   = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
        $out[$i] = json_decode($o, true) ?: ['code' => -1, 'body' => 'WORKER: ' . trim($o . ' ' . $err), 'mails' => [], 'ga4' => []];
    }
    return $out;
}
$raceMails = fn(array $res, string $to) => array_values(array_filter(array_merge(...array_map(fn($r) => $r['mails'] ?? [], $res)),
                                                                     fn($m) => ($m['to'] ?? '') === $to));
$raceGa4   = fn(array $res) => array_merge(...array_map(fn($r) => $r['ga4'] ?? [], $res));
$raceShow  = fn(array $res) => implode(' | ', array_map(fn($r) => is_array($r['body'] ?? null)
    ? 'verify:' . ($r['body']['status'] ?? $r['body']['error'] ?? '?') . ':' . ($r['body']['note'] ?? '-') : (string) ($r['body'] ?? ''), $res));
$jenc = fn(array $ev) => json_encode($ev, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// ── S1 (a): výpadek uprostřed vystavení — BEFORE INSERT trigger shodí INSERT licence (jen e-maily t654-fail…) ──
j_trigger($pdo, 't654_fail_ins', "CREATE TRIGGER t654_fail_ins BEFORE INSERT ON vendor_licenses FOR EACH ROW BEGIN
    IF NEW.customer_email LIKE 't654-fail%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'T654 simulovany vypadek vystaveni'; END IF; END");
$GLOBALS['MAILS'] = []; $GLOBALS['GA4'] = [];
$csF = j_cs();
$oF  = mkorder($pdo, ['customer_email' => 't654-fail@example.invalid', 'payment_id' => $csF]);
$evF = cs_event('checkout.session.completed', ['id' => $csF, 'client_reference_id' => $oF['order_no'], 'amount_total' => 1598000]);
$nLic = $licCount();
$thrown = null;
try { wh_send($evF); } catch (Throwable $e) { $thrown = $e; }
ok($thrown !== null && str_contains($thrown->getMessage(), 'T654'), 'webhook: vystavení spadlo → výjimka (endpoint odpoví 500 → Stripe doručení zopakuje)');
$OF = orow($pdo, $oF['id']);
ok($OF['payment_status'] === 'pending' && $OF['license_id'] === null && $OF['paid_at'] === null && $OF['payment_id'] === $csF && $licCount() === $nLic,
   'nic se nezapsalo: objednávka pending bez licence, payment_id beze změny — žádné „zaplaceno bez licence"');
$al = $mails('ADMIN-ALERT');
ok(count($al) === 1 && str_contains($al[0]['subj'], 'licence se po platbě nevystavila') && str_contains($al[0]['subj'], $oF['order_no'])
   && str_contains($al[0]['text'], 'T654'), 'dodavatel dostal upozornění i s chybou');
ok(!$mails('t654-fail@example.invalid') && !$GLOBALS['GA4'] && !$mails('ADMIN-NOTIF'), 'zákazník nic, GA4 nic, notifikace o prodeji nic');
// ověření po návratu během výpadku (jiná objednávka)
$csFV   = j_cs();
$oFV    = mkorder($pdo, ['customer_email' => 't654-fail-v@example.invalid', 'payment_id' => $csFV]);
$sessFV = j_session($csFV, $oFV['order_no'], 1598000);
[$code, $out] = j_verify($csFV, $oFV['order_no'], $sessFV);
$OFV = orow($pdo, $oFV['id']);
ok($code === 500 && $out === ['ok' => false, 'error' => 'server_error'], 'ověření: vystavení spadlo → 500 bez textu chyby');
ok($OFV['payment_status'] === 'pending' && $OFV['license_id'] === null && $OFV['payment_id'] === $csFV,
   'ověření: nic se nezapsalo (session zůstala → obnovení stránky to zkusí znovu)');
ok(count($mails('ADMIN-ALERT')) === 2, 'ověření: dodavatel dostal upozornění');
// Stripe zkouší znovu, výpadek trvá → v auditu ano, další upozornění ne (max 1× za 6 h na objednávku)
try { wh_send($evF); } catch (Throwable $e) {}
ok(count($mails('ADMIN-ALERT')) === 2 && $audits('shop_fulfil_failed', $oF['order_no']) === 2, 'opakované selhání: upozornění jen jednou, v auditu obě');
// v3.0.656 (N2) — stopa u objednávky: poznámka s id platby JEDNOU (i po opakovaném selhání) → odznak ve vendoru
$piF = $evF['data']['object']['payment_intent'];
$OFn = orow($pdo, $oF['id']);
ok(substr_count((string) $OFn['notes'], SHOP_FULFIL_FAILED_MARK) === 1 && str_contains((string) $OFn['notes'], SHOP_FULFIL_FAILED_MARK . " [$piF]")
   && shop_fulfil_failed_open($OFn) && shop_fulfil_failed_payment_id($OFn) === $piF, 'N2: poznámka „PLATBA PŘIJATA – LICENCE NEVYSTAVENA [pi_…]" jednou po 2 selháních');
$alF = $mails('ADMIN-ALERT')[0]['text'] ?? '';
ok(str_contains($alF, 'Označit jako zaplaceno → Vygenerovat licenci') && str_contains($alF, SHOP_FULFIL_FAILED_MARK) && !str_contains($alF, 'Objednávky → Vygenerovat licenci'),
   'N2: upozornění radí „Označit jako zaplaceno → Vygenerovat licenci" (nevyřízená objednávka tlačítko pro licenci nemá)');
ok(str_contains((string) orow($pdo, $oFV['id'])['notes'], SHOP_FULFIL_FAILED_MARK . ' [' . $sessFV['payment_intent'] . ']'), 'N2: i ověření po návratu zapíše poznámku s id platby');
// výpadek skončil → další doručení / obnovení stránky objednávku dokončí
$pdo->exec("DROP TRIGGER IF EXISTS t654_fail_ins");
[$code, $body] = wh_send($evF);
$OF = orow($pdo, $oF['id']);
ok($code === 200 && $body === 'OK' && $OF['payment_status'] === 'paid' && (int) $OF['license_id'] > 0
   && $OF['payment_id'] === $evF['data']['object']['payment_intent'], "webhook po výpadku → dokončeno, licence vystavená (je $code $body)");
ok($licsFor($oF['order_no']) === 1 && count($mails('t654-fail@example.invalid')) === 1 && $GLOBALS['GA4'] === [$oF['order_no']],
   'právě jedna licence, jeden e-mail s klíčem, GA4 jednou');
ok(!shop_fulfil_failed_open(orow($pdo, $oF['id'])), 'N2: po dokončení odznak zmizí (licence je)');
[$code, $out] = j_verify($csFV, $oFV['order_no'], $sessFV);
ok($code === 200 && ($out['status'] ?? '') === 'paid' && ($out['total_kc'] ?? null) === 15980.0 && (int) orow($pdo, $oFV['id'])['license_id'] > 0
   && $licsFor($oFV['order_no']) === 1, 'ověření po výpadku → paid + total_kc, licence právě jedna');

// prodloužení: výpadek uprostřed (BEFORE UPDATE na licenci) → objednávka se nezabere, licence beze změny
j_trigger($pdo, 't654_fail_upd', "CREATE TRIGGER t654_fail_upd BEFORE UPDATE ON vendor_licenses FOR EACH ROW BEGIN
    IF OLD.customer_email LIKE 't654-fail%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'T654 simulovany vypadek prodlouzeni'; END IF; END");
$GLOBALS['MAILS'] = [];
$datedF = mklic($pdo, ['expires_at' => '2027-09-30', 'customer_email' => 't654-fail-r@example.invalid']);
$oRF2   = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $datedF, 'rental_months' => 12, 'total_kc' => 3490]);
$evRF   = cs_event('checkout.session.completed', ['client_reference_id' => $oRF2['order_no'], 'amount_total' => 349000]);
$thrown = null;
try { wh_send($evRF); } catch (Throwable $e) { $thrown = $e; }
$ORF = orow($pdo, $oRF2['id']);
ok($thrown !== null && $ORF['payment_status'] === 'pending' && $ORF['license_id'] === null && lic($pdo, $datedF)['expires_at'] === '2027-09-30',
   'prodloužení spadlo → objednávka nezabraná, licence beze změny');
ok(count($mails('ADMIN-ALERT')) === 1, 'prodloužení spadlo → upozornění dodavateli');
ok(str_contains($mails('ADMIN-ALERT')[0]['text'] ?? '', 'Označit jako zaplaceno (tím se prodloužení provede)') && shop_fulfil_failed_open(orow($pdo, $oRF2['id'])),
   'N2: u prodloužení radí „Označit jako zaplaceno" (tím se provede), poznámka u objednávky');
$pdo->exec("DROP TRIGGER IF EXISTS t654_fail_upd");
[, $body] = wh_send($evRF);
ok($body === 'OK · renewal extended 12m' && lic($pdo, $datedF)['expires_at'] === '2028-09-30' && orow($pdo, $oRF2['id'])['payment_status'] === 'paid',
   "retry → prodlouženo (je $body)");
[, $body] = wh_send($evRF);
ok($body === 'already paid' && lic($pdo, $datedF)['expires_at'] === '2028-09-30', 'další doručení → nic, podruhé neprodlouží');

// ── S1: „zaplaceno bez licence" ze starších verzí (výpadek, ruční „zaplaceno") — každá cesta ho dokončí ──
// a) webhook TÉŽE platby → dokončí, nic nehlásí, datum zaplacení zůstává
$GLOBALS['MAILS'] = []; $GLOBALS['GA4'] = [];
$piL = j_pi();
$oL  = mkorder($pdo, ['payment_status' => 'paid', 'payment_id' => $piL]);
$pdo->prepare("UPDATE vendor_shop_orders SET paid_at = '2026-11-30 10:00:00' WHERE id = :id")->execute(['id' => $oL['id']]);
[$code, $body] = wh_send(cs_event('checkout.session.completed', ['client_reference_id' => $oL['order_no'], 'amount_total' => 1598000, 'payment_intent' => $piL]));
$OL = orow($pdo, $oL['id']);
ok($code === 200 && $body === 'OK · completed (order was paid without licence)' && (int) $OL['license_id'] > 0 && $OL['paid_at'] === '2026-11-30 10:00:00',
   "zaplaceno bez licence + webhook téže platby → dokončeno, datum zaplacení zůstalo (je $code $body)");
ok(count($mails('t650@example.invalid')) === 1 && !$mails('ADMIN-ALERT') && !$GLOBALS['GA4'],
   'zákazník dostal klíč; upozornění ne (táž platba); GA4 ne (prodej se započítal při zaplacení)');
// b) zaplaceno JINOU platbou bez licence + přijde další → dokončí a nahlásí možnou dvojí platbu (jednou)
$GLOBALS['MAILS'] = [];
$piOld = j_pi();
$oL2   = mkorder($pdo, ['payment_status' => 'paid', 'payment_id' => $piOld]);
$evL2  = cs_event('checkout.session.completed', ['client_reference_id' => $oL2['order_no'], 'amount_total' => 1598000]);
[, $body] = wh_send($evL2);
$OL2 = orow($pdo, $oL2['id']);
$al  = $mails('ADMIN-ALERT');
ok($body === 'OK · completed (order was paid without licence)' && (int) $OL2['license_id'] > 0 && $OL2['payment_id'] === $piOld,
   'zaplaceno jinou platbou bez licence → dokončeno, uložená platba zůstala');
ok(count($al) === 1 && str_contains($al[0]['text'], 'Teď se dokončila') && str_contains($al[0]['text'], $piOld)
   && str_contains((string) $OL2['notes'], SHOP_PAYMENT_PROBLEM_MARK . ' [' . $evL2['data']['object']['payment_intent'] . ']'),
   'dodavatel ví o možné dvojí platbě (upozornění s oběma platbami + poznámka)');
[, $body] = wh_send($evL2);
ok($body === 'already paid · other payment reported' && count($mails('ADMIN-ALERT')) === 1, 'opakované doručení → druhé upozornění NEodejde');
// c) ruční „Vygenerovat licenci" ve vendoru (zaplaceno převodem) — tatáž funkce, souběh s bránou hlídá zámek
$oL3 = mkorder($pdo, ['payment_status' => 'paid', 'payment_method' => 'bank']);
$r3  = shop_fulfil_order($pdo, $oL3['id'], null, 'Auto-generated z objednávky ' . $oL3['order_no'], 'vendor-test', 7);
ok($r3['status'] === 'issued' && !$r3['claimed'] && $r3['repaired'] && (int) (lic($pdo, (int) $r3['license_id'])['issued_by_id'] ?? 0) === 7,
   'vendor: zaplacená bez licence → vystaveno (issued_by_id), znovu se nezabírá');
ok(shop_fulfil_order($pdo, $oL3['id'], null, 'x', 'vendor-test', 7)['status'] === 'done' && $licsFor($oL3['order_no']) === 1,
   'vendor: druhé kliknutí → done, licence jedna');
// d) ověření po návratu: zaplaceno bez licence s uloženým PaymentIntentem — session musí patřit TÉŽE platbě
$piV  = j_pi();
$csV2 = j_cs();
$oLV  = mkorder($pdo, ['payment_status' => 'paid', 'payment_id' => $piV]);
[$code, $out] = j_verify($csV2, $oLV['order_no'], j_session($csV2, $oLV['order_no'], 1598000));   // session jiné platby
ok($code === 409 && $out === ['ok' => false, 'error' => 'unknown_session'] && orow($pdo, $oLV['id'])['license_id'] === null,
   'zaplaceno bez licence + session jiné platby → 409, nic nevystaveno');
[$code, $out] = j_verify($csV2, $oLV['order_no'], j_session($csV2, $oLV['order_no'], 1598000, ['payment_intent' => $piV]));
ok($code === 200 && ($out['status'] ?? '') === 'paid' && ($out['note'] ?? '') === 'completed' && ($out['total_kc'] ?? null) === 15980.0
   && (int) orow($pdo, $oLV['id'])['license_id'] > 0, 'session téže platby → dokončeno (note completed, total_kc)');

// ── S1 (b): obě události pro jednu objednávku → právě jedna licence ──
$GLOBALS['MAILS'] = []; $GLOBALS['GA4'] = [];
foreach (['session → PaymentIntent' => true, 'PaymentIntent → session' => false] as $label => $sessionFirst) {
    $oE2 = mkorder($pdo, []);
    $piE = j_pi();
    $evS = cs_event('checkout.session.completed', ['client_reference_id' => $oE2['order_no'], 'amount_total' => 1598000, 'payment_intent' => $piE]);
    $evI = pi_event($oE2['order_no'], 1598000, ['id' => $piE]);
    [, $b1] = wh_send($sessionFirst ? $evS : $evI);
    [, $b2] = wh_send($sessionFirst ? $evI : $evS);
    ok($b1 === 'OK' && $b2 === 'already paid' && $licsFor($oE2['order_no']) === 1 && orow($pdo, $oE2['id'])['payment_id'] === $piE,
       "$label (táž platba): jedna licence, druhá událost already paid (je $b1 / $b2)");
}
ok(count($mails('t650@example.invalid')) === 2 && count($GLOBALS['GA4']) === 2 && !$mails('ADMIN-ALERT'),
   'po jednom e-mailu a GA4 na objednávku, žádné upozornění');

// SOUBĚH: 6 procesů NAJEDNOU — 2× checkout.session.completed, 2× payment_intent.succeeded (táž platba), 2× ověření po návratu
$csX = j_cs();
$piX = j_pi();
$oX  = mkorder($pdo, ['payment_id' => $csX]);
$pS  = $jenc(cs_event('checkout.session.completed', ['id' => $csX, 'client_reference_id' => $oX['order_no'], 'amount_total' => 1598000, 'payment_intent' => $piX]));
$pI  = $jenc(pi_event($oX['order_no'], 1598000, ['id' => $piX]));
$vin = ['session' => j_session($csX, $oX['order_no'], 1598000, ['payment_intent' => $piX]), 'session_id' => $csX, 'order_no' => $oX['order_no']];
$res = j_race([['wh', ['payload' => $pS]], ['wh', ['payload' => $pS]], ['wh', ['payload' => $pI]], ['wh', ['payload' => $pI]],
               ['verify', $vin + ['ip' => '10.66.0.1']], ['verify', $vin + ['ip' => '10.66.0.2']]]);
$OX = orow($pdo, $oX['id']);
// diagnostika: procesy opravdu běžely naráz (start v rozmezí ms, všechny vyrazily dřív, než první skončil)
$t0s = array_filter(array_column($res, 't0'));
$t1s = array_filter(array_column($res, 't1'));
if (count($t0s) === 6 && count($t1s) === 6) {
    printf("  (souběh: 6 procesů vyrazilo v rozmezí %.1f ms; první skončil %.1f ms po startu → %s)\n",
           (max($t0s) - min($t0s)) * 1000, (min($t1s) - min($t0s)) * 1000, max($t0s) < min($t1s) ? 'běh se překrýval' : 'BEZ překryvu');
}
ok(!array_filter($res, fn($r) => ($r['code'] ?? 0) !== 200), 'souběh: všech 6 odpovědí 200 (' . $raceShow($res) . ')');
ok($licsFor($oX['order_no']) === 1 && $OX['payment_status'] === 'paid' && (int) $OX['license_id'] > 0 && $OX['payment_id'] === $piX,
   'souběh 6 procesů → právě JEDNA licence, objednávka zaplacená, payment_id = PaymentIntent');
$issuers = array_filter($res, fn($r) => ($r['body'] ?? null) === 'OK'
    || (is_array($r['body'] ?? null) && ($r['body']['status'] ?? '') === 'paid' && !isset($r['body']['note'])));
ok(count($issuers) === 1, 'licenci vystavil právě jeden proces, ostatní already paid / already_processed');
// total_kc přes JSON z workeru: podle serialize_precision přijde 15980 nebo 15980.0 → porovnat číselně (JS je nerozlišuje)
ok(count(array_filter($res, fn($r) => is_array($r['body'] ?? null) && ($r['body']['status'] ?? '') === 'paid'
         && isset($r['body']['total_kc']) && (float) $r['body']['total_kc'] === 15980.0)) === 2,
   'obě ověření po návratu: paid + total_kc (i to, které čekalo na zámek)');
ok(count($raceMails($res, 't650@example.invalid')) === 1 && count($raceGa4($res)) === 1 && !$raceMails($res, 'ADMIN-ALERT'),
   'souběh: jeden e-mail s klíčem, GA4 jednou, žádné upozornění (táž platba)');

// SOUBĚH dvou RŮZNÝCH plateb (zákazník zaplatil ve dvou záložkách) → jedna licence + upozornění vrátit tu druhou, jednou
$oY  = mkorder($pdo, []);
$piY = [j_pi(), j_pi()];
$pY  = array_map(fn($p) => $jenc(cs_event('checkout.session.completed', ['client_reference_id' => $oY['order_no'], 'amount_total' => 1598000, 'payment_intent' => $p])), $piY);
$res = j_race([['wh', ['payload' => $pY[0]]], ['wh', ['payload' => $pY[0]]], ['wh', ['payload' => $pY[1]]], ['wh', ['payload' => $pY[1]]]]);
$OY    = orow($pdo, $oY['id']);
$loser = $OY['payment_id'] === $piY[0] ? $piY[1] : $piY[0];
$al    = $raceMails($res, 'ADMIN-ALERT');
ok($licsFor($oY['order_no']) === 1 && in_array($OY['payment_id'], $piY, true), 'dvě různé platby souběžně → právě jedna licence (' . $raceShow($res) . ')');
ok(count($al) === 1 && str_contains($al[0]['text'], $loser) && substr_count((string) $OY['notes'], SHOP_PAYMENT_PROBLEM_MARK) === 1
   && str_contains((string) $OY['notes'], "[$loser]"), 'upozornění vrátit DRUHOU platbu právě jednou (+ poznámka u objednávky)');

// SOUBĚH u prodloužení: 2× webhook + 1× ověření → prodlouženo právě jednou
$datedX = mklic($pdo, ['expires_at' => '2027-04-04']);
$csR = j_cs();
$piR = j_pi();
$oRX = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $datedX, 'rental_months' => 12, 'total_kc' => 3490, 'payment_id' => $csR]);
$pR  = $jenc(cs_event('checkout.session.completed', ['id' => $csR, 'client_reference_id' => $oRX['order_no'], 'amount_total' => 349000, 'payment_intent' => $piR]));
$res = j_race([['wh', ['payload' => $pR]], ['wh', ['payload' => $pR]],
               ['verify', ['session' => j_session($csR, $oRX['order_no'], 349000, ['payment_intent' => $piR]), 'session_id' => $csR,
                           'order_no' => $oRX['order_no'], 'ip' => '10.66.1.1']]]);
ok(lic($pdo, $datedX)['expires_at'] === '2028-04-04' && (int) orow($pdo, $oRX['id'])['license_id'] === $datedX && orow($pdo, $oRX['id'])['payment_status'] === 'paid',
   'prodloužení v souběhu → +12 měsíců právě jednou (je ' . lic($pdo, $datedX)['expires_at'] . '; ' . $raceShow($res) . ')');
ok(count($raceMails($res, 't650@example.invalid')) === 1 && count($raceGa4($res)) === 1, 'prodloužení v souběhu: jeden e-mail, GA4 jednou');

// ── S2 + S4: ověření po návratu (payment-done.html) ──
$calls0 = $GLOBALS['STRIPE_CALLS'];
[$code, $out] = j_verify(j_cs(), '', null);
ok($code === 400 && $out === ['ok' => false, 'error' => 'missing_order'], 'bez ?order= → 400 missing_order');
[$code, $out] = j_verify('cs_test_kratke', 'T650-abcdef', null);
ok($code === 400 && $out === ['ok' => false, 'error' => 'invalid_session_id'], 'nesmyslné session_id → 400');
[$code, $out] = j_verify(j_cs(), 'T650-NEEXISTUJE', null);
ok($code === 404 && $out === ['ok' => false, 'error' => 'order_not_found'], 'neznámá objednávka → 404');
ok($GLOBALS['STRIPE_CALLS'] === $calls0, '…a Stripe se kvůli tomu vůbec nevolal');
$csA = j_cs();
$oU  = mkorder($pdo, ['payment_id' => $csA, 'total_kc' => 12990]);
[$code, $out] = j_verify(j_cs(), $oU['order_no'], j_session($csA, $oU['order_no'], 1299000));
ok($code === 409 && $out === ['ok' => false, 'error' => 'unknown_session'] && $GLOBALS['STRIPE_CALLS'] === $calls0,
   'session, kterou objednávka nezná (cizí / stará záložka) → 409 bez volání Stripe');
$oU0 = mkorder($pdo, []);
[$code] = j_verify($csA, $oU0['order_no'], j_session($csA, $oU0['order_no'], 1598000));
ok($code === 409 && orow($pdo, $oU0['id'])['payment_status'] === 'pending', 'objednávka bez uložené session (nešla přes Stripe) → 409, nic se nezměnilo');
[$code, $out] = j_verify($csA, $oU['order_no'], null);
ok($code === 502 && $out === ['ok' => false, 'error' => 'stripe_api_failed'], 'Stripe API selže → 502 bez detailu chyby');
[$code, $out] = j_verify($csA, $oU['order_no'], j_session($csA, 'T650-CIZI00', 1299000));
ok($code === 400 && $out === ['ok' => false, 'error' => 'order_mismatch'], 'session jiné objednávky → 400 order_mismatch');
[, $out] = j_verify($csA, $oU['order_no'], j_session($csA, $oU['order_no'], 1299000, ['payment_status' => 'unpaid', 'status' => 'open']));
ok(($out['status'] ?? '') === 'pending', 'nezaplaceno → pending');
[, $out] = j_verify($csA, $oU['order_no'], j_session($csA, $oU['order_no'], 1299000, ['payment_status' => 'unpaid', 'status' => 'expired']));
ok(($out['status'] ?? '') === 'failed', 'vypršelá session → failed');
// částka nesedí → 409; upozornění + poznámka + audit JEN JEDNOU, i když zákazník stránku obnovuje
$GLOBALS['MAILS'] = [];
$sessBad = j_session($csA, $oU['order_no'], 99900);
for ($i = 0; $i < 3; $i++) { [$code, $out] = j_verify($csA, $oU['order_no'], $sessBad); }
ok($code === 409 && $out === ['ok' => false, 'error' => 'amount_mismatch', 'order_no' => $oU['order_no']] && orow($pdo, $oU['id'])['payment_status'] === 'pending',
   'nesedí částka → 409, objednávka nezaplacená');
ok(count($mails('ADMIN-ALERT')) === 1 && $audits('shop_payment_problem', $oU['order_no'] . ' · %') === 1
   && substr_count((string) orow($pdo, $oU['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK) === 1, 'upozornění, audit i poznámka jen JEDNOU po 3 obnoveních');
// zaplaceno → přesně {ok, status, order_no, total_kc} (S2), bez klíče a e-mailu (S4)
$GLOBALS['MAILS'] = [];
$sessOk = j_session($csA, $oU['order_no'], 1299000);
[$code, $out] = j_verify($csA, $oU['order_no'], $sessOk);
$OU = orow($pdo, $oU['id']);
ok($code === 200 && $out === ['ok' => true, 'status' => 'paid', 'order_no' => $oU['order_no'], 'total_kc' => 12990.0],
   'zaplaceno → paid + total_kc 12990 (je ' . json_encode($out) . ')');
ok(!str_contains(json_encode($out), (string) $OU['license_key']) && !str_contains(json_encode($out), '@'), 'odpověď bez licenčního klíče a e-mailu');
ok($OU['payment_status'] === 'paid' && (int) $OU['license_id'] > 0 && $OU['payment_id'] === $sessOk['payment_intent'], 'objednávka zaplacená, payment_id přepsán na PaymentIntent');
ok(count($mails('t650@example.invalid')) === 1, 'klíč odešel e-mailem (ne v odpovědi)');
// obnovení po zaplacení: payment_id je teď pi_… → odpověď z DB, Stripe se nevolá, total_kc pořád (S2 i u already_processed)
$calls1 = $GLOBALS['STRIPE_CALLS'];
[$code, $out] = j_verify($csA, $oU['order_no'], null);
ok($code === 200 && $out === ['ok' => true, 'status' => 'paid', 'order_no' => $oU['order_no'], 'total_kc' => 12990.0, 'note' => 'already_processed']
   && $GLOBALS['STRIPE_CALLS'] === $calls1, 'obnovení po zaplacení → paid + total_kc + already_processed, bez volání Stripe');
// prodloužení přes ověření: total_kc i u prodloužení a u neprovedeného prodloužení
$datedV = mklic($pdo, ['expires_at' => '2027-11-11']);
$csR2   = j_cs();
$oRV    = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $datedV, 'rental_months' => 12, 'total_kc' => 3490, 'payment_id' => $csR2]);
[, $out] = j_verify($csR2, $oRV['order_no'], j_session($csR2, $oRV['order_no'], 349000));
ok(($out['status'] ?? '') === 'paid' && ($out['note'] ?? '') === 'renewed' && ($out['total_kc'] ?? null) === 3490.0 && lic($pdo, $datedV)['expires_at'] === '2028-11-11',
   'ověření: prodloužení → paid, note renewed, total_kc 3490');
$foreverV = mklic($pdo, ['expires_at' => null]);
$csR3     = j_cs();
$oRV2     = mkorder($pdo, ['tier' => 'renewal', 'renew_license_id' => $foreverV, 'rental_months' => 12, 'total_kc' => 3490, 'payment_id' => $csR3]);
[, $out] = j_verify($csR3, $oRV2['order_no'], j_session($csR3, $oRV2['order_no'], 349000));
// v3.0.656 — neprovedená obnova NENÍ úspěch: vlastní stav bez total_kc → děkovná stránka neukáže úspěch ani nespustí konverzi
ok($out === ['ok' => true, 'status' => 'renewal_not_applied', 'order_no' => $oRV2['order_no']] && lic($pdo, $foreverV)['expires_at'] === null
   && orow($pdo, $oRV2['id'])['payment_status'] === 'paid', 'ověření: prodloužení licence navždy → renewal_not_applied (ne paid), licence zůstala navždy (je ' . json_encode($out) . ')');
$calls2 = $GLOBALS['STRIPE_CALLS'];
[, $out] = j_verify($csR3, $oRV2['order_no'], null);
ok($out === ['ok' => true, 'status' => 'renewal_not_applied', 'order_no' => $oRV2['order_no']] && $GLOBALS['STRIPE_CALLS'] === $calls2,
   'obnovení stránky → pořád renewal_not_applied (z DB, Stripe se nevolá)');
// limit dotazů na IP (jako shop_buy: první adresa z X-Forwarded-For)
$ipL = '10.67.0.1';
for ($i = 1; $i <= STRIPE_VERIFY_MAX_HITS; $i++) { [$code] = j_verify(j_cs(), 'T650-LIMIT0', null, $ipL); }
ok($code === 404, STRIPE_VERIFY_MAX_HITS . '. dotaz z jedné IP ještě projde');
[$code, $out] = j_verify(j_cs(), 'T650-LIMIT0', null, $ipL);
ok($code === 429 && $out === ['ok' => false, 'error' => 'rate_limited'], 'další dotaz z téže IP → 429');
[$code] = j_verify(j_cs(), 'T650-LIMIT0', null, '10.67.0.2');
ok($code === 404, 'jiná IP limit nemá');
ok(stripe_verify_client_ip(['HTTP_X_FORWARDED_FOR' => '203.0.113.9, 10.0.0.1', 'REMOTE_ADDR' => '10.0.0.1']) === '203.0.113.9'
   && stripe_verify_client_ip(['REMOTE_ADDR' => '192.0.2.4']) === '192.0.2.4', 'IP klienta: první z X-Forwarded-For, jinak REMOTE_ADDR');
// endpoint je tenký obal: vstup se kontroluje dřív, než se načte vendor; v odpovědi není detail chyby ani klíč
$svw = file_get_contents($repo . '/api/stripe_session_verify.php');
ok(str_contains($svw, 'stripe_verify_handle(') && !str_contains($svw, "'detail'") && !str_contains($svw, 'license_key')
   && strpos($svw, 'stripe_verify_input_error(') < strpos($svw, 'require_once $vendorRoot'), 'api/stripe_session_verify.php: obal, špatný vstup → 400 před vendorem');
$pdSrc = file_get_contents($repo . '/payment-done.html');
ok(str_contains($pdSrc, "j.payment_status === 'paid' && j.has_license") && str_contains($pdSrc, "'&order=' + encodeURIComponent(orderNo)"),
   'payment-done.html: úspěch ze shop_status jen s licencí; ověření posílá ?order=');

// ── S3: víc podpisů v1 (rotace webhook secretu) ──
$sigPay = '{"id":"evt_t654_sig","type":"ping"}';
$t      = time();
$good   = hash_hmac('sha256', "$t.$sigPay", $WHSEC);
$bad1   = hash_hmac('sha256', "$t.$sigPay", 'whsec_stary_t654');
$bad2   = str_repeat('0', 64);
ok(stripe_verify_signature($sigPay, "t=$t,v1=$bad1,v1=$good"), 'víc v1: platný jako DRUHÝ → přijato (dřív vyhrál jen poslední)');
ok(stripe_verify_signature($sigPay, "t=$t,v1=$good,v1=$bad1"), 'víc v1: platný jako PRVNÍ → přijato');
ok(stripe_verify_signature($sigPay, "t=$t,v1=$bad1,v0=$bad2,v1=$good"), 'v0 mezi nimi nevadí');
ok(!stripe_verify_signature($sigPay, "t=$t,v1=$bad1,v1=$bad2"), 'žádný v1 nesedí → odmítnuto');
ok(!stripe_verify_signature($sigPay, "t=$t,v0=$good"), 'jen v0 (i se správnou hodnotou) → odmítnuto');
ok(stripe_verify_signature($sigPay, "t=$t,v1=" . strtoupper($good)), 'hex velkými písmeny → přijato');
ok(!stripe_verify_signature($sigPay, "t=$t,v1={$good}zz"), 'poškozený v1 → odmítnuto');
ok(!stripe_verify_signature($sigPay, "v1=$good"), 'bez t= → odmítnuto');
$tOld = $t - 600;
ok(!stripe_verify_signature($sigPay, "t=$tOld,v1=$bad1,v1=" . hash_hmac('sha256', "$tOld.$sigPay", $WHSEC)), 'starý čas i s platným v1 → odmítnuto');
$oSig   = mkorder($pdo, []);
$paySig = $jenc(cs_event('checkout.session.completed', ['client_reference_id' => $oSig['order_no'], 'amount_total' => 1598000]));
$hdr    = "t=$t,v1=" . hash_hmac('sha256', "$t.$paySig", 'whsec_stary_t654') . ',v1=' . hash_hmac('sha256', "$t.$paySig", $WHSEC);
[$code, $body] = stripe_webhook_handle($pdo, $paySig, $hdr);
ok($code === 200 && $body === 'OK' && orow($pdo, $oSig['id'])['payment_status'] === 'paid', "webhook během rotace secretu (starý + nový v1) → zpracován (je $code $body)");

// ── S5: platba, kterou objednávka nepotřebovala → poznámka + audit + upozornění JEDNOU ──
$GLOBALS['MAILS'] = [];
$o5   = mkorder($pdo, []);
$pi5a = j_pi();
$ev5a = cs_event('checkout.session.completed', ['client_reference_id' => $o5['order_no'], 'amount_total' => 1598000, 'payment_intent' => $pi5a]);
[, $b] = wh_send($ev5a);
ok($b === 'OK', 'první platba → licence');
$GLOBALS['MAILS'] = [];
[, $b] = wh_send($ev5a);
ok($b === 'already paid' && !$mails('ADMIN-ALERT') && !str_contains((string) orow($pdo, $o5['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK),
   'táž platba znovu → already paid, nic nehlásí');
$ev5b = cs_event('checkout.session.completed', ['client_reference_id' => $o5['order_no'], 'amount_total' => 1598000]);
$pi5b = $ev5b['data']['object']['payment_intent'];
$nLic = $licCount();
[$code, $b] = wh_send($ev5b);
$al = $mails('ADMIN-ALERT');
ok($code === 200 && $b === 'already paid · other payment reported' && $licCount() === $nLic, "druhá platba → 200, druhá licence NEvznikla (je $b)");
ok(count($al) === 1 && str_contains($al[0]['subj'], 'platba navíc') && str_contains($al[0]['subj'], $o5['order_no'])
   && str_contains($al[0]['text'], $pi5b) && str_contains($al[0]['text'], $pi5a) && str_contains($al[0]['text'], '15 980,00 CZK'),
   'upozornění dodavateli: obě platby + částka');
ok(str_contains((string) orow($pdo, $o5['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK . " [$pi5b]") && $audits('shop_payment_problem', $o5['order_no'] . " · $pi5b") === 1,
   'poznámka u objednávky + audit');
wh_send($ev5b);
ok(count($mails('ADMIN-ALERT')) === 1 && substr_count((string) orow($pdo, $o5['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK . " [$pi5b]") === 1
   && $audits('shop_payment_problem', $o5['order_no'] . " · $pi5b") === 1, 'Stripe doručí znovu → žádné další upozornění, poznámka ani audit');
// vrácená objednávka + nová platba → vrátit; táž (původní) platba → ticho
$pdo->prepare("UPDATE vendor_shop_orders SET payment_status = 'refunded' WHERE id = :id")->execute(['id' => $o5['id']]);
$GLOBALS['MAILS'] = [];
[, $b] = wh_send($ev5a);
ok($b === 'already paid' && !$mails('ADMIN-ALERT'), 'vrácená objednávka + původní platba znovu → ticho');
[, $b] = wh_send(cs_event('checkout.session.completed', ['client_reference_id' => $o5['order_no'], 'amount_total' => 1598000]));
$al = $mails('ADMIN-ALERT');
ok($b === 'already paid · other payment reported' && count($al) === 1 && str_contains($al[0]['text'], 'VRÁCENÁ') && orow($pdo, $o5['id'])['payment_status'] === 'refunded',
   'vrácená objednávka + nová platba → upozornění vrátit, stav zůstal refunded');
// upozornění neodejde (chybí adresa dodavatele) → poznámka zůstane a audit to řekne (návratová hodnota se kontroluje)
$GLOBALS['MAILS'] = [];
$GLOBALS['ALERT_FAIL'] = true;
$oNF = mkorder($pdo, []);
[, $b] = wh_send(cs_event('checkout.session.completed', ['client_reference_id' => $oNF['order_no'], 'amount_total' => 99900]));
$GLOBALS['ALERT_FAIL'] = false;
ok($b === 'amount mismatch — not processed' && str_contains((string) orow($pdo, $oNF['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK)
   && $audits('shop_payment_problem', $oNF['order_no'] . ' · % · upozornění NEodešlo') === 1, 'upozornění neodešlo → poznámka zůstala, audit „upozornění NEodešlo"');
$oPP = mkorder($pdo, ['notes' => 'Poznámka zákazníka']);
$GLOBALS['ALERT_FAIL'] = true;
$rp1 = shop_payment_problem($pdo, $oPP, 'pi_t654_pp1', 'test', 'n1', 'S', 'T');
$GLOBALS['ALERT_FAIL'] = false;
$rp2 = shop_payment_problem($pdo, $oPP, 'pi_t654_pp1', 'test', 'n1', 'S', 'T');
$rp3 = shop_payment_problem($pdo, $oPP, 'pi_t654_pp2', 'test', 'n2', 'S', 'T');
ok([$rp1, $rp2, $rp3] === ['not_sent', 'already', 'sent'], "shop_payment_problem: neodesláno → not_sent, táž platba → already, jiná → sent (je $rp1/$rp2/$rp3)");
ok(str_starts_with((string) orow($pdo, $oPP['id'])['notes'], "Poznámka zákazníka\n" . SHOP_PAYMENT_PROBLEM_MARK . ' [pi_t654_pp1]'), 'poznámka zákazníka zůstala, značka na novém řádku');

// GoPay: endpoint je od v3.0.656 tenký obal — chování callbacku testuje sekce K přes gopay_callback_handle()
$gcSrc = file_get_contents($repo . '/api/gopay_callback.php');
ok(str_contains($gcSrc, 'gopay_callback_handle(') && str_contains($gcSrc, 'http_response_code($code)') && !str_contains($gcSrc, 'shop_fulfil_order(')
   && strpos($gcSrc, "\$paymentId === ''") < strpos($gcSrc, 'require_once $vendorRoot'), 'api/gopay_callback.php: obal (bez id → 400 před vendorem), logika v _gopay_callback_lib.php');
$gclSrc = file_get_contents($repo . '/api/_gopay_callback_lib.php');
ok(str_contains($gclSrc, "AND payment_status IN ('pending', 'failed', 'cancelled')") && str_contains($gclSrc, 'shop_fulfil_failure($pdo, $order, \'gopay_callback\', $e, $paymentId)')
   && str_contains($gclSrc, "return [500, 'server error']"), 'GoPay: payment_id jen u nevyřízené, selhání → poznámka + upozornění + 500 (GoPay zopakuje)');
$vsSrc = file_get_contents($repo . '/vendor/shop.php');
ok(str_contains($vsSrc, "if (\$res['status'] !== 'issued')") && str_contains($vsSrc, "!empty(\$o['payment_problem_at'])") && str_contains($vsSrc, 'platba k vyřešení'),
   'vendor: ruční vystavení přes zámek; seznam ukazuje „platba k vyřešení" (v3.0.659 ze sloupce)');

// ═════ K) v3.0.656 — navazující opravy po nezávislé kontrole v3.0.654 ═════
section('K) v3.0.656: obnovy REN · GoPay nesoulad / druhá platba · N1 v obou pořadích · N2 · ruční „zaplaceno" · payment-done');
require_once $repo . '/api/_gopay_callback_lib.php';
/** Ověřený stav GoPay platby ve tvaru gopay_verify_status() (částka v Kč, měna v raw) — GoPay se nevolá. */
function k_gp(string $orderNo, float $kc, string $state = 'PAID', string $cur = 'CZK'): array {
    return ['ok' => true, 'state' => $state, 'amount_kc' => $kc, 'order_number' => $orderNo, 'raw' => ['state' => $state, 'currency' => $cur]];
}
function k_gid(): string { return '3' . random_int(100000000, 999999999); }
function k_no(string $kind): string { return "APPEK-$kind-" . date('Ymd') . '-T' . strtoupper(bin2hex(random_bytes(3))); }

// ── 1) shop_status: obnova APPEK-REN-… (dřív 400) + neprovedená obnova není úspěch ──
ok(shop_order_no_valid('APPEK-ORD-20261205-AB12') && shop_order_no_valid('APPEK-REN-20261205-AB12'), 'shop_status: ORD i REN (obnova z portálu) projdou');
ok(!shop_order_no_valid('APPEK-XYZ-20261205-AB12') && !shop_order_no_valid('') && !shop_order_no_valid('APPEK-REN-<b>')
   && !shop_order_no_valid("APPEK-ORD-20261205-AB12\n") && !shop_order_no_valid('T650-abc'), 'shop_status: jiné / podvržené číslo → 400');
// skutečný endpoint v podprocesu (lokální vendor DB jen ČTE neexistující objednávku; config se jen načte, nic z něj netiskne)
$kStatus = function (string $orderNo) use ($repo): array {
    $code = 'chdir(' . var_export($repo, true) . '); $_GET["order"] = ' . var_export($orderNo, true) . ';'
          . ' register_shutdown_function(function () { echo "\n#HTTP:" . (int) http_response_code(); });'
          . ' include "api/shop_status.php";';
    $out  = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
    $http = preg_match('/#HTTP:(\d+)\s*$/', $out, $m) ? (int) $m[1] : -1;
    return [$http, json_decode(trim((string) preg_replace('/#HTTP:\d+\s*$/', '', $out)), true)];
};
[$h, $j] = $kStatus('APPEK-REN-19990101-T0NONE');
ok($h === 404 && ($j['error'] ?? '') === 'order_not_found', "api/shop_status.php: APPEK-REN-… → 404 order_not_found, už ne 400 (je $h " . json_encode($j) . ')');
[$h, $j] = $kStatus('APPEK-XYZ-1');
ok($h === 400 && ($j['error'] ?? '') === 'invalid_order', "api/shop_status.php: jiné číslo → 400 invalid_order (je $h)");

$GLOBALS['MAILS'] = []; $GLOBALS['GA4'] = [];
$datedK = mklic($pdo, ['expires_at' => '2027-03-31']);
$gR  = k_gid();
$oKR = mkorder($pdo, ['order_no' => k_no('REN'), 'tier' => 'renewal', 'renew_license_id' => $datedK, 'rental_months' => 12, 'total_kc' => 3490, 'payment_id' => $gR]);
ok(shop_status_payload(orow($pdo, $oKR['id'])) === ['order_no' => $oKR['order_no'], 'payment_status' => 'pending', 'has_license' => false, 'total_kc' => 3490.0, 'renewal' => true],
   'shop_status REN před platbou → pending, has_license false, renewal true');
[$code, $txt] = gopay_callback_handle($pdo, $gR, k_gp($oKR['order_no'], 3490));
$P = shop_status_payload(orow($pdo, $oKR['id']));
ok($code === 200 && $txt === 'OK · paid · renewal extended 12m' && lic($pdo, $datedK)['expires_at'] === '2028-03-31', "GoPay REN → prodlouženo (je $code $txt)");
ok($P === ['order_no' => $oKR['order_no'], 'payment_status' => 'paid', 'has_license' => true, 'total_kc' => 3490.0, 'renewal' => true],
   'shop_status REN provedená → has_license + total_kc 3490 → děkovná stránka: úspěch + konverze (je ' . json_encode($P) . ')');
$foreverK = mklic($pdo, ['expires_at' => null]);
$gS  = k_gid();
$oKS = mkorder($pdo, ['order_no' => k_no('REN'), 'tier' => 'renewal', 'renew_license_id' => $foreverK, 'rental_months' => 12, 'total_kc' => 3490, 'payment_id' => $gS]);
[$code, $txt] = gopay_callback_handle($pdo, $gS, k_gp($oKS['order_no'], 3490));
$RS = orow($pdo, $oKS['id']);
$P  = shop_status_payload($RS);
ok($txt === 'OK · paid · renewal NOT applied (perpetual — refund)' && $RS['payment_status'] === 'paid' && (int) $RS['license_id'] === $foreverK
   && lic($pdo, $foreverK)['expires_at'] === null, "GoPay REN licence navždy → neprovedeno: zaplaceno, license_id = stará licence (je $txt)");
ok($P['has_license'] === false && ($P['renewal_not_applied'] ?? null) === true && $P['payment_status'] === 'paid' && $P['renewal'] === true,
   'shop_status neprovedená obnova → has_license false + renewal_not_applied → žádný úspěch ani konverze (je ' . json_encode($P) . ')');
ok(shop_renewal_not_applied($RS) && !shop_order_delivered($RS) && shop_order_delivered(orow($pdo, $oKR['id'])) && !shop_renewal_not_applied(orow($pdo, $oKR['id'])),
   'shop_renewal_not_applied / shop_order_delivered rozliší provedenou a neprovedenou obnovu (obě mají license_id)');
ok($GLOBALS['GA4'] === [$oKR['order_no']], 'GA4 nákup jen u provedené obnovy, ne u neprovedené (dodavatel platbu vrátí)');

// ── 2) GoPay: běžná platba, opakovaná notifikace, DRUHÁ platba, vrácená objednávka ──
$GLOBALS['MAILS'] = []; $GLOBALS['GA4'] = [];
$g1 = k_gid();
$oG = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $g1]);
[$code, $txt] = gopay_callback_handle($pdo, $g1, k_gp($oG['order_no'], 15980));
$OG = orow($pdo, $oG['id']);
ok($code === 200 && $txt === 'OK · paid · license generated' && $OG['payment_status'] === 'paid' && (int) $OG['license_id'] > 0 && $OG['payment_id'] === $g1,
   "GoPay PAID → licence (je $code $txt)");
ok(count($mails('t650@example.invalid')) === 1 && $GLOBALS['GA4'] === [$oG['order_no']] && !$mails('ADMIN-ALERT'), 'e-mail s klíčem, GA4 jednou, žádné upozornění');
$nLic = $licCount();
[$code, $txt] = gopay_callback_handle($pdo, $g1, k_gp($oG['order_no'], 15980));
ok($code === 200 && $txt === 'OK · already paid' && !$mails('ADMIN-ALERT') && $licCount() === $nLic, 'táž platba znovu (GoPay hlásí každou změnu) → ticho');
$g2 = k_gid();
for ($i = 0; $i < 3; $i++) { [$code, $txt] = gopay_callback_handle($pdo, $g2, k_gp($oG['order_no'], 15980)); }
$al = $mails('ADMIN-ALERT');
ok($code === 200 && $txt === 'OK · already paid · other payment reported' && $licCount() === $nLic, "druhá platba GoPay → 200, druhá licence nevznikla (je $txt)");
ok(count($al) === 1 && str_contains($al[0]['subj'], 'platba navíc') && str_contains($al[0]['text'], $g2) && str_contains($al[0]['text'], $g1)
   && str_contains($al[0]['text'], 'v administraci GoPay') && str_contains($al[0]['text'], '15 980,00 CZK'),
   'druhá platba: upozornění JEDNOU po 3 notifikacích — obě platby, částka, vrátit v GoPay (dřív tiché „OK · state=PAID")');
ok(substr_count((string) orow($pdo, $oG['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK . " [$g2]") === 1 && $audits('shop_payment_problem', $oG['order_no'] . " · $g2") === 1,
   'druhá platba: poznámka + audit jednou');
$pdo->prepare("UPDATE vendor_shop_orders SET payment_status = 'refunded' WHERE id = :id")->execute(['id' => $oG['id']]);
$GLOBALS['MAILS'] = [];
[, $txt] = gopay_callback_handle($pdo, $g1, k_gp($oG['order_no'], 15980));
ok($txt === 'OK · already paid' && !$mails('ADMIN-ALERT'), 'vrácená + původní platba znovu → ticho');
[, $txt] = gopay_callback_handle($pdo, k_gid(), k_gp($oG['order_no'], 15980));
$al = $mails('ADMIN-ALERT');
ok($txt === 'OK · already paid · other payment reported' && count($al) === 1 && str_contains($al[0]['text'], 'VRÁCENÁ') && orow($pdo, $oG['id'])['payment_status'] === 'refunded',
   'vrácená + nová platba GoPay → upozornění vrátit, stav zůstal refunded');

// ── 3) GoPay nesoulad částky / měny → 200, poznámka + audit + upozornění JEDNOU, payment_id se NEpřepíše ──
$GLOBALS['MAILS'] = [];
$csKeep = j_cs();
$oGA = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $csKeep]);   // zákazník mezitím zkusil i Stripe
$gA  = k_gid();
for ($i = 0; $i < 3; $i++) { [$code, $txt] = gopay_callback_handle($pdo, $gA, k_gp($oGA['order_no'], 159.80)); }
$OGA = orow($pdo, $oGA['id']);
$al  = $mails('ADMIN-ALERT');
ok($code === 200 && $txt === 'amount mismatch — not processed' && $OGA['payment_status'] === 'pending' && $OGA['license_id'] === null,
   "nesedí částka → 200 (GoPay neopakuje), nezaplaceno (je $code $txt)");
ok($OGA['payment_id'] === $csKeep, 'nesedí částka → payment_id se nepřepsal (dřív ano, ještě před kontrolou)');
ok(count($al) === 1 && str_contains($al[0]['subj'], 'GoPay platba nesedí') && str_contains($al[0]['text'], '159,80') && str_contains($al[0]['text'], $gA)
   && substr_count((string) $OGA['notes'], SHOP_PAYMENT_PROBLEM_MARK . " [$gA]") === 1 && $audits('shop_payment_problem', $oGA['order_no'] . " · $gA") === 1,
   'nesedí částka → upozornění, poznámka i audit JEDNOU po 3 notifikacích (dřív jen error_log)');
$GLOBALS['MAILS'] = [];
$csKeep2 = j_cs();
$oGC = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $csKeep2]);
$gC  = k_gid();
for ($i = 0; $i < 3; $i++) { [$code, $txt] = gopay_callback_handle($pdo, $gC, k_gp($oGC['order_no'], 15980, 'PAID', 'EUR')); }
$OGC = orow($pdo, $oGC['id']);
$al  = $mails('ADMIN-ALERT');
ok($code === 200 && $txt === 'currency mismatch — not processed' && $OGC['payment_status'] === 'pending' && $OGC['payment_id'] === $csKeep2,
   "jiná měna → 200, nezaplaceno, payment_id beze změny (je $code $txt)");
ok(count($al) === 1 && str_contains($al[0]['text'], 'EUR') && substr_count((string) $OGC['notes'], SHOP_PAYMENT_PROBLEM_MARK . " [$gC]") === 1,
   'jiná měna → upozornění JEDNOU po 3 notifikacích (dřív při každé)');
[, $txt] = gopay_callback_handle($pdo, $gC, k_gp($oGC['order_no'], 15980, 'CANCELED'));
ok($txt === 'OK · cancelled' && orow($pdo, $oGC['id'])['payment_status'] === 'cancelled', 'CANCELED u nevyřízené → zrušeno (beze změny)');
[, $txt] = gopay_callback_handle($pdo, k_gid(), k_gp($oG['order_no'], 15980, 'TIMEOUTED'));
ok($txt === 'OK · state=TIMEOUTED' && orow($pdo, $oG['id'])['payment_id'] === $g1, 'jiný stav u vyřízené objednávky → nic nepřepíše');

// ── 4) N2 přes GoPay: vystavení spadne → 500, poznámka s id platby JEDNOU, upozornění radí ruční postup, retry dokončí ──
j_trigger($pdo, 't656_fail_ins', "CREATE TRIGGER t656_fail_ins BEFORE INSERT ON vendor_licenses FOR EACH ROW BEGIN
    IF NEW.customer_email LIKE 't656-fail%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'T656 simulovany vypadek vystaveni'; END IF; END");
$GLOBALS['MAILS'] = [];
$gF  = k_gid();
$oGF = mkorder($pdo, ['order_no' => k_no('ORD'), 'customer_email' => 't656-fail@example.invalid', 'payment_id' => $gF]);
[$c1, $t1] = gopay_callback_handle($pdo, $gF, k_gp($oGF['order_no'], 15980));
[$c2]      = gopay_callback_handle($pdo, $gF, k_gp($oGF['order_no'], 15980));
$OGF = orow($pdo, $oGF['id']);
ok([$c1, $t1, $c2] === [500, 'server error', 500] && $OGF['payment_status'] === 'pending' && $OGF['license_id'] === null, 'GoPay: vystavení spadlo → 500, nic se nezapsalo');
ok(substr_count((string) $OGF['notes'], SHOP_FULFIL_FAILED_MARK) === 1 && str_contains((string) $OGF['notes'], SHOP_FULFIL_FAILED_MARK . " [$gF]")
   && shop_fulfil_failed_open($OGF) && shop_fulfil_failed_payment_id($OGF) === $gF, 'N2: poznámka s id platby GoPay jednou po 2 selháních → odznak ve vendoru');
$al = $mails('ADMIN-ALERT');
ok(count($al) === 1 && str_contains($al[0]['text'], 'Označit jako zaplaceno → Vygenerovat licenci'), 'N2: upozornění jednou, radí „Označit jako zaplaceno → Vygenerovat licenci"');
$pdo->exec("DROP TRIGGER IF EXISTS t656_fail_ins");
[$code, $txt] = gopay_callback_handle($pdo, $gF, k_gp($oGF['order_no'], 15980));
ok($code === 200 && $txt === 'OK · paid · license generated' && !shop_fulfil_failed_open(orow($pdo, $oGF['id'])), 'GoPay zopakuje → licence vystavená, odznak zmizí');

// ── 5) N2 ručně: „Označit jako zaplaceno" převezme id platby ze značky → pozdější doručení TÉŽE platby nic nenahlásí ──
j_trigger($pdo, 't656_fail_man', "CREATE TRIGGER t656_fail_man BEFORE INSERT ON vendor_licenses FOR EACH ROW BEGIN
    IF NEW.customer_email LIKE 't656-man%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'T656 vypadek'; END IF; END");
$csM = j_cs();
$oM  = mkorder($pdo, ['customer_email' => 't656-man@example.invalid', 'payment_id' => $csM]);
$evM = cs_event('checkout.session.completed', ['id' => $csM, 'client_reference_id' => $oM['order_no'], 'amount_total' => 1598000]);
$piM = $evM['data']['object']['payment_intent'];
try { wh_send($evM); } catch (Throwable $e) {}
$pdo->exec("DROP TRIGGER IF EXISTS t656_fail_man");
$OM = orow($pdo, $oM['id']);
ok(shop_mark_paid_manual($pdo, $OM) === $piM && orow($pdo, $oM['id'])['payment_id'] === $piM && orow($pdo, $oM['id'])['payment_status'] === 'paid',
   'ruční „zaplaceno" u N2 → paid + payment_id = platba ze značky');
$resM = shop_fulfil_order($pdo, (int) $oM['id'], null, 'Auto-generated z objednávky ' . $oM['order_no'], 'vendor-test');   // „Vygenerovat licenci"
ok($resM['status'] === 'issued', 'ruční „Vygenerovat licenci" → vystaveno');
$GLOBALS['MAILS'] = [];
[$code, $b] = wh_send($evM);
ok($code === 200 && $b === 'already paid' && !$mails('ADMIN-ALERT') && $licsFor($oM['order_no']) === 1,
   "Stripe pak doručí tutéž platbu → already paid, žádná falešná „platba navíc\" (je $b)");
$threw = null;
try { shop_mark_paid_manual($pdo, orow($pdo, $oM['id'])); } catch (RuntimeException $e) { $threw = $e->getMessage(); }
ok($threw !== null && str_contains($threw, 'teď: paid'), 'ruční „zaplaceno" u zaplacené → hláška, nic se nezmění');
$oMR = mkorder($pdo, ['payment_status' => 'refunded']);
$threw = null;
try { shop_mark_paid_manual($pdo, $oMR); } catch (RuntimeException $e) { $threw = $e->getMessage(); }
ok($threw !== null && str_contains($threw, 'teď: refunded') && orow($pdo, $oMR['id'])['payment_status'] === 'refunded' && orow($pdo, $oMR['id'])['paid_at'] === null,
   'ruční „zaplaceno" u vrácené → hláška, zůstala vrácená (dřív ji přepsal na zaplacenou)');
$oMC = mkorder($pdo, ['payment_status' => 'cancelled']);
ok(shop_mark_paid_manual($pdo, $oMC) === null && orow($pdo, $oMC['id'])['payment_status'] === 'paid', 'ruční „zaplaceno" u zrušené (přišel převod) → zaplaceno');

// ── 6) N1: zrušená objednávka, která už licenci má, a přijde platba → nahlásí ji KAŽDÁ cesta, v každém pořadí, JEDNOU ──
$n1 = function () use ($pdo): array {
    $cs = j_cs();
    $o  = mkorder($pdo, ['payment_status' => 'cancelled', 'payment_id' => $cs]);
    shop_issue_licence($pdo, $o, 'vystaveno dřív');
    return [$o, $cs];
};
// a) ověření po návratu PŘED webhookem (dřív se nenahlásilo vůbec)
$GLOBALS['MAILS'] = [];
[$oN1, $csN1] = $n1();
$sessN1 = j_session($csN1, $oN1['order_no'], 1598000);
$nLic = $licCount();
[$code] = j_verify($csN1, $oN1['order_no'], $sessN1);
[, $b] = wh_send(cs_event('checkout.session.completed', ['id' => $csN1, 'client_reference_id' => $oN1['order_no'], 'amount_total' => 1598000,
                                                         'payment_intent' => $sessN1['payment_intent']]));
$al = $mails('ADMIN-ALERT');
ok($code === 200 && $b === 'already paid' && $licCount() === $nLic, "N1 ověření → webhook: zaplaceno, druhá licence nevznikla (je $code / $b)");
ok(count($al) === 1 && str_contains($al[0]['text'], 'Druhou licenci nevystavuji') && str_contains($al[0]['text'], 'v administraci Stripe')
   && substr_count((string) orow($pdo, $oN1['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK . ' [' . $sessN1['payment_intent'] . ']') === 1,
   'N1 ověření → webhook: nahlášeno právě jednou (dřív vůbec)');
// b) webhook PŘED ověřením
$GLOBALS['MAILS'] = [];
[$oN2, $csN2] = $n1();
$sessN2 = j_session($csN2, $oN2['order_no'], 1598000);
[, $b] = wh_send(cs_event('checkout.session.completed', ['id' => $csN2, 'client_reference_id' => $oN2['order_no'], 'amount_total' => 1598000,
                                                         'payment_intent' => $sessN2['payment_intent']]));
[$code] = j_verify($csN2, $oN2['order_no'], $sessN2);
$al = $mails('ADMIN-ALERT');
ok($b === 'OK · paid · license already issued' && $code === 200 && count($al) === 1 && str_contains($al[0]['text'], 'Druhou licenci nevystavuji')
   && substr_count((string) orow($pdo, $oN2['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK) === 1, "N1 webhook → ověření: nahlášeno právě jednou (je $b)");
// c) GoPay — v3.0.659: objednávka s licencí má v payment_id platbu, která ji ZAPLATILA ($gOld; ruční „zaplaceno" tam od F2
//    nechává NULL). Nová platba $gN se nahlásí; opakované doručení $gOld je no-op (NF1, sekce L).
$GLOBALS['MAILS'] = [];
$gN  = k_gid();
$gOld = k_gid();
$oN3 = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_status' => 'cancelled', 'payment_id' => $gOld]);
shop_issue_licence($pdo, $oN3, 'vystaveno dřív');
$nLic = $licCount();
[, $t1] = gopay_callback_handle($pdo, $gN, k_gp($oN3['order_no'], 15980));
[, $t2] = gopay_callback_handle($pdo, $gN, k_gp($oN3['order_no'], 15980));
$al = $mails('ADMIN-ALERT');
ok($t1 === 'OK · paid · license already issued' && $t2 === 'OK · already paid' && $licCount() === $nLic && count($al) === 1
   && str_contains($al[0]['text'], 'v administraci GoPay') && str_contains((string) orow($pdo, $oN3['id'])['notes'], SHOP_PAYMENT_PROBLEM_MARK . " [$gN]"),
   "N1 GoPay: nahlášeno jednou, druhá licence nevznikla (je $t1 / $t2)");
ok(shop_order_unpayable($pdo, orow($pdo, $oN1['id'])) === 'already_paid'
   && shop_order_unpayable($pdo, ['payment_status' => 'cancelled', 'license_id' => (int) orow($pdo, $oN3['id'])['license_id']]) === 'license_exists',
   'N1: novou platbu ke zrušené objednávce s licencí brána nezaloží (license_exists)');

// ── 7) zdroj: endpointy, vendor, děkovná stránka ──
$ssSrc = file_get_contents($repo . '/api/shop_status.php');
ok(str_contains($ssSrc, 'shop_order_no_valid($orderNo)') && str_contains($ssSrc, 'shop_status_payload($row)') && !str_contains($ssSrc, "'/^APPEK-ORD-/'"),
   'api/shop_status.php: REN přes shop_order_no_valid, odpověď ze shop_status_payload');
$vsSrc = file_get_contents($repo . '/vendor/shop.php');
ok(str_contains($vsSrc, 'shop_mark_paid_manual($pdo, $order)') && !str_contains($vsSrc, "SET payment_status = 'paid', paid_at = NOW() WHERE id = :id\")"),
   'vendor: „Označit jako zaplaceno" jen přes shop_mark_paid_manual (stav + rowCount)');
ok(str_contains($vsSrc, "'🔑 Vaše APPEK licence je připravená'") && !str_contains($vsSrc, "'🔑 Vaše APPEK licence — ' . \$key"),
   'vendor: ruční e-mail bez klíče v předmětu (jako automatický)');
ok(str_contains($vsSrc, 'shop_fulfil_failed_open($o)') && str_contains($vsSrc, 'platba přijata – licence nevystavena') && str_contains($vsSrc, 'shop_fulfil_failed_open($detail)'),
   'vendor: odznak „platba přijata – licence nevystavena" v seznamu + nápověda a „Označit jako zaplaceno" v detailu');
$pdSrc = file_get_contents($repo . '/payment-done.html');
ok(str_contains($pdSrc, 'escHtml(orderNo)') && !str_contains($pdSrc, '<div class="order-no">${orderNo}</div>'), 'payment-done: číslo objednávky z URL escapované');

// ── 8) payment-done.html skutečně spuštěná v node (podvržený fetch, DOM a gtag — nic se nevolá) ──
$PD_HARNESS = <<<'JS'
const vm = require('vm');
const [search, respJson] = process.argv.slice(1);
const resp = JSON.parse(respJson);
const root = { innerHTML: '' };
const gtagCalls = [];
const store = () => { const m = {}; return { getItem: k => (k in m ? m[k] : null), setItem: (k, v) => { m[k] = String(v); } }; };
const ctx = {
  window: { location: { search } }, URLSearchParams, console,
  document: { getElementById: () => root },
  localStorage: store(), sessionStorage: store(),
  gtag: (...a) => gtagCalls.push(a),
  fetch: async (url) => {
    const k = Object.keys(resp).find(p => url.startsWith(p));
    return { ok: !!k, json: async () => (k ? resp[k] : {}) };
  },
  setTimeout: (fn) => setTimeout(fn, 0),
};
let src = '';
process.stdin.setEncoding('utf8');
process.stdin.on('data', d => { src += d; });
process.stdin.on('end', () => {
  vm.createContext(ctx);
  vm.runInContext(src, ctx);
  setTimeout(() => process.stdout.write(JSON.stringify({ html: root.innerHTML, gtag: gtagCalls })), 300);
});
JS;
$nodeBin = trim((string) shell_exec('command -v node 2>/dev/null'));
$pdJs    = preg_match('#<script>\s*(const urlParams.*?)</script>#s', $pdSrc, $mjs) ? $mjs[1] : '';
$pdRun = function (string $search, array $resp) use ($nodeBin, $pdJs, $PD_HARNESS): array {
    $p = proc_open([$nodeBin, '-e', $PD_HARNESS, $search, json_encode($resp)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return ['html' => '', 'gtag' => [], 'err' => 'proc_open'];
    fwrite($pipes[0], $pdJs); fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]); $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return (json_decode($out, true) ?: ['html' => '', 'gtag' => []]) + ['err' => trim($err)];
};
if ($nodeBin === '' || $pdJs === '') {
    ok(false, 'payment-done: node nebo hlavní skript stránky nenalezen — chování nejde ověřit');
} else {
    $convValue = fn(array $r) => array_values(array_map(fn($c) => isset($c[2]['value']) ? (float) $c[2]['value'] : null, array_filter($r['gtag'], fn($c) => ($c[1] ?? '') === 'conversion')));
    $r = $pdRun('?order=APPEK-REN-20261205-T1', ['/api/shop_status.php' => ['order_no' => 'APPEK-REN-20261205-T1', 'payment_status' => 'paid',
                                                  'has_license' => true, 'total_kc' => 3490, 'renewal' => true]]);
    ok(str_contains($r['html'], 'Prodloužení zaplaceno!') && str_contains($r['html'], 'https://my.appek.cz/') && !str_contains($r['html'], 'install.php')
       && $convValue($r) === [3490.0], 'payment-done REN provedená → „Prodloužení zaplaceno!", odkaz do portálu, konverze 3490 (' . ($r['err'] ?: 'ok') . ')');
    $r = $pdRun('?order=APPEK-REN-20261205-T2', ['/api/shop_status.php' => ['order_no' => 'APPEK-REN-20261205-T2', 'payment_status' => 'paid',
                                                  'has_license' => false, 'total_kc' => 3490, 'renewal' => true, 'renewal_not_applied' => true]]);
    ok(str_contains($r['html'], 'Prodloužení se nedalo provést') && !str_contains($r['html'], 'zaplaceno!') && $r['gtag'] === [],
       'payment-done REN neprovedená → vysvětlení, žádný úspěch ani konverze (' . ($r['err'] ?: 'ok') . ')');
    $r = $pdRun('?order=APPEK-REN-20261205-T3&session_id=cs_test_x', ['/api/stripe_session_verify.php' => ['ok' => true, 'status' => 'renewal_not_applied',
                                                  'order_no' => 'APPEK-REN-20261205-T3']]);
    ok(str_contains($r['html'], 'Prodloužení se nedalo provést') && $r['gtag'] === [], 'payment-done přes ověření Stripe: renewal_not_applied → bez úspěchu i konverze');
    $r = $pdRun('?order=APPEK-ORD-20261205-T4', ['/api/shop_status.php' => ['order_no' => 'APPEK-ORD-20261205-T4', 'payment_status' => 'paid',
                                                  'has_license' => true, 'total_kc' => 15980, 'renewal' => false]]);
    ok(str_contains($r['html'], 'Platba přijata!') && str_contains($r['html'], 'install.php') && $convValue($r) === [15980.0], 'payment-done koupě → beze změny (kroky instalace, konverze 15980)');
    $r = $pdRun('?order=' . rawurlencode('<img src=x onerror=alert(1)>'), []);
    ok(str_contains($r['html'], '&lt;img src=x onerror=alert(1)&gt;') && !str_contains($r['html'], '<img'), 'payment-done: ?order=<img onerror…> se vypíše jako text (dřív HTML)');
}

// ═════ L) v3.0.659 — opravy po nezávislé kontrole v3.0.656 ═════
section('L) v3.0.659: F1 stavy ve sloupcích · F2 ruční „zaplaceno" · F3 „Zrušit" · NF1 tatáž platba · migrace na čisté DB');

/**
 * Vykreslí vendor/shop.php (GET detail / seznam, nebo POST akci) v SAMOSTATNÉM procesu proti SCRATCH DB: přihlášení
 *   i CSRF podvržené v auto_prepend (VENDOR_DB_NAME = appek_t650 dřív než config). Jen akce bez e-mailů (detail, seznam,
 *   ruční „zaplaceno" u koupě, „Zrušit") — skutečný mailer vendoru se tu nepodvrhuje.
 */
function l_vendor(array $get, array $post = []): string {
    $sid  = 't659' . bin2hex(random_bytes(8));
    $prep = sys_get_temp_dir() . "/{$sid}_prepend.php";
    file_put_contents($prep, "<?php\ndefine('VENDOR_DB_NAME', 'appek_t650');\n"   // dřív než vendor/config.local.php → vendor_db() = scratch
        . "if (session_status() === PHP_SESSION_NONE) { session_name('APPEKVENDORSID'); session_save_path(sys_get_temp_dir()); session_id('$sid'); @session_start(); }\n"
        . "\$_SESSION['vendor_user'] = ['id' => 1, 'username' => 'test659', 'display_name' => 'Test 659', 'role' => 'admin'];\n"
        . "\$_SESSION['_csrf'] = 't659csrf';\n"
        . '$_GET = ' . var_export($get, true) . ";\n"
        . '$_POST = ' . var_export($post ? $post + ['_csrf' => 't659csrf'] : [], true) . ";\n"
        . "\$_SERVER['REQUEST_METHOD'] = '" . ($post ? 'POST' : 'GET') . "';\n\$_SERVER['SCRIPT_NAME'] = '/vendor/shop.php';\n");
    $p = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$prep", '-d', 'display_errors=0', '-d', 'log_errors=0',
                    $GLOBALS['repo'] . '/vendor/shop.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $GLOBALS['repo'] . '/vendor');
    $out = is_resource($p) ? (string) stream_get_contents($pipes[1]) : '';
    if (is_resource($p)) { stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); proc_close($p); }
    @unlink($prep);
    @unlink(sys_get_temp_dir() . "/sess_$sid");
    return $out;
}
$N2BOX = 'Platba přijata – licence nevystavena.</strong>';   // červený box v detailu (vendor/shop.php)
$hasForm = fn(string $html, string $action) => str_contains($html, 'name="action" value="' . $action . '"');

// ── 1) čistá instalace (tabulky přesně ze vendor/_schema.sql) + migrace starší DB bez sloupců stavů plateb ──
$CLEAN = 'appek_t659_clean';
$srv->exec("DROP DATABASE IF EXISTS `$CLEAN`");
$srv->exec("CREATE DATABASE `$CLEAN` CHARACTER SET utf8mb4");
$schemaSql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($repo . '/vendor/_schema.sql'));
foreach (['vendor_shop_orders', 'vendor_licenses', 'vendor_audit_log'] as $t) {
    if (preg_match('/CREATE TABLE IF NOT EXISTS ' . $t . ' \(.*?\)\s*ENGINE=[^;]*;/s', $schemaSql, $mt)) {
        $srv->exec("USE `$CLEAN`");
        $srv->exec($mt[0]);
    } else {
        ok(false, "čistá DB: vendor/_schema.sql nemá $t");
    }
}
$cleanPdo = fn() => new PDO('mysql:host=' . VENDOR_DB_HOST . ";dbname=$CLEAN;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$pc = $cleanPdo();
$flagCols  = ['fulfil_failed_payment_id', 'fulfil_failed_at', 'payment_problem_ids', 'payment_problem_at', 'renewal_skipped', 'detached_payment_id'];
$binIdCols = ['fulfil_failed_payment_id', 'payment_problem_ids', 'detached_payment_id'];
$cleanCols = fn() => $pc->query("SHOW COLUMNS FROM vendor_shop_orders")->fetchAll(PDO::FETCH_COLUMN);
$binCols   = fn() => $pc->query("SHOW FULL COLUMNS FROM vendor_shop_orders WHERE Collation = 'utf8mb4_bin'")->fetchAll(PDO::FETCH_COLUMN);
ok(!array_diff($flagCols, $cleanCols()) && array_keys(SHOP_ORDER_FLAG_COLS) === $flagCols,
   'F-5: čistá instalace (vendor/_schema.sql) má všech 6 sloupců stavů plateb rovnou (3.0.659 je přidávala až runtime migrace)');
ok(!array_diff($binIdCols, $binCols()), 'F-5: id plateb v čisté instalaci s utf8mb4_bin (přesné porovnání)');
ok(shop_order_flags_ensure_cols($pc) === true, 'F-5: migrace na čisté instalaci nic nepřidává, vrátí true');
// starší instalace (před 3.0.659 / 3.0.663): sloupce odebrat → migrace je musí přidat
$pc->exec('ALTER TABLE vendor_shop_orders ' . implode(', ', array_map(fn($c) => "DROP COLUMN $c", $flagCols)));
ok($cleanCols() && !array_intersect($flagCols, $cleanCols()), 'starší DB (sloupce odebrané): sloupce stavů plateb nemá');
$pcL = $cleanPdo();   // nové spojení — výsledek migrace se pamatuje na spojení
$pcL->beginTransaction();
$pcL->exec("INSERT INTO vendor_shop_orders (order_no, customer_name, customer_email) VALUES ('T659-TX', 'T', 't659@example.invalid')");
$inTx = shop_order_flags_ensure_cols($pcL);
$pcL->rollBack();
ok($inTx === false && (int) $pc->query("SELECT COUNT(*) FROM vendor_shop_orders")->fetchColumn() === 0 && !array_intersect($flagCols, $cleanCols()),
   'starší DB: migrace uvnitř transakce nic neudělá, vrátí false a transakci necommitne (rollback vrátil i INSERT)');
ok(shop_order_flags_ensure_cols($pcL) === true && !array_diff($flagCols, $cleanCols()) && !array_diff($binIdCols, $binCols()),
   'starší DB: migrace mimo transakci přidá všech 6 sloupců (id plateb utf8mb4_bin) a vrátí true');
$pc2 = $cleanPdo();
ok(shop_order_flags_ensure_cols($pc2) === true && count(array_intersect($cleanCols(), $flagCols)) === 6, 'starší DB: druhá migrace (nové spojení) je no-op');
$pc->exec("INSERT INTO vendor_shop_orders (order_no, customer_name, customer_email, total_kc, payment_method, payment_status, payment_id, notes)
           VALUES ('T659-CLEAN-1', 'T', 't659@example.invalid', 15980, 'card', 'pending', '3111111111', 'Zákazník píše')");
$cid  = (int) $pc->lastInsertId();
$crow = function (int $id) use ($pc): array { $s = $pc->prepare('SELECT * FROM vendor_shop_orders WHERE id = :id'); $s->execute(['id' => $id]); return $s->fetch() ?: []; };
$GLOBALS['MAILS'] = [];
shop_fulfil_failure($pc, $crow($cid), 'gopay_callback', new RuntimeException('T659 výpadek'), '3111111111');
shop_fulfil_failure($pc, $crow($cid), 'gopay_callback', new RuntimeException('T659 výpadek'), '3111111111');
$CR = $crow($cid);
ok(shop_fulfil_failed_open($CR) && shop_fulfil_failed_payment_id($CR) === '3111111111' && substr_count((string) $CR['notes'], SHOP_FULFIL_FAILED_MARK) === 1
   && str_starts_with((string) $CR['notes'], "Zákazník píše\n"), 'čistá DB: N2 do sloupců + čitelná kopie v poznámce jednou');
ok(shop_payment_problem($pc, $CR, '3111111112', 'gopay_callback', 'T659', 'S', 'T') === 'sent'
   && shop_payment_problem($pc, $crow($cid), '3111111112', 'gopay_callback', 'T659', 'S', 'T') === 'already'
   && !empty($crow($cid)['payment_problem_at']) && $crow($cid)['payment_problem_ids'] === '3111111112', 'čistá DB: platba k vyřešení jednou, ve sloupcích');
ok(shop_mark_paid_manual($pc, $crow($cid)) === '3111111111' && $crow($cid)['payment_status'] === 'paid', 'čistá DB: ruční „zaplaceno" u N2 převezme id platby ze sloupce');
$threw = null;
try { shop_cancel_manual($pc, $crow($cid)); } catch (RuntimeException $e) { $threw = $e->getMessage(); }
ok($threw !== null && $crow($cid)['payment_status'] === 'paid', 'čistá DB: zaplacenou zrušit nejde');

// ── 2) F1: značka N2 od zákazníka vs. skutečné N2 z brány (vykreslený detail ve vendoru) ──
$spoofPi = 'pi_spoof_' . bin2hex(random_bytes(5));
$spoof   = SHOP_FULFIL_FAILED_MARK . " [$spoofPi] 13. 12. 2026 10:00 (stripe_webhook): platba přišla, vystavení selhalo. "
         . 'Brána to zkouší znovu; když se objednávka nedokončí sama, ručně: Označit jako zaplaceno → Vygenerovat licenci.';
$oSp = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_status' => 'cancelled', 'payment_id' => j_cs(), 'notes' => "Dobrý den,\n$spoof"]);
$OSp = orow($pdo, $oSp['id']);
ok(!shop_fulfil_failed_open($OSp) && shop_fulfil_failed_payment_id($OSp) === null, 'F1: značka N2 v poznámce zákazníka → stav N2 není, id platby žádné');
$hSp = l_vendor(['detail' => (string) $oSp['id']]);
ok(str_contains($hSp, $oSp['order_no']) && !str_contains($hSp, $N2BOX) && !$hasForm($hSp, 'mark_paid') && !$hasForm($hSp, 'generate_license'),
   'F1: detail zrušené objednávky s podvrženou značkou → žádný červený box, žádné „Označit jako zaplaceno" (dřív obojí)');
ok(str_contains($hSp, 'Poznámka zákazníka') && str_contains($hSp, SHOP_FULFIL_FAILED_MARK . " [$spoofPi]") && !str_contains($hSp, 'Záznamy systému'),
   'F-4: značka N2 (i s ⚠) bez stavu ve sloupci → v detailu jako „Poznámka zákazníka", ne „Záznamy systému" (3.0.659 ji ukázal jako záznam systému)');
ok(shop_mark_paid_manual($pdo, $OSp) === null && orow($pdo, $oSp['id'])['payment_id'] === null,
   'F1: i kdyby „zaplaceno" označil ručně, id platby od zákazníka se neuloží');
// skutečná cesta útoku od 3.0.659: poznámka z checkoutu projde shop_customer_note (jako api/shop_buy.php)
$oSc = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_status' => 'cancelled', 'payment_id' => j_cs(),
                      'notes' => shop_customer_note("Dobrý den,\n$spoof")]);
$hSc = l_vendor(['detail' => (string) $oSc['id']]);
ok(str_contains($hSc, 'Poznámka zákazníka') && str_contains($hSc, 'PLATBA PŘIJATA – LICENCE NEVYSTAVENA [' . $spoofPi . ']')
   && !str_contains($hSc, 'Záznamy systému') && !str_contains($hSc, $N2BOX) && !$hasForm($hSc, 'mark_paid'),
   'F1: značka zapsaná přes checkout → v detailu jen jako „Poznámka zákazníka" (bez ⚠), žádný box ani „Označit jako zaplaceno"');
ok(str_contains(l_vendor(['q' => $oSc['order_no']]), $oSc['order_no']), 'vendor: hledání v objednávkách funguje (dřív opakovaný :q → „Invalid parameter number")');
// skutečné N2: Stripe potvrdí platbu ke ZRUŠENÉ objednávce, vystavení spadne (trigger) → box + „Označit jako zaplaceno"
j_trigger($pdo, 't659_fail_ins', "CREATE TRIGGER t659_fail_ins BEFORE INSERT ON vendor_licenses FOR EACH ROW BEGIN
    IF NEW.customer_email LIKE 't659-fail%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'T659 vypadek'; END IF; END");
$csR = j_cs();
$oRe = mkorder($pdo, ['order_no' => k_no('ORD'), 'customer_email' => 't659-fail@example.invalid', 'payment_status' => 'cancelled', 'payment_id' => $csR]);
$evR = cs_event('checkout.session.completed', ['id' => $csR, 'client_reference_id' => $oRe['order_no'], 'amount_total' => 1598000]);
$code = 0;
try { [$code] = wh_send($evR); } catch (Throwable $e) { $code = 500; }
$pdo->exec("DROP TRIGGER IF EXISTS t659_fail_ins");
$ORe = orow($pdo, $oRe['id']);
ok($code === 500 && shop_fulfil_failed_open($ORe) && shop_fulfil_failed_payment_id($ORe) === $evR['data']['object']['payment_intent']
   && $ORe['payment_status'] === 'cancelled', 'F1: skutečné N2 z webhooku → sloupce s id platby od Stripe');
$hRe = l_vendor(['detail' => (string) $oRe['id']]);
ok(str_contains($hRe, $N2BOX) && str_contains($hRe, htmlspecialchars($evR['data']['object']['payment_intent'])) && $hasForm($hRe, 'mark_paid')
   && str_contains($hRe, 'Záznamy systému'), 'F1: detail skutečného N2 → červený box s id platby + „Označit jako zaplaceno"');
// platba k vyřešení: zákazníkova „⚠️ PLATBA K VYŘEŠENÍ [—]" nesmí potlačit skutečné upozornění bez id platby
$oPq = mkorder($pdo, ['order_no' => k_no('ORD'), 'notes' => SHOP_PAYMENT_PROBLEM_MARK . ' [—] vymyšlené']);
ok(!str_contains(l_vendor(['q' => $oPq['order_no']]), 'platba k vyřešení</span>'), 'F1: podvržená „PLATBA K VYŘEŠENÍ" → v seznamu žádný odznak');
$GLOBALS['MAILS'] = [];
ok(shop_payment_problem($pdo, orow($pdo, $oPq['id']), '', 'stripe_webhook', 'skutečný problém', 'S', 'T') === 'sent' && count($mails('ADMIN-ALERT')) === 1,
   'F1: skutečný problém bez id platby se nahlásí i přes podvrženou značku (dřív „already" = ticho)');
ok(str_contains(l_vendor(['q' => $oPq['order_no']]), 'platba k vyřešení</span>'), 'F1: …a teprve teď odznak v seznamu (ze sloupce)');
// neprovedená obnova: značka v poznámce u PROVEDENÉ obnovy nic nemění; skutečné přeskočení → sloupec s důvodem + odznak
$datedL = mklic($pdo, ['expires_at' => date('Y-m-d', strtotime('+20 days')), 'rental' => 1]);
$oRn = mkorder($pdo, ['order_no' => k_no('REN'), 'tier' => 'renewal', 'renew_license_id' => $datedL, 'rental_months' => 12, 'total_kc' => 3490,
                      'payment_status' => 'paid', 'notes' => VENDOR_RENEWAL_SKIP_MARK . ': vymyšlené']);
vendor_apply_renewal($pdo, orow($pdo, $oRn['id']), 'test');
$ORn = orow($pdo, $oRn['id']);
ok((int) $ORn['license_id'] === $datedL && !shop_renewal_not_applied($ORn) && shop_status_payload($ORn)['has_license'] === true
   && !isset(shop_status_payload($ORn)['renewal_not_applied']), 'F1: značka „PRODLOUŽENÍ NEPROVEDENO" u provedené obnovy → úspěch (rozhoduje sloupec)');
$foreverL = mklic($pdo, ['expires_at' => null]);
$oRs = mkorder($pdo, ['order_no' => k_no('REN'), 'tier' => 'renewal', 'renew_license_id' => $foreverL, 'rental_months' => 12, 'total_kc' => 3490, 'payment_status' => 'paid']);
vendor_apply_renewal($pdo, orow($pdo, $oRs['id']), 'test');
$ORs = orow($pdo, $oRs['id']);
ok($ORs['renewal_skipped'] === 'perpetual' && shop_renewal_not_applied($ORs) && str_contains(l_vendor(['q' => $oRs['order_no']]), 'vyřešit platbu</span>')
   && !str_contains(l_vendor(['q' => $oRn['order_no']]), 'vyřešit platbu</span>'), 'F1: skutečné přeskočení → renewal_skipped=perpetual + odznak; podvrh odznak nemá');
$hRn = l_vendor(['detail' => (string) $oRn['id']]);
$hRs = l_vendor(['detail' => (string) $oRs['id']]);
ok(str_contains($hRn, 'Poznámka zákazníka') && !str_contains($hRn, 'Záznamy systému')
   && str_contains($hRs, 'Záznamy systému') && str_contains($hRs, VENDOR_RENEWAL_SKIP_MARK . ': ') && !str_contains($hRs, 'Poznámka zákazníka'),
   'F-4: „PRODLOUŽENÍ NEPROVEDENO" u provedené obnovy = text zákazníka; skutečné přeskočení (renewal_skipped) = záznam systému');
// poznámka zákazníka z checkoutu: bez ⚠ a řídicích znaků → nikdy nevypadá jako záznam systému
$cn = shop_customer_note("⚠️ PLATBA PŘIJATA – LICENCE NEVYSTAVENA [pi_x]\r\n\u{202E}Fa\u{200B}ktura");
ok($cn === "PLATBA PŘIJATA – LICENCE NEVYSTAVENA [pi_x]\nFaktura" && shop_notes_split($cn)['system'] === [] && shop_notes_split($cn)['customer'] === $cn,
   'F1: shop_customer_note vypustí ⚠ i neviditelné znaky → text zůstane „Poznámka zákazníka"');
ok(shop_customer_note('   ') === null && shop_customer_note(null) === null && shop_customer_note(['x']) === null
   && mb_strlen((string) shop_customer_note(str_repeat('á', 3000))) === 2000, 'F1: prázdná / ne-text → null, max. 2000 znaků');
$spTxt = "Text zákazníka\n" . SHOP_PAYMENT_PROBLEM_MARK . " [pi_1] 1. 1. 2027: x\n" . VENDOR_RENEWAL_SKIP_MARK . ': y';
$sp  = shop_notes_split($spTxt, ['payment_problem_at' => '2027-01-01 00:00:00', 'renewal_skipped' => 'perpetual']);
$sp1 = shop_notes_split($spTxt, ['payment_problem_at' => '2027-01-01 00:00:00', 'renewal_skipped' => null, 'fulfil_failed_at' => null]);
$sp0 = shop_notes_split($spTxt);
ok($sp['customer'] === 'Text zákazníka' && count($sp['system']) === 2, 'F1: shop_notes_split oddělí záznamy systému (potvrzené sloupcem) od textu zákazníka');
ok(count($sp1['system']) === 1 && str_starts_with($sp1['system'][0], SHOP_PAYMENT_PROBLEM_MARK) && str_contains($sp1['customer'], VENDOR_RENEWAL_SKIP_MARK)
   && $sp0['system'] === [] && $sp0['customer'] === $spTxt, 'F-4: značka bez potvrzení sloupcem (nebo bez objednávky) → text zákazníka');

// ── 3) F2 + F-1 (v3.0.663): ruční „zaplaceno" odpojí pokus o platbu (detached_payment_id) → pozdní potvrzení TÉHOŽ pokusu
//       = „zkontrolovat" (3.0.659: „platba navíc (vrátit?)" i k jediné platbě), JINÁ platba = dál „platba navíc" ──
$PODP = 'Pokus o platbu z doby před ručním označením: <code>';   // řádek v detailu (vendor/shop.php)
$gA  = k_gid();
$oF2 = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $gA]);   // gopay_init uložil SKUTEČNOU platbu, notifikace se zdržela
l_vendor([], ['action' => 'mark_paid', 'id' => (string) $oF2['id']]);   // vendor: „Označit jako zaplaceno"
$OF2 = orow($pdo, $oF2['id']);
ok($OF2['payment_status'] === 'paid' && $OF2['payment_id'] === null && $OF2['detached_payment_id'] === $gA
   && $audits('shop_mark_paid', '%' . $oF2['order_no'] . " · pokus o platbu $gA odpojen%") === 1,
   'F2/F-1: vendor „Označit jako zaplaceno" → payment_id NULL, pokus v detached_payment_id (3.0.659 ho zahodil) + v auditu');
ok(str_contains(l_vendor(['detail' => (string) $oF2['id']]), $PODP . $gA . '</code>'), 'F-1: detail ukáže odpojený pokus o platbu');
shop_fulfil_order($pdo, (int) $oF2['id'], null, 'Auto-generated z objednávky ' . $oF2['order_no'], 'vendor-test');   // „Vygenerovat licenci"
$GLOBALS['MAILS'] = [];
[$c1, $t1] = gopay_callback_handle($pdo, $gA, k_gp($oF2['order_no'], 15980));   // pozdní notifikace TÉ JEDINÉ platby
[$c2, $t2] = gopay_callback_handle($pdo, $gA, k_gp($oF2['order_no'], 15980));
$al  = $mails('ADMIN-ALERT');
$OF2 = orow($pdo, $oF2['id']);
ok([$c1, $t1, $c2, $t2] === [200, 'OK · already paid · manual attempt reported', 200, 'OK · already paid'] && count($al) === 1
   && str_contains($al[0]['subj'], 'platba k ručně zaplacené objednávce') && str_contains($al[0]['subj'], '(zkontrolovat)')
   && !str_contains($al[0]['subj'], 'vrátit?') && str_contains($al[0]['text'], 'nic nevracej') && str_contains($al[0]['text'], $gA),
   "F-1: GoPay pozdě potvrdí odpojený pokus → jedno upozornění „zkontrolovat\", ne „platba navíc (vrátit?)\"; opakování tiše (je $t1 / $t2)");
ok($OF2['payment_id'] === $gA && $OF2['detached_payment_id'] === null && $OF2['payment_status'] === 'paid' && !empty($OF2['payment_problem_at'])
   && !str_contains(l_vendor(['detail' => (string) $oF2['id']]), $PODP),
   'F-1: platba zpět v payment_id (payment_refund ji najde — dřív no_payment_id), pokus vyřešen, odznak k vyřešení zůstává');
$gB   = k_gid();
$oF2b = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $gB]);
shop_mark_paid_manual($pdo, orow($pdo, $oF2b['id']));                   // zaplaceno ručně, licenci ještě nevygeneroval
$GLOBALS['MAILS'] = [];
[, $t] = gopay_callback_handle($pdo, $gB, k_gp($oF2b['order_no'], 15980));
$al   = $mails('ADMIN-ALERT');
$OF2b = orow($pdo, $oF2b['id']);
ok($t === 'OK · paid · license generated' && count($al) === 1 && str_contains($al[0]['subj'], '(zkontrolovat)') && str_contains($al[0]['text'], 'teď se tím dokončila')
   && !str_contains($al[0]['text'], 'už byla zaplacená jinak') && $OF2b['payment_id'] === $gB && (int) $OF2b['license_id'] > 0,
   "F-1: zaplaceno ručně bez licence + pozdní platba odpojeného pokusu → dokončeno, „zkontrolovat\" (ne „zaplatil dvakrát?\"), platba uložena (je $t)");
[, $t] = gopay_callback_handle($pdo, $gB, k_gp($oF2b['order_no'], 15980));
ok($t === 'OK · already paid' && count($mails('ADMIN-ALERT')) === 1, "F-1: další notifikace téže platby → tiše (je $t)");
$gC = k_gid();   // JINÁ platba (ne odpojený pokus) → pořád platba navíc
[, $t] = gopay_callback_handle($pdo, $gC, k_gp($oF2b['order_no'], 15980));
$al = $mails('ADMIN-ALERT');
ok($t === 'OK · already paid · other payment reported' && count($al) === 2 && str_contains($al[1]['subj'], 'platba navíc') && str_contains($al[1]['text'], $gC),
   "F-1: JINÁ platba po ručním „zaplaceno\" se dál hlásí jako platba navíc (vrátit?) (je $t)");

// ── 4) F3: „Zrušit" jen u čekající / neúspěšné ──
$oF3 = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_status' => 'paid', 'payment_id' => j_pi()]);
shop_issue_licence($pdo, $oF3, 'F3');
$hF3 = l_vendor([], ['action' => 'mark_cancelled', 'id' => (string) $oF3['id'], 'detail' => '1']);   // stará záložka: zákazník mezitím zaplatil
ok(str_contains($hF3, 'nelze zrušit') && str_contains($hF3, 'vrácením platby') && orow($pdo, $oF3['id'])['payment_status'] === 'paid'
   && !$audits('shop_cancel', $oF3['order_no']), 'F3: „Zrušit" u zaplacené s licencí → odmítnuto s hláškou, zůstala zaplacená (dřív zrušeno)');
$cancelMsg = function (array $o) use ($pdo): ?string {
    try { shop_cancel_manual($pdo, $o); return null; } catch (RuntimeException $e) { return $e->getMessage(); }
};
$oRf = mkorder($pdo, ['payment_status' => 'refunded']);
$oCc = mkorder($pdo, ['payment_status' => 'cancelled']);
$oPe = mkorder($pdo, ['payment_status' => 'pending']);
$oFa = mkorder($pdo, ['payment_status' => 'failed']);
ok(str_contains((string) $cancelMsg($oRf), 'už je vrácená') && orow($pdo, $oRf['id'])['payment_status'] === 'refunded'
   && str_contains((string) $cancelMsg($oCc), 'už je zrušená'), 'F3: vrácenou / zrušenou → odmítnuto, beze změny');
ok($cancelMsg($oPe) === null && orow($pdo, $oPe['id'])['payment_status'] === 'cancelled'
   && $cancelMsg($oFa) === null && orow($pdo, $oFa['id'])['payment_status'] === 'cancelled', 'F3: čekající i neúspěšnou → zrušeno');
$oFa2 = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_status' => 'failed']);
ok($hasForm(l_vendor(['detail' => (string) $oFa2['id']]), 'mark_cancelled') && !$hasForm(l_vendor(['detail' => (string) $oF3['id']]), 'mark_cancelled'),
   'F3: tlačítko „Zrušit" u neúspěšné ano, u zaplacené ne');

// ── 5) NF1: tatáž platba znovu ke zrušené objednávce s licencí → žádná změna, žádné upozornění ──
$piP = j_pi();
$csP = j_cs();
$oNF = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_status' => 'cancelled', 'payment_id' => $piP]);   // zaplatila ji $piP, pak zrušena
shop_issue_licence($pdo, $oNF, 'zaplaceno, pak zrušeno');
$GLOBALS['MAILS'] = []; $GLOBALS['GA4'] = [];
$evP = cs_event('checkout.session.completed', ['id' => $csP, 'client_reference_id' => $oNF['order_no'], 'amount_total' => 1598000, 'payment_intent' => $piP]);
[$c1, $b1] = wh_send($evP);
[$c2, $b2] = wh_send($evP);
$ONF = orow($pdo, $oNF['id']);
ok([$c1, $b1, $c2, $b2] === [200, 'already paid', 200, 'already paid'] && $ONF['payment_status'] === 'cancelled' && $ONF['paid_at'] === null
   && !$mails('ADMIN-ALERT') && $GLOBALS['GA4'] === [] && empty($ONF['payment_problem_at']),
   "NF1: Stripe doručí tutéž platbu znovu → stav zůstal zrušený, žádné upozornění ani GA4 (dřív zaplaceno + „platba navíc\"; je $b1)");
$rNF = shop_fulfil_order($pdo, (int) $oNF['id'], $piP, 'x', 'stripe_webhook');
ok($rNF['status'] === 'done' && empty($rNF['claimed']), 'NF1: shop_fulfil_order s toutéž platbou → done, nic nezabral');
$gP  = k_gid();
$oNG = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_status' => 'cancelled', 'payment_id' => $gP]);
shop_issue_licence($pdo, $oNG, 'zaplaceno přes GoPay, pak zrušeno');
$GLOBALS['MAILS'] = [];
[, $t1] = gopay_callback_handle($pdo, $gP, k_gp($oNG['order_no'], 15980));
[, $t2] = gopay_callback_handle($pdo, $gP, k_gp($oNG['order_no'], 15980));
ok($t1 === 'OK · already paid' && $t2 === $t1 && orow($pdo, $oNG['id'])['payment_status'] === 'cancelled' && !$mails('ADMIN-ALERT'),
   "NF1: GoPay tutéž platbu 2× → beze změny, bez upozornění (je $t1)");
$gZ = k_gid();   // starší pokus z druhé záložky: jiný stav nesmí přepsat payment_id objednávky s licencí…
[, $tz] = gopay_callback_handle($pdo, $gZ, k_gp($oNG['order_no'], 15980, 'CREATED'));
ok(orow($pdo, $oNG['id'])['payment_id'] === $gP, "NF1: notifikace jiného stavu starého pokusu payment_id NEpřepíše (je $tz)");
[, $tp] = gopay_callback_handle($pdo, $gZ, k_gp($oNG['order_no'], 15980));   // …takže když ho zákazník zaplatí, je to JINÁ platba
$al = $mails('ADMIN-ALERT');
ok($tp === 'OK · paid · license already issued' && count($al) === 1 && str_contains($al[0]['text'], $gZ),
   "NF1: zaplacený starý pokus = jiná platba → nahlášena (N1), nezapadne jako „tatáž\" (je $tp)");

// ── 6) zdroj: o penězích ani licenci nerozhoduje poznámka ──
$vsSrc  = file_get_contents($repo . '/vendor/shop.php');
$libSrc = file_get_contents($repo . '/api/_shop_pricing_lib.php');
$rnSrc  = file_get_contents($repo . '/vendor/_renewal.php');
ok(!preg_match('/str_contains\(\(string\) \(\$(o|detail|order)\[.notes.\]/', $vsSrc . $libSrc) && !str_contains($libSrc, "LOCATE(:tag, COALESCE(notes"),
   'zdroj: žádné rozhodnutí podle poznámky (str_contains / LOCATE nad notes) ve vendor/shop.php ani v knihovně');
ok(str_contains($vsSrc, 'shop_cancel_manual($pdo, $order)') && !str_contains($vsSrc, "SET payment_status = 'cancelled' WHERE id = :id\")")
   && str_contains(file_get_contents($repo . '/api/shop_buy.php'), "'notes' => shop_customer_note("), 'zdroj: „Zrušit" přes shop_cancel_manual, poznámka z checkoutu přes shop_customer_note');
ok(str_contains($rnSrc, 'renewal_skipped = :skip') && strpos($rnSrc, 'shop_order_flags_ensure_cols($pdo)') < strpos($rnSrc, '$pdo->beginTransaction()'),
   'zdroj: vendor_apply_renewal zapisuje renewal_skipped a migruje PŘED BEGIN');

// ═════ M) v3.0.663 — opravy po nezávislé kontrole v3.0.659 ═════
section('M) v3.0.663: F-1 odpojený pokus (obnova z portálu, Stripe webhook i ověření, N2) · F-2 starší DB bez práva ALTER');

// ── 1) F-1: obnova z my.appek.cz kartou (GoPay) zaplacená ručně → pozdní platba neprodlouží podruhé ──
$mLic = mklic($pdo, ['expires_at' => date('Y-m-d', strtotime('+20 days')), 'rental' => 1]);
$mG   = k_gid();
$mRen = mkorder($pdo, ['order_no' => k_no('REN'), 'tier' => 'renewal', 'renew_license_id' => $mLic, 'rental_months' => 12, 'total_kc' => 3490,
                       'payment_id' => $mG]);                                // my_pay_card uložil skutečnou GoPay platbu
shop_mark_paid_manual($pdo, orow($pdo, $mRen['id']));                        // vendor: „Označit jako zaplaceno" …
$mRes = vendor_apply_renewal($pdo, orow($pdo, $mRen['id']), 'vendor-test');  // … a prodloužení hned (jako vendor/shop.php)
$mExp = lic($pdo, $mLic)['expires_at'];
$GLOBALS['MAILS'] = [];
[, $t1] = gopay_callback_handle($pdo, $mG, k_gp($mRen['order_no'], 3490));
[, $t2] = gopay_callback_handle($pdo, $mG, k_gp($mRen['order_no'], 3490));
$al   = $mails('ADMIN-ALERT');
$MREN = orow($pdo, $mRen['id']);
ok(!empty($mRes['months']) && $t1 === 'OK · already paid · manual attempt reported' && $t2 === 'OK · already paid' && count($al) === 1
   && str_contains($al[0]['subj'], '(zkontrolovat)') && lic($pdo, $mLic)['expires_at'] === $mExp && $MREN['payment_id'] === $mG,
   "F-1: obnova z portálu (GoPay) zaplacená ručně → pozdní platba = „zkontrolovat\" jednou, neprodlouží podruhé, platba uložena (je $t1 / $t2)");

// ── 2) F-1: Stripe — session uložená stripe_init, odpojená ručním „zaplaceno", pak ji Stripe potvrdí ──
$mCs  = j_cs();
$mOrd = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $mCs]);
shop_mark_paid_manual($pdo, orow($pdo, $mOrd['id']));
shop_fulfil_order($pdo, (int) $mOrd['id'], null, 'Auto-generated z objednávky ' . $mOrd['order_no'], 'vendor-test');
$GLOBALS['MAILS'] = [];
$mEv = cs_event('checkout.session.completed', ['id' => $mCs, 'client_reference_id' => $mOrd['order_no'], 'amount_total' => 1598000]);
$mPi = $mEv['data']['object']['payment_intent'];
[$c1, $b1] = wh_send($mEv);
[$c2, $b2] = wh_send($mEv);
[$c3, $b3] = wh_send(pi_event($mOrd['order_no'], 1598000, ['id' => $mPi]));
$al   = $mails('ADMIN-ALERT');
$MORD = orow($pdo, $mOrd['id']);
ok([$c1, $b1, $c2, $b2, $c3, $b3] === [200, 'already paid · manual attempt reported', 200, 'already paid', 200, 'already paid'] && count($al) === 1
   && str_contains($al[0]['subj'], '(zkontrolovat)') && str_contains($al[0]['text'], 'Stripe') && str_contains($al[0]['text'], '15 980,00 CZK')
   && $MORD['payment_id'] === $mPi && $MORD['detached_payment_id'] === null,
   "F-1: Stripe — odpojená session → „zkontrolovat\" jednou, PaymentIntent uložen; další události téže platby tiše (je $b1 / $b2 / $b3)");
$mCsR  = j_cs();   // zaplaceno ručně, licence ještě ne → webhook odpojené session licenci dokončí
$mOrdR = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $mCsR]);
shop_mark_paid_manual($pdo, orow($pdo, $mOrdR['id']));
$GLOBALS['MAILS'] = [];
$mEvR = cs_event('checkout.session.completed', ['id' => $mCsR, 'client_reference_id' => $mOrdR['order_no'], 'amount_total' => 1598000]);
[$c1, $b1] = wh_send($mEvR);
$al    = $mails('ADMIN-ALERT');
$MORDR = orow($pdo, $mOrdR['id']);
ok([$c1, $b1] === [200, 'OK · completed (order was paid without licence)'] && count($al) === 1 && str_contains($al[0]['text'], 'teď se tím dokončila')
   && !str_contains($al[0]['text'], 'už byla zaplacená jinak') && (int) $MORDR['license_id'] > 0 && $MORDR['payment_id'] === $mEvR['data']['object']['payment_intent'],
   "F-1: Stripe — zaplaceno ručně bez licence + webhook odpojené session → dokončeno, „zkontrolovat\" (ne „zaplatil dvakrát?\"), platba uložena (je $b1)");

// ── 3) F-1: ověření po návratu se session odpojenou ručním „zaplaceno" (3.0.659: 409 unknown_session) ──
$mCsV  = j_cs();
$mOrdV = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $mCsV]);
shop_mark_paid_manual($pdo, orow($pdo, $mOrdV['id']));                      // zaplaceno ručně, licence ještě není
$GLOBALS['MAILS'] = [];
$mSess = j_session($mCsV, $mOrdV['order_no'], 1598000);
[$code, $out] = j_verify($mCsV, $mOrdV['order_no'], $mSess);
$al    = $mails('ADMIN-ALERT');
$MORDV = orow($pdo, $mOrdV['id']);
ok($code === 200 && ($out['status'] ?? '') === 'paid' && ($out['note'] ?? '') === 'completed' && (int) $MORDV['license_id'] > 0
   && $MORDV['payment_id'] === $mSess['payment_intent'] && $MORDV['detached_payment_id'] === null
   && count($al) === 1 && str_contains($al[0]['text'], 'teď se tím dokončila') && str_contains($al[0]['text'], '15 980,00 CZK'),
   "F-1: ověření po návratu s odpojenou session → dokončeno (3.0.659: 409), „zkontrolovat\", PaymentIntent uložen (je $code)");
[$c1, $b1] = wh_send(cs_event('checkout.session.completed', ['id' => $mCsV, 'client_reference_id' => $mOrdV['order_no'],
                                                            'amount_total' => 1598000, 'payment_intent' => $mSess['payment_intent']]));
ok([$c1, $b1] === [200, 'already paid'] && count($mails('ADMIN-ALERT')) === 1, "F-1: webhook téže platby po ověření → tiše (je $b1)");
$mOrdX = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => j_cs()]);
shop_mark_paid_manual($pdo, orow($pdo, $mOrdX['id']));
$mCsX = j_cs();
[$code, $out] = j_verify($mCsX, $mOrdX['order_no'], j_session($mCsX, $mOrdX['order_no'], 1598000));
ok($code === 409 && $out === ['ok' => false, 'error' => 'unknown_session'] && orow($pdo, $mOrdX['id'])['license_id'] === null,
   'F-1: cizí session k ručně zaplacené objednávce → 409 (přijme se jen odpojený pokus)');

// ── 4) F-1: N2 + ruční „zaplaceno" — session TÉŽE platby (pi už je uložená) → dokončit bez upozornění ──
$mCsN  = j_cs();
$mPiN  = j_pi();
$mOrdN = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $mCsN]);
shop_fulfil_failure($pdo, orow($pdo, $mOrdN['id']), 'stripe_webhook', new RuntimeException('T663 výpadek'), $mPiN);   // Stripe potvrdil, vystavení spadlo
$mPaid = shop_mark_paid_manual($pdo, orow($pdo, $mOrdN['id']));
ok($mPaid === $mPiN && orow($pdo, $mOrdN['id'])['detached_payment_id'] === $mCsN, 'N2 + ruční „zaplaceno": platba ze sloupce do payment_id, session odpojená');
$GLOBALS['MAILS'] = [];
[$code, $out] = j_verify($mCsN, $mOrdN['order_no'], j_session($mCsN, $mOrdN['order_no'], 1598000, ['payment_intent' => $mPiN]));
ok($code === 200 && ($out['note'] ?? '') === 'completed' && !$mails('ADMIN-ALERT') && (int) orow($pdo, $mOrdN['id'])['license_id'] > 0,
   "F-1: N2 — ověření po návratu se session TÉŽE platby → dokončeno bez upozornění (je $code)");

// ── 4b) F-1 při souběhu: licenci mezitím vystavil vendor („Vygenerovat licenci") → větev „done" pozná odpojený pokus ──
final class T663HookPDO extends PDO {
    public static ?Closure $onLock = null;   // spustí se jednou těsně před zamčením řádku (SELECT … FOR UPDATE v shop_fulfil_order)
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if (self::$onLock && str_contains($query, 'FOR UPDATE')) { $f = self::$onLock; self::$onLock = null; $f(); }
        return parent::prepare($query, $options);
    }
}
$hp = new T663HookPDO('mysql:host=' . VENDOR_DB_HOST . ";dbname=$SCR;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$vendorGen = fn(array $o) => function () use ($pdo, $o) {   // „jiný požadavek": vendor vystaví licenci druhým spojením
    shop_fulfil_order($pdo, (int) $o['id'], null, 'Auto-generated z objednávky ' . $o['order_no'], 'vendor-test');
};
$hG   = k_gid();
$hOrd = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $hG]);
shop_mark_paid_manual($pdo, orow($pdo, $hOrd['id']));                       // zaplaceno ručně, licence ještě ne
T663HookPDO::$onLock = $vendorGen($hOrd);
$GLOBALS['MAILS'] = [];
[, $th] = gopay_callback_handle($hp, $hG, k_gp($hOrd['order_no'], 15980));
$al = $mails('ADMIN-ALERT');
ok(T663HookPDO::$onLock === null && $th === 'OK · already paid' && count($al) === 1 && str_contains($al[0]['subj'], '(zkontrolovat)')
   && orow($pdo, $hOrd['id'])['payment_id'] === $hG && $licsFor($hOrd['order_no']) === 1,
   "F-1: souběh (GoPay) — licenci mezitím vystavil vendor → „zkontrolovat\", ne „platba navíc\"; licence jedna (je $th)");
$hCs   = j_cs();
$hOrdS = mkorder($pdo, ['order_no' => k_no('ORD'), 'payment_id' => $hCs]);
shop_mark_paid_manual($pdo, orow($pdo, $hOrdS['id']));
T663HookPDO::$onLock = $vendorGen($hOrdS);
$GLOBALS['MAILS'] = [];
$hEv  = cs_event('checkout.session.completed', ['id' => $hCs, 'client_reference_id' => $hOrdS['order_no'], 'amount_total' => 1598000]);
$hPay = json_encode($hEv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
[, $bh] = stripe_webhook_handle($hp, $hPay, wh_sign($hPay, $WHSEC));
$al = $mails('ADMIN-ALERT');
ok(T663HookPDO::$onLock === null && $bh === 'already paid' && count($al) === 1 && str_contains($al[0]['subj'], '(zkontrolovat)')
   && orow($pdo, $hOrdS['id'])['payment_id'] === $hEv['data']['object']['payment_intent'] && $licsFor($hOrdS['order_no']) === 1,
   "F-1: souběh (Stripe) — licenci mezitím vystavil vendor → „zkontrolovat\", PaymentIntent uložen; licence jedna (je $bh)");

// ── 5) F-2: starší DB bez sloupců stavů plateb a bez práva ALTER (PDO, kterému ALTER selže jako na hostingu bez práv) ──
final class T663NoAlterPDO extends PDO {
    public static int $alters = 0;   // kolikrát se ALTER zkusil (výsledek se má pamatovat na spojení)
    public function exec(string $statement): int|false {
        if (preg_match('/^\s*ALTER\s+TABLE/i', $statement)) { self::$alters++; throw new PDOException('T663: ALTER command denied to user (test)'); }
        return parent::exec($statement);
    }
}
$LEG = 'appek_t663_legacy';
$srv->exec("DROP DATABASE IF EXISTS `$LEG`");
$srv->exec("CREATE DATABASE `$LEG` CHARACTER SET utf8mb4");
foreach (['vendor_licenses', 'vendor_shop_orders', 'vendor_packages', 'vendor_audit_log', 'vendor_settings'] as $t) {
    $srv->exec("CREATE TABLE `$LEG`.`$t` LIKE `$SCR`.`$t`");
}
$srv->exec("ALTER TABLE `$LEG`.vendor_shop_orders " . implode(', ', array_map(fn($c) => "DROP COLUMN $c", $flagCols)));
$legPdo = fn() => new T663NoAlterPDO('mysql:host=' . VENDOR_DB_HOST . ";dbname=$LEG;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$np = $legPdo();
$GLOBALS['MAILS'] = [];
$e1 = shop_order_flags_ensure_cols($np);
$e2 = shop_order_flags_ensure_cols($np);
$e3 = shop_order_flags_ensure_cols($legPdo());   // nové spojení: ALTER znovu selže, upozornění už ne (1× za 6 h)
$alarm = array_values(array_filter($mails('ADMIN-ALERT'), fn($m) => str_contains($m['subj'], 'chybí sloupce stavů plateb')));
ok($e1 === false && $e2 === false && $e3 === false && count($alarm) === 1 && str_contains($alarm[0]['text'], 'právo ALTER') && T663NoAlterPDO::$alters === 2
   && (int) $np->query("SELECT COUNT(*) FROM vendor_audit_log WHERE action = 'shop_flags_missing'")->fetchColumn() === 1,
   'F-2: ALTER nejde → migrace vrátí false, dodavatel dostane upozornění jednou (audit shop_flags_missing), další spojení už ne');
// souběh dvou prvních požadavků po nasazení: sloupce přidá první, ALTER druhého spadne na „Duplicate column" → v pořádku, bez poplachu
final class T663RacePDO extends PDO {
    public static ?Closure $before = null;   // „jiný požadavek" přidá sloupce těsně před naším ALTER
    public function exec(string $statement): int|false {
        if (self::$before && preg_match('/^\s*ALTER\s+TABLE/i', $statement)) { $f = self::$before; self::$before = null; $f(); }
        return parent::exec($statement);
    }
}
$RACE = 'appek_t663_race';
$srv->exec("DROP DATABASE IF EXISTS `$RACE`");
$srv->exec("CREATE DATABASE `$RACE` CHARACTER SET utf8mb4");
foreach (['vendor_shop_orders', 'vendor_audit_log'] as $t) $srv->exec("CREATE TABLE `$RACE`.`$t` LIKE `$SCR`.`$t`");
$srv->exec("ALTER TABLE `$RACE`.vendor_shop_orders " . implode(', ', array_map(fn($c) => "DROP COLUMN $c", $flagCols)));
T663RacePDO::$before = fn() => $srv->exec("ALTER TABLE `$RACE`.vendor_shop_orders "
                                          . implode(', ', array_map(fn($c) => "ADD COLUMN $c " . SHOP_ORDER_FLAG_COLS[$c], $flagCols)));
$rp = new T663RacePDO('mysql:host=' . VENDOR_DB_HOST . ";dbname=$RACE;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$GLOBALS['MAILS'] = [];
$rOk = shop_order_flags_ensure_cols($rp);
ok($rOk === true && T663RacePDO::$before === null && !$mails('ADMIN-ALERT')
   && count(array_intersect($flagCols, $rp->query("SHOW COLUMNS FROM vendor_shop_orders")->fetchAll(PDO::FETCH_COLUMN))) === 6
   && (int) $rp->query("SELECT COUNT(*) FROM vendor_audit_log WHERE action = 'shop_flags_missing'")->fetchColumn() === 0,
   'F-2: souběh migrace — ALTER druhého požadavku spadne na „Duplicate column" → true, bez poplachu');
// neprovedená obnova přes Stripe bez sloupce renewal_skipped (3.0.659: výjimka → rollback → 500 a Stripe opakuje donekonečna)
$legLic = mklic($np, ['expires_at' => null]);   // licence navždy → nic k prodloužení
$legRen = mkorder($np, ['order_no' => k_no('REN'), 'tier' => 'renewal', 'renew_license_id' => $legLic, 'rental_months' => 12, 'total_kc' => 3490]);
$legEv  = json_encode(cs_event('checkout.session.completed', ['client_reference_id' => $legRen['order_no'], 'amount_total' => 349000]),
                      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$legWh  = function () use ($np, $legEv): array {
    try { return stripe_webhook_handle($np, $legEv, wh_sign($legEv, $GLOBALS['WHSEC'])); }
    catch (Throwable $e) { return [500, 'EXCEPTION ' . $e->getMessage()]; }
};
$GLOBALS['MAILS'] = [];
[$c1, $b1] = $legWh();
[$c2, $b2] = $legWh();
$LEGR   = orow($np, $legRen['id']);
$skipAl = array_values(array_filter($mails('ADMIN-ALERT'), fn($m) => str_contains($m['subj'], 'neprovedlo')));
ok($c1 === 200 && $b1 === 'OK · renewal NOT applied (perpetual — refund)' && [$c2, $b2] === [200, 'already paid'] && count($skipAl) === 1
   && $LEGR['payment_status'] === 'paid' && (int) $LEGR['license_id'] === $legLic && str_contains((string) $LEGR['notes'], VENDOR_RENEWAL_SKIP_MARK)
   && !array_key_exists('renewal_skipped', $LEGR),
   "F-2: bez sloupce renewal_skipped → neprovedená obnova přes Stripe = 200 + poznámka + upozornění jednou (je $c1 $b1 / $c2 $b2)");
// platba k vyřešení: jednou na platbu podle auditu (3.0.659: výjimka → žádné „already" → upozornění s každým opakováním)
$legP = mkorder($np, ['order_no' => k_no('ORD')]);
$GLOBALS['MAILS'] = [];
$p1 = shop_payment_problem($np, orow($np, $legP['id']), 'pi_t663_leg1', 'stripe_webhook', 'T663 nesedí', 'APPEK — T663', 'T');
$p2 = shop_payment_problem($np, orow($np, $legP['id']), 'pi_t663_leg1', 'stripe_webhook', 'T663 nesedí', 'APPEK — T663', 'T');
$p3 = shop_payment_problem($np, orow($np, $legP['id']), 'pi_t663_leg2', 'stripe_webhook', 'T663 jiná', 'APPEK — T663', 'T');
$LEGP = orow($np, $legP['id']);
ok([$p1, $p2, $p3] === ['sent', 'already', 'sent'] && count($mails('ADMIN-ALERT')) === 2 && substr_count((string) $LEGP['notes'], SHOP_PAYMENT_PROBLEM_MARK) === 2,
   'F-2: bez sloupců „platba k vyřešení" jednou na platbu (podle auditu), čitelná kopie v poznámce');
// N2: čitelná kopie i upozornění jednou; stav N2 ani „záznam systému" se z poznámky neodvodí
$legF = mkorder($np, ['order_no' => k_no('ORD'), 'payment_status' => 'cancelled']);
$GLOBALS['MAILS'] = [];
shop_fulfil_failure($np, orow($np, $legF['id']), 'stripe_webhook', new RuntimeException('T663 výpadek'), 'pi_t663_legf');
shop_fulfil_failure($np, orow($np, $legF['id']), 'stripe_webhook', new RuntimeException('T663 výpadek'), 'pi_t663_legf');
$LEGF = orow($np, $legF['id']);
ok(count($mails('ADMIN-ALERT')) === 1 && substr_count((string) $LEGF['notes'], SHOP_FULFIL_FAILED_MARK) === 1 && !shop_fulfil_failed_open($LEGF)
   && shop_notes_split($LEGF['notes'], $LEGF)['system'] === [],
   'F-2: bez sloupců N2 → čitelná kopie i upozornění jednou; stav N2 ani „záznam systému" se z poznámky neodvodí');
// ruční „zaplaceno" bez sloupců → pokus zůstane v payment_id (jako 3.0.656) → pozdní platba téhož pokusu bez falešného „vrátit?"
$legG = k_gid();
$legM = mkorder($np, ['order_no' => k_no('ORD'), 'payment_id' => $legG]);
$legR = shop_mark_paid_manual($np, orow($np, $legM['id']));
$LEGM = orow($np, $legM['id']);
$GLOBALS['MAILS'] = [];
[, $tL] = gopay_callback_handle($np, $legG, k_gp($legM['order_no'], 15980));
ok($legR === $legG && $LEGM['payment_status'] === 'paid' && $LEGM['payment_id'] === $legG && $tL === 'OK · paid · license generated' && !$mails('ADMIN-ALERT'),
   "F-2: bez sloupců ruční „zaplaceno\" pokus NEodpojí (jako 3.0.656) → pozdní platba téhož pokusu dokončí bez falešného „vrátit?\" (je $tL)");

// ── 6) zdroj ──
$gpSrc = file_get_contents($repo . '/api/_gopay_callback_lib.php');
$whSrc = file_get_contents($repo . '/api/_stripe_webhook_lib.php');
$vfSrc = file_get_contents($repo . '/api/_stripe_verify_lib.php');
ok(substr_count($gpSrc, 'shop_detached_payment_report(') === 3 && substr_count($whSrc, 'shop_detached_payment_report(') === 3
   && substr_count($vfSrc, 'shop_detached_payment_report(') === 1, 'zdroj: odpojený pokus pozná GoPay (3 místa), Stripe webhook (3) i ověření po návratu');
ok(!str_contains($libSrc, 'SET payment_id = IF(fulfil_failed_at IS NOT NULL') && str_contains($libSrc, 'detached_payment_id = COALESCE(:det, detached_payment_id)')
   && str_contains((string) file_get_contents($repo . '/api/payment_refund.php'), 'no_payment_id'),
   'zdroj: ruční „zaplaceno" pokus odpojí do detached_payment_id (nezahodí) — vrácení platby bez payment_id nejde (no_payment_id)');

echo "\n" . ($fails === 0 ? "✅ OK" : "❌ CHYBY") . " — $oks prošlo, $fails selhalo\n";
exit($fails === 0 ? 0 : 1);
