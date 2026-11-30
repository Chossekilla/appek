<?php
/**
 * CLI test v3.0.652 (LOKÁLNĚ, nikdy na produkci):  php scripts/tests/test_lan_heartbeat_652.php
 *
 * Heartbeat z lokální / LAN instalace — jen PLATNOST licence (dev:1, bez otisku). Ověřuje:
 *   A) klient (license_is_dev_host) a dodavatel (vendor_hb_is_dev_host) poznají stejné lokální adresy
 *   B) vendor_hb_dev_reply nad scratch DB: datum / pronájem / balíček zdarma / nový klíč / neznámý klíč;
 *      vazba licence beze změny, žádný záznam mezi piráty
 *   C) skutečný vendor/heartbeat.php (HEAD i v3.0.651 = teď naostro) na php -S: dev → jen platnost; příznak dev
 *      z veřejné adresy → plná kontrola; běžná anti-pirát cesta beze změny; STARÝ dodavatel + nový
 *      LAN klient (bez otisku) → nic se nezamkne; starý klient bez příznaku → jako dřív
 *   D) skutečný klient api/license_heartbeat.php (HEAD + verze z git tagů) na php -S:
 *      příběh 3.0.413 → 3.0.437 / 3.0.650 / 3.0.651 → HEAD (staré datum na LAN visí, HEAD ho smaže),
 *      pronájem na LAN po vypršení zamkne a po prodloužení odemkne, odvolání ani pirát LAN nezamknou,
 *      výzva k novému klíči, neznámý klíč nic nemění, veřejná adresa dál s otiskem
 *   E) pomalý / nedostupný dodavatel neblokuje ostatní požadavky admina (zámek session se uvolní)
 *
 * Vše proti SCRATCH DB appek_t652 (struktura z lokální vendor DB) a dočasným kopiím vendor/ a api/.
 * Klient NIKDY nevolá ostrého dodavatele: adresa jde přes APPEK_VENDOR_HEARTBEAT_URL (auto_prepend_file)
 * a před prvním heartbeatem se ověří, že míří na 127.0.0.1. Přihlášení = podvržená session (žádný zápis
 * do lokální DB; klient jen čte počty na veřejné adrese v D7).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$repo = realpath(__DIR__ . '/../..');
chdir($repo);

require $repo . '/vendor/_lib.php';   // license_generate_with_packages, license_valid, LICENSE_SALT, VENDOR_DB_*

$fails = 0; $oks = 0;
function ok($cond, string $msg) { global $fails, $oks; if ($cond) { $oks++; } else { $fails++; echo "  ✗ $msg\n"; } }
function section(string $t) { echo "\n── $t\n"; }
/** zdroj funkce `function <sig> { … }` (konec = "}" na začátku řádku) */
function fn_src(string $src, string $sig): string {
    return preg_match('/function ' . preg_quote($sig, '/') . ' \{.*?\n\}/s', $src, $m) ? $m[0] : '';
}
function git_file(string $tag, string $path): string {
    global $repo;
    if ($tag === 'HEAD') return (string) @file_get_contents("$repo/$path");   // pracovní strom
    return (string) shell_exec('git -C ' . escapeshellarg($repo) . ' show ' . escapeshellarg("$tag:$path") . ' 2>/dev/null');
}

if (!defined('LICENSE_GRACE_DAYS')) define('LICENSE_GRACE_DAYS', 14);
if (!defined('LICENSE_WARN_DAYS'))  define('LICENSE_WARN_DAYS', 30);
$hbSrc  = git_file('HEAD', 'vendor/heartbeat.php');
$enfSrc = git_file('HEAD', 'api/_license_enforce.php');
define('SUPERSEDED_GRACE_DAYS', preg_match('/const SUPERSEDED_GRACE_DAYS = (\d+);/', $hbSrc, $mg) ? (int) $mg[1] : 30);

