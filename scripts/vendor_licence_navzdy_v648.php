<?php
/**
 * Jednorázový převod: dřív prodané (koupené) licence s roční expirací → NAVŽDY (expires_at NULL).
 *
 * Prodejní model od v3.0.648: koupená licence (rental = 0) platí navždy, pronájem (rental = 1)
 * má dál datum. Licence prodané před 648 dostaly „+1 rok“ — tenhle skript je srovná s modelem.
 *
 * Bezpečnost:
 *   • bez --apply jen vypíše, co by udělal (nanečisto), nic nemění;
 *   • převádí JEN očekávaná id (EXPECTED_IDS) a jen pokud pořád odpovídají (rental=0, status active,
 *     datum vyplněné) — když se cokoli liší, skončí bez změny;
 *   • před změnou uloží zálohu (JSON) do ~/appek-backups/ a vypíše ji i na výstup;
 *   • změna v jedné transakci + záznam do vendor_audit_log ke každé licenci.
 *
 * Spuštění na serveru (vendor DB):  php vendor_licence_navzdy_v648.php [--apply]
 * Vrácení: ze zálohy UPDATE vendor_licenses SET expires_at = '<puvodni>' WHERE id = <id>.
 *
 * PŘEDPOKLAD (v3.0.650 — jinak skript skončí bez změny):
 *   • vendor/heartbeat.php posílá u licence bez data '' (vendor_hb_expires) — instalace v3.0.301–643
 *     by si jinak nechaly staré datum a po něm vypnuly balíčky;
 *   • vendor/_renewal.php neprodlužuje licenci navždy (perpetual) + my.appek.cz nenabízí prodloužení
 *     (my_can_renew) — zaplacené prodloužení by jinak licenci datum VRÁTILO;
 *   • k licencím neexistuje nezaplacené prodloužení a žádná nevznikla z PRONÁJMU (rental_months > 0).
 */

const EXPECTED_IDS = [4, 5, 9, 11, 12, 13, 14, 15, 26, 27, 28, 29];

$apply = in_array('--apply', $argv ?? [], true);
$root  = getenv('HOME') . '/domains/appek.cz/public_html';
require $root . '/vendor/config.local.php';

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', VENDOR_DB_HOST, defined('VENDOR_DB_PORT') ? VENDOR_DB_PORT : 3306, VENDOR_DB_NAME),
    VENDOR_DB_USER, VENDOR_DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

function fail(string $msg): void { fwrite(STDOUT, "STOP: $msg\n"); exit(1); }

// 0) opravy v3.0.650 musí být NASAZENÉ na tomhle serveru (převod bez nich by licencím uškodil)
$need = [
    '/vendor/heartbeat.php' => 'function vendor_hb_expires',
    '/vendor/_renewal.php'  => 'function vendor_renewal_skip_reason',
    '/my/index.php'         => 'function my_can_renew',
];
foreach ($need as $rel => $marker) {
    $src = @file_get_contents($root . $rel);
    if ($src === false || strpos($src, $marker) === false) fail("na serveru chybí oprava v3.0.650 ($rel) — nejdřív nasaď vydání");
}

$in = implode(',', array_map('intval', EXPECTED_IDS));

