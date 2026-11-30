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
 *   I) v3.0.651 Stripe webhook s PODEPSANÝMI falešnými eventy: payment_intent.succeeded (Apple Pay /
 *      Google Pay z checkout.html) vystaví licenci / prodlouží, ověří částku + měnu, PaymentIntent
 *      z Checkout Session ignoruje; Checkout Session cesta beze změny
 *
 * Pracuje ve SCRATCH databázi appek_t650 (tabulky zkopírované z lokální vendor DB) — lokální vendor
 * data ani produkci nemění. E-maily jsou podvržené (nic se neodesílá), GA4 taky, Stripe se nevolá.
 * Webhook secret je testovací a leží jen ve scratch vendor_settings.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$repo = realpath(__DIR__ . '/../..');
chdir($repo);

// ── podvržené e-maily (definované DŘÍV než cokoli z vendoru) ──
$GLOBALS['MAILS'] = [];
function vendor_send_mail($to, $subj, $html, $text = null, $reply = null, &$err = null) { $GLOBALS['MAILS'][] = ['to' => $to, 'subj' => $subj, 'html' => $html, 'text' => $text]; return true; }
function vendor_send_admin_alert($subj, $text) { $GLOBALS['MAILS'][] = ['to' => 'ADMIN-ALERT', 'subj' => $subj, 'text' => $text]; return true; }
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
$srv = new PDO('mysql:host=' . VENDOR_DB_HOST . ';charset=utf8mb4', VENDOR_DB_USER, VENDOR_DB_PASS,
               [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$srv->exec("CREATE DATABASE IF NOT EXISTS `$SCR` CHARACTER SET utf8mb4");
foreach (['vendor_licenses', 'vendor_shop_orders', 'vendor_packages', 'vendor_audit_log', 'vendor_settings'] as $t) {
    $srv->exec("DROP TABLE IF EXISTS `$SCR`.`$t`");
    $srv->exec("CREATE TABLE `$SCR`.`$t` LIKE `" . VENDOR_DB_NAME . "`.`$t`");
}
$srv->exec("INSERT INTO `$SCR`.vendor_packages SELECT * FROM `" . VENDOR_DB_NAME . "`.vendor_packages");
$pdo = new PDO('mysql:host=' . VENDOR_DB_HOST . ";dbname=$SCR;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS,
               [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
shop_pricing_ensure_cols($pdo);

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
    if (!$enf || !$hbc) { ok(false, "$tag: nelze načíst zdroj"); continue; }
    // license_validity z dané verze (stav podstrčený místo souboru)
    if (!preg_match('/function license_validity\(\): array \{.*?\n\}/s', $enf, $mv)) { ok(false, "$tag: license_validity nenalezena"); continue; }
    $fn = 'lv_' . $i;
    eval(str_replace(['function license_validity(): array', 'license_state_load()'], ["function $fn(): array", '$GLOBALS[\'__state\']'], $mv[0]));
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
ok(substr_count($stripeSrc, '$currency = stripe_shop_currency();') === 2 && !str_contains($stripeSrc, "\$cfg['stripe_currency'] ?: 'czk'"),
   'checkout i payment intent účtují v CZK (ne podle nastavení)');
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
ok(str_contains(file_get_contents($repo . '/api/stripe_session_verify.php'), "in_array(\$stripePaymentStatus, ['paid', 'no_payment_required'], true)"), 'session_verify: zaplaceno nebo 0 Kč');
ok(str_contains(file_get_contents($repo . '/vendor/_stripe.php'), "'allow_promotion_codes'      => 'false'"), 'slevové kódy Stripe vypnuté');
$sv = file_get_contents($repo . '/api/stripe_session_verify.php');
ok(!str_contains($sv, '$orderNoIn ?:'), 'session_verify už nevěří ?order=');
foreach (['api/gopay_callback.php', 'api/_stripe_webhook_lib.php', 'api/stripe_session_verify.php', 'vendor/shop.php'] as $f) {
    $src = file_get_contents($repo . '/' . $f);
    ok(str_contains($src, 'shop_issue_licence(') && !str_contains($src, 'INSERT INTO vendor_licenses'), "$f vystavuje jen přes shop_issue_licence");
    ok(!str_contains($src, "'perpetual'"), "$f používá výsledek 'skipped' (ne starý 'perpetual')");
}
foreach (['api/gopay_init.php', 'api/stripe_init.php', 'api/stripe_payment_intent.php'] as $f) {
    ok(str_contains(file_get_contents($repo . '/' . $f), 'shop_order_unpayable('), "$f odmítá nezaplatitelné objednávky");
}
$gc = file_get_contents($repo . '/api/gopay_callback.php');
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
section('I) webhook: payment_intent.succeeded (Apple/Google Pay) + Checkout Session');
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
/** payment_intent.succeeded jako z Payment Request Button (checkout.html → api/stripe_payment_intent.php). */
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
$oC = mkorder($pdo, ['payment_status' => 'cancelled']);
shop_issue_licence($pdo, $oC, 'vystaveno dřív');
$nLic = $licCount();
[, $body] = wh_send(pi_event($oC['order_no'], 1598000));
ok($body === 'OK · paid · license already issued' && $licCount() === $nLic, "už vystavená licence → druhá nevznikne (je $body)");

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
$setSrc = file_get_contents($repo . '/vendor/settings.php');
ok(str_contains($setSrc, 'payment_intent.succeeded') && str_contains($setSrc, 'checkout.session.completed') && str_contains($setSrc, 'checkout.session.async_payment_succeeded'),
   'nápověda Stripe ve vendoru: webhook odebírá i payment_intent.succeeded');

echo "\n" . ($fails === 0 ? "✅ OK" : "❌ CHYBY") . " — $oks prošlo, $fails selhalo\n";
exit($fails === 0 ? 0 : 1);
