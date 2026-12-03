<?php
/**
 * CLI test v3.0.652 + v3.0.655 (LOKÁLNĚ, nikdy na produkci):  php scripts/tests/test_lan_heartbeat_652.php
 *
 * Heartbeat z lokální / LAN instalace — jen PLATNOST licence (dev:1, bez otisku). Ověřuje:
 *   A) klient (license_is_dev_host) a dodavatel (vendor_hb_url_host + vendor_hb_is_dev_host) poznají stejné
 *      lokální adresy: IP jen přesné privátní rozsahy, jméno jen podle sufixu / bez tečky (L5, L8 — v3.0.655)
 *   B) vendor_hb_dev_reply nad scratch DB: datum / pronájem / balíček zdarma / nový klíč i po 30 dnech (L3) /
 *      odvolání jen podle status, ne lock_state (L4) / první kontakt z LAN v dev_* sloupcích (L1) /
 *      1 řádek heartbeatu na licenci + adresu + den, max 20 adres, 30denní úklid (L7);
 *      vazba licence beze změny, žádný záznam mezi piráty
 *   C) skutečný vendor/heartbeat.php (HEAD i v3.0.651) na php -S: dev → jen platnost; install_url musí sedět
 *      s install_host (L7); příznak dev z veřejné adresy → plná kontrola; anti-pirát beze změny; STARÝ
 *      dodavatel + nový LAN klient (bez otisku) → nic se nezamkne; starý klient bez příznaku → jako dřív
 *   D) skutečný klient api/license_heartbeat.php (HEAD + verze z git tagů) na php -S nad SCRATCH klientskou DB:
 *      příběh 3.0.413 → 437/650/651 → HEAD (staré datum na LAN visí, HEAD ho smaže); pronájem na LAN: grace
 *      od prvního kontaktu (L1; 3.0.652 zamkla hned), po grace zamkne, pokladní účet ho po zaplacení odemkne
 *      sám (L2); odvolání vypne placené balíčky bez zámku (L4); dev host nepřepíše tvrdý zámek ani pirátský
 *      příznak (L6); výzva k novému klíči i po 30 dnech a nezmizí při unknown_key (L3); neznámý klíč nic
 *      nemění; veřejná adresa dál s otiskem; vypínač APPEK_HEARTBEAT_DISABLED (L9)
 *   E) pomalý / nedostupný dodavatel neblokuje ostatní požadavky admina (zámek session se uvolní)
 *
 * Vše proti SCRATCH DB s unikátními názvy (L10): appek_t652v_<pid> (dodavatel) a appek_t652c_<pid> (klient) —
 * struktura z lokálních DB, bez dat; lokální appek / appek_vendor se jen čtou (struktura). Plus dočasné kopie
 * vendor/ a api/. Klient NIKDY nevolá ostrého dodavatele: adresa jde přes APPEK_VENDOR_HEARTBEAT_URL
 * (auto_prepend_file) a před prvním heartbeatem se ověří, že míří na 127.0.0.1 a do scratch DB.
 * Přihlášení = podvržená session. Scratch DB se na konci smažou (KEEP_T652=1 je nechá pro ladění).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$repo = realpath(__DIR__ . '/../..');
chdir($repo);

require $repo . '/vendor/_lib.php';   // license_generate_with_packages, license_valid, LICENSE_SALT, VENDOR_DB_*, vendor_ensure_pirate_columns

$fails = 0; $oks = 0;
function ok($cond, string $msg) { global $fails, $oks; if ($cond) { $oks++; if (getenv('V')) echo "  ✓ $msg\n"; } else { $fails++; echo "  ✗ $msg\n"; } }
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
$today  = date('Y-m-d');

// ═════ úklid: servery, dočasné soubory, scratch DB — i při pádu uprostřed ═════
$PID  = getmypid();
$SCR  = 'appek_t652v_' . $PID;   // scratch dodavatel
$SCRC = 'appek_t652c_' . $PID;   // scratch klient
$TMP  = rtrim(sys_get_temp_dir(), '/') . '/appek-t652-' . $PID;
@mkdir($TMP, 0700, true);
$SERVERS = []; $DBSRV = [];   // spuštěné php -S; [PDO serveru, scratch DB]
register_shutdown_function(function () use ($TMP) {
    global $SERVERS, $DBSRV;
    foreach ($SERVERS as $p) { @proc_terminate($p); @proc_close($p); }
    exec('rm -rf ' . escapeshellarg($TMP));
    if (getenv('KEEP_T652')) { echo 'KEEP_T652: scratch DB ponechány: ' . implode(', ', array_column($DBSRV, 1)) . "\n"; return; }
    foreach ($DBSRV as [$s, $db]) { try { $s->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable $e) {} }
});
/** prázdná kopie struktury DB (jen tabulky, bez dat); smí jen do appek_t652?_<pid> */
function clone_schema(PDO $srv, string $from, string $to): int {
    global $DBSRV;
    if (!preg_match('/^appek_t652[vc]_\d+$/', $to) || $to === $from) throw new RuntimeException("scratch DB musí být appek_t652?_<pid>: $to");
    $srv->exec("DROP DATABASE IF EXISTS `$to`");
    $srv->exec("CREATE DATABASE `$to` CHARACTER SET utf8mb4");
    $DBSRV[] = [$srv, $to];
    $n = 0;
    foreach ($srv->query("SHOW FULL TABLES FROM `$from` WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $t) {
        $srv->exec("CREATE TABLE `$to`.`{$t[0]}` LIKE `$from`.`{$t[0]}`");
        $n++;
    }
    return $n;
}

// ═════ A) lokální adresa: klient ↔ dodavatel ═════
section('A) lokální adresa: klient ↔ dodavatel (L5/L8)');
foreach (['vendor_hb_expires($licenseRow)', 'vendor_hb_is_dev_host(string $host): bool', 'vendor_hb_ip_is_local(string $ip): bool',
          'vendor_hb_url_host(string $installUrl, string $installHost): string',
          'vendor_hb_dev_reply(PDO $pdo, string $key, array $hb): array'] as $sig) {
    $f = fn_src($hbSrc, $sig);
    ok($f !== '', "vendor/heartbeat.php: $sig nalezena");
    if ($f !== '') eval($f);
}
foreach (['license_host_is_local(string $host): bool', 'license_ip_is_local(string $ip): bool'] as $sig) {
    $f = fn_src($enfSrc, $sig);
    ok($f !== '', "api/_license_enforce.php: $sig nalezena");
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
    // v3.0.655 (L8): název bez tečky, .home.arpa, .internal, CGNAT 100.64/10, link-local 169.254/16, IPv6 ULA fc00::/7 + fe80::/10
    'local' => true, 'mylan' => true, 'kasa' => true, 'pokladna-pc' => true, 'pokladna-pc:8080' => true,
    'kasa.home.arpa' => true, 'kasa.internal' => true, '100.64.0.1' => true, '100.127.255.254' => true, '169.254.10.20' => true,
    '[fe80::1]' => true, '[fd12:3456::1]' => true, '[fc00::5]:8443' => true,
    '172.15.0.1' => false, '172.32.0.1' => false, '192.169.0.1' => false, '11.0.0.1' => false, 'demo.appek.cz' => false,
    'appek.cz' => false, 'pekarna-test.example' => false, 'localhost.example.com' => false, 'shop.cz:8443' => false,
    // v3.0.655 (L5): veřejné jméno, které jen ZAČÍNÁ jako privátní IP, není LAN; hranice rozsahů
    '10.pekarna.cz' => false, '192.168.1.10.sslip.io' => false, '127.0.0.1.nip.io' => false, '172.16.shop.cz' => false,
    '100.63.255.255' => false, '100.128.0.1' => false, '169.255.0.1' => false, '[2001:db8::1]' => false, '[fec0::1]' => false,
];
foreach ($hosts as $h => $want) {
    $_SERVER['HTTP_HOST'] = $h;
    $client = t_client_dev();
    // stejná cesta jako naživo: klient pošle install_url + install_host, dodavatel host normalizuje a ověří proti URL
    $sent = preg_replace('/^www\./', '', strtolower($h));
    $norm = preg_replace('/[^a-z0-9\.\-:]/', '', preg_replace('/^www\./', '', strtolower(trim($sent))));
    $urlHost = vendor_hb_url_host("http://$h", $norm);
    $vendor = vendor_hb_is_dev_host($urlHost);
    ok($client === $want && $vendor === $want && $urlHost !== '',
       "$h → klient " . var_export($client, true) . ', dodavatel ' . var_export($vendor, true) . " (URL host '$urlHost', čekám " . var_export($want, true) . ')');
}
unset($_SERVER['HTTP_HOST']);
ok(vendor_hb_url_host('https://pekarna-test.example', '192.168.1.95') === '' && vendor_hb_url_host('http://192.168.1.95', 'pekarna-test.example') === ''
   && vendor_hb_url_host('ftp://192.168.1.95', '192.168.1.95') === '' && vendor_hb_url_host('192.168.1.95', '192.168.1.95') === '',
   'L7: install_url nesedí s install_host / není http(s) → dev větev se nepoužije');
ok(vendor_hb_is_dev_host('') === false, 'dodavatel: prázdná adresa není lokální');

// ═════ scratch DB dodavatele ═════
if (in_array(VENDOR_DB_NAME, [$SCR, $SCRC], true)) { echo "STOP: scratch DB = vendor DB\n"; exit(2); }
$opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$srv = new PDO('mysql:host=' . VENDOR_DB_HOST . ';port=' . (int) VENDOR_DB_PORT . ';charset=utf8mb4', VENDOR_DB_USER, VENDOR_DB_PASS, $opt);
clone_schema($srv, VENDOR_DB_NAME, $SCR);
$pdo = new PDO('mysql:host=' . VENDOR_DB_HOST . ';port=' . (int) VENDOR_DB_PORT . ";dbname=$SCR;charset=utf8mb4", VENDOR_DB_USER, VENDOR_DB_PASS, $opt);
$pdo->exec("SET time_zone = '" . date('P') . "'");
vendor_ensure_pirate_columns($pdo);   // runtime migrace jako vendor_db() naživo (v3.0.655: sloupce dev_*)
$vcols = $pdo->query('SHOW COLUMNS FROM vendor_licenses')->fetchAll(PDO::FETCH_COLUMN);
ok(!array_diff(['dev_first_seen_at', 'dev_last_seen_at', 'dev_last_seen_host', 'dev_last_seen_version'], $vcols), 'runtime migrace dodavatele: sloupce dev_* (v3.0.655)');

function lic(PDO $pdo, int $id): array { $s = $pdo->prepare('SELECT * FROM vendor_licenses WHERE id = :id'); $s->execute(['id' => $id]); return $s->fetch() ?: []; }
/** sloupce vazby licence na instalaci (otisk, doména, počítadla, zámek) — dev heartbeat na ně nesmí sáhnout */
function binding(array $row): array {
    return array_intersect_key($row, array_flip(['install_fingerprint', 'fingerprint_first_seen', 'install_url', 'last_seen_at', 'last_seen_host',
        'last_seen_version', 'heartbeat_count', 'mismatch_count', 'lock_state', 'lock_until', 'status', 'expires_at', 'updated_at']));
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
$hbMeta = ['install_url' => 'http://192.168.1.95', 'install_host' => '192.168.1.95', 'app_version' => '3.0.655', 'php_version' => PHP_VERSION, 'ip' => '127.0.0.1'];
$B1 = mklic($pdo, ['free_package' => 'restaurace', 'install_fingerprint' => str_repeat('a', 64),
                   'install_url' => 'https://pekarna-test.example', 'last_seen_host' => 'pekarna-test.example']);
$r = vendor_hb_dev_reply($pdo, $B1['license_key'], $hbMeta);
ok($r['status'] === 'ok' && $r['dev'] === 1 && $r['license_status'] === 'active' && $r['revoked'] === 0, 'licence navždy → ok, dev, active, neodvolaná');
ok(array_key_exists('expires_at', $r) && $r['expires_at'] === '', 'licence navždy → expires_at "" (ne null — staré klienty by si nechaly datum)');
ok($r['rental'] === 0 && $r['free_package'] === 'restaurace', 'rental 0 + balíček zdarma');
ok(binding(lic($pdo, $B1['id'])) === binding($B1), 'vazba licence beze změny (otisk, doména, last_seen, počítadla, updated_at)');
$row = lic($pdo, $B1['id']);
ok(($r['dev_first_seen'] ?? null) === $today && substr((string) $row['dev_first_seen_at'], 0, 10) === $today
   && $row['dev_last_seen_host'] === '192.168.1.95' && $row['dev_last_seen_version'] === '3.0.655',
   'L1/L7: první + poslední kontakt z LAN ve vlastních sloupcích dev_*, dev_first_seen v odpovědi');
ok(cnt($pdo, "SELECT COUNT(*) FROM vendor_license_heartbeats WHERE license_id = {$B1['id']} AND install_host = '192.168.1.95'") === 1, 'záznam heartbeatu s LAN adresou');
$pdo->exec("UPDATE vendor_licenses SET dev_first_seen_at = '2026-01-15 10:00:00' WHERE id = {$B1['id']}");
$r = vendor_hb_dev_reply($pdo, $B1['license_key'], $hbMeta);
ok(cnt($pdo, "SELECT COUNT(*) FROM vendor_license_heartbeats WHERE license_id = {$B1['id']} AND install_host = '192.168.1.95'") === 1,
   'L7: další heartbeat ze stejné adresy týž den → týž řádek (upsert, ne nový)');
ok(($r['dev_first_seen'] ?? null) === '2026-01-15', 'L1: první kontakt se nepřepisuje');
for ($i = 1; $i <= 25; $i++) {
    vendor_hb_dev_reply($pdo, $B1['license_key'], ['install_url' => "http://kasa$i.local", 'install_host' => "kasa$i.local"] + $hbMeta);
}
ok(cnt($pdo, "SELECT COUNT(*) FROM vendor_license_heartbeats WHERE license_id = {$B1['id']} AND seen_at >= CURDATE()") === 20,
   'L7: max 20 adres na licenci za den (dřív bez limitu)');
$pdo->exec("INSERT INTO vendor_license_heartbeats (license_id, license_key, install_url, install_host, app_version, php_version, ip, seen_at)
            VALUES ({$B1['id']}, 'x', 'http://stara.local', 'stara.local', '3.0.600', '8.2', '127.0.0.1', DATE_SUB(NOW(), INTERVAL 40 DAY))");
vendor_hb_dev_reply($pdo, $B1['license_key'], $hbMeta);
ok(cnt($pdo, 'SELECT COUNT(*) FROM vendor_license_heartbeats WHERE seen_at < DATE_SUB(NOW(), INTERVAL 30 DAY)') === 0, 'L7: 30denní úklid záznamů i na dev cestě');

$expired = date('Y-m-d', strtotime('-20 days'));
$B2 = mklic($pdo, ['rental' => 1, 'expires_at' => $expired, 'status' => 'expired']);
$r = vendor_hb_dev_reply($pdo, $B2['license_key'], $hbMeta);
ok($r['expires_at'] === $expired && $r['rental'] === 1 && $r['license_status'] === 'expired' && ($r['dev_first_seen'] ?? null) === $today,
   'vypršelý pronájem → datum + rental 1 + první kontakt dnes (klient: grace od dneška, L1)');

$B3 = mklic($pdo, ['status' => 'revoked', 'expires_at' => '2027-01-01']);
$r = vendor_hb_dev_reply($pdo, $B3['license_key'], $hbMeta);
ok($r['status'] === 'ok' && $r['license_status'] === 'revoked' && $r['revoked'] === 1 && $r['reason'] === 'revoked' && $r['expires_at'] === '2027-01-01',
   'L4: odvolaná (status revoked) → revoked 1 + důvod + datum (klient vypne placené balíčky, nezamyká)');
$B3b = mklic($pdo, ['lock_state' => 'locked', 'mismatch_count' => 3]);
$r = vendor_hb_dev_reply($pdo, $B3b['license_key'], $hbMeta);
ok($r['status'] === 'ok' && $r['revoked'] === 0 && $r['reason'] === null, 'L4: lock_state locked (3 neshody otisku) NENÍ odvolání → revoked 0');

$B4 = mklic($pdo, []);
$old4 = license_generate_with_packages(['restaurace']);
history($pdo, $B4['id'], $old4, 5);
$r = vendor_hb_dev_reply($pdo, $old4, $hbMeta);
ok($r['status'] === 'superseded' && $r['reason'] === 'key_superseded' && $r['expires_at'] === '', 'starý klíč po reissue (5 dní) → výzva k novému klíči + platnost');
$old5 = license_generate_with_packages(['restaurace']);
history($pdo, $B4['id'], $old5, 40);
$r = vendor_hb_dev_reply($pdo, $old5, $hbMeta);
ok($r['status'] === 'superseded' && $r['reason'] === 'key_superseded' && array_key_exists('expires_at', $r),
   'L3: starý klíč 40 dní po reissue → na LAN pořád výzva k novému klíči + platnost (dřív unknown_key)');
$old5b = license_generate_with_packages(['restaurace']);
history($pdo, $B4['id'], $old5b, 400);
ok(vendor_hb_dev_reply($pdo, $old5b, $hbMeta)['status'] === 'superseded', 'L3: … i po 400 dnech');
$B6 = mklic($pdo, ['status' => 'revoked']);
$old6 = license_generate_with_packages(['restaurace']);
history($pdo, $B6['id'], $old6, 2);
$r = vendor_hb_dev_reply($pdo, $old6, $hbMeta);
ok($r['status'] === 'ok' && $r['license_status'] === 'revoked' && $r['revoked'] === 1, 'starý klíč odvolané licence → žádná výzva k novému klíči, revoked 1');

$r = vendor_hb_dev_reply($pdo, license_generate_with_packages(['restaurace']), $hbMeta);
ok($r['reason'] === 'unknown_key' && !array_key_exists('expires_at', $r) && !array_key_exists('revoked', $r) && $r['status'] === 'ok',
   'neznámý platný klíč → ok, BEZ expires_at a revoked (klient si nechá, co měl)');
$r = vendor_hb_dev_reply($pdo, 'APPEK-XXXX-YYYY', $hbMeta);
ok($r['reason'] === 'invalid_format' && !array_key_exists('expires_at', $r), 'neplatný klíč → BEZ expires_at');
$r = vendor_hb_dev_reply($pdo, '', $hbMeta);
ok($r['reason'] === 'no_key' && !array_key_exists('expires_at', $r), 'bez klíče → BEZ expires_at');
ok(cnt($pdo, 'SELECT COUNT(*) FROM vendor_pirate_installs') === 0, 'žádný záznam mezi piráty');

// ═════ dočasné servery ═════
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
    $e = getenv();
    unset($e['APPEK_HEARTBEAT_DISABLED']);   // L9 vypínač jen tam, kde ho test výslovně chce
    $SERVERS[] = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                           $pipes, null, array_merge($e, $env));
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
                                                'app_version' => '3.0.655', 'php_version' => PHP_VERSION, 'dev' => 1];
$normalPayload = fn(string $key, string $host, string $fp) => ['license_key' => $key, 'install_url' => "https://$host", 'install_host' => $host,
                                                              'app_version' => '3.0.413', 'php_version' => PHP_VERSION, 'install_fingerprint' => $fp];

$C1 = mklic($pdo, ['free_package' => 'cukrarna', 'install_fingerprint' => str_repeat('b', 64),
                   'install_url' => 'https://pekarna-test.example', 'last_seen_host' => 'pekarna-test.example']);
$pir0 = cnt($pdo, 'SELECT COUNT(*) FROM vendor_pirate_installs');
$r = http_json($vhUrl, $devPayload($C1['license_key'], '192.168.1.95'));
ok($r['code'] === 200 && ($r['json']['dev'] ?? null) === 1 && ($r['json']['expires_at'] ?? null) === ''
   && ($r['json']['free_package'] ?? null) === 'cukrarna' && ($r['json']['revoked'] ?? null) === 0, 'HEAD + dev z LAN → jen platnost: ' . $r['raw']);
ok(binding(lic($pdo, $C1['id'])) === binding($C1), 'HEAD + dev: vazba licence beze změny (otisk, doména, last_seen, počítadla)');
ok(cnt($pdo, 'SELECT COUNT(*) FROM vendor_pirate_installs') === $pir0, 'HEAD + dev: žádný záznam mezi piráty');
$lanEmails = 0;
try { $lanEmails = cnt($pdo, "SELECT COUNT(*) FROM vendor_install_emails WHERE install_url LIKE 'http://192.168.%'"); } catch (Throwable $e) {}
ok($lanEmails === 0, 'HEAD + dev: žádné e-maily instalace s LAN adresou (resolve mobilní appky)');
foreach (['localhost:8899', '[::1]:8080', 'pekarna.local', 'kasa', '[fd12:3456::1]'] as $h) {
    $r = http_json($vhUrl, $devPayload($C1['license_key'], $h));
    ok(($r['json']['dev'] ?? null) === 1, "HEAD + dev z $h → dev větev");
}
$r = http_json($vhUrl, $devPayload($C1['license_key'], 'pekarna-test.example'));
ok(!array_key_exists('dev', $r['json']) && ($r['json']['status'] ?? '') === 'ok', 'příznak dev z VEŘEJNÉ adresy → plná kontrola (bez dev větve)');
$r = http_json($vhUrl, $devPayload($C1['license_key'], '10.pekarna.cz'));
ok(!array_key_exists('dev', $r['json']), 'L5: příznak dev z 10.pekarna.cz (veřejné jméno) → plná kontrola');
$C2 = mklic($pdo, []);
$r1 = http_json($vhUrl, ['install_url' => 'https://pekarna-test.example'] + $devPayload($C2['license_key'], '192.168.1.95'));
$r2 = http_json($vhUrl, ['install_url' => 'http://192.168.1.95'] + $devPayload($C2['license_key'], 'pekarna-test.example'));
ok(!array_key_exists('dev', $r1['json']) && !array_key_exists('dev', $r2['json']) && lic($pdo, $C2['id'])['dev_last_seen_at'] === null,
   'L7: dev, ale install_url nesedí s install_host → plná kontrola, žádný LAN záznam: ' . $r1['raw'] . ' | ' . $r2['raw']);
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
section('D) klient api/license_heartbeat.php naživo (HEAD + git tagy, scratch klientská DB)');
$cfg = (string) @file_get_contents("$repo/api/config.local.php");
$cc = function (string $name) use ($cfg) {
    return preg_match("/define\(\s*'$name'\s*,\s*(?:'([^']*)'|(\d+))\s*\)/", $cfg, $m) ? ((($m[2] ?? '') !== '') ? $m[2] : $m[1]) : null;
};
$cdb = ['host' => $cc('DB_HOST') ?? '127.0.0.1', 'port' => (int) ($cc('DB_PORT') ?? 3306), 'name' => (string) $cc('DB_NAME'),
        'user' => $cc('DB_USER') ?? 'root', 'pass' => $cc('DB_PASS') ?? ''];
if ($cdb['name'] === '' || in_array($cdb['name'], [$SCR, $SCRC], true)) { echo "STOP: api/config.local.php bez DB_NAME\n"; exit(2); }
$srvC = new PDO("mysql:host={$cdb['host']};port={$cdb['port']};charset=utf8mb4", $cdb['user'], $cdb['pass'], $opt);
$nT = clone_schema($srvC, $cdb['name'], $SCRC);
ok($nT > 10, "L10: scratch klientská DB $SCRC — $nT tabulek (struktura z {$cdb['name']}, bez dat)");
$ins = $srvC->prepare("INSERT INTO `$SCRC`.admin_users (id, email, jmeno, heslo_hash, role, aktivni, pos_only) VALUES (:id, :em, :jm, '', :role, 1, :po)");
$ins->execute(['id' => 1, 'em' => 't652-admin@example.invalid', 'jm' => 'T652', 'role' => 'admin', 'po' => 0]);
$ins->execute(['id' => 2, 'em' => 't652-kasa@example.invalid', 'jm' => 'Kasa', 'role' => 'prodavac', 'po' => 1]);

$CL = "$TMP/client";
@mkdir("$CL/api", 0700, true);
exec('rsync -a --exclude zalohy --exclude .license-state.json --exclude .pirate-flag --exclude .heartbeat-last --exclude .installed '
     . '--exclude .mail-sink --exclude config.local.php ' . escapeshellarg("$repo/api/") . ' ' . escapeshellarg("$CL/api/"), $o, $rc);
ok($rc === 0, 'kopie api/');
$Kc = license_generate_with_packages(['restaurace', 'cukrarna']);
$cfg2 = preg_replace("/define\(\s*'APP_LICENSE_KEY'\s*,\s*'[^']*'\s*\)/", "define('APP_LICENSE_KEY', '$Kc')", $cfg, 1, $n1);
$cfg2 = preg_replace("/define\(\s*'DB_NAME'\s*,\s*'[^']*'\s*\)/", "define('DB_NAME', '$SCRC')", $cfg2, 1, $n2);
// L9: lokální config má heartbeat vypnutý — test ho potřebuje zapnutý (dodavatel je tu scratch na 127.0.0.1)
$cfg2 = preg_replace('/^.*APPEK_HEARTBEAT_DISABLED.*$\n?/m', '', $cfg2);
if ($n1 !== 1 || $n2 !== 1) { ok(false, "api/config.local.php: APP_LICENSE_KEY ($n1) / DB_NAME ($n2) nenalezen"); echo "\n❌ CHYBY — $oks prošlo, $fails selhalo\n"; exit(1); }
file_put_contents("$CL/api/config.local.php", $cfg2);
@mkdir("$TMP/sess", 0700);
$SID = bin2hex(random_bytes(16));
file_put_contents("$TMP/sess/sess_$SID", 'admin_id|i:1;admin_jmeno|s:4:"T652";admin_role|s:5:"admin";');
$SIDPOS = bin2hex(random_bytes(16));   // pokladní účet (PIN, pos_only) — L2
file_put_contents("$TMP/sess/sess_$SIDPOS", 'admin_id|i:2;admin_jmeno|s:4:"Kasa";admin_role|s:8:"prodavac";pos_only_user|i:1;');
file_put_contents("$TMP/vendor_url.txt", $vhUrl);
file_put_contents("$TMP/prepend.php", "<?php\ndefine('APPEK_VENDOR_HEARTBEAT_URL', trim((string) @file_get_contents("
    . var_export("$TMP/vendor_url.txt", true) . ")));\n");
file_put_contents("$CL/api/_t652_probe.php", "<?php require __DIR__ . '/config.php'; header('Content-Type: application/json');\n"
    . "echo json_encode(['url' => defined('APPEK_VENDOR_HEARTBEAT_URL') ? APPEK_VENDOR_HEARTBEAT_URL : null, 'db' => defined('DB_NAME') ? DB_NAME : null,\n"
    . "  'off' => defined('APPEK_HEARTBEAT_DISABLED') || getenv('APPEK_HEARTBEAT_DISABLED') !== false]);\n");
$CINI = ['session.save_path' => "$TMP/sess", 'session.serialize_handler' => 'php', 'session.use_strict_mode' => '0', 'auto_prepend_file' => "$TMP/prepend.php"];
$CP = serve($CL, $CINI);
$probe = http_json("http://127.0.0.1:$CP/api/_t652_probe.php", null);
$safe = is_string($probe['json']['url'] ?? null) && str_starts_with($probe['json']['url'], 'http://127.0.0.1:') && ($probe['json']['db'] ?? null) === $SCRC;
ok($safe, 'POJISTKA: klient volá jen lokálního dodavatele a píše jen do scratch DB: ' . $probe['raw']);
ok(($probe['json']['off'] ?? null) === false, 'klient pro test: vypínač heartbeatu není nastaven');
if (!$safe) { echo "STOP: klient by mohl volat ostrého dodavatele nebo sahat na lokální DB\n"; exit(2); }

$STATE = "$CL/api/.license-state.json";
function client_use(string $tag): void {
    global $CL;
    foreach (['license_heartbeat.php', '_license_enforce.php'] as $f) {
        $src = git_file($tag, "api/$f");
        if ($src === '') throw new RuntimeException("$tag: api/$f nenalezen");
        file_put_contents("$CL/api/$f", $src);
    }
}
function hb(string $host, ?string $sid = null, ?int $port = null): array {
    global $CP, $SID;
    return http_json('http://127.0.0.1:' . ($port ?? $CP) . '/api/license_heartbeat.php', [], ["Host: $host", 'Cookie: APPEKSID=' . ($sid ?? $SID)]);
}
function st_write(array $s, ?int $lastCheck = null): void {
    global $STATE;
    $s['last_check'] = $lastCheck ?? time();
    $c = $s; unset($c['_checksum']);
    $s['_checksum'] = hash_hmac('sha256', json_encode($c, JSON_UNESCAPED_UNICODE), LICENSE_SALT);
    file_put_contents($STATE, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
function st_read(): array { global $STATE; $d = json_decode((string) @file_get_contents($STATE), true); return is_array($d) ? $d : []; }
/** posune čas posledního ověření (throttle ne-admin ověření = 60 s) */
function st_age(int $secs): void { $s = st_read(); unset($s['_checksum']); st_write($s, time() - $secs); }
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
$r = hb('localhost:8899');
$s = st_read();
$lr = lic($pdo, $LC['id']);
ok(($r['json']['dev'] ?? null) === true && ($r['json']['status'] ?? '') === 'ok' && ($lr['dev_last_seen_host'] ?? '') === 'localhost:8899',
   'HEAD na localhostu: heartbeat jde (dev), dodavatel zapsal kontakt z LAN: ' . $r['raw']);
ok(array_key_exists('valid_until', $s) && $s['valid_until'] === null && st_signed($s), 'HEAD: staré datum smazáno, stav podepsaný (klient ho přijme)');
ok(validity('HEAD', $s)['packages_active'] === true, 'HEAD: balíčky zase běží');
ok(substr((string) $lr['dev_first_seen_at'], 0, 10) === $today && ($s['grace_from'] ?? null) === $today,
   'L1: první kontakt z LAN = dnes, uložen u dodavatele i v klientském stavu (grace_from)');
ok(is_file("$CL/api/.heartbeat-last"), 'HEAD: zapsán čas posledního heartbeatu');

// ── D2 pronájem na LAN
$fp413 = lic($pdo, $LC['id'])['install_fingerprint'];
$pdo->exec("UPDATE vendor_licenses SET rental = 1, expires_at = '$expired', status = 'expired' WHERE id = {$LC['id']}");
client_use('v3.0.652');
$r = hb('192.168.1.95');
ok(($r['json']['full_lock'] ?? null) === true, 'v3.0.652: první LAN kontakt s pronájmem 20 dní po datu → zamčeno HNED, bez varování (opravovaná chyba L1)');
client_use('HEAD');
$r = hb('192.168.1.95');
$s = st_read();
$v = validity('HEAD', $s);
ok(($r['json']['full_lock'] ?? null) === false && $v['expiry_state'] === 'grace' && ($s['grace_from'] ?? null) === $today
   && in_array((int) $v['days_left'], [LICENSE_GRACE_DAYS, LICENSE_GRACE_DAYS + 1], true),
   'L1 HEAD: týž pronájem, první kontakt z LAN dnes → grace 14 dní od dneška, kasa běží (dní: ' . $v['days_left'] . '): ' . $r['raw']);
ok((int) ($s['rental'] ?? 0) === 1 && ($s['valid_until'] ?? null) === $expired, 'stav: rental 1 + datum');
$hbRow = $pdo->query("SELECT * FROM vendor_license_heartbeats WHERE license_id = {$LC['id']} AND install_host = '192.168.1.95' ORDER BY id DESC LIMIT 1")->fetch();
ok(($hbRow['install_host'] ?? '') === '192.168.1.95' && $hbRow['customer_orders_count'] === null && $hbRow['customer_b2b_count'] === null,
   'z LAN odešel jen klíč, adresa a verze (žádné počty)');
ok(lic($pdo, $LC['id'])['install_fingerprint'] === $fp413, 'dev heartbeat nezměnil vazbu licence na otisk');
$pdo->exec("UPDATE vendor_licenses SET dev_first_seen_at = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
$s = st_read();
ok(($r['json']['full_lock'] ?? null) === true && validity('HEAD', $s)['full_lock'] === true && ($s['grace_from'] ?? '') === date('Y-m-d', strtotime('-30 days')),
   'LAN pronájem 20 dní po datu, první kontakt před 30 dny → grace pryč, celá appka zamčená: ' . $r['raw']);
$inGrace = date('Y-m-d', strtotime('-5 days'));
$pdo->exec("UPDATE vendor_licenses SET expires_at = '$inGrace' WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
ok(($r['json']['full_lock'] ?? null) === false && validity('HEAD', st_read())['expiry_state'] === 'grace', 'LAN pronájem 5 dní po vypršení → ještě grace, běží');
$pdo->exec("UPDATE vendor_licenses SET expires_at = '$expired', status = 'expired' WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
ok(($r['json']['full_lock'] ?? null) === true, 'zase po grace → zamčeno');
// L2: pokladna (PIN účet) dostane 402 s license_lock → v pokladně spustí ověření; po zaplacení ji odemkne sama
$pos = fn() => http_json("http://127.0.0.1:$CP/api/admin_pos.php?action=open_ucty", null, ['Host: 192.168.1.95', "Cookie: APPEKSID=$SIDPOS"]);
$p = $pos();
ok($p['code'] === 402 && ($p['json']['license_lock'] ?? '') === 'rental', 'L2: zamčená LAN kasa → POS požadavek 402 + license_lock (spouštěč ověření v pokladně): ' . $p['raw']);
$paid = date('Y-m-d', strtotime('+30 days'));
$pdo->exec("UPDATE vendor_licenses SET expires_at = '$paid', status = 'active' WHERE id = {$LC['id']}");
st_age(30);
$r = hb('192.168.1.95', $SIDPOS);
ok(($r['json']['status'] ?? '') === 'throttled' && ($r['json']['full_lock'] ?? null) === true, 'L2: POS účet do 60 s od posledního ověření → throttled, stav pořád zamčený: ' . $r['raw']);
st_age(120);
$r = hb('192.168.1.95', $SIDPOS);
ok(($r['json']['status'] ?? '') === 'ok' && ($r['json']['full_lock'] ?? null) === false && (st_read()['valid_until'] ?? '') === $paid,
   'L2: POS účet v zámku smí ověřit licenci → po zaplacení se LAN kasa odemkne sama: ' . $r['raw']);
$p = $pos();
ok(!array_key_exists('license_lock', $p['json']), "L2: zopakovaný POS požadavek už licence nezamyká (HTTP {$p['code']})");

// ── D3 odvolání (L4) + dev host nepřepíše tvrdý zámek ani pirátský příznak z veřejné kontroly (L6)
$pdo->exec("UPDATE vendor_licenses SET rental = 0, expires_at = NULL, status = 'revoked' WHERE id = {$LC['id']}");
st_write(['state' => 'locked', 'reason' => 'key_reuse', 'hard' => 1, 'lock_until' => null, 'valid_until' => $paid, 'rental' => 1, 'grace_from' => $today]);
file_put_contents("$CL/api/.pirate-flag", '{"reason":"key_reuse"}');
$r = hb('192.168.1.95');
$s = st_read();
$v = validity('HEAD', $s);
ok(($r['json']['status'] ?? '') === 'ok' && ($r['json']['enforce_ok'] ?? null) === true && ($r['json']['full_lock'] ?? null) === false,
   'odvolaná licence LAN nezamkne: ' . $r['raw']);
ok((int) ($s['revoked'] ?? 0) === 1 && $v['revoked'] === true && $v['packages_active'] === false && $v['full_lock'] === false,
   'L4: odvolání → placené balíčky vypnuté, core a POS jedou (žádný zámek)');
ok(($s['state'] ?? '') === 'locked' && (int) ($s['hard'] ?? 0) === 1 && ($s['reason'] ?? '') === 'key_reuse' && file_exists("$CL/api/.pirate-flag") && st_signed($s),
   'L6: dev host zapsal jen platnost — tvrdý zámek, důvod i pirátský příznak (z veřejné kontroly) zůstaly');
ok(array_key_exists('valid_until', $s) && $s['valid_until'] === null && (int) ($s['rental'] ?? 1) === 0, '… a platnost se převzala (navždy, bez pronájmu)');
@unlink("$CL/api/.pirate-flag");   // úklid pro D4/D6
$pdo->exec("UPDATE vendor_licenses SET status = 'active' WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
ok((int) (st_read()['revoked'] ?? 1) === 0 && validity('HEAD', st_read())['packages_active'] === true, 'L4: po zrušení odvolání se placené balíčky zase zapnou');

// ── D4 reissue: starý klíč → výzva k novému klíči i na LAN (L3: i po 30 dnech, unknown_key ji nesmaže)
$newKey = license_generate_with_packages(['restaurace', 'cukrarna', 'lahudky']);
$pdo->prepare("UPDATE vendor_licenses SET status = 'active', license_key = :k WHERE id = :id")->execute(['k' => $newKey, 'id' => $LC['id']]);
history($pdo, $LC['id'], $Kc, 1);
$r = hb('192.168.1.95');
ok(($r['json']['status'] ?? '') === 'superseded' && (int) (st_read()['key_superseded'] ?? 0) === 1 && ($r['json']['key_superseded'] ?? null) === true,
   'reissue → výzva k novému klíči i na LAN');
$ps = http_json("http://127.0.0.1:$CP/api/admin_pirate_status.php", null, ['Host: 192.168.1.95', "Cookie: APPEKSID=$SID"]);
ok(($ps['json']['key_superseded'] ?? null) === true && ($ps['json']['pirate_flag'] ?? null) === false && !empty($ps['json']['last_heartbeat']),
   'admin_pirate_status na LAN: výzva k novému klíči + čas heartbeatu, žádný pirát: ' . $ps['raw']);
$pdo->prepare('UPDATE vendor_license_key_history SET superseded_at = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE license_key = :k')->execute(['k' => $Kc]);
$pdo->exec("UPDATE vendor_licenses SET rental = 1, expires_at = '$paid' WHERE id = {$LC['id']}");
$r = hb('192.168.1.95');
$s = st_read();
ok(($r['json']['status'] ?? '') === 'superseded' && (int) ($s['key_superseded'] ?? 0) === 1 && ($s['valid_until'] ?? '') === $paid,
   'L3: starý klíč 40 dní po reissue → pořád výzva k novému klíči a datum se dál aktualizuje: ' . $r['raw']);
$pdo->prepare('DELETE FROM vendor_license_key_history WHERE license_key = :k')->execute(['k' => $Kc]);
$r = hb('192.168.1.95');
ok(($r['json']['reason'] ?? '') === 'unknown_key' && (int) (st_read()['key_superseded'] ?? 0) === 1 && ($r['json']['key_superseded'] ?? null) === true,
   'L3: neznámý klíč nesmaže výzvu k novému klíči z předchozího stavu: ' . $r['raw']);

// ── D5 neznámý klíč: nic se nemění
st_write(['state' => 'active', 'reason' => null, 'hard' => 0, 'lock_until' => null, 'valid_until' => '2030-01-31', 'rental' => 0]);
$r = hb('192.168.1.95');
$s = st_read();
ok(($r['json']['status'] ?? '') === 'ok' && ($s['valid_until'] ?? null) === '2030-01-31' && ($r['json']['enforce_ok'] ?? null) === true
   && (int) ($s['key_superseded'] ?? 0) === 0,
   'neznámý klíč na LAN → nic se nemění (datum zůstane, žádný zámek, žádná výzva)');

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

// ── D8 vypínač APPEK_HEARTBEAT_DISABLED (L9): lokální vývoj / testy nevolají dodavatele
file_put_contents("$CL/api/config.local.php", $cfg2 . "\ndefined('APPEK_HEARTBEAT_DISABLED') || define('APPEK_HEARTBEAT_DISABLED', true);\n");
$pdo->exec("UPDATE vendor_licenses SET dev_last_seen_host = 't652-znacka' WHERE id = {$LC['id']}");
$s0 = st_read();
$r1 = hb('192.168.1.95');
$r2 = hb('localhost:8899');
ok(($r1['json']['status'] ?? '') === 'disabled' && ($r2['json']['status'] ?? '') === 'disabled' && lic($pdo, $LC['id'])['dev_last_seen_host'] === 't652-znacka'
   && st_read() == $s0, 'L9: konstanta v config.local.php → LAN i localhost bez kontaktu s dodavatelem, stav beze změny: ' . $r1['raw']);
$ls0 = lic($pdo, $LC['id'])['last_seen_at'];
sleep(1);
$r = hb('pekarna-test.example');
ok(($r['json']['status'] ?? '') === 'ok' && ($r['json']['dev'] ?? null) === false && lic($pdo, $LC['id'])['last_seen_at'] !== $ls0,
   'L9: veřejná adresa vypínač ignoruje (produkce se dodavateli hlásí vždy)');
file_put_contents("$CL/api/config.local.php", $cfg2);
$CPoff = serve($CL, $CINI, ['APPEK_HEARTBEAT_DISABLED' => '1']);
$r = hb('192.168.1.95', null, $CPoff);
ok(($r['json']['status'] ?? '') === 'disabled' && lic($pdo, $LC['id'])['dev_last_seen_host'] === 't652-znacka',
   'L9: proměnná prostředí APPEK_HEARTBEAT_DISABLED=1 (php -S) → vypnuto');
$r = hb('192.168.1.95');
ok(($r['json']['status'] ?? '') === 'ok' && lic($pdo, $LC['id'])['dev_last_seen_host'] === '192.168.1.95', 'L9: bez vypínače zase normálně (dev)');

// ═════ E) zámek session při pomalém dodavateli ═════
section('E) pomalý / nedostupný dodavatel neblokuje admina');
@mkdir("$TMP/slow", 0700);
file_put_contents("$TMP/slow/heartbeat.php", "<?php sleep(3); header('Content-Type: application/json');\n"
    . "echo json_encode(['status' => 'ok', 'dev' => 1, 'license_status' => 'unknown']);\n");
$slowUrl = 'http://127.0.0.1:' . serve("$TMP/slow") . '/heartbeat.php';
// klient s více workery (jinak php -S obsluhuje požadavky po jednom a souběh nejde ověřit)
$CP2 = serve($CL, $CINI, ['PHP_CLI_SERVER_WORKERS' => '4']);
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

echo "\n" . ($fails === 0 ? "✅ OK" : "❌ CHYBY") . " — $oks prošlo, $fails selhalo  (scratch DB $SCR + $SCRC se teď smažou"
   . (getenv('KEEP_T652') ? ' — KEEP_T652: ne' : '') . ")\n";
exit($fails === 0 ? 0 : 1);