// ═════ A) lokální adresa: klient ↔ dodavatel ═════
section('A) lokální adresa: klient ↔ dodavatel');
foreach (['vendor_hb_expires($licenseRow)', 'vendor_hb_is_dev_host(string $host): bool',
          'vendor_hb_dev_reply(PDO $pdo, string $key, array $hb): array'] as $sig) {
    $f = fn_src($hbSrc, $sig);
    ok($f !== '', "vendor/heartbeat.php: $sig nalezena");
    if ($f !== '') eval($f);
}
$cf = fn_src($enfSrc, 'license_is_dev_host(): bool');
ok($cf !== '', 'api/_license_enforce.php: license_is_dev_host nalezena');
eval(str_replace('function license_is_dev_host(): bool', 'function t_client_dev(): bool', $cf));
$hosts = [
    'localhost' => true, 'localhost:8899' => true, 'LOCALHOST' => true, '127.0.0.1' => true, '127.0.0.1:8899' => true,
    '127.8.0.1' => true, '[::1]' => true, '[::1]:8080' => true, '10.0.0.5' => true, '10.0.0.5:8080' => true,
    '192.168.1.95' => true, '192.168.1.95:80' => true, '172.16.0.1' => true, '172.31.255.254' => true,
    'pekarna.local' => true, 'www.pekarna.local' => true, 'kasa.lan' => true, 'appek.test' => true, 'app.localhost' => true,
    '172.15.0.1' => false, '172.32.0.1' => false, '192.169.0.1' => false, '11.0.0.1' => false, 'demo.appek.cz' => false,
    'appek.cz' => false, 'pekarna-test.example' => false, 'localhost.example.com' => false, 'local' => false,
    'mylan' => false, '[fe80::1]' => false, 'shop.cz:8443' => false,
];
foreach ($hosts as $h => $want) {
    $_SERVER['HTTP_HOST'] = $h;
    $client = t_client_dev();
    // stejná cesta jako naživo: klient pošle install_host, dodavatel ho normalizuje
    $sent = preg_replace('/^www\./', '', strtolower($h));
    $norm = preg_replace('/[^a-z0-9\.\-:]/', '', preg_replace('/^www\./', '', strtolower(trim($sent))));
    $vendor = vendor_hb_is_dev_host($norm);
    ok($client === $want && $vendor === $want,
       "$h → klient " . var_export($client, true) . ', dodavatel ' . var_export($vendor, true) . ' (čekám ' . var_export($want, true) . ')');
}
unset($_SERVER['HTTP_HOST']);

