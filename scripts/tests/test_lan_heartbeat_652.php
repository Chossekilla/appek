<?php
/**
 * CLI test v3.0.652 + v3.0.655 + v3.0.657 + v3.0.660 + v3.0.666 + v3.0.668 (LOKÁLNĚ, nikdy na produkci):  php scripts/tests/test_lan_heartbeat_652.php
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
 *   F) v3.0.657: brána obou pokladen (admin/pos.php, pos/index.php — H4): licence vypnula pokladnu → server ověří
 *      u dodavatele a ukáže zámkovou stránku (402, druhy jako overlay v pos.js); po zaplacení odemkne JEDEN reload
 *      (bez session i s PIN pokladní); throttle ověření per instalace pro všechny role (ručně 20 s, automaticky
 *      110 s; pokus se zapíše i při nedostupném dodavateli; souběh = busy; nový klíč throttle obejde — N2);
 *      grace_from jen na lokální / LAN adrese (N1); admin_pos 402 + license_lock (expired / revoked / rental,
 *      výjimka Restaurace zdarma); texty zámkové stránky = pos.js (druhy ověřené i přes node), české uvozovky
 *   G) v3.0.660 (nezávislá kontrola 3.0.657): F1 brána volá dodavatele jen z kanonické adresy (APP_URL, jinak ok_host —
 *      host posledního přijatého heartbeatu) → cizí Host („domena:443", alias, localhost) nezvedne počítadlo neshod ani
 *      nezamkne licenci (repro pod 3.0.657: 3× → zámek na 90 dní), po zaplacení odemkne kanonická adresa; otisk beze
 *      změny; F2 tvrdý zámek 423 (i 'revoked') spouští ověření a odemčení (node + server); F3 chyba ověření = obecný
 *      text + kód chyby (detail jen v logu); F4 bez curl_close; záznam pokusu PŘED voláním — brána bez zápisu
 *      dodavatele nevolá (přihlášená cesta ano); ping stanice z pokladny vrací při zámku licence 402 + license_lock
 *   H) v3.0.666 (nezávislá kontrola 3.0.660): R1 kanonický host = ok_host (vazba otisku u dodavatele), APP_URL jen
 *      záloha — APP_URL ≠ ok_host už nezamyká (repro pod 3.0.660: 3× → zámek); ok_host jen z heartbeatu s otiskem
 *      (ne z LAN); R2 license_heartbeat.php bez plného admina (pokladní PIN, vedoucí, účet admin přes PIN) z cizí
 *      adresy dodavatele nevolá (repro pod 3.0.660: 3× → zámek), plný admin beze změny (→ I); R3 lokální / LAN adresa
 *      bránou projde jako dev heartbeat (bez otisku, po zaplacení odemkne), neznámá hlavní adresa = rada
 *      „správce se musí jednou přihlásit"; R4 APP_URL s diakritikou → punycode (idn_to_ascii; bez intl ok_host)
 *   I) v3.0.668 (rozhodnutí uživatele „stejná brána"): plný admin z cizí adresy (alias, :443, www…:8080, tečka na
 *      konci) — ručně i časovač zámku pokladny {"auto":1} — dodavatele nevolá: foreign_host s hlavní adresou, neshody 0
 *      (repro pod 3.0.667: 3× → zámek na 90 dní); hlavní adresa (i „WWW.“) a LAN beze změny; neznámá kanonická adresa
 *      → plný admin ověří jako dřív a zapíše ok_host, pak už brána; admin.js u foreign_host banner podle uloženého
 *      stavu (node); stavový řádek foreign_host s hlavní adresou: zámková stránka = pos.js (node)
 *
 * Vše proti SCRATCH DB s unikátními názvy (L10): appek_t652v_<pid> (dodavatel) a appek_t652c_<pid> (klient) —
 * struktura z lokálních DB, bez dat; lokální appek / appek_vendor se jen čtou (struktura). Plus dočasné kopie
 * vendor/, api/ a obou pokladen. Klient NIKDY nevolá ostrého dodavatele: adresa jde přes APPEK_VENDOR_HEARTBEAT_URL
 * (auto_prepend_file) a před prvním heartbeatem se ověří, že míří na 127.0.0.1 a do scratch DB.
 * 🔒 Lokální api/config.local.php test NEČTE ani netiskne — jen ho require-uje podproces, který rovnou zapíše
 * config dočasné kopie klienta (v3.0.657). Servery php -S běží se zend.exception_ignore_args (log bez argumentů).
 * Přihlášení = podvržená session. Scratch DB se na konci smažou (KEEP_T652=1 je nechá pro ladění) a servery
 * php -S se ukončí i s workery (L10 — dřív zůstávaly viset s ppid 1).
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
$recSrc = git_file('HEAD', 'api/_license_recheck.php');   // v3.0.657 — throttle per instalace + brána pokladny
$GAP_M  = preg_match('/LICENSE_RECHECK_GAP_MANUAL\s*=\s*(\d+)/', $recSrc, $m) ? (int) $m[1] : 0;
$GAP_A  = preg_match('/LICENSE_RECHECK_GAP_AUTO\s*=\s*(\d+)/', $recSrc, $m) ? (int) $m[1] : 0;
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
    foreach ($SERVERS as $p) {
        // 🐛 v3.0.657 (L10) — php -S s PHP_CLI_SERVER_WORKERS forkne workery; SIGTERM jen hlavnímu procesu je nechal
        //   běžet dál (ppid 1, obsazený port) → nejdřív děti, pak hlavní proces
        $pid = (int) (@proc_get_status($p)['pid'] ?? 0);
        if ($pid > 0) exec('pkill -TERM -P ' . $pid . ' 2>/dev/null');
        @proc_terminate($p);
        @proc_close($p);
    }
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
ok(str_contains((string) $r['message'], 'core a balíček zdarma běží dál; placené balíčky jsou vypnuté, včetně POS Kasy, pokud není balíčkem zdarma'),
   'N3 (v3.0.657): zpráva o odvolání roční licence — POS Kasa vypnutá, pokud není balíčkem zdarma: ' . $r['message']);
$B3r = mklic($pdo, ['status' => 'revoked', 'rental' => 1, 'expires_at' => '2027-01-01']);
$r = vendor_hb_dev_reply($pdo, $B3r['license_key'], $hbMeta);
ok($r['revoked'] === 1 && str_contains((string) $r['message'], 'core běží dál; placené balíčky jsou vypnuté, včetně POS Kasy.')
   && !str_contains((string) $r['message'], 'balíček zdarma'), 'N3: zpráva o odvolání pronájmu — bez výjimky pro balíček zdarma: ' . $r['message']);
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
    // zend.exception_ignore_args — stack trace v logu bez hodnot argumentů (při chybě se log tiskne)
    $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', "error_log=$TMP/php-errors.log", '-d', 'opcache.enable=0',
            '-d', 'zend.exception_ignore_args=1'];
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
// 🔒 v3.0.657 — lokální api/config.local.php test NEČTE ani netiskne: jen ho require-uje podproces, který rovnou zapíše
//   config dočasné kopie klienta (všechny konstanty kromě APP_LICENSE_KEY a DB_NAME, které přepíše, a vypínače
//   heartbeatu APPEK_HEARTBEAT_DISABLED — L9, test heartbeat potřebuje zapnutý; dodavatel je tu scratch na 127.0.0.1)
//   a přístup k lokální DB pro klon struktury (soubor 0600, test ho hned smaže a drží jen v paměti).
$CL = "$TMP/client";
@mkdir("$CL/api", 0700, true);
$Kc = license_generate_with_packages(['restaurace', 'cukrarna']);
$CFG_CLIENT = "$CL/api/config.local.php";
file_put_contents("$TMP/gen_cfg.php", <<<'GEN'
<?php
[, $src, $dst, $dbOut, $key, $db] = $argv;
$before = get_defined_constants(true)['user'] ?? [];
require $src;
$out = "<?php\n// dočasná kopie klienta (test_lan_heartbeat_652) — vygenerováno, smaže se na konci testu\n";
foreach (array_diff_key(get_defined_constants(true)['user'] ?? [], $before) as $n => $v) {
    if (in_array($n, ['APP_LICENSE_KEY', 'DB_NAME', 'APPEK_HEARTBEAT_DISABLED', 'APP_URL'], true)) continue;   // APP_URL řídí test (app_url.txt)
    $out .= 'define(' . var_export($n, true) . ', ' . var_export($v, true) . ");\n";
}
$out .= 'define(\'APP_LICENSE_KEY\', ' . var_export($key, true) . ");\ndefine('DB_NAME', " . var_export($db, true) . ");\n";
file_put_contents($dst, $out);
chmod($dst, 0600);
file_put_contents($dbOut, json_encode(['host' => defined('DB_HOST') ? (string) DB_HOST : '127.0.0.1', 'port' => defined('DB_PORT') ? (int) DB_PORT : 3306,
    'name' => defined('DB_NAME') ? (string) DB_NAME : '', 'user' => defined('DB_USER') ? (string) DB_USER : 'root', 'pass' => defined('DB_PASS') ? (string) DB_PASS : '']));
chmod($dbOut, 0600);
GEN);
exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', "$TMP/gen_cfg.php",
     "$repo/api/config.local.php", $CFG_CLIENT, "$TMP/clientdb.json", $Kc, $SCRC])) . ' >/dev/null 2>&1', $o, $rcGen);
$cdb = json_decode((string) @file_get_contents("$TMP/clientdb.json"), true);
@unlink("$TMP/clientdb.json");
if ($rcGen !== 0 || !is_array($cdb) || ($cdb['name'] ?? '') === '' || in_array($cdb['name'], [$SCR, $SCRC], true) || !is_file($CFG_CLIENT)) {
    echo "STOP: lokální api/config.local.php nejde načíst (chybí, nebo bez DB_NAME)\n"; exit(2);
}
$srvC = new PDO("mysql:host={$cdb['host']};port={$cdb['port']};charset=utf8mb4", $cdb['user'], $cdb['pass'], $opt);
$nT = clone_schema($srvC, $cdb['name'], $SCRC);
unset($cdb['pass']);
ok($nT > 10, "L10: scratch klientská DB $SCRC — $nT tabulek (struktura z lokální klientské DB, bez dat)");
$ins = $srvC->prepare("INSERT INTO `$SCRC`.admin_users (id, email, jmeno, heslo_hash, role, aktivni, pos_only) VALUES (:id, :em, :jm, '', :role, 1, :po)");
$ins->execute(['id' => 1, 'em' => 't652-admin@example.invalid', 'jm' => 'T652', 'role' => 'admin', 'po' => 0]);
$ins->execute(['id' => 2, 'em' => 't652-kasa@example.invalid', 'jm' => 'Kasa', 'role' => 'prodavac', 'po' => 1]);

exec('rsync -a --exclude zalohy --exclude .license-state.json --exclude .license-attempt.json --exclude .pirate-flag --exclude .heartbeat-last '
     . '--exclude .installed --exclude .mail-sink --exclude config.local.php ' . escapeshellarg("$repo/api/") . ' ' . escapeshellarg("$CL/api/"), $o, $rc);
ok($rc === 0, 'kopie api/');
// v3.0.657 (H4) — obě pokladny kvůli bráně licence (načítají jen ../api/*)
foreach (['admin/pos.php', 'pos/index.php'] as $f) { @mkdir(dirname("$CL/$f"), 0700, true); copy("$repo/$f", "$CL/$f"); }
@mkdir("$TMP/sess", 0700);
$SID = bin2hex(random_bytes(16));
file_put_contents("$TMP/sess/sess_$SID", 'admin_id|i:1;admin_jmeno|s:4:"T652";admin_role|s:5:"admin";');
$SIDPOS = bin2hex(random_bytes(16));   // pokladní účet (PIN, pos_only) — L2
file_put_contents("$TMP/sess/sess_$SIDPOS", 'admin_id|i:2;admin_jmeno|s:4:"Kasa";admin_role|s:8:"prodavac";pos_only_user|i:1;');
file_put_contents("$TMP/vendor_url.txt", $vhUrl);
file_put_contents("$TMP/app_url.txt", '');   // v3.0.660 (F1) — kanonická adresa klienta (APP_URL z config.local.php); prázdné = nezadaná
file_put_contents("$TMP/prepend.php", "<?php\ndefine('APPEK_VENDOR_HEARTBEAT_URL', trim((string) @file_get_contents("
    . var_export("$TMP/vendor_url.txt", true) . ")));\n"
    . "\$__t659u = trim((string) @file_get_contents(" . var_export("$TMP/app_url.txt", true) . "));\n"
    . "if (\$__t659u !== '') define('APP_URL', \$__t659u);\nunset(\$__t659u);\n"
    // v3.0.666 (R4) — náhradní idn_to_ascii JEN pro testovací doménu, jen bez rozšíření intl (lokální XAMPP PHP ho nemá)
    //   a jen s příznakem idn_stub.txt; referenční punycode = Python idna i intl na serveru (xn--kavrna-test-m7a.example)
    . "if (!function_exists('idn_to_ascii') && is_file(" . var_export("$TMP/idn_stub.txt", true) . ")) {\n"
    . "    function idn_to_ascii(\$d) { return ['kavárna-test.example' => 'xn--kavrna-test-m7a.example'][(string) \$d] ?? false; }\n"
    . "}\n");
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
$ATT   = "$CL/api/.license-attempt.json";   // v3.0.657 — záznam posledního pokusu o ověření (throttle per instalace)
function client_use(string $tag): void {
    global $CL;
    foreach (['license_heartbeat.php', '_license_enforce.php', '_license_recheck.php'] as $f) {
        $src = git_file($tag, "api/$f");
        if ($src === '' && $f === '_license_recheck.php') continue;   // ≤ 3.0.656: heartbeat celý v license_heartbeat.php
        if ($src === '') throw new RuntimeException("$tag: api/$f nenalezen");
        file_put_contents("$CL/api/$f", $src);
    }
}
/** ověření licence (POST license_heartbeat.php). v3.0.657: throttle per instalace → záznam posledního pokusu se před
 *  voláním smaže (každé volání = skutečné ověření); $keep = nechat ho (test throttlu), $auto = tělo {"auto":1} (časovač). */
