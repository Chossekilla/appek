<?php
/**
 * 🔒 LICENSE ENFORCE — anti-piracy install fingerprinting (v2.6.1).
 *
 * Generuje deterministický install fingerprint který:
 *   - Je UNIKÁTNÍ per customer install (HMAC z hosting domain + DB name + install timestamp)
 *   - Se NEMĚNÍ mezi requesty (deterministicky vychází z server config)
 *   - Lze ho ověřit u vendora přes heartbeat
 *
 * Pokud customer zkopíruje admin/ + b2b/ + license_key na jiný hosting:
 *   - HOST + DB jméno bude jiné → fingerprint se změní
 *   - Vendor server zjistí mismatch → flag pirate, lock po 3 výskytech
 *
 * Stará data necháváme nedotčená.
 */

require_once __DIR__ . '/config.php';

/**
 * Vrátí deterministický fingerprint této instalace.
 * Komponenty:
 *   - host (HTTP_HOST), bez www. prefix
 *   - DB_NAME
 *   - install timestamp (.installed file mtime)
 *   - APP_LICENSE_KEY (pro bind na konkrétní klíč)
 *
 * Hash: SHA-256 HMAC s LICENSE_SALT, vrací 64 hex chars.
 */
function license_install_fingerprint(): string {
    static $cached = null;
    if ($cached !== null) return $cached;

    require_once __DIR__ . '/_license.php';

    $host = strtolower($_SERVER['HTTP_HOST'] ?? gethostname() ?: 'unknown');
    $host = preg_replace('/^www\./', '', $host);
    $host = preg_replace('/[^a-z0-9\.\-:]/', '', $host);

    $dbName = defined('DB_NAME') ? DB_NAME : 'no_db';

    // Install timestamp — file mtime instalovaného flaglu (vytvořen při install.php)
    $installedFile = __DIR__ . '/.installed';
    $installTs = file_exists($installedFile) ? filemtime($installedFile) : 0;

    $licenseKey = defined('APP_LICENSE_KEY') ? APP_LICENSE_KEY : '';

    $material = $host . '|' . $dbName . '|' . $installTs . '|' . $licenseKey;
    $hash = hash_hmac('sha256', $material, LICENSE_SALT);
    $cached = $hash;
    return $hash;
}

/**
 * License state cache file (binární, hashovaný).
 *
 * Po každém heartbeatu zapíše JSON:
 *   { state: 'active'|'locked'|'grace'|'revoked',
 *     reason: '...',
 *     lock_until: 'YYYY-MM-DD HH:MM:SS' nebo null,
 *     last_check: timestamp,
 *     checksum: HMAC ověření že soubor nebyl ručně upraven }
 *
 * Customer admin NEMŮŽE soubor smazat aby obešel lock — pokud chybí, admin.js
 * forknul heartbeat synchronně a vyžaduje fresh state.
 */
function license_state_path(): string {
    return __DIR__ . '/.license-state.json';
}

function license_state_load(): array {
    $path = license_state_path();
    if (!file_exists($path)) {
        return ['state' => 'active', 'reason' => null, 'lock_until' => null, 'last_check' => 0];
    }
    $raw = @file_get_contents($path);
    $data = json_decode($raw, true);
    if (!is_array($data)) return ['state' => 'active', 'last_check' => 0];

    // Verify HMAC checksum (anti-tamper)
    require_once __DIR__ . '/_license.php';
    $checksum = $data['_checksum'] ?? '';
    unset($data['_checksum']);
    $expected = hash_hmac('sha256', json_encode($data, JSON_UNESCAPED_UNICODE), LICENSE_SALT);
    if (!$checksum || !hash_equals($expected, $checksum)) {
        // Tampered — treat as locked! (klientský overlay + vynucený heartbeat ho přepíše verdiktem vendora)
        // 🐛 v3.0.644 — `tampered` = server NEvynucuje 423 jen kvůli rozbitému souboru stavu (poškozený
        //   zápis / jiný LICENSE_SALT po migraci) bez potvrzení od vendora — jinak by při nedostupném
        //   vendoru zůstala celá instalace vč. pokladny zamčená. last_check 0 → heartbeat proběhne hned.
        return ['state' => 'locked', 'reason' => 'Tampered license state file', 'last_check' => 0, 'tampered' => true];
    }
    return $data;
}

