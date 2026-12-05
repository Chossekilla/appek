<?php
/**
 * 📡 VENDOR HEARTBEAT — public endpoint pro customer instalace.
 *
 * URL: https://vendor.appek.cz/heartbeat.php (POST JSON)
 *
 * Customer admin posílá denně (cron-style trigger z admin loginu) tento payload:
 *   {
 *     "license_key": "APPEK-XXXX-...",  // nebo null
 *     "install_url": "https://customer.com",
 *     "install_host": "customer.com",
 *     "app_version": "2.1.0",
 *     "php_version": "8.2.10",
 *     "b2b_count": 42,
 *     "orders_count": 1834,
 *     "days_since_install": 120,
 *     "admin_email": "admin@customer.com" // pro outreach pokud pirate
 *   }
 *
 * Server logika:
 *   - klíč chybí / neplatný format → pirate (no_key / invalid_format)
 *   - klíč není ve vendor_licenses → pirate (unknown_key)
 *   - klíč je revoked / expired ALE customer ho používá → pirate (revoked_used / expired_used)
 *   - klíč existuje, ALE host nesedí s předchozími heartbeaty → pirate (key_reuse)
 *   - jinak → legit: update vendor_licenses.last_seen_* a vlož do vendor_license_heartbeats
 *   - 🆕 v3.0.652 dev:1 z lokální / LAN adresy → JEN platnost licence (vendor_hb_dev_reply):
 *     bez vazby na otisk, bez pirátské kontroly, vendor_licenses beze změny
 *
 * Response:
 *   { "status": "ok" | "pirate", "license_status": "active|expired|revoked|unknown",
 *     "message": "..." }
 *
 * NEPOTŘEBUJE LOGIN — public API endpoint (rate-limited via Cloudflare/IP).
 */

require_once __DIR__ . '/_lib.php';

/**
 * 🐛 v3.0.650 — expires_at pro klienta. Licence BEZ DATA (koupená = navždy) → '' místo null:
 *   instalace v3.0.301–3.0.643 ukládají `expires_at ?? předchozí` → explicitní null jim NECHÁ staré
 *   datum (po převodu licencí na „navždy" by se jim po něm vypnuly balíčky). '' berou všechny verze
 *   jako „bez expirace" (license_validity: !$vu → active), od v3.0.644 se '' mapuje na null.
 *   Licence neexistuje → null (klient si nechá, co měl — beze změny).
 */
function vendor_hb_expires($licenseRow) {
    if (!$licenseRow) return null;
    $exp = $licenseRow['expires_at'] ?? null;
    return ($exp === null || $exp === '') ? '' : (string) $exp;
}

/**
 * 🆕 v3.0.652 — LOKÁLNÍ / LAN adresa instalace. Zrcadlo klientského license_host_is_local()
 *   (api/_license_enforce.php) — měnit OBĚ. Vstup = host z install_url („název:port" / „[IPv6]:port",
 *   viz vendor_hb_url_host): normalizovaný install_host IPv6 závorky ztrácí (port pak nejde oddělit).
 * 🐛 v3.0.655 — IP přesně (filter_var + rozsahy), název jen podle KONCOVKY (dřív prefix „10." / „127."
 *   pustil i 10.pekarna.cz nebo 127.0.0.1.nip.io — L5); + název bez tečky, .home.arpa, .internal,
 *   100.64/10, 169.254/16, fc00::/7, fe80::/10 (L8).
 */
function vendor_hb_is_dev_host(string $host): bool {
    $h = rtrim(strtolower(trim($host)), '.');
    if ($h === '') return false;
    if ($h[0] === '[') {                                        // [IPv6] / [IPv6]:port
        $end = strpos($h, ']');
        return $end !== false && vendor_hb_ip_is_local(substr($h, 1, $end - 1));
    }
    if (substr_count($h, ':') > 1) {                            // IPv6 bez závorek
        return filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && vendor_hb_ip_is_local($h);
    }
    $h = preg_replace('/:\d*$/', '', $h);                       // port
    if (filter_var($h, FILTER_VALIDATE_IP) !== false) return vendor_hb_ip_is_local($h);
    if (!preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $h)) return false;
    if (strpos($h, '.') === false) return true;                 // název bez tečky = jen v LAN
    foreach (['.local', '.lan', '.test', '.localhost', '.home.arpa', '.internal'] as $suf) {
        if (substr($h, -strlen($suf)) === $suf) return true;
    }
    return false;
}