function hb(string $host, ?string $sid = null, ?int $port = null, bool $keep = false, bool $auto = false): array {
    global $CP, $SID;
    if (!$keep) att_clear();
    return http_json('http://127.0.0.1:' . ($port ?? $CP) . '/api/license_heartbeat.php', $auto ? ['auto' => 1] : [],
                     ["Host: $host", 'Cookie: APPEKSID=' . ($sid ?? $SID)]);
}
function st_write(array $s, ?int $lastCheck = null): void {
    global $STATE;
    $s['last_check'] = $lastCheck ?? time();
    $c = $s; unset($c['_checksum']);
    $s['_checksum'] = hash_hmac('sha256', json_encode($c, JSON_UNESCAPED_UNICODE), LICENSE_SALT);
    file_put_contents($STATE, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}
function st_read(): array { global $STATE; $d = json_decode((string) @file_get_contents($STATE), true); return is_array($d) ? $d : []; }
/** 🆕 v3.0.657 (N2) — záznam posledního pokusu o ověření (throttle per instalace, api/_license_recheck.php): pokus před
 *  $age s, otisk klíče jako license_attempt_key_fp() ($key = jiný klíč → throttle se neuplatní) */
function att_set(int $age, string $status = 'ok', ?string $key = null): void {
    global $ATT, $Kc;
    file_put_contents($ATT, json_encode(['at' => time() - $age, 'status' => $status, 'key' => substr(hash('sha256', $key ?? $Kc), 0, 16)]));
}
function att_read(): array { global $ATT; $d = json_decode((string) @file_get_contents($ATT), true); return is_array($d) ? $d : []; }
function att_clear(): void { global $ATT; @unlink($ATT); }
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
        // v3.0.657 (N1): HEAD čte license_is_dev_host() → $GLOBALS['__dev'] (výchozí true = LAN adresa jako hb() níž)
        eval(str_replace(['function license_validity(): array', 'license_state_load()', 'license_is_dev_host()'],
                         ['function ' . $fns[$tag] . '(): array', '$GLOBALS[\'__state\']', '($GLOBALS[\'__dev\'] ?? true)'], $f));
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
$pos = fn(string $host = '192.168.1.95', ?string $sid = null) => http_json("http://127.0.0.1:$CP/api/admin_pos.php?action=open_ucty", null,
                                                                          ["Host: $host", 'Cookie: APPEKSID=' . ($sid ?? $SIDPOS)]);
$p = $pos();
ok($p['code'] === 402 && ($p['json']['license_lock'] ?? '') === 'rental', 'L2: zamčená LAN kasa → POS požadavek 402 + license_lock (spouštěč ověření v pokladně): ' . $p['raw']);
$paid = date('Y-m-d', strtotime('+30 days'));
$pdo->exec("UPDATE vendor_licenses SET expires_at = '$paid', status = 'active' WHERE id = {$LC['id']}");
// v3.0.657 (N2) — throttle per instalace pro všechny role (ručně 20 s) od posledního pokusu kohokoli (tady admina výš)
ok($GAP_M > 0 && $GAP_A > $GAP_M, "api/_license_recheck.php: throttle ručně $GAP_M s, automaticky $GAP_A s");
att_set(5);
$r = hb('192.168.1.95', $SIDPOS, null, true);
ok(($r['json']['status'] ?? '') === 'throttled' && ($r['json']['full_lock'] ?? null) === true && ($r['json']['pos_lock'] ?? '') === 'rental',
   'L2/N2: POS účet do 20 s od posledního ověření → throttled bez volání dodavatele, stav pořád zamčený: ' . $r['raw']);
att_set($GAP_M + 5);
$r = hb('192.168.1.95', $SIDPOS, null, true);
ok(($r['json']['status'] ?? '') === 'ok' && ($r['json']['full_lock'] ?? null) === false && array_key_exists('pos_lock', $r['json'])
   && $r['json']['pos_lock'] === null && (st_read()['valid_until'] ?? '') === $paid,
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
ok((int) ($s['revoked'] ?? 0) === 1 && $v['revoked'] === true && $v['packages_active'] === false && $v['full_lock'] === false
   && ($r['json']['pos_lock'] ?? '') === 'revoked',
   'L4/N3: odvolání → placené balíčky vypnuté včetně POS Kasy (pos_lock revoked — Restaurace není balíčkem zdarma), core jede, appka se nezamyká');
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
copy($CFG_CLIENT, "$TMP/client-config.orig");
file_put_contents($CFG_CLIENT, "defined('APPEK_HEARTBEAT_DISABLED') || define('APPEK_HEARTBEAT_DISABLED', true);\n", FILE_APPEND);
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
copy("$TMP/client-config.orig", $CFG_CLIENT);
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
att_clear();   // v3.0.657 — throttle per instalace: tenhle heartbeat musí opravdu k dodavateli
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

// ═════ F) v3.0.657: brána pokladny (H4), throttle per instalace (N2), N1, admin_pos 402 + license_lock, texty ═════
section('F) v3.0.657: brána obou pokladen (H4), throttle per instalace (N2), N1, admin_pos 402, texty');
/** GET stránky bez přesměrování → kód, tělo, Location, titulek, druh zámku (data-kind), stavový řádek, plánované obnovení */
function page(string $path, string $host, ?string $sid = null): array {
    global $CP;
    $loc = '';
    $hdr = ["Host: $host"];
    if ($sid !== null) $hdr[] = "Cookie: APPEKSID=$sid";
    $ch = curl_init("http://127.0.0.1:$CP/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $hdr,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$loc) { if (stripos($h, 'Location:') === 0) $loc = trim(substr($h, 9)); return strlen($h); }]);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $g = fn(string $re) => preg_match($re, $body, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : null;
    return ['code' => $code, 'body' => $body, 'loc' => $loc, 'title' => (string) $g('/<title>([^<]*)<\/title>/'),
            'kind' => (string) $g('/data-kind="([a-z]+)"/'), 'line' => (string) $g('/id="pos-license-lock-msg" data-at="\d+">([^<]*)</'),
            'retry' => ($ri = $g('/var retryIn = (\d+);/')) === null ? null : (int) $ri];
}
$pd = fn(array $p) => "HTTP {$p['code']}, druh „{$p['kind']}“, titulek „{$p['title']}“, řádek „{$p['line']}“"
    . ($p['loc'] !== '' ? ", Location {$p['loc']}" : '') . ($p['code'] >= 500 ? ' | ' . substr(trim(strip_tags($p['body'])), 0, 400) : '');
$vset = function (array $set) use ($pdo, $LC): void {
    $sql = [];
    foreach ($set as $k => $v) $sql[] = "`$k` = " . ($v === null ? 'NULL' : $pdo->quote((string) $v));
    $pdo->exec('UPDATE vendor_licenses SET ' . implode(', ', $sql) . " WHERE id = {$LC['id']}");
};
/** značka u dodavatele: volání z LAN přepíše dev_last_seen_host, z veřejné adresy last_seen_at → $vcalled() */
$vmark = fn() => $pdo->exec("UPDATE vendor_licenses SET dev_last_seen_host = 't656-znacka', last_seen_at = '2000-01-01 00:00:00' WHERE id = {$LC['id']}");
$vcalled = function () use ($pdo, $LC): bool {
    $r = lic($pdo, $LC['id']);
    return ($r['dev_last_seen_host'] ?? '') !== 't656-znacka' || (string) ($r['last_seen_at'] ?? '') !== '2000-01-01 00:00:00';
};
client_use('HEAD');
file_put_contents("$TMP/vendor_url.txt", $vhUrl);
// v3.0.660 (F1) — brána volá dodavatele jen z kanonické adresy → F testuje LAN kasu s APP_URL na její adrese
//   (F6: pekarna-test.example je pak cizí adresa — zámek dál bez dodavatele); kanonickou adresu prověřuje G
file_put_contents("$TMP/app_url.txt", 'http://192.168.1.95');
@unlink("$CL/api/.pirate-flag");
ok($GAP_M === 20 && $GAP_A === 110, "N2: throttle ověření per instalace — ručně $GAP_M s, automaticky $GAP_A s (časovač zamčené pokladny 120 s)");
$grace30 = date('Y-m-d', strtotime('-30 days'));
$S0 = ['state' => 'active', 'reason' => null, 'hard' => 0, 'lock_until' => null, 'valid_until' => null, 'rental' => 0,
       'free_package' => null, 'grace_from' => $grace30, 'revoked' => 0, 'key_superseded' => 0];
$S_RENT = ['valid_until' => $expired, 'rental' => 1] + $S0;   // pronájem 20 dní po datu, první kontakt z LAN před 30 dny → zamčeno
$S_YEAR = ['valid_until' => $expired] + $S0;                  // roční licence 20 dní po datu → placené balíčky vypnuté
$V_RENT = ['license_key' => $Kc, 'status' => 'expired', 'rental' => 1, 'expires_at' => $expired, 'free_package' => null];
$pdo->exec("UPDATE vendor_licenses SET dev_first_seen_at = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE id = {$LC['id']}");

// ── F1 H4: zamčená pokladna ukáže zámkovou stránku; po zaplacení stačí JEDEN reload (obě pokladny, bez session i s PINem)
$posCases = [
    ['admin/pos.php', null,    'bez session',      fn(array $p) => $p['code'] === 200 && $p['title'] === 'APPEK POS — Přihlášení', 'PIN přihlášení'],
    ['admin/pos.php', $SIDPOS, 'pokladní s PINem', fn(array $p) => $p['code'] === 200 && $p['title'] === 'APPEK POS — Kasa',       'pokladna'],
    ['pos/',          null,    'bez session',      fn(array $p) => $p['code'] === 302 && str_starts_with($p['loc'], '/admin/'),    'přesměrování na přihlášení'],
    ['pos/',          $SIDPOS, 'pokladní s PINem', fn(array $p) => $p['code'] === 200 && $p['title'] === 'APPEK POS — Kasa',       'pokladna'],
];
foreach ($posCases as [$path, $sid, $who, $unlocked, $what]) {
    $vset($V_RENT);
    st_write($S_RENT);
    att_clear();
    $vmark();
    $p = page($path, '192.168.1.95', $sid);
    ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $vcalled() && (att_read()['status'] ?? '') === 'ok'
       && str_contains($p['body'], 'id="pos-license-lock-retry"') && str_contains($p['body'], 'href="https://my.appek.cz"')
       && (bool) preg_match('/^Ověřeno v \d{2}:\d{2} — pokladna je pořád zamčená\.$/u', $p['line']),
       "H4 /$path ($who): nezaplacený pronájem → server ověří u dodavatele a ukáže zámkovou stránku 402 (dřív 403 „není v balíčku“): " . $pd($p));
    $vset(['status' => 'active', 'expires_at' => $paid]);   // zaplaceno (my.appek.cz / jiné zařízení)
    att_set($GAP_M + 5);
    $p = page($path, '192.168.1.95', $sid);
    ok($unlocked($p) && $p['kind'] === '' && (st_read()['valid_until'] ?? '') === $paid,
       "H4 /$path ($who): po zaplacení stačí JEDEN reload → $what: " . $pd($p));
}

// ── F2 N2 na bráně: reload do 20 s od posledního pokusu → bez dodavatele, odpočet + jedno obnovení po něm; lic_auto = 110 s
$vset($V_RENT);
st_write($S_RENT);
att_set(5);
$vmark();
$p = page('pos/', '192.168.1.95');
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && !$vcalled() && in_array($p['retry'], [$GAP_M - 6, $GAP_M - 5], true)
   && (bool) preg_match('/^Ověřeno v \d{2}:\d{2}\. Další ověření za \d+ s\.$/u', $p['line']),
   "N2 brána: ruční reload 5 s po ověření → zámek bez volání dodavatele, odpočet a jedno obnovení po něm (retryIn {$p['retry']}): " . $pd($p));
att_set($GAP_M + 5);
$vmark();
$p = page('pos/?lic_auto=1', '192.168.1.95');
ok($p['code'] === 402 && !$vcalled() && $p['retry'] === 0,
   'N2 brána: automatické obnovení (lic_auto) 25 s po ověření → throttle 110 s, bez dodavatele a bez dalšího plánu: ' . $pd($p));
att_set($GAP_A + 5);
$vmark();
$p = page('pos/?lic_auto=1', '192.168.1.95');
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $vcalled(), 'N2 brána: automatické obnovení 115 s po ověření → ověří u dodavatele: ' . $pd($p));