// ═════ scratch DB ═════
$SCR = 'appek_t652';
if (VENDOR_DB_NAME === $SCR) { echo "STOP: scratch DB = vendor DB\n"; exit(2); }
$opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$srv = new PDO('mysql:host=' . VENDOR_DB_HOST . ';port=' . (int) VENDOR_DB_PORT . ';charset=utf8mb4', VENDOR_DB_USER, VENDOR_DB_PASS, $opt);
$srv->exec("DROP DATABASE IF EXISTS `$SCR`");
$srv->exec("CREATE DATABASE `$SCR` CHARACTER SET utf8mb4");
foreach ($srv->query('SHOW TABLES FROM `' . VENDOR_DB_NAME . '`')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $srv->exec("CREATE TABLE `$SCR`.`$t` LIKE `" . VENDOR_DB_NAME . "`.`$t`");
}
$pdo = new PDO('mysql:host=' . VENDOR_DB_HOST . ';port=' . (int) VENDOR_DB_PORT . ";dbname=$SCR;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS, $opt);
$pdo->exec("SET time_zone = '" . date('P') . "'");

function lic(PDO $pdo, int $id): array { $s = $pdo->prepare('SELECT * FROM vendor_licenses WHERE id = :id'); $s->execute(['id' => $id]); return $s->fetch() ?: []; }
/** sloupce vazby licence na instalaci (otisk, doména, počítadla, zámek) — dev heartbeat na ně nesmí sáhnout */
function binding(array $row): array {
    return array_intersect_key($row, array_flip(['install_fingerprint', 'fingerprint_first_seen', 'install_url', 'last_seen_at', 'last_seen_host',
        'last_seen_version', 'heartbeat_count', 'mismatch_count', 'lock_state', 'lock_until', 'status', 'expires_at']));
}
function mklic(PDO $pdo, array $l): array {
    $l += ['license_key' => license_generate_with_packages(['restaurace']), 'customer_name' => 'T652', 'customer_email' => 't652@example.invalid',
           'status' => 'active', 'paid' => 1, 'rental' => 0, 'expires_at' => null, 'note' => 'TEST v652'];
    $cols = array_keys($l);
    $pdo->prepare('INSERT INTO vendor_licenses (' . implode(',', $cols) . ') VALUES (:' . implode(',:', $cols) . ')')->execute($l);
    return lic($pdo, (int) $pdo->lastInsertId());
}
function history(PDO $pdo, int $licId, string $key, int $daysAgo): void {
    $pdo->prepare('INSERT INTO vendor_license_key_history (license_id, license_key, superseded_at) VALUES (:id, :k, DATE_SUB(NOW(), INTERVAL :d DAY))')
        ->execute(['id' => $licId, 'k' => $key, 'd' => $daysAgo]);
}
function cnt(PDO $pdo, string $sql): int { return (int) $pdo->query($sql)->fetchColumn(); }

// ═════ B) vendor_hb_dev_reply ═════
section('B) vendor_hb_dev_reply (jen platnost)');
$hbMeta = ['install_url' => 'http://192.168.1.95', 'install_host' => '192.168.1.95', 'app_version' => '3.0.652', 'php_version' => PHP_VERSION, 'ip' => '127.0.0.1'];
$B1 = mklic($pdo, ['free_package' => 'restaurace', 'install_fingerprint' => str_repeat('a', 64),
                   'install_url' => 'https://pekarna-test.example', 'last_seen_host' => 'pekarna-test.example']);
$r = vendor_hb_dev_reply($pdo, $B1['license_key'], $hbMeta);
ok($r['status'] === 'ok' && $r['dev'] === 1 && $r['license_status'] === 'active', 'licence navždy → ok, dev, active');
ok(array_key_exists('expires_at', $r) && $r['expires_at'] === '', 'licence navždy → expires_at "" (ne null — staré klienty by si nechaly datum)');
ok($r['rental'] === 0 && $r['free_package'] === 'restaurace', 'rental 0 + balíček zdarma');
ok(binding(lic($pdo, $B1['id'])) === binding($B1), 'vazba licence beze změny (otisk, doména, last_seen, počítadla)');
ok(cnt($pdo, "SELECT COUNT(*) FROM vendor_license_heartbeats WHERE license_id = {$B1['id']} AND install_host = '192.168.1.95'") === 1, 'záznam heartbeatu s LAN adresou');

$expired = date('Y-m-d', strtotime('-20 days'));
$B2 = mklic($pdo, ['rental' => 1, 'expires_at' => $expired, 'status' => 'expired']);
$r = vendor_hb_dev_reply($pdo, $B2['license_key'], $hbMeta);
ok($r['expires_at'] === $expired && $r['rental'] === 1 && $r['license_status'] === 'expired', 'vypršelý pronájem → datum + rental 1');

$B3 = mklic($pdo, ['status' => 'revoked', 'expires_at' => '2027-01-01']);
$r = vendor_hb_dev_reply($pdo, $B3['license_key'], $hbMeta);
ok($r['status'] === 'ok' && $r['license_status'] === 'revoked' && $r['expires_at'] === '2027-01-01', 'odvolaná → jen stav licence (LAN se nezamyká), datum');

$B4 = mklic($pdo, []);
$old4 = license_generate_with_packages(['restaurace']);
history($pdo, $B4['id'], $old4, 5);
$r = vendor_hb_dev_reply($pdo, $old4, $hbMeta);
ok($r['status'] === 'superseded' && $r['reason'] === 'key_superseded' && $r['expires_at'] === '', 'starý klíč po reissue (5 dní) → výzva k novému klíči + platnost');
$old5 = license_generate_with_packages(['restaurace']);
history($pdo, $B4['id'], $old5, 40);
$r = vendor_hb_dev_reply($pdo, $old5, $hbMeta);
ok($r['reason'] === 'unknown_key' && !array_key_exists('expires_at', $r), 'starý klíč po lhůtě → neznámý, BEZ expires_at');
$B6 = mklic($pdo, ['status' => 'revoked']);
$old6 = license_generate_with_packages(['restaurace']);
history($pdo, $B6['id'], $old6, 2);
$r = vendor_hb_dev_reply($pdo, $old6, $hbMeta);
ok($r['status'] === 'ok' && $r['license_status'] === 'revoked', 'starý klíč odvolané licence → žádná výzva k novému klíči');

$r = vendor_hb_dev_reply($pdo, license_generate_with_packages(['restaurace']), $hbMeta);
ok($r['reason'] === 'unknown_key' && !array_key_exists('expires_at', $r) && $r['status'] === 'ok', 'neznámý platný klíč → ok, BEZ expires_at (klient si nechá, co měl)');
$r = vendor_hb_dev_reply($pdo, 'APPEK-XXXX-YYYY', $hbMeta);
ok($r['reason'] === 'invalid_format' && !array_key_exists('expires_at', $r), 'neplatný klíč → BEZ expires_at');
$r = vendor_hb_dev_reply($pdo, '', $hbMeta);
ok($r['reason'] === 'no_key' && !array_key_exists('expires_at', $r), 'bez klíče → BEZ expires_at');
ok(cnt($pdo, 'SELECT COUNT(*) FROM vendor_pirate_installs') === 0, 'žádný záznam mezi piráty');

// ═════ dočasné servery ═════
$TMP = rtrim(sys_get_temp_dir(), '/') . '/appek-t652-' . getmypid();
@mkdir($TMP, 0700, true);
$SERVERS = [];
register_shutdown_function(function () use ($TMP) {
    global $SERVERS;
    foreach ($SERVERS as $p) { @proc_terminate($p); @proc_close($p); }
    exec('rm -rf ' . escapeshellarg($TMP));
});
function free_port(): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $n = stream_socket_get_name($s, false);
    fclose($s);
    return (int) substr((string) strrchr($n, ':'), 1);
}
function serve(string $docroot, array $ini = [], array $env = []): int {
    global $SERVERS, $TMP;
    $port = free_port();
    $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$TMP/php-errors.log", '-d', 'opcache.enable=0'];
    foreach ($ini as $k => $v) { $cmd[] = '-d'; $cmd[] = "$k=$v"; }
    array_push($cmd, '-S', "127.0.0.1:$port", '-t', $docroot);
    $SERVERS[] = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                           $pipes, null, $env ? array_merge(getenv(), $env) : null);
    for ($i = 0; $i < 50; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.1);
        if ($c) { fclose($c); return $port; }
        usleep(100000);
    }
    throw new RuntimeException("server $docroot nenaběhl");
}
function http_json(string $url, ?array $body, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers)]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = json_decode($raw, true);
    return ['code' => $code, 'json' => is_array($j) ? $j : [], 'raw' => $raw];
}
function mk_vendor_dir(string $dir, string $tag): void {
    global $SCR;
    @mkdir($dir, 0700, true);
    foreach (['heartbeat.php', '_lib.php', '_license.php', '_totp.php'] as $f) {
        $src = git_file($tag, "vendor/$f");
        if ($src === '') throw new RuntimeException("$tag: vendor/$f nenalezen");
        file_put_contents("$dir/$f", $src);
    }
    file_put_contents("$dir/config.local.php", "<?php\n"
        . "define('VENDOR_DB_HOST', " . var_export(VENDOR_DB_HOST, true) . ");\n"
        . "define('VENDOR_DB_PORT', " . var_export((int) VENDOR_DB_PORT, true) . ");\n"
        . "define('VENDOR_DB_NAME', " . var_export($SCR, true) . ");\n"
        . "define('VENDOR_DB_USER', " . var_export(VENDOR_DB_USER, true) . ");\n"
        . "define('VENDOR_DB_PASS', " . var_export(VENDOR_DB_PASS, true) . ");\n");
}