function license_state_save(array $state): void {
    require_once __DIR__ . '/_license.php';
    $state['last_check'] = time();
    $clean = $state;
    unset($clean['_checksum']);
    $checksum = hash_hmac('sha256', json_encode($clean, JSON_UNESCAPED_UNICODE), LICENSE_SALT);
    $state['_checksum'] = $checksum;
    @file_put_contents(license_state_path(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    @chmod(license_state_path(), 0600);
}

/**
 * Server-side gate — pokud license_state = locked, vrátí 423 (Locked) všem admin endpointům.
 * Voláno z _admin_auth.php require_admin().
 * 🐛 v3.0.644 — dřív se ve skutečnosti NEvolalo nikde (docblock lhal); teď ho require_admin()
 *   opravdu volá (423 + allowlist heartbeat/license_update, viz _admin_auth.php).
 *
 * Grace period: pokud lock_until > NOW, ale je v grace (např. 7 dnů), admin uvidí warning
 * ale ještě funguje.
 */
/**
 * 🛠️ v3.0.437 — Je aktuální host vývojový (localhost / privátní síť)?
 * Dev stroj NIKDY není reálný zákazník → nemá smysl ho anti-pirát gate-ovat.
 * Bezpečné: produkce běží na veřejné doméně; útočník servírující reálným uživatelům
 * nemůže být na localhostu. Používá se pro výjimku ze zámku za pirátství/odvolání.
 * 🆕 v3.0.652 — heartbeat z dev hostu se POSÍLÁ, ale jen kvůli platnosti licence (dev:1, bez otisku,
 *   viz license_heartbeat.php) → vypršelý pronájem se zamkne i na LAN a staré datum se smaže.
 *   Stejnou adresu pozná i dodavatel (vendor_hb_is_dev_host ve vendor/heartbeat.php) — měnit OBĚ.
 */
function license_is_dev_host(): bool {
    $host = strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '');
    $host = preg_replace('/:\d+$/', '', $host);            // strip port
    $host = trim($host, '[]');                             // strip IPv6 brackets
    if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1') return true;
    if (preg_match('/(\.local|\.test|\.localhost|\.lan)$/', $host)) return true;   // dev TLD
    if (preg_match('/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[01])\.)/', $host)) return true; // privátní IP
    return false;
}

function license_enforce_check(): array {
    // 🛠️ v3.0.437 — DEV/localhost výjimka: lokální vývoj se NIKDY nezamyká.
    if (license_is_dev_host()) {
        return ['ok' => true, 'state' => 'active', 'dev' => true];
    }

    $state = license_state_load();
    $now = time();

    // 🐛 v3.0.644 — server (require_admin → 423, i pro POS) vynucuje jen TVRDÝ zámek potvrzený
    //   vendorem: `hard` z heartbeatu (revoked_used / vendor_lock / unknown_key). Starší soubory
    //   stavu bez pole `hard`: 'revoked' vzniká jen z revoked_used → tvrdý; 'locked' (key_reuse
    //   po PRVNÍM mismatchi, vendor zamyká až po 3) → jen varování. Tampered soubor → nevynucovat
    //   (rozhodne příští heartbeat, který stav přepíše odpovědí vendora).
    $hard = !empty($state['tampered']) ? false
        : (array_key_exists('hard', $state) ? !empty($state['hard']) : (($state['state'] ?? '') === 'revoked'));
    if (($state['state'] === 'locked' || $state['state'] === 'revoked') && $hard) {
        return [
            'ok' => false,
            'state' => $state['state'],
            'reason' => $state['reason'] ?? 'License locked',
            'message' => 'Licenční klíč byl zablokován. Kontaktujte dodavatele systému.',
        ];
    }

    return ['ok' => true, 'state' => $state['state'] ?? 'active',
        'soft_lock' => ($state['state'] ?? '') === 'locked' || ($state['state'] ?? '') === 'revoked'];
}

// ════════════════════════════════════════════════════════════
// 🆕 v3.0.301 — ROČNÍ EXPIRACE LICENCE (expirace ≠ pirátství)
//   valid_until (= vendorReply.expires_at) ukládá heartbeat do .license-state.json.
//   Po vypršení + grace se vypnou JEN add-on balíčky (core/POS jede dál) — NE full lock.
//   Bez valid_until → vždy 'active' (zpětně kompatibilní, žádná expirace).
// ════════════════════════════════════════════════════════════
const LICENSE_GRACE_DAYS = 14;  // po vypršení appka + balíčky ještě jedou (s varováním)
const LICENSE_WARN_DAYS  = 30;  // kolik dní předem začít upozorňovat

/**
 * Stav platnosti licence dle valid_until.
 *   active        — platí, >30 dní do konce
 *   expiring_soon — platí, ≤30 dní do konce (žluté upozornění)
 *   grace         — vypršela, ale v grace období (≤14 dní) → balíčky JEŠTĚ jedou (červené upozornění)
 *   expired       — po grace → balíčky VYPNUTÉ (core jede dál)
 * Vrací: ['expiry_state','valid_until','days_left','packages_active']
 */
function license_validity(): array {
    $state = license_state_load();
    $vu = $state['valid_until'] ?? null;
    // 🆕 PRONÁJEM (my.appek.cz): rental=1 → po grace se zamkne CELÁ appka (ne jen balíčky).
    //    Roční/perpetual licence: rental prázdné → chování beze změny.
    $rental = !empty($state['rental']);
    if (!$vu || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $vu)) {
        return ['expiry_state' => 'active', 'valid_until' => null, 'days_left' => null, 'packages_active' => true, 'rental' => $rental, 'full_lock' => false];
    }
    $now = time();
    $exp = strtotime($vu . ' 23:59:59');
    $graceEnd = $exp + LICENSE_GRACE_DAYS * 86400;
    if ($now <= $exp) {
        $daysLeft = (int) ceil(($exp - $now) / 86400);
        return ['expiry_state' => $daysLeft <= LICENSE_WARN_DAYS ? 'expiring_soon' : 'active', 'valid_until' => $vu, 'days_left' => $daysLeft, 'packages_active' => true, 'rental' => $rental, 'full_lock' => false];
    }
    if ($now <= $graceEnd) {
        return ['expiry_state' => 'grace', 'valid_until' => $vu, 'days_left' => (int) ceil(($graceEnd - $now) / 86400), 'packages_active' => true, 'rental' => $rental, 'full_lock' => false];
    }
    // Po grace: roční → vypnou se JEN balíčky (core jede). PRONÁJEM → hard-lock celé appky.
    return ['expiry_state' => $rental ? 'rental_expired' : 'expired', 'valid_until' => $vu, 'days_left' => 0, 'packages_active' => false, 'rental' => $rental, 'full_lock' => $rental];
}

/** Jsou add-on balíčky aktivní? (false = po grace, balíčky se vypnou; core vždy jede)
 *  Per-request cache — package_enabled() se volá vícekrát, valid_until se v rámci requestu nemění. */
function license_packages_active(): bool {
    static $c = null;
    if ($c === null) $c = license_validity()['packages_active'];
    return $c;
}

/** 🆕 Hard-lock CELÉ appky? (true = PRONÁJEM po grace vypršel → zamknout vše, ne jen balíčky).
 *  Roční/perpetual: vždy false. Per-request cache. */
function license_full_lock(): bool {
    static $c = null;
    if ($c === null) $c = (bool) (license_validity()['full_lock'] ?? false);
    return $c;
}