// ── F3 N2: nedostupný dodavatel → zámek „offline“, pokus se zapíše (unreachable) a do 20 s se znovu nezkouší
file_put_contents("$TMP/vendor_url.txt", 'http://127.0.0.1:' . free_port() . '/heartbeat.php');   // tam nikdo neposlouchá
st_write($S_RENT);
att_clear();
$p = page('admin/pos.php', '192.168.1.95');
$a = att_read();
ok($p['code'] === 402 && $p['kind'] === 'offline' && ($a['status'] ?? '') === 'unreachable' && str_contains($p['body'], 'licenční server teď není dostupný')
   && (bool) preg_match('/^Zkoušeno v \d{2}:\d{2} — server nedostupný\.$/u', $p['line']),
   'H4/N2: nedostupný dodavatel → zámek „offline“ + „Zkoušeno v HH:MM — server nedostupný“, pokus zapsán (unreachable): ' . $pd($p));
$p = page('admin/pos.php', '192.168.1.95');
$r = hb('192.168.1.95', $SIDPOS, null, true);
ok($p['kind'] === 'offline' && (att_read()['at'] ?? 0) === ($a['at'] ?? -1)
   && (bool) preg_match('/^Zkoušeno v \d{2}:\d{2} — server nedostupný\. Další ověření za \d+ s\.$/u', $p['line'])
   && ($r['json']['status'] ?? '') === 'throttled' && ($r['json']['last_status'] ?? '') === 'unreachable' && ($r['json']['pos_lock'] ?? '') === 'rental'
   && ($r['json']['checked_at'] ?? 0) === ($a['at'] ?? -1),
   'N2: do 20 s po nedostupnosti ani reload, ani pokladna (pos.js) dodavatele znovu nezkouší → „offline“ s odpočtem: ' . $pd($p) . ' | ' . $r['raw']);
file_put_contents("$TMP/vendor_url.txt", $vhUrl);

// ── F4 starý klíč po reissue → „Starý licenční klíč“ (Nastavení → Balíčky → Aktualizovat klíč) + odkaz do administrace
$vset(['license_key' => license_generate_with_packages(['restaurace', 'cukrarna'])] + $V_RENT);
history($pdo, $LC['id'], $Kc, 1);
st_write($S_RENT);
att_clear();
$p = page('pos/', '192.168.1.95');
$p2 = page('admin/pos.php', '192.168.1.95');   // throttle → druh ze stavu (key_superseded)
ok($p['code'] === 402 && $p['kind'] === 'key' && str_contains($p['body'], 'Nastavení → Balíčky → Aktualizovat klíč')
   && str_contains($p['body'], 'požádejte administrátora') && str_contains($p['body'], 'href="/admin/#nastaveni"')
   && $p2['kind'] === 'key' && str_contains($p2['body'], 'href="../admin/#nastaveni"'),
   'H4: starý klíč → zámek „Starý licenční klíč“ s cestou Nastavení → Balíčky → Aktualizovat klíč a odkazem do administrace: ' . $pd($p));
$vset(['license_key' => $Kc]);
$pdo->prepare('DELETE FROM vendor_license_key_history WHERE license_key = :k')->execute(['k' => $Kc]);

// ── F5 roční licence po grace / odvolání: admin_pos 402 + license_lock, zámek pokladny; Restaurace zdarma jede dál
$vset(['status' => 'expired', 'rental' => 0, 'expires_at' => $expired, 'free_package' => null]);
st_write($S_YEAR);
$p = $pos();
ok($p['code'] === 402 && ($p['json']['license_lock'] ?? '') === 'expired' && str_contains((string) ($p['json']['error'] ?? ''), 'včetně POS Kasy'),
   'admin_pos: vypršelá roční licence → 402 + license_lock expired (dřív HTTP 200 bez license_lock): ' . $p['raw']);
att_clear();
$pg = page('pos/', '192.168.1.95', $SIDPOS);
ok($pg['code'] === 402 && $pg['kind'] === 'expired' && str_contains($pg['body'], 'Core a balíček zdarma běží dál'),
   'H4: vypršelá roční licence → zámek „Licence vypršela“ (placené balíčky vč. POS Kasy vypnuté): ' . $pd($pg));
$r = hb('192.168.1.95', $SIDPOS);
ok($r['code'] === 200 && ($r['json']['status'] ?? '') === 'ok' && ($r['json']['pos_lock'] ?? '') === 'expired' && ($r['json']['full_lock'] ?? null) === false,
   'pokladní účet smí ověřit licenci, i když licence vypnula jen pokladnu (dřív 403 admin only): ' . $r['raw']);
$vset(['free_package' => 'restaurace']);
st_write(['free_package' => 'restaurace'] + $S_YEAR);
$p = $pos();
att_clear();
$vmark();
$pg = page('pos/', '192.168.1.95', $SIDPOS);
ok($p['code'] !== 402 && !array_key_exists('license_lock', $p['json']) && $pg['code'] === 200 && $pg['kind'] === '' && !$vcalled() && att_read() === [],
   "Restaurace = balíček zdarma → po vypršení roční licence pokladna jede (admin_pos HTTP {$p['code']}, /pos/ {$pg['code']}), brána dodavatele nevolá");
st_write(['free_package' => 'restaurace', 'rental' => 1] + $S_YEAR);
$p = $pos();
ok($p['code'] === 402 && ($p['json']['license_lock'] ?? '') === 'rental', 'pronájem po grace → 402 rental i s Restaurací zdarma (pronájem výjimku nemá): ' . $p['raw']);
$vset(['status' => 'revoked', 'expires_at' => null, 'free_package' => null]);
st_write(['revoked' => 1] + $S0);
$p = $pos();
att_clear();
$pg = page('admin/pos.php', '192.168.1.95');
ok($p['code'] === 402 && ($p['json']['license_lock'] ?? '') === 'revoked' && $pg['code'] === 402 && $pg['kind'] === 'revoked'
   && str_contains($pg['body'], 'Dodavatel licenci odvolal'),
   'odvolaná licence (LAN) → admin_pos 402 + license_lock revoked a zámek „Licence byla odvolána“: ' . $p['raw'] . ' | ' . $pd($pg));
$vset(['status' => 'active']);
st_write($S0);
$r = hb('192.168.1.95', $SIDPOS);
ok($r['code'] === 403 && ($r['json']['error'] ?? '') === 'admin only', 'mimo zámek smí ověření licence spustit jen admin (403 admin only): ' . $r['raw']);

// ── F6 N1: grace_from (první kontakt z LAN) platí jen na lokální / LAN adrese — podvržený Host: localhost veřejnou instalaci neodemkne
$vset($V_RENT);
$pdo->exec("UPDATE vendor_licenses SET dev_first_seen_at = NULL WHERE id = {$LC['id']}");
st_write(['grace_from' => null] + $S_RENT);
$p = $pos('pekarna-test.example');
ok($p['code'] === 402 && ($p['json']['license_lock'] ?? '') === 'rental', 'N1 výchozí stav: veřejná instalace, pronájem 20 dní po datu → 402 rental: ' . $p['raw']);
$r = hb('localhost', $SID);
$s = st_read();
ok(($s['grace_from'] ?? null) === $today && ($r['json']['dev'] ?? null) === true,
   'N1: heartbeat s podvrženou hlavičkou Host: localhost zapsal grace_from = dnes: ' . $r['raw']);
$GLOBALS['__dev'] = false;
$vPub = validity('HEAD', $s);
$GLOBALS['__dev'] = true;
$vLan = validity('HEAD', $s);
ok($vPub['full_lock'] === true && $vLan['full_lock'] === false && $vLan['expiry_state'] === 'grace',
   'N1 (license_validity): grace_from se použije jen na lokální / LAN adrese');
$p = $pos('pekarna-test.example');
att_set(2);
$vmark();
$pg = page('pos/', 'pekarna-test.example');
ok($p['code'] === 402 && ($p['json']['license_lock'] ?? '') === 'rental' && $pg['code'] === 402 && $pg['kind'] === 'unpaid' && !$vcalled(),
   'N1: veřejná adresa po podvrženém heartbeatu zamčená dál — admin_pos 402 rental, /pos/ zámek (dřív odemčeno až na 14 dní): ' . $p['raw'] . ' | ' . $pd($pg));
$p = $pos('192.168.1.95');
$pg = page('pos/', '192.168.1.95');
ok($p['code'] !== 402 && !array_key_exists('license_lock', $p['json']) && $pg['code'] === 302,
   "N1: na LAN adrese grace od prvního kontaktu platí dál (admin_pos HTTP {$p['code']}, /pos/ HTTP {$pg['code']})");

// ── F7 N2 na license_heartbeat.php: throttle per instalace i pro admina (20 s), automaticky 110 s, jiný klíč, souběh = busy
$vset(['status' => 'active', 'rental' => 0, 'expires_at' => null]);
st_write($S0);
$vmark();
$r1 = hb('192.168.1.95');
$c1 = $vcalled();
$perm = (int) @fileperms($ATT) & 0777;
$vmark();
$r2 = hb('192.168.1.95', null, null, true);
ok(($r1['json']['status'] ?? '') === 'ok' && $c1 && $perm === 0600 && ($r2['json']['status'] ?? '') === 'throttled' && !$vcalled()
   && in_array((int) ($r2['json']['retry_in'] ?? 0), [$GAP_M - 1, $GAP_M], true) && array_key_exists('full_lock', $r2['json'])
   && array_key_exists('pos_lock', $r2['json']) && ($r2['json']['checked_at'] ?? 0) === (att_read()['at'] ?? -1),
   sprintf('N2: admin podruhé hned → throttled bez dodavatele, s aktuálním stavem zámků a časem ověření (záznam pokusu %o): %s', $perm, $r2['raw']));
att_set($GAP_M + 5);
$vmark();
$r = hb('192.168.1.95', null, null, true);
ok(($r['json']['status'] ?? '') === 'ok' && $vcalled(), 'N2: ruční ověření 25 s po posledním → znovu u dodavatele: ' . $r['raw']);
att_set($GAP_M + 5);
$vmark();
$r = hb('192.168.1.95', null, null, true, true);
ok(($r['json']['status'] ?? '') === 'throttled' && !$vcalled() && (int) ($r['json']['retry_in'] ?? 0) >= $GAP_A - $GAP_M - 6,
   'N2: automatické ověření ({"auto":1}) 25 s po posledním → throttle 110 s: ' . $r['raw']);
att_set($GAP_A + 5);
$vmark();
$r = hb('192.168.1.95', null, null, true, true);
ok(($r['json']['status'] ?? '') === 'ok' && $vcalled(), 'N2: automatické ověření 115 s po posledním → u dodavatele: ' . $r['raw']);
att_set(2, 'ok', 'APPEK-JINY-KLIC');
$vmark();
$r = hb('192.168.1.95', null, null, true);
ok(($r['json']['status'] ?? '') === 'ok' && $vcalled(), 'N2: poslední pokus s JINÝM klíčem (právě vložený nový klíč) → throttle se neuplatní: ' . $r['raw']);
att_set($GAP_M + 5);
$fh = fopen($ATT, 'c+');
flock($fh, LOCK_EX);   // jiné zařízení právě ověřuje
$vmark();
$t0 = microtime(true);
$r = hb('192.168.1.95', null, null, true);
$dt = microtime(true) - $t0;
flock($fh, LOCK_UN);
fclose($fh);
ok(($r['json']['status'] ?? '') === 'throttled' && ($r['json']['busy'] ?? null) === true && (int) ($r['json']['retry_in'] ?? 0) === 5 && !$vcalled() && $dt < 2,
   sprintf('N2: souběžné ověření (jiné zařízení drží zámek pokusu) → busy za %.2f s, bez čekání a bez dodavatele: %s', $dt, $r['raw']));

// ── F8 texty: zámková stránka (PHP) = overlay v obou pos.js; české uvozovky; žádné staré „core/POS jede dál“ (N3/L4)
$jsA = git_file('HEAD', 'admin/pos.js');
$jsP = git_file('HEAD', 'pos/pos.js');
$blk = function (string $js): string {
    $a = strpos($js, 'let _licP = null');
    $b = strpos($js, 'function showLicenseLock');
    return ($a !== false && $b !== false && $b > $a) ? substr($js, $a, $b - $a) : '';
};
$bA = $blk($jsA);
ok($bA !== '' && $bA === $blk($jsP), 'licenční blok admin/pos.js = pos/pos.js (ověření, druhy, texty, stavový řádek)');
// overlay zámku musí ležet nad VŠEMI vrstvami pokladny — panel K vyzvednutí (pos/pos-pickup.js, 100050–100060) ho dřív zakrýval
$zOv = preg_match("/ov\.style\.cssText = 'position:fixed;inset:0;z-index:(\d+);/", $jsA, $mz) ? (int) $mz[1] : 0;
$zMax = 0;
foreach (['admin/pos.js', 'pos/pos.js', 'pos/pos-pickup.js', 'admin/pos-i18n.js', 'admin/pos.css', 'pos/pos.css', 'admin/pos.php', 'pos/index.php'] as $zf) {
    preg_match_all('/z-index:\s*(\d+)/', git_file('HEAD', $zf), $mm);
    foreach ($mm[1] as $zv) if ((int) $zv !== $zOv) $zMax = max($zMax, (int) $zv);
}
ok($zOv > 0 && $zOv > $zMax && str_contains($jsP, "inset:0;z-index:$zOv;"), "overlay zámku (z-index $zOv) leží v obou pokladnách nad všemi jejich vrstvami (nejvyšší jiná $zMax)");
ok(str_contains($bA, "Date.now() - _licDoneAt < 60000 || document.getElementById('pos-license-lock')") && str_contains($bA, "auto ? '{\"auto\":1}' : '{}'")
   && substr_count($jsA, 'licenseRecheck(true') === 1 && substr_count($jsP, 'licenseRecheck(true') === 1 && str_contains($jsA, '}, 120000);'),
   'N2 klient: bez force výsledek z paměti (do 60 s / s otevřeným zámkem); dodavatele volá jen tlačítko a časovač 120 s ({"auto":1})');