// ═════ C) vendor/heartbeat.php naživo ═════
section('C) vendor/heartbeat.php naživo (HEAD + v3.0.651)');
mk_vendor_dir("$TMP/v-head", 'HEAD');
mk_vendor_dir("$TMP/v-old", 'v3.0.651');
$vhUrl   = 'http://127.0.0.1:' . serve("$TMP/v-head") . '/heartbeat.php';
$vOldUrl = 'http://127.0.0.1:' . serve("$TMP/v-old") . '/heartbeat.php';
$devPayload = fn(string $key, string $host) => ['license_key' => $key, 'install_url' => "http://$host", 'install_host' => $host,
                                                'app_version' => '3.0.652', 'php_version' => PHP_VERSION, 'dev' => 1];
$normalPayload = fn(string $key, string $host, string $fp) => ['license_key' => $key, 'install_url' => "https://$host", 'install_host' => $host,
                                                              'app_version' => '3.0.413', 'php_version' => PHP_VERSION, 'install_fingerprint' => $fp];

$C1 = mklic($pdo, ['free_package' => 'cukrarna', 'install_fingerprint' => str_repeat('b', 64),
                   'install_url' => 'https://pekarna-test.example', 'last_seen_host' => 'pekarna-test.example']);
$pir0 = cnt($pdo, 'SELECT COUNT(*) FROM vendor_pirate_installs');
$r = http_json($vhUrl, $devPayload($C1['license_key'], '192.168.1.95'));
ok($r['code'] === 200 && ($r['json']['dev'] ?? null) === 1 && ($r['json']['expires_at'] ?? null) === ''
   && ($r['json']['free_package'] ?? null) === 'cukrarna', 'HEAD + dev z LAN → jen platnost: ' . $r['raw']);
ok(binding(lic($pdo, $C1['id'])) === binding($C1), 'HEAD + dev: vazba licence beze změny (otisk, doména, last_seen, počítadla)');
ok(cnt($pdo, 'SELECT COUNT(*) FROM vendor_pirate_installs') === $pir0, 'HEAD + dev: žádný záznam mezi piráty');
$lanEmails = 0;
try { $lanEmails = cnt($pdo, "SELECT COUNT(*) FROM vendor_install_emails WHERE install_url LIKE 'http://192.168.%'"); } catch (Throwable $e) {}
ok($lanEmails === 0, 'HEAD + dev: žádné e-maily instalace s LAN adresou (resolve mobilní appky)');
foreach (['localhost:8899', '[::1]:8080', 'pekarna.local'] as $h) {
    $r = http_json($vhUrl, $devPayload($C1['license_key'], $h));
    ok(($r['json']['dev'] ?? null) === 1, "HEAD + dev z $h → dev větev");
}
$r = http_json($vhUrl, $devPayload($C1['license_key'], 'pekarna-test.example'));
ok(!array_key_exists('dev', $r['json']) && ($r['json']['status'] ?? '') === 'ok', 'příznak dev z VEŘEJNÉ adresy → plná kontrola (bez dev větve)');
$r = http_json($vhUrl, $normalPayload($C1['license_key'], 'pekarna-test.example', str_repeat('b', 64)));
ok(($r['json']['status'] ?? '') === 'ok' && !array_key_exists('dev', $r['json']), 'běžný heartbeat se shodným otiskem → ok (beze změny)');
$r = http_json($vhUrl, $normalPayload($C1['license_key'], 'pekarna-test.example', str_repeat('c', 64)));
ok(($r['json']['status'] ?? '') === 'pirate' && ($r['json']['reason'] ?? '') === 'key_reuse' && (int) lic($pdo, $C1['id'])['mismatch_count'] === 1,
   'běžný heartbeat s cizím otiskem → key_reuse + počítadlo neshod (anti-pirát beze změny)');
