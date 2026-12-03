<?php
/**
 * 📡 LICENSE HEARTBEAT (customer-side) — denně se hlásí vendoru s aktuálním stavem instalace.
 *
 * URL: /api/license_heartbeat.php (POST, admin-authenticated)
 *
 * Spouští se 1× denně automaticky z admin loginu (admin.js detekuje:
 * pokud localStorage.appek_heartbeat_date != dnes → fetch tento endpoint).
 *
 * Payload odesílaný na vendor.appek.cz/heartbeat.php obsahuje JEN technické statistiky —
 * NIKDY zákaznická data (jména/emaily zákazníků, produkty, ceny, objednávky).
 *
 * Response je důležitá: customer admin podle toho ví, jestli instalace je legit nebo
 * pirate. Pirate flag se uloží do api/.pirate-flag a admin UI zobrazí varovný banner.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_authz.php';
require_once __DIR__ . '/_license.php';
require_once __DIR__ . '/_license_enforce.php';

// 🐛 v3.0.411 — session_start() otevíral DEFAULT (PHPSESSID) session, ale admin login
//   žije v APPEKSID (session_secure_start) → ctx vždy prázdný → 403 „admin only" na
//   KAŽDÉM loadu adminu = denní klientský heartbeat nikdy neproběhl.
session_secure_start();
header('Content-Type: application/json; charset=UTF-8');

// Admin-only — nesmí volat anonym
$ctx = aktualni_uzivatel_z_session();
if (!$ctx) {
    http_response_code(403);
    echo json_encode(['error' => 'admin only']);
    exit;
}
if (($ctx['role'] ?? '') !== 'admin') {
    // 🐛 v3.0.644 — když je appka ZAMČENÁ (pronájem po grace = 402, locked/revoked = 423),
    //   smí ověření u vendora spustit i ne-admin role (vedoucí/prodavač na pokladně), ať se po
    //   zaplacení appka odemkne sama a nečeká se do zítřka. Mimo zámek zůstává admin-only.
    //   Throttle: max 1× za 60 s (vendor nemá být spamován z každého zamčeného zařízení).
    $zamceno = (function_exists('license_full_lock') && license_full_lock())
        || (function_exists('license_enforce_check') && (function ($e) { return empty($e['ok']) || !empty($e['soft_lock']); })(license_enforce_check()));
    $last = (int) (license_state_load()['last_check'] ?? 0);
    if (!$zamceno) {
        http_response_code(403);
        echo json_encode(['error' => 'admin only']);
        exit;
    }
    if ($last > 0 && (time() - $last) < 60) {
        echo json_encode(['status' => 'throttled', 'message' => 'Ověření proběhlo před chvílí — zkus to za minutu.',
            'full_lock' => (bool) (license_validity()['full_lock'] ?? false),
            'enforce_ok' => (bool) (license_enforce_check()['ok'] ?? true)], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// 🆕 v3.0.652 — LOKÁLNÍ / LAN instalace (license_is_dev_host: localhost, 127.x, 10.x, 192.168.x,
//   172.16–31.x, *.local / *.lan / *.test): heartbeat se POSÍLÁ, ale jen kvůli PLATNOSTI licence
//   (datum, pronájem, balíček zdarma, výzva k novému klíči). Příznak dev, BEZ otisku instalace a bez
//   e-mailů/statistik → dodavatel nic neváže na instalaci (stejná LAN instalace má víc adres: localhost /
//   192.168.x / název.local; hybrid jede se stejným klíčem i v cloudu) a nehlídá pirátství.
//   Pirátství ani odvolání dev host dál NEzamyká (license_enforce_check), vypršelý pronájem ANO
//   (license_validity). v3.0.437–3.0.651 se z dev hostu neposílalo vůbec → pronájem se na LAN nikdy
//   nezamkl a dřív uložené datum se nikdy nesmazalo. Starší dodavatel (bez dev větve) bez otisku
//   nepočítá neshody → nic nezamkne.
$devHost = license_is_dev_host();

// 🆕 v3.0.655 (L9) — lokální vývoj / testy: heartbeat VYPNUTÝ (APPEK_HEARTBEAT_DISABLED v config.local.php
//   nebo v prostředí; platí jen na lokální / LAN adrese, viz license_heartbeat_disabled) → dodavatel se
//   nekontaktuje a stav licence se nemění. Od 3.0.652 by jinak lokální admin denně volal ostrého dodavatele.
if (license_heartbeat_disabled()) {
    session_write_close();
    echo json_encode(['status' => 'disabled', 'dev' => true,
        'message' => 'Heartbeat licence je na této lokální instalaci vypnutý (APPEK_HEARTBEAT_DISABLED) — dodavatel se nekontaktuje.',
        'full_lock' => (bool) (license_validity()['full_lock'] ?? false),
        'enforce_ok' => (bool) (license_enforce_check()['ok'] ?? true)], JSON_UNESCAPED_UNICODE);
    exit;
}

// 🆕 v3.0.652 — session už nepotřebujeme → uvolni její zámek HNED. Volání dodavatele trvá až 10 s
//   (timeout) a souborová session by po tu dobu blokovala ostatní požadavky téhož admina — teď nově
//   i na LAN bez internetu, kde se dřív heartbeat vůbec neposílal.
session_write_close();

// Vendor URL (kam posíláme heartbeat) — konfigurabilní pro test, default production
$vendorUrl = defined('APPEK_VENDOR_HEARTBEAT_URL')
    ? APPEK_VENDOR_HEARTBEAT_URL
    : 'https://vendor.appek.cz/heartbeat.php';

try {
    $pdo = db(); // 🐛 v3.0.411 — db_connect() NEEXISTUJE (Call to undefined) → 500;
                 //   bug byl skrytý za session-403 (endpoint se za auth nikdy nedostal).

    // ─── Sbírej technické statistiky (ne zákaznická data) ─────────
    $licenseKey = defined('APP_LICENSE_KEY') ? APP_LICENSE_KEY : '';
    $appVersion = defined('APP_VERSION')      ? APP_VERSION : '';
    $phpVersion = PHP_VERSION;

    $host = $_SERVER['HTTP_HOST'] ?? gethostname();
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $installUrl = $scheme . '://' . $host;

    $payload = [
        'license_key'        => $licenseKey,
        'install_url'        => $installUrl,
        'install_host'       => preg_replace('/^www\./', '', strtolower($host)),
        'app_version'        => $appVersion,
        'php_version'        => $phpVersion,
    ];

    if ($devHost) {
        // 🆕 v3.0.652 — lokální / LAN: jen platnost licence (bez otisku, e-mailů a statistik, viz výše)
        $payload['dev'] = 1;
    } else {
        $b2bCount    = null;
        $ordersCount = null;
        $daysSince   = null;

        try { $b2bCount    = (int) $pdo->query("SELECT COUNT(*) FROM odberatele WHERE login_email IS NOT NULL AND login_email <> ''")->fetchColumn(); } catch (Throwable $e) {}
        try { $ordersCount = (int) $pdo->query("SELECT COUNT(*) FROM objednavky")->fetchColumn(); } catch (Throwable $e) {}
        try {
            $firstOrder = $pdo->query("SELECT MIN(DATE(vytvoreno)) FROM objednavky")->fetchColumn();
            if ($firstOrder) {
                $daysSince = (int) ((time() - strtotime($firstOrder)) / 86400);
            }
        } catch (Throwable $e) {}

        $payload += [
            'b2b_count'          => $b2bCount,
            'orders_count'       => $ordersCount,
            'days_since_install' => $daysSince,
            'admin_email'        => $ctx['email'] ?? '',
            'admin_emails'       => (function () {
                // 🆕 Fáze 1A — všechny admin e-maily (pro centrální login mobilní appky / vendor resolve)
                try {
                    $rows = db()->query("SELECT email FROM admin_users WHERE email IS NOT NULL AND email != ''")->fetchAll(PDO::FETCH_COLUMN);
                    return array_values(array_unique(array_map('strtolower', array_map('trim', $rows))));
                } catch (Throwable $e) { return []; }
            })(),
            // 🆕 v2.6.1 — Anti-piracy install fingerprint (HMAC unikátní per install)
            'install_fingerprint' => license_install_fingerprint(),
        ];
    }

    // ─── HTTP POST → vendor ───────────────────────────────────────
    $ch = curl_init($vendorUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT      => 'APPEK-Heartbeat/' . $appVersion,
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($resp === false || $http >= 400) {
        // Nepodařilo se připojit — neblokuje admin, jen log
        echo json_encode([
            'status'  => 'unreachable',
            'message' => 'Vendor server nedostupný — heartbeat odložen.',
            'http'    => $http,
            'error'   => $err,
        ]);
        exit;
    }

    $vendorReply = json_decode($resp, true);
    if (!is_array($vendorReply)) {
        echo json_encode(['status' => 'unreachable', 'message' => 'Neplatná odpověď vendora.']);
        exit;
    }

    // ─── Pokud pirate → ulož flag pro admin UI ─────────────────────
    $pirateFlagFile = __DIR__ . '/.pirate-flag';
    // 🐛 v3.0.644 — 'superseded' = starý klíč po reissue (dodavatel vydal nový s jinými balíčky).
    //   NENÍ pirátství → žádný flag ani zámek, jen výzva k vložení nového klíče (key_superseded ve stavu).
    $superseded = (($vendorReply['status'] ?? '') === 'superseded');
    // 🆕 v3.0.652 — lokální / LAN instalace se za pirátství NEzamyká a nedostane pirátský příznak.
    //   (Dodavatel ≥ 3.0.652 jí 'pirate' ani nepošle; starší by mohl kvůli adrese → ignorovat.)
    $pirate = (($vendorReply['status'] ?? '') === 'pirate') && !$devHost;
    if ($pirate) {
        $flagData = [
            'reason'   => $vendorReply['reason'] ?? 'unknown',
            'message'  => $vendorReply['message'] ?? '',
            'flagged_at' => date('c'),
            'license_status' => $vendorReply['license_status'] ?? 'unknown',
        ];
        @file_put_contents($pirateFlagFile, json_encode($flagData, JSON_PRETTY_PRINT));
    } elseif (!$devHost) {
        // Vyčisti pirate flag pokud existoval (instalace se srovnala)
        // 🐛 v3.0.655 (L6) — jen z VEŘEJNÉ adresy: heartbeat z lokální / LAN adresy (i podvržený Host) ho
        //   nesmaže; na dev hostu se pirát stejně nehlásí (admin_pirate_status) ani nevynucuje.
        if (file_exists($pirateFlagFile)) {
            @unlink($pirateFlagFile);
        }
    }

    // 🆕 v2.6.1 — Ulož license_state cache (anti-tamper HMAC)
    //    Mapování reason → state:
    //      no_key / unknown_key / invalid_format → state="locked" (rychlý lock)
    //      key_reuse / revoked_used / expired_used → state="locked"
    //      OK → state="active"
    $newState = 'active';
    $newReason = null;
    // 🐛 v3.0.644 — `hard` = zámek, který server VYNUCUJE (423 na admin API vč. POS, viz
    //   license_enforce_check). Jen jednoznačné stavy: odvolaný klíč (revoked_used — sem spadá
    //   i vendor lock_state po 3 mismatchích), vendor výslovně hlásí zámek (vendor_lock), nebo
    //   klíč, který dodavatel nikdy nevydal (unknown_key). key_reuse POD limitem vendora
    //   (dočasná doména *.hostingersite.com, migrace serveru, přejmenovaná DB…) = jen klientský
    //   overlay/varování, pokladna a API jedou dál.
    $hard = 0;
    if ($pirate) {
        $reason = $vendorReply['reason'] ?? '';
        if ($reason === 'revoked_used' || $reason === 'unknown_key' || !empty($vendorReply['vendor_lock'])) $hard = 1;
        if ($reason === 'expired_used') {
            // 🆕 v3.0.301 — VYPRŠENÍ ≠ pirátství: nezamyká celý admin, jen balíčky (přes valid_until).
            $newState = 'active';
        } elseif ($reason === 'revoked_used') {
            $newState = 'revoked';
        } elseif (in_array($reason, ['key_reuse', 'unknown_key'], true)) {
            $newState = 'locked';
        } else {
            $newState = 'locked';
        }
        $newReason = $vendorReply['message'] ?? $reason;
    }
    // 🆕 v3.0.301 — ulož valid_until (= expires_at od vendora) pro roční expiraci.
    //   Když vendor pole nepošle, zachovej předchozí (neztratit datum mezi heartbeaty).
    $prevState = license_state_load();
    // 🐛 v3.0.655 — PLATNOST licence: to jediné, co smí změnit heartbeat z lokální / LAN adresy (viz níž)
    $validity = [
        // 🐛 v3.0.644 — vendor posílá klíč expires_at VŽDY; explicitní null = licence bez expirace (∞).
        //   Dřív `?? prev` při null vzalo STARÉ datum → po zrušení expirace (převod na doživotní)
        //   se po starém datu + grace vypnuly balíčky / zamkl pronájem. Fallback jen když klíč chybí.
        //   Pirate odpověď BEZ nalezené licence (no_key/unknown_key → license_status 'unknown')
        //   o expiraci nic neví → tam se předchozí datum zachová.
        'valid_until' => (array_key_exists('expires_at', $vendorReply)
                && (($vendorReply['status'] ?? '') !== 'pirate'
                    || !in_array($vendorReply['license_status'] ?? 'unknown', ['unknown', '', null], true)))
            ? (($vendorReply['expires_at'] === '' || $vendorReply['expires_at'] === null) ? null : (string) $vendorReply['expires_at'])
            : ($prevState['valid_until'] ?? null),
        'rental'      => $vendorReply['rental'] ?? ($prevState['rental'] ?? 0),
        // 🎁 v3.0.647 — balíček zdarma ke core (jede i po vypršení roční licence)
        'free_package' => array_key_exists('free_package', $vendorReply) ? $vendorReply['free_package'] : ($prevState['free_package'] ?? null),  // 🆕 pronájem flag (my.appek.cz) — po grace hard-lock
        // 🐛 v3.0.655 (L3) — výzva k novému klíči NEZMIZÍ, když dodavatel starý klíč už nezná (unknown_key):
        //   zákazník nový klíč pořád nevložil (dřív výzva zmizela, datum zamrzlo a zámek pronájmu mátl).
        'key_superseded' => ($superseded || (($vendorReply['reason'] ?? '') === 'unknown_key' && !empty($prevState['key_superseded']))) ? 1 : 0,
        'last_check'  => time(),
    ];
    if ($devHost) {
        // 🐛 v3.0.655 (L6) — LOKÁLNÍ / LAN adresa: jen platnost. Stav zámku (state / reason / hard / lock_until)
        //   zůstává, jak ho zapsal heartbeat z veřejné adresy — dřív podvržená hlavička Host (localhost) trvale
        //   smazala tvrdý zámek dodavatele. Na dev hostu se zámek stejně nevynucuje (license_enforce_check).
        //   Rozbitý soubor stavu (tampered) se nepřebírá.
        $base = empty($prevState['tampered']) ? $prevState : [];
        unset($base['_checksum'], $base['tampered']);
        $base += ['state' => 'active', 'reason' => null, 'hard' => 0, 'lock_until' => null];
        // 🆕 v3.0.655 (L1) — první kontakt LAN instalace s dodavatelem: grace nejdřív od něj (license_validity)
        $gf = (string) ($vendorReply['dev_first_seen'] ?? '');
        $validity['grace_from'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $gf) ? $gf : ($prevState['grace_from'] ?? null);
        // 🆕 v3.0.655 (L4) — záměrně odvolaná licence → placené balíčky vypnuté, core a POS jedou dál.
        //   Odpověď bez pole (neznámý klíč, starší dodavatel) → předchozí hodnota.
        $validity['revoked'] = array_key_exists('revoked', $vendorReply)
            ? (empty($vendorReply['revoked']) ? 0 : 1) : (int) ($prevState['revoked'] ?? 0);
        license_state_save(array_merge($base, $validity));
    } else {
        license_state_save(array_merge([
            'state'       => $newState,
            'reason'      => $newReason,
            'hard'        => $hard,
            'lock_until'  => $vendorReply['lock_until'] ?? null,
        ], $validity));
    }
    // Aktuální stav zámků PO uložení (bez per-request cache license_full_lock) → klient podle toho
    //   pozná, jestli se appka odemkla (např. po zaplacení pronájmu) a může stránku obnovit.
    $valNow = license_validity();
    $enfNow = license_enforce_check();

    // Update timestamp posledního heartbeatu (pro client-side detekci)
    @file_put_contents(__DIR__ . '/.heartbeat-last', date('c'));

    echo json_encode([
        // 🆕 v3.0.652 — na lokální / LAN instalaci se pirátská odpověď (jen starší dodavatel) nehlásí
        'status'      => (!$pirate && ($vendorReply['status'] ?? '') === 'pirate') ? 'ok' : ($vendorReply['status'] ?? 'ok'),
        'dev'         => $devHost,
        'license_status' => $vendorReply['license_status'] ?? null,
        'reason'      => $vendorReply['reason'] ?? null,
        'message'     => $vendorReply['message'] ?? '',
        'expires_at'  => $vendorReply['expires_at'] ?? null,
        'key_superseded' => !empty($validity['key_superseded']),   // 🆕 v3.0.655 — zámek ukáže „vložte nový klíč"
        'pirate_flag' => file_exists($pirateFlagFile),
        'full_lock'   => (bool) ($valNow['full_lock'] ?? false),
        'enforce_ok'  => (bool) ($enfNow['ok'] ?? true),
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {
    http_response_code(500);
    error_log('license_heartbeat: ' . $e->getMessage());
    echo json_encode(['error' => 'Server error', 'message' => $e->getMessage()]);
}