foreach (['license_pos_lock_kind(array $res, int $httpStatus = 402): string', 'license_pos_lock_texts(string $kind, array $res): array'] as $sig) {
    $f = fn_src($recSrc, $sig);
    ok($f !== '', "api/_license_recheck.php: $sig nalezena");
    if ($f !== '') eval($f);
}
$jsN = str_replace("' + retry + '", 'klepněte na „Zkusit znovu“', $bA);
foreach (['offline', 'error', 'disabled', 'key', 'blocked', 'unpaid', 'expired', 'revoked', 'locked'] as $kind) {
    $t = license_pos_lock_texts($kind, []);
    $whole = !in_array($kind, ['error', 'blocked'], true);   // tyhle dva skládají text ze zprávy serveru
    ok(str_contains($jsN, "kind: '$kind'") && str_contains($jsN, "title: '{$t['title']}'") && (!$whole || str_contains($jsN, "'{$t['text']}'")),
       "zámek „{$kind}“: nadpis" . ($whole ? ' i text' : '') . ' zámkové stránky = overlay v pos.js');
}
foreach (['Ověřeno v ', ' — pokladna je pořád zamčená.', 'Zkoušeno v ', ' — server nedostupný.', ' — ověření selhalo.', ' Další ověření za ',
          'Licence se právě ověřuje z jiného zařízení — výsledek za pár sekund.', 'Ověřování licence je na této instalaci vypnuté.'] as $frag) {
    ok(str_contains($recSrc, $frag) && str_contains($bA, $frag), "stavový řádek „{$frag}“: zámková stránka i pos.js");
}
$cases = [[402, ['status' => 'unreachable']], [402, ['status' => 'throttled', 'last_status' => 'unreachable', 'full_lock' => true]],
          [402, ['error' => 'Server error', 'message' => 'x']], [402, ['status' => 'disabled', 'full_lock' => true]],
          [402, ['status' => 'superseded', 'full_lock' => true]], [402, ['status' => 'ok', 'key_superseded' => true, 'pos_lock' => 'rental']],
          [402, ['status' => 'pirate']], [423, ['status' => 'ok']], [402, ['status' => 'ok', 'enforce_ok' => false]],
          [402, ['status' => 'ok', 'full_lock' => true]], [402, ['status' => 'throttled', 'last_status' => 'ok', 'pos_lock' => 'rental']],
          [402, ['status' => 'ok', 'pos_lock' => 'expired']], [402, ['status' => 'ok', 'pos_lock' => 'revoked']], [402, ['status' => 'ok']]];
$phpKinds = array_map(fn($c) => license_pos_lock_kind($c[1], $c[0]), $cases);
ok($phpKinds === ['offline', 'offline', 'error', 'disabled', 'key', 'key', 'blocked', 'blocked', 'blocked', 'unpaid', 'unpaid', 'expired', 'revoked', 'locked'],
   'druhy zámku (PHP) v pořadí offline / error / disabled / key / blocked / unpaid / expired / revoked / locked: ' . json_encode($phpKinds));
$node = '';
foreach (['/usr/local/bin/node', '/opt/homebrew/bin/node', trim((string) shell_exec('command -v node 2>/dev/null'))] as $c) {
    if ($c !== '' && is_executable($c)) { $node = $c; break; }
}
$fnLock = preg_match('/function licenseLockInfo\(httpStatus, lic\) \{.*?\n  \}\n/s', $bA, $m) ? $m[0] : '';
ok($fnLock !== '', 'pos.js: licenseLockInfo nalezena');
if ($node !== '' && $fnLock !== '') {
    file_put_contents("$TMP/kinds.js", $fnLock . "\nconst c = JSON.parse(process.argv[2]);\n"
        . "process.stdout.write(JSON.stringify(c.map(x => licenseLockInfo(x[0], x[1]).kind)));\n");
    $jsKinds = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$TMP/kinds.js") . ' ' . escapeshellarg(json_encode($cases)) . ' 2>&1'), true);
    ok($jsKinds === $phpKinds, 'druh zámku pro ' . count($cases) . ' odpovědí: PHP (license_pos_lock_kind) = pos.js (licenseLockInfo přes node): ' . json_encode($jsKinds));
} else {
    echo "  (node nenalezen — porovnání druhů zámku PHP ↔ pos.js přeskočeno)\n";
}
foreach (['api/_license_recheck.php' => $recSrc, 'admin/pos.js' => $jsA, 'pos/pos.js' => $jsP] as $f => $src) {
    ok(str_contains($src, '„Zkusit znovu“') && !str_contains($src, '„Zkusit znovu"') && !str_contains($src, 'Nastavení → Licence'),
       "$f: „Zkusit znovu“ s českou koncovou uvozovkou, žádné „Nastavení → Licence“");
}
$adminJs = git_file('HEAD', 'admin/admin.js');
ok(str_contains($adminJs, 'placené balíčky jsou vypnuté, včetně POS Kasy, pokud není balíčkem zdarma') && str_contains($adminJs, 'Core a balíček zdarma běží dál'),
   'admin banner (vypršelá / odvolaná licence): POS Kasa vypnutá, pokud není balíčkem zdarma (N3/L4)');
$stale = trim((string) shell_exec('git -C ' . escapeshellarg($repo) . " grep --untracked -n -e 'core/POS jede' -e 'core a POS jedou' -e 'core a pokladna jedou'"
    . " -e 'POS) jede dál' -- api admin/src admin/admin.js admin/pos.js pos vendor 2>/dev/null"));
ok($stale === '', 'žádné staré znění „core / POS jede dál“ (POS Kasa je placený balíček Restaurace): ' . $stale);

// ═════ G) v3.0.660: nezávislá kontrola 3.0.657 — F1 / F2 / F3 / F4, záznam pokusu předem, ping stanice ═════
section('G) v3.0.660: brána jen z kanonické adresy (F1), 423 se ověřuje (F2), obecná chyba (F3), bez curl_close (F4), záznam pokusu, ping');
$PUB = 'pekarna-test.example';
// v3.0.666 (R3) — localhost / 192.168.1.95 už cizí nejsou: lokální adresa bránou projde jako dev heartbeat (sekce H)
$FOREIGN = ["www.$PUB:443", "$PUB:8080", 'evil.example', "$PUB."];
$lineForeignOld = 'Z této adresy pokladna licenci u dodavatele neověřuje — otevřete ji na hlavní adrese instalace, nebo ať se přihlásí administrátor.';   // 3.0.660–3.0.667 (repro)
// 🐛 v3.0.668 — z cizí adresy neověří ani administrátor → rada jen „otevřete pokladnu na hlavní adrese (…)“ (main_host ze serveru)
$lineForeignPfx = 'Z této adresy se licence u dodavatele neověřuje — otevřete pokladnu na hlavní adrese instalace';
$lineForeign = fn(string $main): string => "$lineForeignPfx ($main).";
$lineUnknown = 'Hlavní adresa instalace zatím není ověřená — správce se musí jednou přihlásit do administrace na hlavní adrese, pak se pokladna po zaplacení odemkne sama.';
$lineRecFail = 'Licenci teď z pokladny nejde ověřit — zkuste to za chvíli, nebo ať se přihlásí administrátor.';
$vreset = fn() => $vset(['install_fingerprint' => null, 'install_url' => null, 'last_seen_host' => null, 'mismatch_count' => 0,
                         'lock_state' => 'active', 'lock_reason' => null, 'lock_until' => null]);
$recNow = git_file('HEAD', 'api/_license_recheck.php');
$enfNow = git_file('HEAD', 'api/_license_enforce.php');

// ── G0 otisk instalace: sdílená normalizace (license_host_norm) dává STEJNÝ otisk jako 3.0.657
$fpFn = function (string $src, string $name): string {
    return str_replace(['function license_install_fingerprint(): string', "require_once __DIR__ . '/_license.php';",
                        'static $cached = null;', 'if ($cached !== null) return $cached;'],
                       ["function $name(): string", '', '$cached = null;', ''], fn_src($src, 'license_install_fingerprint(): string'));
};
$normSrc = fn_src($enfNow, 'license_host_norm(string $host): string');
$fp657Src = $fpFn(git_file('v3.0.657', 'api/_license_enforce.php'), 't659_fp_657');
$fpNowSrc = $fpFn($enfNow, 't659_fp_now');
ok($normSrc !== '' && str_contains($fp657Src, 'function t659_fp_657') && str_contains($fpNowSrc, 'license_host_norm('),
   'api/_license_enforce.php: license_host_norm a otisk (HEAD i 3.0.657) nalezeny');
if (!function_exists('license_host_norm')) eval($normSrc);
eval($fp657Src);
eval($fpNowSrc);
$same = true; $uniq = [];
foreach (['pekarna-test.example', 'WWW.Pekarna-Test.Example:443', 'kasa', '192.168.1.95:8080', '[fd00::1]:8080', 'fir_ma.cz', 'ÚČET.cz', '', null] as $h) {
    if ($h === null) unset($_SERVER['HTTP_HOST']); else $_SERVER['HTTP_HOST'] = $h;
    $a = t659_fp_657();
    $b = t659_fp_now();
    $same = $same && $a === $b && strlen($a) === 64;
    $uniq[$b] = true;
}
unset($_SERVER['HTTP_HOST']);
ok($same && count($uniq) >= 8, 'F1: otisk instalace (HEAD přes license_host_norm) = 3.0.657 pro 9 hostů (www, port, IPv6, znaky mimo [a-z0-9.-:], prázdný, bez Host)');
ok(license_host_norm('WWW.Firma.CZ:443') === 'firma.cz:443' && license_host_norm('[fd00::1]:8080') === 'fd00::1:8080'
   && license_host_norm('fir_ma.cz') === 'firma.cz' && license_host_norm('firma.cz.') === 'firma.cz.',
   'license_host_norm: malá písmena, bez „www.“, port zůstává, jen [a-z0-9.-:] (stejně jako dodavatel u install_host)');

// ── G1 příprava + REPRO pod 3.0.657: brána bez přihlášení posílá otisk z hlavičky Host → 3× „domena:443“ = zámek na 90 dní
file_put_contents("$TMP/app_url.txt", '');
$vset(['license_key' => $Kc, 'status' => 'active', 'rental' => 0, 'expires_at' => null, 'free_package' => null]);
$vreset();
@unlink("$CL/api/.pirate-flag");
st_write($S0);
$r = hb($PUB);   // přihlášený admin na hlavní adrese → vazba otisku (jako D7)
$row = lic($pdo, $LC['id']);
$fpBound = (string) $row['install_fingerprint'];
ok(($r['json']['status'] ?? '') === 'ok' && strlen($fpBound) === 64 && $row['last_seen_host'] === $PUB && (int) $row['mismatch_count'] === 0,
   "příprava: licence u dodavatele vázaná na otisk hlavní adresy $PUB: " . $r['raw']);
ok((st_read()['ok_host'] ?? '') === $PUB && st_signed(st_read()),
   'F1: přijatý heartbeat z hlavní adresy zapsal ok_host (kanonický host brány, když chybí APP_URL): ' . json_encode(st_read()['ok_host'] ?? null));
client_use('v3.0.657');
$vset($V_RENT);
$mc = [];
for ($i = 0; $i < 3; $i++) {
    st_write($S_RENT);
    att_clear();
    page('pos/', "$PUB:443");
    $mc[] = (int) lic($pdo, $LC['id'])['mismatch_count'];
}
$row = lic($pdo, $LC['id']);
ok($mc === [1, 2, 3] && $row['lock_state'] === 'locked' && strtotime((string) $row['lock_until']) > time() + 80 * 86400,
   "REPRO 3.0.657 (F1): 3× GET /pos/ bez přihlášení s Host: $PUB:443 → neshody otisku " . json_encode($mc)
   . " a licence u dodavatele zamčená do {$row['lock_until']}");
client_use('HEAD');
$vreset();   // úklid repra: zámek a počítadlo pryč, vazba otisku znovu z hlavní adresy
$vset(['status' => 'active', 'rental' => 0, 'expires_at' => null]);
@unlink("$CL/api/.pirate-flag");
st_write($S0);
$r = hb($PUB);
ok(($r['json']['status'] ?? '') === 'ok' && (string) lic($pdo, $LC['id'])['install_fingerprint'] === $fpBound,
   'úklid repra: vazba na stejný otisk hlavní adresy obnovená: ' . $r['raw']);