$pdo->exec("UPDATE vendor_licenses SET mismatch_count = 0 WHERE id = {$C1['id']}");

$before = lic($pdo, $C1['id']);
for ($i = 0; $i < 3; $i++) $r = http_json($vOldUrl, $devPayload($C1['license_key'], 'localhost:8899'));
$after = lic($pdo, $C1['id']);
ok((int) $after['mismatch_count'] === 0 && ($after['lock_state'] ?? 'active') === 'active' && $after['install_fingerprint'] === $before['install_fingerprint'],
   'STARÝ dodavatel v3.0.651 + nový LAN klient bez otisku 3× → nic se nezamkne (neshody 0, lock active)');
ok(($r['json']['expires_at'] ?? null) === '', 'starý dodavatel i tak vrátí platnost licence ("" = navždy)');

$C5 = mklic($pdo, []);
$r = http_json($vhUrl, $normalPayload($C5['license_key'], 'localhost:8899', str_repeat('d', 64)));
ok(($r['json']['status'] ?? '') === 'ok' && !array_key_exists('dev', $r['json']) && lic($pdo, $C5['id'])['install_fingerprint'] === str_repeat('d', 64),
   'starý klient 3.0.411–436 (bez dev, s otiskem) z localhostu → jako dřív (první vazba)');

// ═════ D) klient naživo ═════
section('D) klient api/license_heartbeat.php naživo (HEAD + git tagy)');
$CL = "$TMP/client";
@mkdir("$CL/api", 0700, true);
exec('rsync -a --exclude zalohy --exclude .license-state.json --exclude .pirate-flag --exclude .heartbeat-last --exclude .installed '
     . escapeshellarg("$repo/api/") . ' ' . escapeshellarg("$CL/api/"), $o, $rc);
ok($rc === 0, 'kopie api/');
$Kc = license_generate_with_packages(['restaurace', 'cukrarna']);
$cfg = (string) @file_get_contents("$repo/api/config.local.php");
$cfg2 = preg_replace("/define\(\s*'APP_LICENSE_KEY'\s*,\s*'[^']*'\s*\)/", "define('APP_LICENSE_KEY', '$Kc')", $cfg, 1, $nRepl);
if ($nRepl !== 1) { ok(false, 'api/config.local.php: APP_LICENSE_KEY nenalezen'); echo "\n❌ CHYBY — $oks prošlo, $fails selhalo\n"; exit(1); }
file_put_contents("$CL/api/config.local.php", $cfg2);
@mkdir("$TMP/sess", 0700);
$SID = bin2hex(random_bytes(16));
file_put_contents("$TMP/sess/sess_$SID", 'admin_id|i:1;admin_jmeno|s:4:"T652";admin_role|s:5:"admin";');
file_put_contents("$TMP/vendor_url.txt", $vhUrl);
file_put_contents("$TMP/prepend.php", "<?php\ndefine('APPEK_VENDOR_HEARTBEAT_URL', trim((string) @file_get_contents("
    . var_export("$TMP/vendor_url.txt", true) . ")));\n");
file_put_contents("$CL/api/_t652_probe.php", "<?php header('Content-Type: application/json');\n"
    . "echo json_encode(['url' => defined('APPEK_VENDOR_HEARTBEAT_URL') ? APPEK_VENDOR_HEARTBEAT_URL : null]);\n");
$CP = serve($CL, ['session.save_path' => "$TMP/sess", 'session.serialize_handler' => 'php',
                  'session.use_strict_mode' => '0', 'auto_prepend_file' => "$TMP/prepend.php"]);
$probe = http_json("http://127.0.0.1:$CP/api/_t652_probe.php", null);
$safe = is_string($probe['json']['url'] ?? null) && str_starts_with($probe['json']['url'], 'http://127.0.0.1:');
ok($safe, 'POJISTKA: klient volá jen lokálního dodavatele (' . ($probe['json']['url'] ?? 'nic') . ')');
if (!$safe) { echo "STOP: klient by mohl volat ostrého dodavatele\n"; exit(2); }

