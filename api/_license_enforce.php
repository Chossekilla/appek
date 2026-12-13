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

    // 🆕 v3.0.660 — normalizace hostu sdílená s bránou pokladny (license_host_norm); výsledek otisku beze změny
    $host = license_host_norm((string) (($_SERVER['HTTP_HOST'] ?? gethostname()) ?: 'unknown'));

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
 * 🆕 v3.0.660 (F1) — host („název", „název:port", „[IPv6]:port") normalizovaný PŘESNĚ jako v otisku instalace:
 *   malá písmena, bez „www.", jen znaky [a-z0-9.-:] — port zůstává („firma.cz:443" ≠ „firma.cz"). Sdílí ho otisk
 *   (license_install_fingerprint) i brána pokladny (license_gate_host v _license_recheck.php), ať se nerozejdou.
 */
function license_host_norm(string $host): string {
    $host = preg_replace('/^www\./', '', strtolower($host));
    return (string) preg_replace('/[^a-z0-9\.\-:]/', '', (string) $host);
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
    license_cache_epoch(true);   // 🆕 v3.0.657 — per-request cache (balíčky / plný zámek) počítat znovu
}

/**
 * 🆕 v3.0.657 — „epocha" per-request cache stavu licence. license_state_save() ji zvýší → license_packages_active()
 *   a license_full_lock() po ověření u dodavatele v TÉMŽE požadavku počítají znovu (brána pokladny ověří licenci
 *   a hned pozná, že se po zaplacení odemkla). Bez uložení stavu se nic nepřepočítává.
 */
function license_cache_epoch(bool $bump = false): int {
    static $e = 0;
    if ($bump) $e++;
    return $e;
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
 * 🐛 v3.0.655 — IP adresa se ověřuje PŘESNĚ (filter_var + rozsahy), název jen podle KONCOVKY:
 *   dřív prefix „10." / „127." pustil jako LAN i 10.pekarna.cz nebo 127.0.0.1.nip.io (L5).
 *   Nově i název bez tečky (kasa, pokladna-pc), *.home.arpa, *.internal, 100.64/10 (CGNAT / Tailscale),
 *   169.254/16 (link-local), fc00::/7 (ULA) a fe80::/10 (L8).
 */
function license_is_dev_host(): bool {
    return license_host_is_local((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
}

/** 🆕 v3.0.655 — host z Host hlavičky („název", „název:port", „IP:port", „[IPv6]:port") je lokální / LAN?
 *  Prázdný host (CLI, cron) = lokální jako dřív. Zrcadlo: vendor_hb_is_dev_host (vendor/heartbeat.php). */
function license_host_is_local(string $host): bool {
    $h = rtrim(strtolower(trim($host)), '.');
    if ($h === '') return true;
    if ($h[0] === '[') {                                        // [IPv6] / [IPv6]:port
        $end = strpos($h, ']');
        return $end !== false && license_ip_is_local(substr($h, 1, $end - 1));
    }
    if (substr_count($h, ':') > 1) {                            // IPv6 bez závorek (SERVER_NAME)
        return filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && license_ip_is_local($h);
    }
    $h = preg_replace('/:\d*$/', '', $h);                       // port
    if (filter_var($h, FILTER_VALIDATE_IP) !== false) return license_ip_is_local($h);
    if (!preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $h)) return false;   // nic, co by šlo přeložit jako název
    if (strpos($h, '.') === false) return true;                 // název bez tečky = jen v LAN (kasa, localhost)
    foreach (['.local', '.lan', '.test', '.localhost', '.home.arpa', '.internal'] as $suf) {
        if (substr($h, -strlen($suf)) === $suf) return true;
    }
    return false;
}

/** 🆕 v3.0.655 — IP v lokálním / privátním rozsahu (loopback, RFC 1918, CGNAT, link-local, ULA)? Přesně po bitech. */
function license_ip_is_local(string $ip): bool {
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
 * 🆕 v3.0.655 — vypínač heartbeatu pro LOKÁLNÍ vývoj a testy (L9): od 3.0.652 se heartbeat posílá i z
 *   localhostu → lokální admin / harness by denně volal ostrého dodavatele (s demo klíčem).
 *   Zapíná se v api/config.local.php: define('APPEK_HEARTBEAT_DISABLED', true); nebo proměnnou prostředí
 *   APPEK_HEARTBEAT_DISABLED=1 (php -S). Platí JEN na lokální / LAN adrese — veřejná instalace se
 *   dodavateli hlásí vždy (vypínač nesmí obejít pronájem ani zámek).
 */
function license_heartbeat_disabled(): bool {
    if (!license_is_dev_host()) return false;
    if (defined('APPEK_HEARTBEAT_DISABLED') && APPEK_HEARTBEAT_DISABLED) return true;
    $env = getenv('APPEK_HEARTBEAT_DISABLED');
    return $env !== false && !in_array(strtolower(trim($env)), ['', '0', 'false', 'no', 'off'], true);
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
//   Po vypršení + grace se vypnou JEN placené balíčky (core a balíček zdarma jedou dál; POS Kasa je součást
//   balíčku Restaurace → jede jen jako balíček zdarma) — NE full lock.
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
    // 🆕 v3.0.655 (L4) — dodavatel licenci ODVOLAL (jen lokální / LAN instalace; veřejnou odvolání zamkne
    //   tvrdě přes license_enforce_check) → placené balíčky vypnuté (včetně POS Kasy, pokud není balíčkem
    //   zdarma); core a balíček zdarma jedou dál.
    $revoked = !empty($state['revoked']);
    if (!$vu || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $vu)) {
        return ['expiry_state' => 'active', 'valid_until' => null, 'days_left' => null, 'packages_active' => !$revoked, 'rental' => $rental, 'full_lock' => false, 'revoked' => $revoked];
    }
    $now = time();
    $exp = strtotime($vu . ' 23:59:59');
    // 🆕 v3.0.655 (L1) — grace se na LAN počítá nejdřív od PRVNÍHO kontaktu s dodavatelem (grace_from =
    //   dev_first_seen u dodavatele): instalace 3.0.437–3.0.651 dodavatele z LAN nekontaktovaly, takže
    //   pronájem po datu by se po aktualizaci zamkl hned bez varování. Zamkne se nejdřív
    //   v max(datum licence, první kontakt) + 14 dní. Ukládá ho jen heartbeat z lokální / LAN adresy.
    // 🐛 v3.0.657 (N1) — a POUŽIJE se jen na lokální / LAN adrese: veřejná instalace by jinak po heartbeatu
    //   s podvrženou hlavičkou Host: localhost (zapíše grace_from) odemkla zamčený pronájem až na 14 dní.
    $graceFrom = license_is_dev_host() ? ($state['grace_from'] ?? null) : null;
    $anchor = $exp;
    if ($graceFrom && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $graceFrom)) {
        $anchor = max($exp, (int) strtotime($graceFrom . ' 23:59:59'));
    }
    $graceEnd = $anchor + LICENSE_GRACE_DAYS * 86400;
    if ($now <= $exp) {
        $daysLeft = (int) ceil(($exp - $now) / 86400);
        return ['expiry_state' => $daysLeft <= LICENSE_WARN_DAYS ? 'expiring_soon' : 'active', 'valid_until' => $vu, 'days_left' => $daysLeft, 'packages_active' => !$revoked, 'rental' => $rental, 'full_lock' => false, 'revoked' => $revoked];
    }
    if ($now <= $graceEnd) {
        return ['expiry_state' => 'grace', 'valid_until' => $vu, 'days_left' => (int) ceil(($graceEnd - $now) / 86400), 'packages_active' => !$revoked, 'rental' => $rental, 'full_lock' => false, 'revoked' => $revoked];
    }
    // Po grace: roční → vypnou se JEN balíčky (core jede). PRONÁJEM → hard-lock celé appky.
    return ['expiry_state' => $rental ? 'rental_expired' : 'expired', 'valid_until' => $vu, 'days_left' => 0, 'packages_active' => false, 'rental' => $rental, 'full_lock' => $rental, 'revoked' => $revoked];
}

/** Jsou add-on balíčky aktivní? (false = po grace, balíčky se vypnou; core vždy jede)
 *  Per-request cache — package_enabled() se volá vícekrát; přepočítá se jen po uložení stavu (license_cache_epoch). */
function license_packages_active(): bool {
    static $c = null, $at = -1;
    $ep = license_cache_epoch();
    if ($c === null || $at !== $ep) { $c = (bool) license_validity()['packages_active']; $at = $ep; }
    return $c;
}

/** 🆕 Hard-lock CELÉ appky? (true = PRONÁJEM po grace vypršel → zamknout vše, ne jen balíčky).
 *  Roční/perpetual: vždy false. Per-request cache (jako license_packages_active). */
function license_full_lock(): bool {
    static $c = null, $at = -1;
    $ep = license_cache_epoch();
    if ($c === null || $at !== $ep) { $c = (bool) (license_validity()['full_lock'] ?? false); $at = $ep; }
    return $c;
}

/**
 * 🆕 v3.0.657 (H4) — je POS Kasa (balíček Restaurace) nedostupná KVŮLI LICENCI? Vrátí druh zámku, jinak null:
 *   'rental'  — pronájem po grace (zamčená celá appka, license_full_lock)
 *   'revoked' — dodavatel licenci odvolal (lokální / LAN instalace; placené balíčky vypnuté)
 *   'expired' — roční licence po grace (placené balíčky vypnuté)
 * null = licence pokladně nebrání: Restaurace není v klíči (= „není v balíčku", ne zámek), nebo je
 * Restaurace balíčkem zdarma ke core (u roční licence jede i po vypršení / odvolání, viz package_enabled).
 * Tvrdý zámek (423, license_enforce_check) sem nepatří — ten pokladnu zamyká přes require_admin.
 */
function license_pos_lock(): ?string {
    if (!function_exists('license_has_package')) require_once __DIR__ . '/_license.php';
    if (!license_has_package('restaurace')) return null;
    if (license_full_lock()) return 'rental';
    if (license_packages_active()) return null;
    $st = license_state_load();
    if (empty($st['rental']) && strtolower((string) ($st['free_package'] ?? '')) === 'restaurace') return null;
    return !empty(license_validity()['revoked']) ? 'revoked' : 'expired';
}