// ── G2 F1 HEAD: kanonická adresa z APP_URL → cizí Host dodavatele nevolá (nic nepočítá, nic nezamyká, nic nezapisuje)
file_put_contents("$TMP/app_url.txt", "https://$PUB");
$vset($V_RENT);
$quiet = true; $det = [];
foreach (array_merge(array_fill(0, 5, "$PUB:443"), $FOREIGN) as $h) {
    st_write($S_RENT);   // pronájem po grace: zamčeno na veřejné i LAN adrese (grace_from před 30 dny)
    att_clear();
    $vmark();
    $p = page('pos/', $h);
    $row = lic($pdo, $LC['id']);
    $q = $p['code'] === 402 && $p['kind'] === 'unpaid' && $p['line'] === $lineForeign($PUB) && !$vcalled() && !file_exists($ATT)
        && (int) $row['mismatch_count'] === 0 && $row['lock_state'] === 'active' && (string) $row['install_fingerprint'] === $fpBound;
    if (!$q) $det[] = "$h → " . $pd($p) . " | neshody {$row['mismatch_count']}, zámek {$row['lock_state']}, dodavatel " . ($vcalled() ? 'volán' : 'ne');
    $quiet = $quiet && $q;
}
ok($quiet, "F1: 5× /pos/ s Host $PUB:443 + " . implode(', ', $FOREIGN) . " (APP_URL https://$PUB) → zámek „unpaid“ s radou otevřít hlavní "
   . 'adresu, dodavatel NEvolán, neshody 0, licence nezamčená, otisk beze změny, záznam pokusu nevznikl' . ($det ? ' | ' . implode(' | ', $det) : ''));
st_write($S_RENT);
att_clear();
$vmark();
$p = page('pos/', "WWW.$PUB");
$row = lic($pdo, $LC['id']);
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $vcalled() && (int) $row['mismatch_count'] === 0 && $row['lock_state'] === 'active'
   && (string) $row['install_fingerprint'] === $fpBound,
   "F1: Host WWW.$PUB (po normalizaci = kanonický) → ověří u dodavatele s kanonickou adresou, otisk sedí (neshody 0): " . $pd($p));
$vset(['status' => 'active', 'expires_at' => $paid]);   // zaplaceno (my.appek.cz / jiné zařízení)
st_write($S_RENT);
att_clear();
$vmark();
$p = page('pos/', $PUB);
$row = lic($pdo, $LC['id']);
ok($p['code'] === 302 && $vcalled() && (st_read()['valid_until'] ?? '') === $paid && (att_read()['status'] ?? '') === 'ok'
   && (int) $row['mismatch_count'] === 0 && $row['lock_state'] === 'active' && (string) $row['install_fingerprint'] === $fpBound,
   "F1: po zaplacení odemkne JEDEN reload na kanonické adrese $PUB (otisk sedí, neshody 0): " . $pd($p));

// ── G3 F1 bez APP_URL: kanonický host = ok_host; bez něj brána nevolá; LAN ani pirátská odpověď veřejný ok_host nepřepíše
file_put_contents("$TMP/app_url.txt", '');
$vset($V_RENT);
st_write($S_RENT);   // stav bez ok_host
att_clear();
$vmark();
$p = page('pos/', $PUB);
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $p['line'] === $lineUnknown && !$vcalled() && !file_exists($ATT),
   'F1: bez APP_URL a bez ok_host brána dodavatele nevolá ani z hlavní adresy (kanonická adresa neznámá → R3 rada „správce se musí jednou přihlásit“): ' . $pd($p));
st_write(['ok_host' => $PUB] + $S_RENT);
att_clear();
$vmark();
$p = page('pos/', $PUB);
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $vcalled() && (int) lic($pdo, $LC['id'])['mismatch_count'] === 0 && (st_read()['ok_host'] ?? '') === $PUB,
   "F1: ok_host = $PUB → brána ověří u dodavatele z hlavní adresy (bez neshody): " . $pd($p));
att_clear();
$vmark();
$p = page('pos/', "$PUB:443");
ok($p['code'] === 402 && $p['line'] === $lineForeign($PUB) && !$vcalled(), "F1: ok_host = $PUB a Host $PUB:443 → cizí adresa, bez dodavatele: " . $pd($p));
$vset(['status' => 'active', 'rental' => 0, 'expires_at' => null]);
st_write(['ok_host' => $PUB] + $S0);
$r = hb('192.168.1.95');
$okLan = st_read()['ok_host'] ?? null;
// 🐛 v3.0.668 — s ok_host / APP_URL už plný admin z cizí domény dodavatele nevolá (sekce I); pirátskou odpověď z cizí adresy
//   tak dostane jen při neznámé kanonické adrese (bez ok_host i APP_URL — bootstrap, jinak by ok_host nevznikl)
st_write($S0);
$r2 = hb('jina-domena.example');   // přihlášený admin z cizí domény při neznámé kanonické adrese → neshoda otisku (pirát)
$okPir = st_read()['ok_host'] ?? null;
$mcPir = (int) lic($pdo, $LC['id'])['mismatch_count'];
ok(($r['json']['status'] ?? '') === 'ok' && $okLan === $PUB && ($r2['json']['status'] ?? '') === 'pirate' && $okPir === null,
   "ok_host: heartbeat z LAN veřejný $PUB nepřepíše a pirátská odpověď (neshoda otisku) ok_host nezapíše: " . $r['raw'] . ' | ' . $r2['raw']);
ok($mcPir === 1, "plný admin při neznámé kanonické adrese (bez ok_host i APP_URL) ověří jako dřív z hlavičky Host — bootstrap 3.0.668 ($mcPir neshoda; s ok_host / APP_URL brána, sekce I)");
$vset(['mismatch_count' => 0]);
@unlink("$CL/api/.pirate-flag");

// ── G4 F2: tvrdý zámek 423 ('revoked') v adminu → ověření u dodavatele → odemčeno (3.0.657 výjimku uplatnila i na 423)
$fnShould = preg_match('/function _licenseLockShouldRecheck\(status, data, path\) \{.*?\n\}\n/s', $adminJs, $m) ? $m[0] : '';
$cond657 = preg_match('/if \((\(res\.status === 402 \|\| res\.status === 423\).*?)\) \{\s*try \{ window\._licenseLockRecheck\(res\.status\)/s',
                      git_file('v3.0.657', 'admin/admin.js'), $m) ? $m[1] : '';
ok($fnShould !== '' && $cond657 !== '' && str_contains($adminJs, 'if (_licenseLockShouldRecheck(res.status, data, path) && typeof window._licenseLockRecheck'),
   'admin.js: _licenseLockShouldRecheck v api helperu (HEAD) a podmínka z 3.0.657 nalezeny');
$f2 = [[423, ['license_lock' => 'revoked'], 'admin_pos.php?action=open_ucty'], [423, ['license_lock' => 'locked'], 'admin_produkty.php'],
       [402, ['license_lock' => 'rental'], 'admin_produkty.php'], [402, ['license_lock' => 'expired'], 'admin_pos.php'],
       [402, ['license_lock' => 'revoked'], 'admin_pos.php'], [402, ['error' => 'Vyžaduje balíček'], 'admin_x.php'],
       [423, ['license_lock' => 'revoked'], 'license_heartbeat.php'], [500, ['license_lock' => 'rental'], 'admin_x.php']];
if ($node !== '' && $fnShould !== '' && $cond657 !== '') {
    file_put_contents("$TMP/f2.js", $fnShould . "\nfunction old657(res, data, path) { const window = { _licenseLockRecheck: function () {} }; return !!(" . $cond657 . "); }\n"
        . "const c = JSON.parse(process.argv[2]);\n"
        . "process.stdout.write(JSON.stringify({ now: c.map(x => _licenseLockShouldRecheck(x[0], x[1], x[2])), old: c.map(x => old657({ status: x[0] }, x[1], x[2])) }));\n");
    $o = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$TMP/f2.js") . ' ' . escapeshellarg(json_encode($f2)) . ' 2>&1'), true);
    ok(($o['now'] ?? null) === [true, true, true, false, false, false, false, false],
       'F2 (node): ověření spouští 423 locked / revoked a 402 rental; 402 expired / revoked (jen POS Kasa), 402 bez markeru, license_heartbeat.php a jiné kódy ne: ' . json_encode($o['now'] ?? null));
    ok(($o['old'] ?? null) === [false, true, true, false, false, false, false, false],
       'REPRO 3.0.657 (F2, node): 423 + revoked ověření NEspustil (tvrdě odvolaný admin zamčený do dalšího dne): ' . json_encode($o['old'] ?? null));
} else {
    echo "  (node nenalezen — F2 přes node přeskočeno)\n";
}
$vset(['status' => 'active', 'rental' => 0, 'expires_at' => null, 'free_package' => null, 'mismatch_count' => 0, 'lock_state' => 'active', 'lock_until' => null]);
st_write(['state' => 'revoked', 'reason' => 'revoked_used', 'hard' => 1] + $S0);
$p = $pos($PUB);
ok($p['code'] === 423 && ($p['json']['license_lock'] ?? '') === 'revoked',
   'F2 výchozí stav: tvrdě odvolaná licence na veřejné adrese → require_admin 423 + license_lock revoked: ' . $p['raw']);
$r = hb($PUB);   // = _licenseLockRecheck(423): dodavatel mezitím zámek zrušil
ok(($r['json']['status'] ?? '') === 'ok' && ($r['json']['enforce_ok'] ?? null) === true && ($r['json']['full_lock'] ?? null) === false,
   'F2: ověření po 423 → dodavatel potvrdil platnost → enforce_ok (admin se reloadem odemkne): ' . $r['raw']);
$p = $pos($PUB);
ok(!in_array($p['code'], [402, 423], true) && !array_key_exists('license_lock', $p['json']), "F2: po ověření admin endpoint zase odpovídá (HTTP {$p['code']})");

// ── G5 F3: chyba při ověření (nedostupná DB) → obecný text + kód chyby; detail jen v logu serveru
file_put_contents("$TMP/app_url.txt", "https://$PUB");
$vset($V_RENT);
$cfgOrig = (string) file_get_contents($CFG_CLIENT);
$cfgBad = str_replace("define('DB_NAME', " . var_export($SCRC, true) . ')', "define('DB_NAME', 't659_neexistujici_db')", $cfgOrig, $nRep);
ok($nRep === 1, 'F3 příprava: kopie klienta s nedostupnou DB (config se nečte ani netiskne, jen přepíše jméno scratch DB)');
$logFrom = strlen((string) @file_get_contents("$TMP/php-errors.log"));
file_put_contents($CFG_CLIENT, $cfgBad);
st_write($S_RENT);
att_clear();
$p = page('pos/', $PUB);
$rj = hb($PUB);
client_use('v3.0.657');
st_write($S_RENT);
att_clear();
$p657 = page('pos/', $PUB);
client_use('HEAD');
file_put_contents($CFG_CLIENT, $cfgOrig);
$log = substr((string) @file_get_contents("$TMP/php-errors.log"), $logFrom);
$rid = preg_match('/kód chyby ([0-9a-f]{8})\./u', $p['body'], $m) ? $m[1] : '';
$leak = fn(string $s) => stripos($s, 'SQLSTATE') !== false || stripos($s, 'neexistujici') !== false || stripos($s, 'Unknown database') !== false
    || str_contains($s, $CL) || str_contains($s, '_license_recheck');
ok($p['code'] === 402 && $p['kind'] === 'error' && $rid !== '' && !$leak($p['body']),
   'F3: zámek „Ověření licence selhalo“ s obecným textem a kódem chyby — bez textu výjimky, názvu DB a cest: ' . $pd($p) . " | kód $rid");
ok($rid !== '' && str_contains($log, "[APPEK][$rid] license_heartbeat:") && stripos($log, 'neexistujici') !== false,
   'F3: detail chyby (výjimka DB) je jen v error_log serveru pod stejným kódem');
ok(!$leak($rj['raw']), "F3: přihlášený klient (JSON) taky bez textu výjimky (HTTP {$rj['code']}): " . substr($rj['raw'], 0, 300));
ok($p657['kind'] === 'error' && $leak($p657['body']),
   'REPRO 3.0.657 (F3): stejná chyba ukázala návštěvníkovi bez přihlášení surový text výjimky (SQLSTATE / název DB v těle stránky): ' . $pd($p657));

// ── G6 F4 + záznam pokusu PŘED voláním dodavatele; nejde-li zapsat, brána dodavatele nevolá (přihlášená cesta ano)
ok(!preg_match('/^\s*curl_close\s*\(/m', $recNow), 'F4: api/_license_recheck.php bez volání curl_close (od PHP 8.5 deprecated → obsluha chyb pokladny = 500)');
ok(str_contains($recNow, 'E_DEPRECATED') && str_contains($recNow, 'restore_error_handler()') && str_contains($recNow, 'throw new ErrorException'),
   'F3/F4: brána při ověření dočasně přebírá obsluhu chyb (deprecated jen do logu, ostatní → obecná chyba s kódem)');
$fnRec = fn_src($recNow, 'license_recheck(bool $auto, ?array $ctx, ?string $gateHost = null): array');
ok($fnRec !== '' && strpos($fnRec, "'status' => 'pending'") !== false
   && strpos($fnRec, "'status' => 'pending'") < strpos($fnRec, '$res = license_heartbeat_run($ctx, $gateHost);'),
   'záznam pokusu (pending) se zapisuje před voláním dodavatele');