// 0b) žádné prodloužení (nezaplacené ani zaplacené — to by převod udělal zbytečným, řešit vrácení) a žádná licence z pronájmu
$ren = (int) $pdo->query("SELECT COUNT(*) FROM vendor_shop_orders
                           WHERE renew_license_id IN ($in) AND payment_status IN ('pending', 'paid')")->fetchColumn();
if ($ren > 0) fail("k licencím existuje $ren prodloužení (nezaplacené/zaplacené) — nejdřív vyřešit");
$fromRental = (int) $pdo->query("SELECT COUNT(*) FROM vendor_shop_orders
                                  WHERE license_id IN ($in) AND rental_months > 0
                                    AND (renew_license_id IS NULL OR renew_license_id = 0)")->fetchColumn();
if ($fromRental > 0) fail("$fromRental licencí vzniklo z objednávky PRONÁJMU — ty navždy nepatří");
$pdo->beginTransaction();
$rows = $pdo->query("SELECT id, license_key, status, rental, expires_at, reminded_until, updated_at, last_seen_version
                       FROM vendor_licenses WHERE id IN ($in) ORDER BY id FOR UPDATE")->fetchAll();

// 1) přesně očekávaná sada a pořád „koupená s datem“
$ids = array_map(fn($r) => (int) $r['id'], $rows);
if ($ids !== EXPECTED_IDS) { $pdo->rollBack(); fail('nesedí sada licencí: ' . implode(',', $ids)); }
foreach ($rows as $r) {
    if ((int) $r['rental'] !== 0)        { $pdo->rollBack(); fail("licence {$r['id']} je pronájem"); }
    if ($r['status'] !== 'active')       { $pdo->rollBack(); fail("licence {$r['id']} má stav {$r['status']}"); }
    if ($r['expires_at'] === null)       { $pdo->rollBack(); fail("licence {$r['id']} už je navždy"); }
}
// 2) žádná jiná koupená licence s datem (ať nic nezůstane napůl)
$other = (int) $pdo->query("SELECT COUNT(*) FROM vendor_licenses WHERE rental = 0 AND expires_at IS NOT NULL
                             AND status <> 'revoked' AND id NOT IN ($in)")->fetchColumn();

$backup = array_map(fn($r) => [
    'id' => (int) $r['id'],
    'license_key_prefix' => substr((string) $r['license_key'], 0, 10),
    'status' => $r['status'], 'expires_at' => $r['expires_at'],
    'reminded_until' => $r['reminded_until'], 'updated_at' => $r['updated_at'],
], $rows);

echo ($apply ? "REŽIM: PROVEDENÍ\n" : "REŽIM: NANEČISTO (bez --apply se nic nemění)\n");
echo "Licencí k převodu: " . count($rows) . "; jiných koupených s datem mimo sadu: $other\n";
foreach ($rows as $i => $r) {
    $b = $backup[$i];
    $ver = $r['last_seen_version'] ?: 'heartbeat zatím žádný';
    echo "  #{$b['id']} {$b['license_key_prefix']}…  {$b['expires_at']} → NAVŽDY   (instalace: $ver)\n";
}

if (!$apply) { $pdo->rollBack(); echo "Hotovo nanečisto.\n"; exit(0); }

// 3) záloha PŘED změnou
$dir = getenv('HOME') . '/appek-backups';
if (!is_dir($dir)) @mkdir($dir, 0700, true);
$file = $dir . '/licence-navzdy-v648-' . date('Ymd-His') . '.json';
$json = json_encode(['created' => date('c'), 'rows' => $backup], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
if (@file_put_contents($file, $json) === false) { $pdo->rollBack(); fail("nelze zapsat zálohu $file"); }
echo "Záloha: $file\nZALOHA_JSON_BEGIN\n$json\nZALOHA_JSON_END\n";

// 4) převod + audit
$upd = $pdo->prepare("UPDATE vendor_licenses SET expires_at = NULL, reminded_until = NULL
                       WHERE id IN ($in) AND rental = 0 AND status = 'active' AND expires_at IS NOT NULL");
$upd->execute();
if ($upd->rowCount() !== count(EXPECTED_IDS)) { $pdo->rollBack(); fail('změněno ' . $upd->rowCount() . ' řádků místo ' . count(EXPECTED_IDS)); }

$aud = $pdo->prepare("INSERT INTO vendor_audit_log (user_id, username, action, target_license_id, target_key, details, ip)
                       VALUES (NULL, 'system', 'licence_navzdy', :lid, :lk, :d, NULL)");
foreach ($rows as $r) {
    $aud->execute(['lid' => (int) $r['id'], 'lk' => $r['license_key'],
                   'd' => "expires_at {$r['expires_at']} → NULL (koupená licence = navždy, model v3.0.648)"]);
}
$pdo->commit();

$left = (int) $pdo->query("SELECT COUNT(*) FROM vendor_licenses WHERE id IN ($in) AND expires_at IS NOT NULL")->fetchColumn();
echo "Převedeno: " . count(EXPECTED_IDS) . "; s datem zůstalo: $left\n";
