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
 * 🆕 v3.0.652 — LOKÁLNÍ / LAN adresa instalace (localhost, 127.x, ::1, 10.x, 192.168.x, 172.16–31.x,
 *   *.local / *.lan / *.test / *.localhost). Zrcadlo klientského license_is_dev_host()
 *   (api/_license_enforce.php), ale nad UŽ normalizovaným install_host (IPv6 bez [], případně s :portem).
 */
function vendor_hb_is_dev_host(string $host): bool {
    $host = strtolower(trim($host));
    if (preg_match('/^::1(:\d+)?$/', $host)) return true;      // IPv6 loopback (normalizace zahodila [])
    $host = preg_replace('/:\d+$/', '', $host);                 // port
    if ($host === '') return false;
    if ($host === 'localhost' || $host === '127.0.0.1') return true;
    if (preg_match('/(\.local|\.test|\.localhost|\.lan)$/', $host)) return true;
    if (preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host)) return true;
    return false;
}

/**
 * 🆕 v3.0.652 — odpověď na heartbeat z LOKÁLNÍ / LAN instalace (klient ≥ 3.0.652 posílá dev:1, bez otisku).
 *   Jen PLATNOST licence: datum (vendor_hb_expires), pronájem, balíček zdarma, výzva k novému klíči.
 *   Žádná vazba na otisk ani adresu, žádný záznam mezi piráty a vendor_licenses se NEMĚNÍ:
 *   last_seen_host / install_url / otisk patří veřejné instalaci a čte je kontrola key_reuse níž.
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
        // starý klíč po reissue (v3.0.644) — v lhůtě patří ke své licenci, po ní je neznámý
        try {
            $sh = $pdo->prepare("SELECT license_id, DATEDIFF(NOW(), superseded_at) AS dni FROM vendor_license_key_history
                                 WHERE license_key = :k ORDER BY superseded_at DESC LIMIT 1");
            $sh->execute(['k' => $key]);
            $h = $sh->fetch() ?: null;
            if ($h && (int) $h['dni'] <= SUPERSEDED_GRACE_DAYS) {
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
    // Odvolaná / zamčená licence: výzva k novému klíči nedává smysl (i nový klíč je odvolaný).
    //   Zámek za odvolání se na LAN neprovádí (jako dřív) — klient jen uloží platnost.
    $revoked = ($row['status'] ?? '') === 'revoked'
        || in_array($row['lock_state'] ?? 'active', ['locked', 'revoked'], true);
    if ($revoked) $superseded = false;
    try {
        // jen rolling záznam (30 dní); vendor_licenses.last_seen_* se NEpřepisuje (viz výše)
        $pdo->prepare("INSERT INTO vendor_license_heartbeats (license_id, license_key, install_url, install_host, app_version, php_version, ip)
                       VALUES (:lid, :lk, :url, :host, :av, :pv, :ip)")
            ->execute(['lid' => $row['id'], 'lk' => $key, 'url' => (string) ($hb['install_url'] ?? ''),
                       'host' => (string) ($hb['install_host'] ?? ''), 'av' => ($hb['app_version'] ?? '') ?: null,
                       'pv' => ($hb['php_version'] ?? '') ?: null, 'ip' => $hb['ip'] ?? null]);
    } catch (Throwable $e) { /* záznam nesmí shodit odpověď */ }
    return [
        'status'         => $superseded ? 'superseded' : 'ok',
        'dev'            => 1,
        'license_status' => ($row['status'] ?? '') ?: 'unknown',
        'reason'         => $superseded ? 'key_superseded' : null,
        'message'        => $superseded
            ? 'Dodavatel vydal pro tuto licenci nový klíč (změna balíčků). Vložte ho v Nastavení → Balíčky → Aktualizovat klíč.'
            : $reply['message'],
        'expires_at'     => vendor_hb_expires($row),
        'free_package'   => $row['free_package'] ?? null,
        'rental'         => !empty($row['rental']) ? 1 : 0,
    ];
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
    if (!empty($data['dev']) && vendor_hb_is_dev_host($installHost)) {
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
                //   grace (14 dní, balíčky ještě jedou) a pak vypne JEN balíčky (core/POS jede dál).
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