file_put_contents("$TMP/app_url.txt", "https://$PUB");
$vset($V_RENT);
st_write($S_RENT);
att_set($GAP_M + 5);
$attBefore = att_read();
chmod($ATT, 0444);
$vmark();
$p = page('pos/', $PUB);
$gateCalled = $vcalled();
$vmark();
$r = hb($PUB, null, null, true);   // přihlášený admin — záznam nejde zapsat, ověří i tak
$adminCalled = $vcalled();
$attAfter = att_read();
chmod($ATT, 0600);
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $p['line'] === $lineRecFail && !$gateCalled && $attAfter === $attBefore,
   'záznam pokusu nejde zapsat (soubor jen pro čtení) → brána pokladny dodavatele NEvolá (fail-closed): ' . $pd($p));
ok(($r['json']['status'] ?? '') === 'ok' && $adminCalled, 'přihlášený admin v téže situaci licenci u dodavatele ověří (beze změny): ' . $r['raw']);
file_put_contents("$TMP/vendor_url.txt", $slowUrl);   // pomalý dodavatel (3 s) — stav záznamu uprostřed volání
st_write($S_RENT);
att_clear();
$hp = curl_init("http://127.0.0.1:$CP2/pos/");
curl_setopt_array($hp, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ["Host: $PUB"]]);
$mh = curl_multi_init();
curl_multi_add_handle($mh, $hp);
$t0 = microtime(true);
do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.05); } while (microtime(true) - $t0 < 0.8);
$attMid = att_read();
$pBusy = page('pos/', $PUB);   // druhá pokladna během volání
do { curl_multi_exec($mh, $running); curl_multi_select($mh, 0.05); } while ($running > 0);
curl_multi_close($mh);
file_put_contents("$TMP/vendor_url.txt", $vhUrl);
ok(($attMid['status'] ?? '') === 'pending' && $pBusy['code'] === 402
   && $pBusy['line'] === 'Licence se právě ověřuje z jiného zařízení — výsledek za pár sekund.' && (att_read()['status'] ?? '') === 'ok',
   'záznam pokusu je během volání dodavatele „pending“ (zapsaný předem), souběžná pokladna dostane „ověřuje se z jiného zařízení“, po doběhnutí „ok“: '
   . json_encode($attMid) . ' | ' . $pd($pBusy));
st_write($S_RENT);   // pomalý dodavatel vrátil license_status 'unknown' → zpět nezaplacený pronájem
att_set(5, 'pending');   // předchozí pokus nedoběhl (pád / timeout) → throttle ho hlásí jako selhané ověření
$p = page('pos/', $PUB);
ok($p['code'] === 402 && (bool) preg_match('/^Zkoušeno v \d{2}:\d{2} — ověření selhalo\. Další ověření za \d+ s\.$/u', $p['line']),
   'nedoběhnutý pokus (pending) → „Zkoušeno v HH:MM — ověření selhalo“ s odpočtem: ' . $pd($p));

// ── G7 ping stanice z pokladny: licence vypnula POS Kasu → 402 + license_lock (pos.js do ≤ 40 s ukáže zámek); admin 200
$CSRF = bin2hex(random_bytes(16));
$SIDPG = bin2hex(random_bytes(16));
file_put_contents("$TMP/sess/sess_$SIDPG", 'admin_id|i:2;admin_jmeno|s:4:"Kasa";admin_role|s:8:"prodavac";pos_only_user|i:1;_csrf_token|s:32:"' . $CSRF . '";');
$SIDPGA = bin2hex(random_bytes(16));
file_put_contents("$TMP/sess/sess_$SIDPGA", 'admin_id|i:1;admin_jmeno|s:4:"T652";admin_role|s:5:"admin";_csrf_token|s:32:"' . $CSRF . '";');
$ping = fn(string $sid, string $role, string $tok) => http_json("http://127.0.0.1:$CP/api/admin_stanice.php?action=ping",
    ['token' => $tok, 'role' => $role, 'nazev' => 'T659'], ['Host: 192.168.1.95', "Cookie: APPEKSID=$sid", "X-CSRF-Token: $CSRF"]);
file_put_contents("$TMP/app_url.txt", 'http://192.168.1.95');
$vset(['status' => 'expired', 'rental' => 0, 'expires_at' => $expired, 'free_package' => null]);
st_write($S_YEAR);
$tokP = 't659pos' . bin2hex(random_bytes(6));
$g = $ping($SIDPG, 'pos', $tokP);
$seen = (int) $srvC->query("SELECT COUNT(*) FROM `$SCRC`.stanice WHERE token = " . $srvC->quote($tokP) . ' AND last_seen IS NOT NULL')->fetchColumn();
ok($g['code'] === 402 && ($g['json']['license_lock'] ?? '') === 'expired' && $seen === 1,
   'ping pokladny (role pos) při vypršelé roční licenci → 402 + license_lock expired (dřív 200 → zámek až při další akci), last_seen zapsán: ' . $g['raw']);
$g = $ping($SIDPGA, 'admin', 't659adm' . bin2hex(random_bytes(6)));
ok($g['code'] === 200 && ($g['json']['ok'] ?? null) === true, 'ping adminu (role admin) dál 200: ' . $g['raw']);
$srvC->prepare("UPDATE `$SCRC`.stanice SET cmd = 'reload' WHERE token = :t")->execute(['t' => $tokP]);
$g1 = $ping($SIDPG, 'pos', $tokP);
$g2 = $ping($SIDPG, 'pos', $tokP);
ok($g1['code'] === 200 && ($g1['json']['cmd'] ?? '') === 'reload' && $g2['code'] === 402,
   'čekající příkaz (reload) se pokladně doručí přednostně, další ping hlásí zámek: ' . $g1['raw'] . ' | ' . $g2['raw']);
$vset(['status' => 'active', 'expires_at' => null]);
st_write($S0);
$g = $ping($SIDPG, 'pos', $tokP);
ok($g['code'] === 200 && ($g['json']['ok'] ?? null) === true, 'platná licence → ping pokladny 200: ' . $g['raw']);
file_put_contents("$TMP/app_url.txt", '');

// ═════ H) v3.0.666: nezávislá kontrola 3.0.660 — R1 ok_host má přednost, R2 přihlášený ne-admin, R3 LAN brána, R4 IDN ═════
section('H) v3.0.666: kanonický host = ok_host (R1), ne-admin / PIN jen z kanonické nebo lokální adresy (R2), LAN brána (R3), IDN (R4)');
$KASA = 'kasa-test.example';                 // jiná adresa TÉŽE instalace, než na jakou míří APP_URL
$IDN  = 'kavárna-test.example';
$PUNY = 'xn--kavrna-test-m7a.example';       // = Python 'kavárna-test.example'.encode('idna') = idn_to_ascii (intl na serveru)
$okLine = fn(array $p) => (bool) preg_match('/^Ověřeno v \d{2}:\d{2} — pokladna je pořád zamčená\.$/u', $p['line']);
$mcNow = fn() => (int) lic($pdo, $LC['id'])['mismatch_count'];
$fpNow = fn() => (string) lic($pdo, $LC['id'])['install_fingerprint'];
$vunlock = fn() => $vset(['mismatch_count' => 0, 'lock_state' => 'active', 'lock_reason' => null, 'lock_until' => null]);
/** vazba otisku u dodavatele znovu na hlavní adresu $PUB (přihlášený admin), licence bez zámku */
$rebindPub = function () use ($vreset, $vset, $PUB, $pdo, $LC, $CL, $S0, $fpBound): bool {
    $vreset();
    $vset(['status' => 'active', 'rental' => 0, 'expires_at' => null]);
    @unlink("$CL/api/.pirate-flag");
    st_write($S0);
    $r = hb($PUB);
    return ($r['json']['status'] ?? '') === 'ok' && (string) lic($pdo, $LC['id'])['install_fingerprint'] === $fpBound;
};
$ins->execute(['id' => 3, 'em' => 't663-vedouci@example.invalid', 'jm' => 'Vedoucí', 'role' => 'vedouci', 'po' => 0]);
$SIDVED = bin2hex(random_bytes(16));    // vedoucí — přihlášení heslem, ne admin
file_put_contents("$TMP/sess/sess_$SIDVED", 'admin_id|i:3;admin_jmeno|s:7:"Vedouci";admin_role|s:7:"vedouci";');
$SIDPINA = bin2hex(random_bytes(16));   // účet s rolí admin přihlášený PINem (PIN session je vždy pos_only — v3.0.644)
file_put_contents("$TMP/sess/sess_$SIDPINA", 'admin_id|i:1;admin_jmeno|s:4:"T652";admin_role|s:5:"admin";pos_only_user|i:1;');
$NONADMIN = [[$SIDPOS, 'pokladní (PIN, prodavač)'], [$SIDVED, 'vedoucí (heslo)'], [$SIDPINA, 'účet admin přes PIN']];

// ── H1 R2 REPRO pod 3.0.660: přihlášená pokladní na alias adrese posílá otisk z hlavičky Host → 3× = zámek na 90 dní
file_put_contents("$TMP/app_url.txt", "https://$PUB");
$vset($V_RENT);
client_use('v3.0.660');
$mc = [];
for ($i = 0; $i < 3; $i++) {
    st_write($S_RENT);
    hb('jina-domena.example', $SIDPOS);
    $mc[] = $mcNow();
}
$row = lic($pdo, $LC['id']);
ok($mc === [1, 2, 3] && $row['lock_state'] === 'locked',
   'REPRO 3.0.660 (R2): pokladní s PINem na cizí adrese — 3× ověření (zámek pokladny: ping 402 → licenseRecheck, časovač) → neshody otisku '
   . json_encode($mc) . " a licence u dodavatele zamčená do {$row['lock_until']}");
client_use('HEAD');
ok($rebindPub(), 'úklid repra R2: zámek a počítadlo pryč, vazba otisku znovu na hlavní adresu');

// ── H2 R2 HEAD: bez plného admina z cizí adresy dodavatele nevolá; z kanonické / LAN adresy ano (LAN jako dev); plný admin beze změny
file_put_contents("$TMP/app_url.txt", "https://$PUB");
$vset($V_RENT);
$quiet = true; $det = [];
foreach ($NONADMIN as [$sid, $who]) {
    foreach (['jina-domena.example', "$PUB:443", "www.$PUB:8080"] as $h) {
        st_write($S_RENT);
        $vmark();
        $r = hb($h, $sid);
        $q = $r['code'] === 200 && ($r['json']['status'] ?? '') === 'foreign_host' && ($r['json']['full_lock'] ?? null) === true
            && ($r['json']['message'] ?? '') !== '' && !$vcalled() && $mcNow() === 0 && !file_exists($ATT) && $fpNow() === $fpBound;
        if (!$q) $det[] = "$who @ $h → {$r['raw']} | neshody " . $mcNow() . ', dodavatel ' . ($vcalled() ? 'volán' : 'ne');
        $quiet = $quiet && $q;
    }
}
ok($quiet, 'R2: přihlášený bez plného admina (pokladní PIN, vedoucí, účet admin přes PIN) z cizí adresy (alias, :443, www…:8080) → HTTP 200 '
   . 'foreign_host se stavem zámku a radou, dodavatel NEvolán, neshody 0, záznam pokusu nevznikl' . ($det ? ' | ' . implode(' | ', $det) : ''));
st_write($S_RENT);
$vmark();
$r = hb($PUB, $SIDPOS);
ok(($r['json']['status'] ?? '') === 'ok' && $vcalled() && $mcNow() === 0 && $fpNow() === $fpBound && ($r['json']['full_lock'] ?? null) === true,
   "R2: pokladní na kanonické adrese $PUB → ověří u dodavatele, otisk sedí (neshody 0), pronájem dál nezaplacený: " . $r['raw']);
$pdo->exec("UPDATE vendor_licenses SET dev_first_seen_at = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE id = {$LC['id']}");
$quiet = true; $det = [];
foreach (['192.168.1.95', 'www.kasa'] as $h) {
    st_write($S_RENT);
    $vmark();
    $r = hb($h, $SIDPOS);
    $row = lic($pdo, $LC['id']);
    $q = ($r['json']['dev'] ?? null) === true && ($row['dev_last_seen_host'] ?? '') !== 't656-znacka'
        && (string) $row['last_seen_at'] === '2000-01-01 00:00:00' && (int) $row['mismatch_count'] === 0 && (string) $row['install_fingerprint'] === $fpBound;
    if (!$q) $det[] = "$h → {$r['raw']} | dev_last_seen_host {$row['dev_last_seen_host']}, last_seen_at {$row['last_seen_at']}, neshody {$row['mismatch_count']}";
    $quiet = $quiet && $q;
}
ok($quiet, 'R2/R3: pokladní z LAN (192.168.1.95, „www.kasa“ → po normalizaci lokální „kasa“) → dev heartbeat bez otisku, neshody 0, vazba beze změny'
   . ($det ? ' | ' . implode(' | ', $det) : ''));