$STATE = "$CL/api/.license-state.json";
function client_use(string $tag): void {
    global $CL;
    foreach (['license_heartbeat.php', '_license_enforce.php'] as $f) {
        $src = git_file($tag, "api/$f");
        if ($src === '') throw new RuntimeException("$tag: api/$f nenalezen");
        file_put_contents("$CL/api/$f", $src);
    }
}
function hb(string $host): array { global $CP, $SID; return http_json("http://127.0.0.1:$CP/api/license_heartbeat.php", [], ["Host: $host", "Cookie: APPEKSID=$SID"]); }
function st_write(array $s): void {
    global $STATE;
    $s['last_check'] = time();
    $c = $s; unset($c['_checksum']);
    $s['_checksum'] = hash_hmac('sha256', json_encode($c, JSON_UNESCAPED_UNICODE), LICENSE_SALT);
    file_put_contents($STATE, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
function st_read(): array { global $STATE; $d = json_decode((string) @file_get_contents($STATE), true); return is_array($d) ? $d : []; }
function st_signed(array $d): bool {
    $c = (string) ($d['_checksum'] ?? ''); unset($d['_checksum']);
    return $c !== '' && hash_equals(hash_hmac('sha256', json_encode($d, JSON_UNESCAPED_UNICODE), LICENSE_SALT), $c);
}
/** license_validity() z dané verze klienta nad podstrčeným stavem */
function validity(string $tag, array $state): array {
    static $fns = [];
    if (!isset($fns[$tag])) {
        $f = fn_src(git_file($tag, 'api/_license_enforce.php'), 'license_validity(): array');
        if ($f === '') throw new RuntimeException("$tag: license_validity nenalezena");
        $fns[$tag] = 'lv_' . preg_replace('/\W/', '_', $tag);
        eval(str_replace(['function license_validity(): array', 'license_state_load()'], ['function ' . $fns[$tag] . '(): array', '$GLOBALS[\'__state\']'], $f));
    }
    $GLOBALS['__state'] = $state;
    return ($fns[$tag])();
}
$hbCount = fn(int $id) => cnt($pdo, "SELECT COUNT(*) FROM vendor_license_heartbeats WHERE license_id = $id");

// ── D1 příběh přes verze: 3.0.413 uložila datum → licence převedena na navždy → 437–651 ho na LAN nesmažou → HEAD ano
$dated = date('Y-m-d', strtotime('-60 days'));
$LC = mklic($pdo, ['license_key' => $Kc, 'expires_at' => $dated, 'status' => 'expired']);
client_use('v3.0.413');
$r = hb('localhost:8899');
$s = st_read();
ok(($s['valid_until'] ?? null) === $dated, "v3.0.413 na localhostu (heartbeat ještě posílala) uložila datum $dated: " . $r['raw']);
ok(validity('v3.0.413', $s)['packages_active'] === false, 'v3.0.413: po datu + 14 dní balíčky vypnuté');
$pdo->exec("UPDATE vendor_licenses SET expires_at = NULL, status = 'active' WHERE id = {$LC['id']}");   // převod na navždy
foreach (['v3.0.437', 'v3.0.650', 'v3.0.651'] as $tag) {
    client_use($tag);
    $n0 = $hbCount($LC['id']);
    $r = hb('localhost:8899');
    ok($hbCount($LC['id']) === $n0 && (st_read()['valid_until'] ?? null) === $dated,
       "$tag: z localhostu dodavatele nekontaktuje → staré datum visí (opravovaná chyba)");
    ok(validity($tag, st_read())['packages_active'] === false, "$tag: balíčky vypnuté, i když je licence navždy");
}
client_use('HEAD');
$n0 = $hbCount($LC['id']);
$r = hb('localhost:8899');
$s = st_read();
ok(($r['json']['dev'] ?? null) === true && ($r['json']['status'] ?? '') === 'ok' && $hbCount($LC['id']) === $n0 + 1, 'HEAD na localhostu: heartbeat jde (dev): ' . $r['raw']);
ok(array_key_exists('valid_until', $s) && $s['valid_until'] === null && st_signed($s), 'HEAD: staré datum smazáno, stav podepsaný (klient ho přijme)');
ok(validity('HEAD', $s)['packages_active'] === true, 'HEAD: balíčky zase běží');
ok(is_file("$CL/api/.heartbeat-last"), 'HEAD: zapsán čas posledního heartbeatu');

// ── D2 pronájem na LAN: po vypršení + grace zamkne, v grace běží, po zaplacení odemkne
$fp413 = lic($pdo, $LC['id'])['install_fingerprint'];
$pdo->exec("UPDATE vendor_licenses SET rental = 1, expires_at = '$expired', status = 'expired' WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
$s = st_read();
ok(($r['json']['full_lock'] ?? null) === true && validity('HEAD', $s)['full_lock'] === true,
   "LAN pronájem 20 dní po vypršení (grace 14) → celá appka zamčená: " . $r['raw']);
ok((int) ($s['rental'] ?? 0) === 1 && ($s['valid_until'] ?? null) === $expired, 'stav: rental 1 + datum');
$hbRow = $pdo->query("SELECT * FROM vendor_license_heartbeats WHERE license_id = {$LC['id']} ORDER BY id DESC LIMIT 1")->fetch();
ok(($hbRow['install_host'] ?? '') === '192.168.1.95' && $hbRow['customer_orders_count'] === null && $hbRow['customer_b2b_count'] === null,
   'z LAN odešel jen klíč, adresa a verze (žádné počty)');
ok(lic($pdo, $LC['id'])['install_fingerprint'] === $fp413, 'dev heartbeat nezměnil vazbu licence na otisk');
$inGrace = date('Y-m-d', strtotime('-5 days'));
$pdo->exec("UPDATE vendor_licenses SET expires_at = '$inGrace' WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
ok(($r['json']['full_lock'] ?? null) === false && validity('HEAD', st_read())['expiry_state'] === 'grace', 'LAN pronájem 5 dní po vypršení → ještě grace, běží');
$pdo->exec("UPDATE vendor_licenses SET expires_at = '$expired', status = 'expired' WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
ok(($r['json']['full_lock'] ?? null) === true, 'zase po grace → zamčeno');
$paid = date('Y-m-d', strtotime('+30 days'));
$pdo->exec("UPDATE vendor_licenses SET expires_at = '$paid', status = 'active' WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
ok(($r['json']['full_lock'] ?? null) === false && (st_read()['valid_until'] ?? '') === $paid, 'po prodloužení se LAN sama odemkne');

// ── D3 odvolaná licence + zbytek pirátského příznaku
$pdo->exec("UPDATE vendor_licenses SET rental = 0, expires_at = NULL, status = 'revoked' WHERE id = {$LC['id']}");
file_put_contents("$CL/api/.pirate-flag", '{"reason":"key_reuse"}');
$r = hb('192.168.1.95');
$s = st_read();
ok(($r['json']['status'] ?? '') === 'ok' && ($r['json']['enforce_ok'] ?? null) === true && ($r['json']['full_lock'] ?? null) === false,
   'odvolaná licence LAN nezamkne (jako dřív): ' . $r['raw']);
ok(($s['state'] ?? '') === 'active' && (int) ($s['hard'] ?? 0) === 0 && !file_exists("$CL/api/.pirate-flag"),
   'stav active, bez tvrdého zámku, starý pirátský příznak smazán');

// ── D4 reissue: starý klíč → výzva k novému klíči i na LAN
$newKey = license_generate_with_packages(['restaurace', 'cukrarna', 'lahudky']);
$pdo->prepare("UPDATE vendor_licenses SET status = 'active', license_key = :k WHERE id = :id")->execute(['k' => $newKey, 'id' => $LC['id']]);
history($pdo, $LC['id'], $Kc, 1);
$r = hb('192.168.1.95');
ok(($r['json']['status'] ?? '') === 'superseded' && (int) (st_read()['key_superseded'] ?? 0) === 1, 'reissue → výzva k novému klíči i na LAN');
$ps = http_json("http://127.0.0.1:$CP/api/admin_pirate_status.php", null, ['Host: 192.168.1.95', "Cookie: APPEKSID=$SID"]);
ok(($ps['json']['key_superseded'] ?? null) === true && ($ps['json']['pirate_flag'] ?? null) === false && !empty($ps['json']['last_heartbeat']),
   'admin_pirate_status na LAN: výzva k novému klíči + čas heartbeatu, žádný pirát: ' . $ps['raw']);

// ── D5 neznámý klíč: nic se nemění
$pdo->prepare('DELETE FROM vendor_license_key_history WHERE license_key = :k')->execute(['k' => $Kc]);
st_write(['state' => 'active', 'reason' => null, 'hard' => 0, 'lock_until' => null, 'valid_until' => '2030-01-31', 'rental' => 0]);
$r = hb('192.168.1.95');
ok(($r['json']['status'] ?? '') === 'ok' && (st_read()['valid_until'] ?? null) === '2030-01-31' && ($r['json']['enforce_ok'] ?? null) === true,
   'neznámý klíč na LAN → nic se nemění (datum zůstane, žádný zámek)');

// ── D6 HEAD klient + STARÝ dodavatel (licence vázaná na veřejnou doménu → starý dodavatel hlásí key_reuse)
$pdo->prepare("UPDATE vendor_licenses SET license_key = :k, status = 'active', expires_at = NULL, rental = 0, install_fingerprint = :fp,
               install_url = 'https://pekarna-test.example', last_seen_host = 'pekarna-test.example', mismatch_count = 0, lock_state = 'active'
               WHERE id = :id")->execute(['k' => $Kc, 'fp' => str_repeat('e', 64), 'id' => $LC['id']]);
st_write(['state' => 'active', 'reason' => null, 'hard' => 0, 'lock_until' => null, 'valid_until' => $dated, 'rental' => 0]);
file_put_contents("$TMP/vendor_url.txt", $vOldUrl);
$r = hb('192.168.1.95');
file_put_contents("$TMP/vendor_url.txt", $vhUrl);
$s = st_read();
ok(($r['json']['status'] ?? '') === 'ok' && !file_exists("$CL/api/.pirate-flag") && ($s['state'] ?? '') === 'active' && (int) ($s['hard'] ?? 0) === 0,
   'HEAD klient + starý dodavatel (pirát kvůli adrese) → na LAN se nehlásí ani nezamyká: ' . $r['raw']);
ok(array_key_exists('valid_until', $s) && $s['valid_until'] === null, '… a platnost (navždy) se i tak převezme');
ok((int) lic($pdo, $LC['id'])['mismatch_count'] === 0, '… a dodavatel nezvýšil počítadlo neshod');

// ── D7 veřejná adresa: běžný heartbeat s otiskem (beze změny)
$pdo->exec("UPDATE vendor_licenses SET install_fingerprint = NULL, install_url = NULL, last_seen_host = NULL, mismatch_count = 0 WHERE id = {$LC['id']}");
$r = hb('pekarna-test.example');
$row = lic($pdo, $LC['id']);
ok(($r['json']['status'] ?? '') === 'ok' && ($r['json']['dev'] ?? null) === false && strlen((string) $row['install_fingerprint']) === 64
   && $row['last_seen_host'] === 'pekarna-test.example', 'veřejná adresa → běžný heartbeat s otiskem (vazba jako dřív): ' . $r['raw']);

// ═════ E) zámek session při pomalém dodavateli ═════
section('E) pomalý / nedostupný dodavatel neblokuje admina');
@mkdir("$TMP/slow", 0700);
file_put_contents("$TMP/slow/heartbeat.php", "<?php sleep(3); header('Content-Type: application/json');\n"
    . "echo json_encode(['status' => 'ok', 'dev' => 1, 'license_status' => 'unknown']);\n");
$slowUrl = 'http://127.0.0.1:' . serve("$TMP/slow") . '/heartbeat.php';
// klient s více workery (jinak php -S obsluhuje požadavky po jednom a souběh nejde ověřit)
$CP2 = serve($CL, ['session.save_path' => "$TMP/sess", 'session.serialize_handler' => 'php',
                   'session.use_strict_mode' => '0', 'auto_prepend_file' => "$TMP/prepend.php"], ['PHP_CLI_SERVER_WORKERS' => '4']);
file_put_contents("$TMP/vendor_url.txt", $slowUrl);
$mkh = function (string $path) use ($CP2, $SID) {
    $h = curl_init("http://127.0.0.1:$CP2/api/$path");
    curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Host: 192.168.1.95', "Cookie: APPEKSID=$SID", 'Content-Type: application/json']]);
    return $h;
};
$h1 = $mkh('license_heartbeat.php');
curl_setopt_array($h1, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{}']);
$h2 = $mkh('admin_pirate_status.php');
$mh = curl_multi_init();
curl_multi_add_handle($mh, $h1);
$t0 = microtime(true);
do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.05); } while (microtime(true) - $t0 < 0.8);   // heartbeat už čeká na dodavatele
$t1 = microtime(true);
curl_multi_add_handle($mh, $h2);
$h2done = null;
do {
    curl_multi_exec($mh, $running);
    while ($info = curl_multi_info_read($mh)) { if ($info['handle'] === $h2 && $h2done === null) $h2done = microtime(true); }
    curl_multi_select($mh, 0.05);
} while ($running > 0);
file_put_contents("$TMP/vendor_url.txt", $vhUrl);
$hbJson = json_decode((string) curl_multi_getcontent($h1), true) ?: [];
ok($h2done !== null && ($h2done - $t1) < 1.5,
   sprintf('souběžný požadavek téhož admina během 3s volání dodavatele: %.2f s (session se uvolnila)', $h2done === null ? -1 : $h2done - $t1));
ok(($hbJson['status'] ?? '') === 'ok', 'heartbeat přes pomalého dodavatele doběhl');

// ═════ chyby serverů ═════
section('servery');
$log = (string) @file_get_contents("$TMP/php-errors.log");
ok(!preg_match('/PHP (Fatal|Parse) error/', $log), 'žádná fatální chyba v php -S (dodavatel i klient)');
if ($fails > 0 && $log !== '') echo "  (php-errors.log)\n" . substr($log, -3000) . "\n";

if ($fails === 0) { try { $srv->exec("DROP DATABASE IF EXISTS `$SCR`"); } catch (Throwable $e) {} }
echo "\n" . ($fails === 0 ? "✅ OK" : "❌ CHYBY") . " — $oks prošlo, $fails selhalo\n";
exit($fails === 0 ? 0 : 1);