/** 🆕 v3.0.655 — zrcadlo license_ip_is_local(): loopback, RFC 1918, CGNAT, link-local, ULA (přesně po bitech). */
function vendor_hb_ip_is_local(string $ip): bool {
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    if (strlen($bin) === 16 && strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) $bin = substr($bin, 12);   // ::ffff:a.b.c.d
    $nets = strlen($bin) === 4
        ? [['127.0.0.0', 8], ['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['100.64.0.0', 10], ['169.254.0.0', 16]]
        : [['::1', 128], ['fc00::', 7], ['fe80::', 10]];
    foreach ($nets as [$net, $bits]) {
        $n = inet_pton($net);
        $full = intdiv($bits, 8);
        if (strncmp($bin, $n, $full) !== 0) continue;
        $rest = $bits % 8;
        if ($rest === 0) return true;
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        if ((ord($bin[$full]) & $mask) === (ord($n[$full]) & $mask)) return true;
    }
    return false;
}

/**
 * 🆕 v3.0.655 (L7) — host z install_url (jen http/https), pokud po STEJNÉ normalizaci jako install_host
 *   sedí s ním; jinak ''. Klient ≥ 3.0.652 posílá obojí ze stejné hlavičky Host → nesoulad = podvržený
 *   nebo poškozený požadavek → nejde dev větví (plná kontrola níž).
 */
function vendor_hb_url_host(string $installUrl, string $installHost): string {
    $p = parse_url($installUrl);
    if (!is_array($p) || empty($p['host']) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) return '';
    $h = strtolower((string) $p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');
    $norm = preg_replace('/[^a-z0-9\.\-:]/', '', preg_replace('/^www\./', '', $h));
    return ($norm !== '' && $norm === $installHost) ? $h : '';
}

/**
 * 🆕 v3.0.652 — odpověď na heartbeat z LOKÁLNÍ / LAN instalace (klient ≥ 3.0.652 posílá dev:1, bez otisku).
 *   Jen PLATNOST licence: datum (vendor_hb_expires), pronájem, balíček zdarma, výzva k novému klíči,
 *   odvolání (v3.0.655) a první kontakt z LAN (dev_first_seen, v3.0.655 — začátek grace u klienta).
 *   Žádná vazba na otisk ani adresu, žádný záznam mezi piráty; z vendor_licenses se mění JEN sloupce
 *   dev_* (v3.0.655): last_seen_host / install_url / otisk patří veřejné instalaci a čte je kontrola key_reuse níž.
 *   Proč bez vazby: stejná LAN instalace se otevírá přes víc adres (localhost / 192.168.x / název.local)
 *   a hybrid jede se stejným klíčem i v cloudu → vazba by zamykala legitimní provoz.
 *   Neznámý / neplatný klíč → odpověď BEZ expires_at (klient si nechá, co měl).
 *   $hb = ['install_url', 'install_host', 'app_version', 'php_version', 'ip'] — jen pro záznam heartbeatu.
 */
function vendor_hb_dev_reply(PDO $pdo, string $key, array $hb): array {
    $reply = ['status' => 'ok', 'dev' => 1, 'license_status' => 'unknown', 'reason' => null,
              'message' => 'Lokální instalace — ověřena jen platnost licence.'];
    if ($key === '' || !license_format_valid($key) || !license_valid($key)) {
        $reply['reason'] = $key === '' ? 'no_key' : 'invalid_format';
        return $reply;
    }
    $st = $pdo->prepare("SELECT * FROM vendor_licenses WHERE license_key = :k LIMIT 1");
    $st->execute(['k' => $key]);
    $row = $st->fetch() ?: null;
    $superseded = false;
    if (!$row) {
        // starý klíč po reissue (v3.0.644) patří ke své licenci
        // 🐛 v3.0.655 (L3) — na LAN BEZ OHLEDU NA STÁŘÍ: není tu vazba na instalaci, kterou by lhůta
        //   SUPERSEDED_GRACE_DAYS chránila. Dřív po 30 dnech 'unknown_key' → výzva k novému klíči zmizela,
        //   datum zamrzlo a zaplacený pronájem se po čase zamkl.
        try {
            $sh = $pdo->prepare("SELECT license_id FROM vendor_license_key_history
                                 WHERE license_key = :k ORDER BY superseded_at DESC LIMIT 1");
            $sh->execute(['k' => $key]);
            $h = $sh->fetch() ?: null;
            if ($h) {
                $sl = $pdo->prepare("SELECT * FROM vendor_licenses WHERE id = :id LIMIT 1");
                $sl->execute(['id' => $h['license_id']]);
                $row = $sl->fetch() ?: null;
                $superseded = $row !== null;
            }
        } catch (Throwable $e) { /* tabulka historie klíčů ještě neexistuje */ }
    }
    if (!$row) {
        $reply['reason'] = 'unknown_key';
        return $reply;
    }
    // 🐛 v3.0.655 (L4) — ODVOLÁNÍ = jen záměrný krok dodavatele (vendor_licenses.status 'revoked'). Klient pak
    //   vypne placené balíčky (core a balíček zdarma jedou; POS Kasa jen jako balíček zdarma). NIKDY podle lock_state: ten se nastaví sám po 3 neshodách
    //   otisku (hybrid LAN + cloud, migrace serveru) a vracel by falešné zámky. Výzva k novému klíči
    //   u odvolané licence nedává smysl (i nový klíč je odvolaný).
    $revoked = ($row['status'] ?? '') === 'revoked';
    if ($revoked) $superseded = false;
    $host = substr((string) ($hb['install_host'] ?? ''), 0, 255);
    // 🆕 v3.0.655 (L1/L7) — první a poslední kontakt z LAN ve VLASTNÍCH sloupcích (kontrola key_reuse čte
    //   install_url / last_seen_host / otisk, tyhle ne). dev_first_seen = začátek grace u klienta: pronájem,
    //   který byl u dodavatele po datu už před aktualizací na 3.0.652+, se nezamkne hned po prvním kontaktu.
    //   updated_at = updated_at → heartbeat nemění „naposledy upraveno" licence.
    $firstSeen = null;
    try {
        $pdo->prepare("UPDATE vendor_licenses SET dev_first_seen_at = COALESCE(dev_first_seen_at, NOW()), dev_last_seen_at = NOW(),
                       dev_last_seen_host = :h, dev_last_seen_version = :v, updated_at = updated_at WHERE id = :id")
            ->execute(['h' => $host, 'v' => substr((string) ($hb['app_version'] ?? ''), 0, 32) ?: null, 'id' => $row['id']]);
        $firstSeen = !empty($row['dev_first_seen_at']) ? substr((string) $row['dev_first_seen_at'], 0, 10) : date('Y-m-d');
    } catch (Throwable $e) { /* sloupce zakládá vendor_ensure_pirate_columns — bez nich jen bez grace od prvního kontaktu */ }
    try {
        // 🐛 v3.0.655 (L7) — rolling záznam (30 dní): JEDEN řádek na licenci + adresu + den (dřív každý požadavek
        //   bez limitu = nový řádek), max 20 adres na licenci za den. Úklid i na dev cestě.
        $vals = ['lk' => $key, 'url' => substr((string) ($hb['install_url'] ?? ''), 0, 500),
                 'av' => substr((string) ($hb['app_version'] ?? ''), 0, 32) ?: null,
                 'pv' => substr((string) ($hb['php_version'] ?? ''), 0, 32) ?: null, 'ip' => $hb['ip'] ?? null];
        $sel = $pdo->prepare("SELECT id FROM vendor_license_heartbeats WHERE license_id = :lid AND install_host = :h
                              AND seen_at >= CURDATE() ORDER BY id DESC LIMIT 1");
        $sel->execute(['lid' => $row['id'], 'h' => $host]);
        $hid = (int) $sel->fetchColumn();
        if ($hid > 0) {
            $pdo->prepare("UPDATE vendor_license_heartbeats SET license_key = :lk, install_url = :url, app_version = :av,
                           php_version = :pv, ip = :ip, seen_at = NOW() WHERE id = :id")->execute($vals + ['id' => $hid]);
        } else {
            $cnt = $pdo->prepare("SELECT COUNT(*) FROM vendor_license_heartbeats WHERE license_id = :lid AND seen_at >= CURDATE()");
            $cnt->execute(['lid' => $row['id']]);
            if ((int) $cnt->fetchColumn() < 20) {
                $pdo->prepare("INSERT INTO vendor_license_heartbeats (license_id, license_key, install_url, install_host, app_version, php_version, ip)
                               VALUES (:lid, :lk, :url, :host, :av, :pv, :ip)")->execute($vals + ['lid' => $row['id'], 'host' => $host]);
            }
        }
        $pdo->exec("DELETE FROM vendor_license_heartbeats WHERE seen_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    } catch (Throwable $e) { /* záznam nesmí shodit odpověď */ }
    $out = [
        'status'         => $superseded ? 'superseded' : 'ok',
        'dev'            => 1,
        'license_status' => ($row['status'] ?? '') ?: 'unknown',
        'reason'         => $superseded ? 'key_superseded' : ($revoked ? 'revoked' : null),
        'message'        => $superseded
            ? 'Dodavatel vydal pro tuto licenci nový klíč (změna balíčků). Vložte ho v Nastavení → Balíčky → Aktualizovat klíč.'
            // 🐛 v3.0.657 (N3) — POS Kasa je placený balíček (Restaurace): jede dál jen jako balíček zdarma (ne u pronájmu)
            : ($revoked ? (!empty($row['rental'])
                ? 'Licence byla dodavatelem odvolána — core běží dál; placené balíčky jsou vypnuté, včetně POS Kasy.'
                : 'Licence byla dodavatelem odvolána — core a balíček zdarma běží dál; placené balíčky jsou vypnuté, včetně POS Kasy, pokud není balíčkem zdarma.')
              : $reply['message']),
        'expires_at'     => vendor_hb_expires($row),
        'free_package'   => $row['free_package'] ?? null,
        'rental'         => !empty($row['rental']) ? 1 : 0,
        'revoked'        => $revoked ? 1 : 0,
    ];
    if ($firstSeen !== null) $out['dev_first_seen'] = $firstSeen;
    return $out;
}

// 🐛 v3.0.644 — jak dlouho po reissue se starý klíč ještě přijímá (jen z původní instalace)
const SUPERSEDED_GRACE_DAYS = 30;

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST only']);
    exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

$key       = strtoupper(trim($data['license_key'] ?? ''));
$installUrl  = trim($data['install_url']  ?? '');
$installHost = strtolower(trim($data['install_host'] ?? parse_url($installUrl, PHP_URL_HOST) ?? ''));
$appVersion  = trim($data['app_version']  ?? '');
$phpVersion  = trim($data['php_version']  ?? '');
$b2bCount    = isset($data['b2b_count']) ? (int) $data['b2b_count'] : null;
$ordersCount = isset($data['orders_count']) ? (int) $data['orders_count'] : null;
$daysSince   = isset($data['days_since_install']) ? (int) $data['days_since_install'] : null;
$adminEmail  = trim($data['admin_email'] ?? '');
$ip          = $_SERVER['REMOTE_ADDR'] ?? null;
// 🆕 v2.6.1 — Install fingerprint (HMAC z install_url + DB_NAME + install_timestamp)
$fingerprint = trim($data['install_fingerprint'] ?? '');

// Normalizace install_host
$installHost = preg_replace('/^www\./', '', $installHost);
$installHost = preg_replace('/[^a-z0-9\.\-:]/', '', $installHost);
if ($installHost === '') {
    http_response_code(400);
    echo json_encode(['error' => 'Missing install_host']);
    exit;
}

try {
    $pdo = vendor_db();

    // 🆕 v3.0.652 — lokální / LAN instalace (klient ≥ 3.0.652 posílá dev:1 bez otisku): jen platnost
    //   licence, žádná vazba na instalaci ani pirátská kontrola (viz vendor_hb_dev_reply). Příznak platí
    //   jen u opravdu lokální adresy — veřejná doména jde vždy plnou kontrolou níž.
    // 🐛 v3.0.655 (L7) — adresa z install_url (http/https) musí sedět s install_host; o lokální adrese se
    //   rozhoduje z ní (zachová [IPv6] i port).
    $devUrlHost = !empty($data['dev']) ? vendor_hb_url_host($installUrl, $installHost) : '';
    if ($devUrlHost !== '' && vendor_hb_is_dev_host($devUrlHost)) {
        echo json_encode(vendor_hb_dev_reply($pdo, $key, [
            'install_url' => $installUrl, 'install_host' => $installHost,
            'app_version' => $appVersion, 'php_version' => $phpVersion, 'ip' => $ip,
        ]), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─── Klasifikace ─────────────────────────────────────────────
    $reason = null;       // pokud pirate → důvod
    $licenseRow = null;
    $licenseStatus = 'unknown';
    $superseded = false;     // 🐛 v3.0.644 — starý (vydaný) klíč po reissue, z původní instalace
    $vendorLock = false;     // 🐛 v3.0.644 — licence je u vendora zamčená/odvolaná → klient vynutí 423
    $customMessage = null;

    if ($key === '') {
        $reason = 'no_key';
    } elseif (!license_format_valid($key)) {
        $reason = 'invalid_format';
    } elseif (!license_valid($key)) {
        $reason = 'invalid_format';
    } else {
        // Najdi v DB
        $stmt = $pdo->prepare("SELECT * FROM vendor_licenses WHERE license_key = :k LIMIT 1");
        $stmt->execute(['k' => $key]);
        $licenseRow = $stmt->fetch();

        if (!$licenseRow && $key === 'APPEK-BED9-RG9D-MRV8-AAA9-8FBC') {
            // 🚑 v3.0.416 SELF-SEED — oficiální DEMO klíč (build-zip.sh ho zapisuje do
            //   demo/api/config.local.php při každém master deployi). Musí ve vendor_licenses
            //   existovat VŽDY; po opravě heartbeat transportu (v411) první průchozí heartbeat
            //   odhalil, že řádek chybí → demo.appek.cz se zamklo na unknown_key.
            //   Idempotentní: založí se jen když chybí; revoked/expired stav se NEpřepisuje.
            $pdo->prepare("INSERT INTO vendor_licenses (license_key, customer_name, customer_email, install_url, note, status, expires_at)
                           VALUES (:k, 'APPEK Demo', 'demo@appek.cz', 'https://demo.appek.cz', 'Interní demo instance — seed z heartbeat.php (v3.0.416)', 'active', NULL)")
                ->execute(['k' => $key]);
            $stmt = $pdo->prepare("SELECT * FROM vendor_licenses WHERE license_key = :k LIMIT 1");
            $stmt->execute(['k' => $key]);
            $licenseRow = $stmt->fetch();
        }

        // 🐛 v3.0.644 — REISSUE (přidání/odebrání balíčku) přepíše license_key v řádku licence
        //   na nový klíč. Dokud zákazník nový klíč nevloží, posílá heartbeat ten starý → dřív
        //   'unknown_key' → celoobrazovkový zámek. Teď přijmeme JEN klíč, který jsme opravdu vydali:
        //   reissue (vendor/api.php) zapíše starý klíč do vendor_license_key_history i s tehdejším
        //   fingerprintem/hostem. NE dohledání podle náhodné části — LICENSE_SALT je veřejná
        //   v customer kódu, takže kdo zná náhodnou část, spočítá si klíč s libovolnými balíčky.
        //   Starý klíč platí jako 'superseded' max SUPERSEDED_GRACE_DAYS po reissue a jen z
        //   instalace, kde běžel (fingerprint/host); jinak key_reuse / unknown_key jako dřív.
        $supersededHist = null;
        if (!$licenseRow) {
            try {
                $sh = $pdo->prepare("SELECT h.*, DATEDIFF(NOW(), h.superseded_at) AS dni_od_reissue
                                     FROM vendor_license_key_history h WHERE h.license_key = :k
                                     ORDER BY h.superseded_at DESC LIMIT 1");
                $sh->execute(['k' => $key]);
                $supersededHist = $sh->fetch() ?: null;
                if ($supersededHist) {
                    $sl = $pdo->prepare("SELECT * FROM vendor_licenses WHERE id = :id LIMIT 1");
                    $sl->execute(['id' => $supersededHist['license_id']]);
                    $licenseRow = $sl->fetch() ?: null;
                    if (!$licenseRow) $supersededHist = null;
                }
            } catch (Throwable $e) {
                $supersededHist = null;   // tabulka historie ještě neexistuje (žádný reissue od v3.0.644)
            }
        }

        if ($supersededHist) {
            $licenseStatus = $licenseRow['status'] ?: 'unknown';
            if ($licenseRow['status'] === 'revoked'
                || in_array($licenseRow['lock_state'] ?? 'active', ['locked', 'revoked'], true)) {
                // Odvolaná / zamčená licence → i starý klíč je odvolaný.
                $reason = 'revoked_used';
                $vendorLock = true;
            } elseif ((int) ($supersededHist['dni_od_reissue'] ?? 0) > SUPERSEDED_GRACE_DAYS) {
                // Po lhůtě se starý klíč chová jako neznámý (zákazník má mít nový klíč vložený).
                $reason = 'unknown_key';
                $customMessage = 'Licenční klíč byl nahrazen novým před více než ' . SUPERSEDED_GRACE_DAYS
                    . ' dny — vložte nový klíč (Nastavení → Balíčky → Aktualizovat klíč) nebo kontaktujte dodavatele.';
            } else {
                // Vazba na instalaci, kde starý klíč běžel (fingerprint obsahuje i klíč → po reissue
                //   se na aktuálním řádku nuluje, proto porovnáváme s historií).
                $histFp   = (string) ($supersededHist['install_fingerprint'] ?? '');
                $histHost = strtolower((string) ($supersededHist['last_seen_host'] ?? ''));
                if ($histHost === '' && !empty($supersededHist['install_url'])) {
                    $histHost = strtolower(parse_url($supersededHist['install_url'], PHP_URL_HOST) ?: '');
                }
                $histHost = preg_replace('/^www\./', '', $histHost);
                if ($histFp !== '') {
                    if ($fingerprint === '' || !hash_equals($histFp, $fingerprint)) $reason = 'key_reuse';
                } elseif ($histHost !== '' && $installHost !== $histHost) {
                    $reason = 'key_reuse';
                }
                if (!$reason) $superseded = true;   // → legit update níž + odpověď 'superseded'
            }
        } elseif (!$licenseRow) {
            $reason = 'unknown_key';
        } else {
            $licenseStatus = $licenseRow['status'] ?: 'unknown';
            if ($licenseRow['status'] === 'revoked') {
                $reason = 'revoked_used';
            } else {
                // 🆕 v3.0.302 — VYPRŠENÍ (status='expired') NENÍ pirátství: nepadá do pirate větve.
                //   Heartbeat vrátí status='ok' + license_status='expired' + expires_at → appka udělá
                //   grace (14 dní, balíčky ještě jedou) a pak vypne JEN placené balíčky (core a balíček zdarma jedou dál).
                //   Fingerprint binding (anti-piracy) běží i tak — vypršelá licence na cizí doméně = pirát.
                // 🆕 v2.6.1 — FINGERPRINT BINDING (anti-piracy enforcement)
                //
                // First-use bind: pokud license ještě nemá fingerprint, zapíšeme tento.
                // Druhé použití klíče = mismatch → flag pirate (key_reuse).
                $storedFingerprint = $licenseRow['install_fingerprint'] ?? '';
                $mismatchCount     = (int) ($licenseRow['mismatch_count'] ?? 0);

                if (!$storedFingerprint && $fingerprint) {
                    // FIRST USE — bind fingerprint na tento install
                    $pdo->prepare("
                        UPDATE vendor_licenses
                        SET install_fingerprint = :fp,
                            fingerprint_first_seen = NOW(),
                            install_url = :url
                        WHERE id = :id
                    ")->execute([
                        'fp'  => $fingerprint,
                        'url' => $installUrl,
                        'id'  => $licenseRow['id'],
                    ]);
                } elseif ($storedFingerprint && $fingerprint && $storedFingerprint !== $fingerprint) {
                    // FINGERPRINT MISMATCH — někdo používá klíč z jiné instalace
                    $mismatchCount++;
                    $pdo->prepare("UPDATE vendor_licenses SET mismatch_count = :mc WHERE id = :id")
                        ->execute(['mc' => $mismatchCount, 'id' => $licenseRow['id']]);

                    // Po 3 mismatch v řadě → LOCK
                    if ($mismatchCount >= 3) {
                        $vendorLock = true;
                        $pdo->prepare("
                            UPDATE vendor_licenses
                            SET lock_state = 'locked',
                                lock_reason = 'Fingerprint mismatch — klíč použit z jiné instalace',
                                lock_until = DATE_ADD(NOW(), INTERVAL 90 DAY)
                            WHERE id = :id
                        ")->execute(['id' => $licenseRow['id']]);
                    }
                    $reason = 'key_reuse';
                } elseif ($storedFingerprint && $fingerprint && $storedFingerprint === $fingerprint) {
                    // OK match — reset mismatch counter (legitimate use)
                    if ($mismatchCount > 0) {
                        $pdo->prepare("UPDATE vendor_licenses SET mismatch_count = 0 WHERE id = :id")
                            ->execute(['id' => $licenseRow['id']]);
                    }
                }

                // Legacy host check (pro back-compat pokud chybí fingerprint)
                $registeredHost = '';
                if (!empty($licenseRow['install_url'])) {
                    $registeredHost = strtolower(parse_url($licenseRow['install_url'], PHP_URL_HOST) ?: '');
                    $registeredHost = preg_replace('/^www\./', '', $registeredHost);
                }
                $lastSeenHost = strtolower((string)($licenseRow['last_seen_host'] ?? ''));

                if (!$reason && $registeredHost && $installHost !== $registeredHost
                    && $lastSeenHost && $installHost !== $lastSeenHost) {
                    $reason = 'key_reuse';
                }

                // 🆕 v2.6.1 — Pokud je license LOCKED (z předchozího mismatch), vrať lock command
                if (in_array($licenseRow['lock_state'] ?? 'active', ['locked', 'revoked'], true)) {
                    $reason = 'revoked_used';  // klient zobrazí "Klíč zablokován"
                    $vendorLock = true;
                }
            }
        }
    }

    // ─── Pokud pirate → log + response ───────────────────────────
    if ($reason !== null) {
        $pdo->prepare("
            INSERT INTO vendor_pirate_installs
              (install_url, install_host, license_key_attempted, reason, matched_license_id,
               app_version, php_version, admin_emails, customer_b2b_count, ip_first, ip_last)
            VALUES
              (:url, :host, :key, :reason, :lid, :av, :pv, :em, :b2b, :ip, :ip2)
            ON DUPLICATE KEY UPDATE
              last_seen = NOW(),
              heartbeat_count = heartbeat_count + 1,
              app_version = :av2,
              php_version = :pv2,
              ip_last = :ip3,
              customer_b2b_count = :b2b2,
              admin_emails = CASE
                WHEN admin_emails IS NULL OR admin_emails = '' THEN :em2
                ELSE admin_emails
              END
        ")->execute([
            'url'   => $installUrl,
            'host'  => $installHost,
            'key'   => $key !== '' ? $key : null,
            'reason'=> $reason,
            'lid'   => $licenseRow['id'] ?? null,
            'av'    => $appVersion ?: null,
            'pv'    => $phpVersion ?: null,
            'em'    => $adminEmail ? json_encode([$adminEmail], JSON_UNESCAPED_UNICODE) : null,
            'b2b'   => $b2bCount,
            'ip'    => $ip,
            'ip2'   => $ip,
            'av2'   => $appVersion ?: null,
            'pv2'   => $phpVersion ?: null,
            'ip3'   => $ip,
            'b2b2'  => $b2bCount,
            'em2'   => $adminEmail ? json_encode([$adminEmail], JSON_UNESCAPED_UNICODE) : null,
        ]);

        echo json_encode([
            'status'         => 'pirate',
            'license_status' => $licenseStatus,
            'reason'         => $reason,
            'message'        => $customMessage ?? match ($reason) {
                'no_key'         => 'Instalace bez licence — kontaktujte dodavatele.',
                'invalid_format' => 'Neplatný formát licenčního klíče.',
                'unknown_key'    => 'Licenční klíč není v naší databázi.',
                'key_reuse'      => 'Tento klíč je registrovaný pro jinou doménu.',
                'revoked_used'   => 'Tento klíč byl odvolán.',
                'expired_used'   => 'Tato licence vypršela — obnovte ji.',
                default          => 'Pirate install.',
            },
            // 🆕 v3.0.387 P1-C — pošli expires_at i v pirate větvi (když licence existuje), ať si klient
            //   nepřepíše datum na null fallbackem (locked = i legit migrace serveru, viz P1-A/P1-B unlock).
            // 🐛 v3.0.650 — licence bez data → '' (ne null), viz vendor_hb_expires()
            'expires_at'     => vendor_hb_expires($licenseRow),
            // 🆕 pronájem flag i v pirate větvi (locked = i legit migrace serveru) — ať klient neztratí rental
            'rental'         => !empty($licenseRow['rental']) ? 1 : 0,
            // 🐛 v3.0.644 — licence je u nás zamčená (3× mismatch / lock_state / revoked) → klient
            //   vynutí 423 i na serveru; samotný key_reuse pod limitem je jen varování.
            'vendor_lock'    => $vendorLock ? 1 : 0,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─── Legit heartbeat → update vendor_licenses + insert do _heartbeats ──
    $pdo->prepare("
        UPDATE vendor_licenses SET
          last_seen_at = NOW(),
          last_seen_host = :host,
          last_seen_version = :ver,
          heartbeat_count = heartbeat_count + 1
        WHERE id = :id
    ")->execute([
        'host' => $installHost,
        'ver'  => $appVersion ?: null,
        'id'   => $licenseRow['id'],
    ]);

    $pdo->prepare("
        INSERT INTO vendor_license_heartbeats
          (license_id, license_key, install_url, install_host, app_version, php_version,
           customer_b2b_count, customer_orders_count, days_since_install, ip)
        VALUES
          (:lid, :lk, :url, :host, :av, :pv, :b2b, :orders, :days, :ip)
    ")->execute([
        'lid'    => $licenseRow['id'],
        'lk'     => $key,
        'url'    => $installUrl,
        'host'   => $installHost,
        'av'     => $appVersion ?: null,
        'pv'     => $phpVersion ?: null,
        'b2b'    => $b2bCount,
        'orders' => $ordersCount,
        'days'   => $daysSince,
        'ip'     => $ip,
    ]);

    // 🆕 Fáze 1A — ulož admin e-maily → instalace (pro vendor/resolve.php = centrální login mobilní appky)
    $emails = $data['admin_emails'] ?? [];
    if (!is_array($emails)) $emails = [];
    if ($adminEmail !== '' && !in_array($adminEmail, $emails, true)) $emails[] = $adminEmail; // back-compat
    $nazevInst = preg_replace('/^https?:\/\//', '', (string) $installUrl);
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_install_emails (
            email VARCHAR(190) NOT NULL, install_url VARCHAR(255) NOT NULL, license_id INT NULL,
            nazev VARCHAR(190) NULL, updated_at DATETIME NOT NULL,
            PRIMARY KEY (email, install_url), INDEX idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $insEm = $pdo->prepare("INSERT INTO vendor_install_emails (email, install_url, license_id, nazev, updated_at)
            VALUES (:e, :u, :lid, :n, NOW())
            ON DUPLICATE KEY UPDATE license_id = VALUES(license_id), nazev = VALUES(nazev), updated_at = NOW()");
        foreach ($emails as $em) {
            $em = strtolower(trim((string) $em));
            if ($em === '' || !filter_var($em, FILTER_VALIDATE_EMAIL)) continue;
            $insEm->execute(['e' => $em, 'u' => $installUrl, 'lid' => $licenseRow['id'], 'n' => $nazevInst]);
        }
    } catch (Throwable $e) { /* heartbeat nesmí spadnout kvůli tomuhle */ }

    // Cleanup: heartbeats starší 30 dnů smaž (rolling window)
    try {
        $pdo->exec("DELETE FROM vendor_license_heartbeats WHERE seen_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
    } catch (Throwable $e) { /* ignore */ }

    // 🐛 v3.0.644 — starý klíč po reissue prošel stejným legit zápisem (last_seen, heartbeats,
    //   install_emails pro resolve mobilní appky) → u vendora nevypadá jako „ztichlý" zákazník.
    echo json_encode([
        'status'         => $superseded ? 'superseded' : 'ok',
        'license_status' => $licenseStatus,
        'reason'         => $superseded ? 'key_superseded' : null,
        'message'        => $superseded
            ? 'Dodavatel vydal pro tuto licenci nový klíč (změna balíčků). Vložte ho v Nastavení → Balíčky → Aktualizovat klíč.'
            : 'Heartbeat zaznamenán.',
        'expires_at'     => vendor_hb_expires($licenseRow),  // 🐛 v3.0.650 — bez data → ''
        // 🎁 v3.0.647 — balíček zdarma ke core: po vypršení roční licence jede dál
        'free_package'   => $licenseRow['free_package'] ?? null,
        // 🆕 PRONÁJEM (my.appek.cz): rental=1 → klient po grace hard-lockne CELOU appku (ne jen balíčky).
        'rental'         => !empty($licenseRow['rental']) ? 1 : 0,
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    error_log('vendor heartbeat: ' . $e->getMessage());
    echo json_encode(['error' => 'Server error']);
}