st_write($S_RENT);
$vmark();
$r = hb('jina-domena.example');   // PLNÝ admin
// 🐛 v3.0.668 — rozhodnutí uživatele „stejná brána": i plný admin z cizí adresy bez dodavatele (3.0.666 tu dostal key_reuse + neshodu; sekce I)
ok(($r['json']['status'] ?? '') === 'foreign_host' && ($r['json']['main_host'] ?? '') === $PUB && !$vcalled() && $mcNow() === 0,
   "R2 → 3.0.668: i PLNÝ admin z cizí adresy dodavatele nevolá (foreign_host, main_host $PUB, neshody 0): " . $r['raw']);
$vunlock();
@unlink("$CL/api/.pirate-flag");
file_put_contents("$TMP/app_url.txt", '');
st_write($S_RENT);   // bez ok_host
$vmark();
$r = hb($PUB, $SIDPOS);
ok(($r['json']['status'] ?? '') === 'host_unknown' && str_contains((string) ($r['json']['message'] ?? ''), 'správce se musí jednou přihlásit') && !$vcalled(),
   'R2/R3: bez APP_URL a bez ok_host → pokladní dostane host_unknown s radou „správce se musí jednou přihlásit“, dodavatel NEvolán: ' . $r['raw']);

// ── H3 R1: APP_URL ≠ ok_host (dodavatel navázal otisk na jinou adresu téže instalace) — kanonický je ok_host
$vreset();
$vset(['status' => 'active', 'rental' => 0, 'expires_at' => null]);
st_write($S0);
$r = hb($KASA);   // admin pracuje na kasa-test.example → dodavatel navázal otisk na ni
$fpKasa = $fpNow();
ok(($r['json']['status'] ?? '') === 'ok' && strlen($fpKasa) === 64 && $fpKasa !== $fpBound && (st_read()['ok_host'] ?? '') === $KASA,
   "R1 příprava: dodavatel navázal otisk na $KASA (ok_host = $KASA): " . $r['raw']);
file_put_contents("$TMP/app_url.txt", "https://$PUB");   // APP_URL míří na jinou adresu téže instalace
$vset($V_RENT);
client_use('v3.0.660');
$mc = [];
for ($i = 0; $i < 3; $i++) {
    st_write(['ok_host' => $KASA] + $S_RENT);
    att_clear();
    page('pos/', $PUB);
    $mc[] = $mcNow();
}
$row = lic($pdo, $LC['id']);
ok($mc === [1, 2, 3] && $row['lock_state'] === 'locked',
   "REPRO 3.0.660 (R1): APP_URL https://$PUB ≠ ok_host $KASA → brána z $PUB (APP_URL měla přednost) poslala nesedící otisk → neshody "
   . json_encode($mc) . " a zámek do {$row['lock_until']}");
client_use('HEAD');
$vunlock();
@unlink("$CL/api/.pirate-flag");
st_write(['ok_host' => $KASA] + $S_RENT);
att_clear();
$vmark();
$p = page('pos/', $PUB);
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $p['line'] === $lineForeign($KASA) && !$vcalled() && $mcNow() === 0 && $fpNow() === $fpKasa,
   "R1: ok_host $KASA má přednost před APP_URL → z $PUB brána dodavatele nevolá (neshody 0, vazba beze změny): " . $pd($p));
att_clear();
$vmark();
$p = page('pos/', $KASA);
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $vcalled() && $mcNow() === 0 && $fpNow() === $fpKasa && $okLine($p),
   "R1: z ok_host $KASA brána ověří u dodavatele, otisk sedí (neshody 0): " . $pd($p));
$vset(['status' => 'active', 'expires_at' => $paid]);
st_write(['ok_host' => $KASA] + $S_RENT);
att_clear();
$p = page('pos/', $KASA);
ok($p['code'] === 302 && (st_read()['valid_until'] ?? '') === $paid && $mcNow() === 0, "R1: po zaplacení odemkne JEDEN reload na $KASA: " . $pd($p));
ok($rebindPub(), "R1 úklid: vazba otisku znovu na $PUB");
file_put_contents("$TMP/app_url.txt", "https://$PUB");
$vset($V_RENT);
st_write(['ok_host' => '192.168.1.95'] + $S_RENT);   // lokální ok_host, jak ho z LAN zapsaly 3.0.660–3.0.665
att_clear();
$vmark();
$p = page('pos/', $PUB);
ok($p['code'] === 402 && $vcalled() && $mcNow() === 0 && $fpNow() === $fpBound && (st_read()['ok_host'] ?? '') === $PUB,
   "R1: lokální ok_host (z LAN, 3.0.660–3.0.665) se ignoruje → kanonický host z APP_URL $PUB, ověří bez neshody a zapíše veřejný ok_host: " . $pd($p));
$vset(['status' => 'active', 'rental' => 0, 'expires_at' => null]);
st_write($S0);   // bez ok_host
$r = hb('192.168.1.95');   // admin z LAN → dev heartbeat bez otisku
$okL = st_read()['ok_host'] ?? null;
client_use('v3.0.660');
st_write($S0);
hb('192.168.1.95');
$okL660 = st_read()['ok_host'] ?? null;
client_use('HEAD');
ok(($r['json']['dev'] ?? null) === true && $okL === null && $okL660 === '192.168.1.95',
   'R1: dev heartbeat z LAN ok_host nezapíše (adresu bez otisku dodavatel neověřil); 3.0.660 z LAN zapsala „kanonický“ 192.168.1.95: ' . json_encode([$okL, $okL660]));

// ── H4 R3: lokální / LAN adresa bránou projde jako dev heartbeat (nic nezamkne, po zaplacení odemkne i z LAN)
file_put_contents("$TMP/app_url.txt", "https://$PUB");
$vset($V_RENT);
$pdo->exec("UPDATE vendor_licenses SET dev_first_seen_at = DATE_SUB(NOW(), INTERVAL 30 DAY) WHERE id = {$LC['id']}");
$LAN = ['localhost', '192.168.1.95', '[fd00::1]:8080', 'www.kasa', 'kasa.local:8080'];
$quiet = true; $det = [];
foreach ($LAN as $h) {
    st_write($S_RENT);
    att_clear();
    $vmark();
    $p = page('pos/', $h);
    $row = lic($pdo, $LC['id']);
    $q = $p['code'] === 402 && $p['kind'] === 'unpaid' && $okLine($p) && ($row['dev_last_seen_host'] ?? '') !== 't656-znacka'
        && (string) $row['last_seen_at'] === '2000-01-01 00:00:00' && (int) $row['mismatch_count'] === 0 && $row['lock_state'] === 'active'
        && (string) $row['install_fingerprint'] === $fpBound;
    if (!$q) $det[] = "$h → " . $pd($p) . " | dev_last_seen_host {$row['dev_last_seen_host']}, last_seen_at {$row['last_seen_at']}, neshody {$row['mismatch_count']}";
    $quiet = $quiet && $q;
}
ok($quiet, 'R3: brána z lokální / LAN adresy (' . implode(', ', $LAN) . ") při APP_URL https://$PUB → dev heartbeat (dodavatel ho vzal jako LAN, "
   . 'bez otisku), neshody 0, vazba beze změny, zámek „Ověřeno v …“' . ($det ? ' | ' . implode(' | ', $det) : ''));
client_use('v3.0.660');
st_write($S_RENT);
att_clear();
$vmark();
$p660 = page('pos/', '192.168.1.95');
client_use('HEAD');
ok($p660['code'] === 402 && $p660['line'] === $lineForeignOld && !$vcalled(),
   "REPRO 3.0.660 (R3): tablet na LAN při APP_URL https://$PUB → brána dodavatele nevolala (cizí adresa) — po zaplacení se pokladna z LAN sama neodemkla: " . $pd($p660));
$vset(['status' => 'active', 'expires_at' => $paid]);
st_write($S_RENT);
att_clear();
$p = page('pos/', '192.168.1.95');
ok($p['code'] === 302 && (st_read()['valid_until'] ?? '') === $paid && $mcNow() === 0 && $fpNow() === $fpBound,
   'R3: po zaplacení odemkne JEDEN reload i na LAN adrese (dev heartbeat): ' . $pd($p));

// ── H5 R4: APP_URL s diakritikou → punycode jako hlavička Host z prohlížeče; bez intl rozhoduje ok_host (R1)
$vreset();
$vset($V_RENT);
@unlink("$CL/api/.pirate-flag");
file_put_contents("$TMP/app_url.txt", "https://$IDN");
$intl = function_exists('idn_to_ascii');   // stejné PHP jako php -S klienta
if (!$intl) {
    st_write($S_RENT);   // bez ok_host
    att_clear();
    $vmark();
    $p = page('pos/', $PUNY);
    ok($p['code'] === 402 && $p['line'] === $lineUnknown && !$vcalled(),
       'R4: bez rozšíření intl se APP_URL s diakritikou nepoužije (normalizace by ji zkomolila) → rada „správce se musí jednou přihlásit“, dodavatel NEvolán: ' . $pd($p));
}
file_put_contents("$TMP/idn_stub.txt", '1');   // jako s intl: náhradní idn_to_ascii v prepend (jen bez intl, jen pro testovací doménu)
st_write($S_RENT);
att_clear();
$vmark();
$p = page('pos/', $PUNY);
ok($p['code'] === 402 && $p['kind'] === 'unpaid' && $vcalled() && $mcNow() === 0 && $okLine($p) && (st_read()['ok_host'] ?? '') === $PUNY,
   "R4: APP_URL https://$IDN → kanonický host $PUNY (punycode jako hlavička Host z prohlížeče) → brána ověří u dodavatele ("
   . ($intl ? 'intl' : 'náhradní idn_to_ascii s referenčním punycode') . '): ' . $pd($p));
client_use('v3.0.660');
st_write($S_RENT);
att_clear();
$vmark();
$p660 = page('pos/', $PUNY);
client_use('HEAD');
ok($p660['code'] === 402 && $p660['line'] === $lineForeignOld && !$vcalled(),
   'REPRO 3.0.660 (R4): normalizace smazala diakritiku („kavrna-test.example“) → hlavička Host s punycode je „cizí“, brána nikdy neověřila: ' . $pd($p660));
@unlink("$TMP/idn_stub.txt");
st_write(['ok_host' => $PUNY] + $S_RENT);
att_clear();
$vmark();
$p = page('pos/', $PUNY);
ok($p['code'] === 402 && $vcalled() && $mcNow() === 0, "R4: bez intl rozhoduje ok_host ($PUNY, R1) → brána ověří i s APP_URL s diakritikou: " . $pd($p));
file_put_contents("$TMP/app_url.txt", '');
ok($rebindPub(), "R4 úklid: vazba otisku znovu na $PUB");

// ── H6 texty a klienti: stavové řádky foreign_host / host_unknown v PHP = obě pos.js; admin nehlásí „nezaplaceno“
$jsA = git_file('HEAD', 'admin/pos.js');
$jsP = git_file('HEAD', 'pos/pos.js');
$adminJs = git_file('HEAD', 'admin/admin.js');
ok(str_contains($recNow, $lineUnknown) && str_contains($recNow, $lineForeignPfx) && str_contains($jsA, $lineUnknown) && str_contains($jsA, $lineForeignPfx)
   && str_contains($jsP, $lineUnknown) && str_contains($jsP, $lineForeignPfx),
   'stavové řádky foreign_host / host_unknown: zámková stránka (PHP) = overlay v admin/pos.js i pos/pos.js (doslovně; foreign_host + hlavní adresa → I)');
ok(str_contains($adminJs, "if (r.status === 'foreign_host' || r.status === 'host_unknown') return r.message")
   && str_contains($adminJs, "['throttled', 'unreachable', 'foreign_host', 'host_unknown'].includes(r.status)"),
   'admin.js: u foreign_host / host_unknown rada ze serveru (ne „Platba zatím nebyla potvrzena“) a neověřený den se nezapíše jako ověřený');

// ═════ I) v3.0.668: rozhodnutí uživatele „stejná brána" — plný admin z cizí adresy dodavatele nevolá ═════
section('I) v3.0.668: plný admin na cizí adrese bez dodavatele (stejná brána jako pokladna / PIN), hlavní a LAN adresa beze změny');
$ALIASES = ['jina-domena.example', "$PUB:443", "www.$PUB:8080", "$PUB."];

// ── I1 REPRO pod 3.0.667: pokladna, kterou má plný admin otevřenou na aliasu (zámek pronájmu, časovač 120 s → {"auto":1}),
//    posílá otisk z hlavičky Host → 3 ověření = 3 neshody = licence zamčená na 90 dní (totéž zámek adminu: 402 → ověření po 60 s)
file_put_contents("$TMP/app_url.txt", "https://$PUB");
ok($rebindPub(), 'výchozí stav I: vazba otisku u dodavatele na hlavní adresu, bez zámku a neshod');
$vset($V_RENT);
client_use('v3.0.667');
$mc = [];
for ($i = 0; $i < 3; $i++) {
    st_write(['ok_host' => $PUB] + $S_RENT);
    hb('jina-domena.example', $SID, null, false, true);   // plný admin (heslo), tělo {"auto":1} = časovač zamčené pokladny
    $mc[] = $mcNow();
}
$row = lic($pdo, $LC['id']);
ok($mc === [1, 2, 3] && $row['lock_state'] === 'locked',
   'REPRO 3.0.667: plný admin s pokladnou otevřenou na aliasu — 3 tiky časovače zámku ({"auto":1}) → neshody otisku ' . json_encode($mc)
   . " a licence u dodavatele zamčená do {$row['lock_until']}");
client_use('HEAD');
ok($rebindPub(), 'úklid repra: zámek a počítadlo pryč, vazba otisku znovu na hlavní adresu');

// ── I2 HEAD: plný admin z cizí adresy (ručně i časovač) → foreign_host s hlavní adresou, dodavatel NEvolán, neshody 0
$vset($V_RENT);
$quiet = true; $det = []; $n = 0;
foreach ([["https://$PUB", []], ['', ['ok_host' => $PUB]]] as [$appUrl, $okSt]) {   // kanonický host z APP_URL / z ok_host (R1)
    file_put_contents("$TMP/app_url.txt", $appUrl);
    foreach ($ALIASES as $h) {
        foreach ([false, true] as $auto) {
            st_write($okSt + $S_RENT);
            $vmark();
            $r = hb($h, $SID, null, false, $auto);
            $n++;
            $q = $r['code'] === 200 && ($r['json']['status'] ?? '') === 'foreign_host' && ($r['json']['main_host'] ?? '') === $PUB
                && ($r['json']['full_lock'] ?? null) === true && str_contains((string) ($r['json']['message'] ?? ''), "hlavní adresa instalace je $PUB")
                && !$vcalled() && $mcNow() === 0 && !file_exists($ATT) && $fpNow() === $fpBound
                && (st_read()['ok_host'] ?? null) === ($okSt['ok_host'] ?? null);
            if (!$q) $det[] = ($appUrl !== '' ? 'APP_URL' : 'ok_host') . " | $h" . ($auto ? ' {auto}' : '') . " → {$r['raw']} | neshody " . $mcNow()
                . ', dodavatel ' . ($vcalled() ? 'volán' : 'ne');
            $quiet = $quiet && $q;
        }
    }
}
ok($quiet, "plný admin (heslo) z cizí adresy — $n ověření: " . implode(', ', $ALIASES) . ', ručně i časovač {"auto":1}, kanonický host z APP_URL i z ok_host '
   . "→ HTTP 200 foreign_host se stavem zámku, main_host $PUB a radou, dodavatel NEvolán, neshody 0, záznam pokusu nevznikl, ok_host beze změny"
   . ($det ? ' | ' . implode(' | ', $det) : ''));

// ── I3 požadavek uživatele: pokladna otevřená adminem na aliasu — časovač zámku po 120 s ani po mnoha ticích nenasbírá neshodu
file_put_contents("$TMP/app_url.txt", "https://$PUB");
$seq = [];
for ($i = 0; $i < 6; $i++) {
    st_write($S_RENT);
    $r = hb('jina-domena.example', $SID, null, false, true);   // záznam pokusu smazán = další tik po skončení throttlu (110 s)
    $seq[] = ($r['json']['status'] ?? '?') . '/' . $mcNow();
}
$row = lic($pdo, $LC['id']);
ok($seq === array_fill(0, 6, 'foreign_host/0') && $row['lock_state'] === 'active' && $fpNow() === $fpBound,
   'požadavek uživatele: 6 tiků časovače zámku pokladny (plný admin na aliasu, {"auto":1}) → pokaždé foreign_host bez dodavatele, neshody 0, '
   . 'licence nezamčená: ' . json_encode($seq));

// ── I4 hlavní adresa beze změny: plný admin na kanonické adrese (i „WWW.“ velkými písmeny) ověří s otiskem, bez neshody
foreach ([$PUB, 'WWW.' . strtoupper($PUB)] as $h) {
    st_write($S_RENT);
    $vmark();
    $r = hb($h, $SID);
    ok(($r['json']['status'] ?? '') === 'ok' && ($r['json']['dev'] ?? null) === false && $vcalled() && $mcNow() === 0 && $fpNow() === $fpBound
       && ($r['json']['full_lock'] ?? null) === true,
       "hlavní adresa beze změny: plný admin na $h (po normalizaci kanonický) → ověří u dodavatele s otiskem, neshody 0, pronájem dál nezaplacený: " . $r['raw']);
}

// ── I5 LAN adresa beze změny: plný admin z LAN → dev heartbeat bez otisku (nic nezamyká, vazba beze změny)
$quiet = true; $det = [];
foreach (['192.168.1.95', 'kasa.local:8080'] as $h) {
    st_write($S_RENT);
    $vmark();
    $r = hb($h, $SID);
    $row = lic($pdo, $LC['id']);
    $q = ($r['json']['dev'] ?? null) === true && ($row['dev_last_seen_host'] ?? '') !== 't656-znacka'
        && (string) $row['last_seen_at'] === '2000-01-01 00:00:00' && (int) $row['mismatch_count'] === 0 && (string) $row['install_fingerprint'] === $fpBound;
    if (!$q) $det[] = "$h → {$r['raw']} | dev_last_seen_host {$row['dev_last_seen_host']}, last_seen_at {$row['last_seen_at']}, neshody {$row['mismatch_count']}";
    $quiet = $quiet && $q;
}
ok($quiet, 'LAN adresa beze změny: plný admin z 192.168.1.95 / kasa.local:8080 → dev heartbeat bez otisku, neshody 0, vazba beze změny'
   . ($det ? ' | ' . implode(' | ', $det) : ''));

// ── I6 kanonická adresa neznámá (bez ok_host i APP_URL): plný admin ověří jako dřív (bootstrap) a zapíše ok_host; pak už brána
file_put_contents("$TMP/app_url.txt", '');
$vreset();   // dodavatel bez vazby otisku (nová instalace / po odemčení u dodavatele) — první přijatý heartbeat ji vytvoří
$vset(['status' => 'active', 'rental' => 0, 'expires_at' => null]);
@unlink("$CL/api/.pirate-flag");
st_write($S0);   // bez ok_host
$vmark();
$r = hb($PUB, $SID);
ok(($r['json']['status'] ?? '') === 'ok' && $vcalled() && $fpNow() === $fpBound && $mcNow() === 0 && (st_read()['ok_host'] ?? '') === $PUB,
   "neznámá kanonická adresa: plný admin na $PUB ověří jako dřív (bootstrap) → dodavatel naváže otisk, zapíše se ok_host $PUB: " . $r['raw']);
$vmark();
$r = hb('jina-domena.example', $SID);
ok(($r['json']['status'] ?? '') === 'foreign_host' && ($r['json']['main_host'] ?? '') === $PUB && !$vcalled() && $mcNow() === 0,
   "po zápisu ok_host už platí brána: plný admin z jina-domena.example → foreign_host (main_host $PUB), dodavatel NEvolán: " . $r['raw']);

// ── I7 admin.js: u foreign_host / host_unknown banner podle uloženého stavu (admin_pirate_status), neodstranit (node)
$trigRe = '/async function triggerLicenseHeartbeatIfDue\(force\) \{.*?\n\}\n/s';
$fnTrig = preg_match($trigRe, $adminJs, $m) ? $m[0] : '';
$fnTrig667 = preg_match($trigRe, git_file('v3.0.667', 'admin/admin.js'), $m) ? $m[0] : '';
ok($fnTrig !== '' && $fnTrig667 !== '', 'admin.js: triggerLicenseHeartbeatIfDue (HEAD i 3.0.667) nalezena');
if ($node !== '' && $fnTrig !== '' && $fnTrig667 !== '') {
    file_put_contents("$TMP/trig.js", "Date.prototype.toYMD = function () { return '2026-12-13'; };\n"
        . "async function run(src, status) {\n"
        . "  const store = {}, calls = []; let removed = false;\n"
        . "  const localStorage = { getItem: k => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = v; }, removeItem: k => { delete store[k]; } };\n"
        . "  const document = { getElementById: id => id === 'appek-pirate-nag' ? { remove: () => { removed = true; } } : null };\n"
        . "  const api = async (p) => { calls.push(p); return p.startsWith('license_heartbeat.php') ? { status } : { pirate_flag: true, reason: 'x', message: 'm' }; };\n"
        . "  const renderPirateNagBanner = () => calls.push('banner'), renderKeySupersededBanner = () => calls.push('superseded');\n"
        . "  const f = new Function('localStorage', 'document', 'api', 'renderPirateNagBanner', 'renderKeySupersededBanner', 'console',\n"
        . "    src + '\\nreturn triggerLicenseHeartbeatIfDue;')(localStorage, document, api, renderPirateNagBanner, renderKeySupersededBanner, { warn: () => {} });\n"
        . "  await f(false);\n"
        . "  return { banner: calls.includes('banner'), removed, day: 'appek_heartbeat_last_date' in store };\n"
        . "}\n"
        . "(async () => { const src = JSON.parse(process.argv[2]), out = {};\n"
        . "  for (const [k, s] of Object.entries(src)) { out[k] = {}; for (const st of ['foreign_host', 'host_unknown', 'ok']) out[k][st] = await run(s, st); }\n"
        . "  process.stdout.write(JSON.stringify(out)); })();\n");
    $o = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$TMP/trig.js") . ' '
        . escapeshellarg(json_encode(['now' => $fnTrig, 'old' => $fnTrig667])) . ' 2>&1'), true);
    $want = ['banner' => true, 'removed' => false, 'day' => false];
    ok(($o['now']['foreign_host'] ?? null) === $want && ($o['now']['host_unknown'] ?? null) === $want
       && ($o['now']['ok'] ?? null) === ['banner' => false, 'removed' => true, 'day' => true],
       'admin.js (node): foreign_host / host_unknown → banner podle uloženého pirátského příznaku, neodstraní ho, den se nezapíše jako ověřený; '
       . 'ok → banner pryč, den zapsán: ' . json_encode($o['now'] ?? null));
    ok(($o['old']['foreign_host'] ?? null) === ['banner' => false, 'removed' => true, 'day' => false],
       'REPRO 3.0.667 (node): u foreign_host pirátský banner ODSTRANIL — plnému adminovi na aliasu by od 3.0.668 zmizel: ' . json_encode($o['old']['foreign_host'] ?? null));
} else {
    echo "  (node nenalezen — chování admin.js přeskočeno)\n";
}

// ── I8 texty: stavový řádek foreign_host s hlavní adresou — zámková stránka (PHP) = pos.js (node); stará rada „…ať se přihlásí administrátor“ pryč
$fnSt = preg_match('/function licenseLockStatus\(lic, manual\) \{.*?\n  \}\n/s', $bA, $m) ? $m[0] : '';
$phpLine = fn_src($recNow, 'license_pos_lock_status_line(array $res): string');
ok($fnSt !== '' && $phpLine !== '', 'pos.js: licenseLockStatus a api/_license_recheck.php: license_pos_lock_status_line nalezeny');
if ($phpLine !== '') eval(str_replace('function license_pos_lock_status_line(', 'function t668_status_line(', $phpLine));
$stCases = [['status' => 'foreign_host', 'main_host' => $PUB], ['status' => 'foreign_host', 'main_host' => 'kasa-test.example:8443'],
            ['status' => 'foreign_host'], ['status' => 'host_unknown']];
$phpLines = function_exists('t668_status_line') ? array_map('t668_status_line', $stCases) : [];
ok($phpLines !== [] && $phpLines[0] === $lineForeign($PUB) && $phpLines[1] === $lineForeign('kasa-test.example:8443')
   && $phpLines[2] === "$lineForeignPfx." && $phpLines[3] === $lineUnknown,
   'zámková stránka (PHP): foreign_host = rada s hlavní adresou (bez ní jen rada), host_unknown beze změny: ' . json_encode($phpLines, JSON_UNESCAPED_UNICODE));
if ($node !== '' && $fnSt !== '') {
    file_put_contents("$TMP/stline.js", $fnSt . "\nconst c = JSON.parse(process.argv[2]);\nprocess.stdout.write(JSON.stringify(c.map(x => licenseLockStatus(x, true))));\n");
    $jsLines = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$TMP/stline.js") . ' ' . escapeshellarg(json_encode($stCases)) . ' 2>&1'), true);
    ok($jsLines === $phpLines, 'stavový řádek foreign_host / host_unknown: zámková stránka (PHP) = overlay pos.js (node; licenční blok obou pos.js je shodný): '
       . json_encode($jsLines, JSON_UNESCAPED_UNICODE));
}
foreach (['api/_license_recheck.php' => $recNow, 'admin/pos.js' => $jsA, 'pos/pos.js' => $jsP] as $f => $src) {
    ok(!str_contains($src, $lineForeignOld) && !str_contains($src, 'nebo ať licenci ověří administrátor'),
       "$f: u cizí adresy už žádná rada „…nebo ať se přihlásí / ověří administrátor“ (z cizí adresy neověří ani administrátor)");
}

// ═════ chyby serverů ═════
section('servery');
$log = (string) @file_get_contents("$TMP/php-errors.log");
ok(!preg_match('/PHP (Fatal|Parse) error/', $log), 'žádná fatální chyba v php -S (dodavatel i klient)');
if ($fails > 0 && $log !== '') echo "  (php-errors.log)\n" . substr($log, -3000) . "\n";

echo "\n" . ($fails === 0 ? "✅ OK" : "❌ CHYBY") . " — $oks prošlo, $fails selhalo  (scratch DB $SCR + $SCRC se teď smažou"
   . (getenv('KEEP_T652') ? ' — KEEP_T652: ne' : '') . ")\n";
exit($fails === 0 ? 0 : 1);
