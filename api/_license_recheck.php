<?php
/**
 * 🆕 v3.0.657 — OVĚŘENÍ LICENCE U DODAVATELE (heartbeat) jako knihovna + BRÁNA POKLADNY.
 *
 *   license_heartbeat_run()  — vlastní volání dodavatele + uložení stavu licence (do 3.0.655 přímo
 *                              v license_heartbeat.php; logika beze změny).
 *   license_recheck()        — totéž s throttlem PER INSTALACE (api/.license-attempt.json): ruční ověření
 *                              (tlačítko, reload, admin) max 1× za 20 s, automatické (časovač zamčené
 *                              pokladny) max 1× za 110 s. Pokus se zapíše i při nedostupném dodavateli
 *                              (N2) → zamčené pokladny dodavatele nezahltí. Po vložení NOVÉHO klíče se
 *                              throttle neuplatní (jiný klíč = nové ověření).
 *   license_pos_gate()       — brána POS stránek (admin/pos.php, pos/index.php, H4): když pokladně brání
 *                              licence (license_pos_lock), ověří ji na serveru u dodavatele a buď pustí dál
 *                              (zaplaceno → stačí JEDEN reload, i pro pokladní s PINem a bez session), nebo
 *                              vykreslí zámkovou stránku se stejnými druhy zámku jako overlay
 *                              #pos-license-lock v pos.js (dřív 403 „POS Kasa není v tvém balíčku").
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_license.php';
require_once __DIR__ . '/_license_enforce.php';

const LICENSE_RECHECK_GAP_MANUAL = 20;    // s — ruční ověření (tlačítko / reload / admin), per instalace
const LICENSE_RECHECK_GAP_AUTO   = 110;   // s — automatické (časovač zamčené pokladny po 120 s)

function license_attempt_path(): string {
    return __DIR__ . '/.license-attempt.json';
}

/** Otisk licenčního klíče v záznamu pokusu (jen zkrácený hash) — nový klíč throttle obejde. */
function license_attempt_key_fp(): string {
    return substr(hash('sha256', defined('APP_LICENSE_KEY') ? (string) APP_LICENSE_KEY : ''), 0, 16);
}

/** Poslední pokus o ověření: ['at' => unix ts, 'status' => ok|unreachable|pirate|superseded|error…, 'key' => otisk]. */
function license_attempt_load(): array {
    $raw = @file_get_contents(license_attempt_path());
    $d = $raw ? json_decode($raw, true) : null;
    return is_array($d) ? $d : [];
}

/**
 * Aktuální stav zámků (ze souboru stavu, po případném uložení) přidaný ke každé odpovědi ověření.
 * Klient (pos.js, admin, zámková stránka) podle něj pozná odemčení i z odpovědi „throttled"
 * (ověřilo jiné zařízení) a druh zámku. Klíče, které už odpověď má, se nepřepisují.
 */
function license_recheck_snapshot(array $res, ?array $attempt): array {
    $st = license_state_load();
    $res += [
        'full_lock'      => license_full_lock(),
        'enforce_ok'     => (bool) (license_enforce_check()['ok'] ?? true),
        'key_superseded' => !empty($st['key_superseded']),
    ];
    $res['pos_lock'] = license_pos_lock();
    if ($attempt && !empty($attempt['at'])) $res['checked_at'] = (int) $attempt['at'];
    return $res;
}

/**
 * Ověření licence s throttlem per instalace. $auto = automatický pokus (časovač zamčené pokladny).
 * $ctx = přihlášený uživatel (jen kvůli admin_email v payloadu) nebo null.
 * Vrací odpověď pro klienta; při chybě serveru obsahuje '_http' => 500 (volající ho odebere).
 */
function license_recheck(bool $auto, ?array $ctx): array {
    // vypnutý heartbeat (lokální vývoj) — dodavatel se nevolá, není co throttlovat
    if (license_heartbeat_disabled()) return license_recheck_snapshot(license_heartbeat_run($ctx), null);

    $fh = @fopen(license_attempt_path(), 'c+');
    $locked = false;
    if ($fh) {
        $wouldBlock = 0;
        $locked = @flock($fh, LOCK_EX | LOCK_NB, $wouldBlock);
        if (!$locked && $wouldBlock) {
            // právě ověřuje jiné zařízení / požadavek → výsledek bude za pár sekund
            @fclose($fh);
            $last = license_attempt_load();
            return license_recheck_snapshot(['status' => 'throttled', 'busy' => true, 'retry_in' => 5,
                'last_status' => $last['status'] ?? null,
                'message' => 'Licence se právě ověřuje z jiného zařízení — výsledek bude za pár sekund.'], $last ?: null);
        }
        // flock nejde (souborový systém bez zámků) → dál bez zámku; throttle hlídá obsah souboru
    }
    $last = [];
    if ($fh) {
        rewind($fh);
        $d = json_decode((string) stream_get_contents($fh), true);
        $last = is_array($d) ? $d : [];
    }
    $gap = $auto ? LICENSE_RECHECK_GAP_AUTO : LICENSE_RECHECK_GAP_MANUAL;
    $age = time() - (int) ($last['at'] ?? 0);
    if ($fh && ($last['key'] ?? '') === license_attempt_key_fp() && $age >= 0 && $age < $gap) {
        if ($locked) @flock($fh, LOCK_UN);
        @fclose($fh);
        $wait = $gap - $age;
        return license_recheck_snapshot(['status' => 'throttled', 'retry_in' => $wait,
            'last_status' => $last['status'] ?? null,
            'message' => 'Licence se ověřovala před chvílí — další ověření bude možné za ' . $wait . ' s.'], $last);
    }

    $res = license_heartbeat_run($ctx);

    $rec = ['at' => time(), 'status' => isset($res['_http']) ? 'error' : (string) ($res['status'] ?? 'ok'),
        'key' => license_attempt_key_fp()];
    if ($fh) {
        @ftruncate($fh, 0);
        @rewind($fh);
        @fwrite($fh, json_encode($rec));
        @fflush($fh);
        if ($locked) @flock($fh, LOCK_UN);
        @fclose($fh);
        @chmod(license_attempt_path(), 0600);
    }
    return license_recheck_snapshot($res, $rec);
}

/**
 * Jedno ověření u dodavatele (heartbeat) + uložení stavu licence — bez throttlu (ten je v license_recheck).
 * Přesunuto z license_heartbeat.php (≤ 3.0.655) beze změny chování; místo echo + exit vrací pole.
 */
function license_heartbeat_run(?array $ctx): array {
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
        return ['status' => 'disabled', 'dev' => true,
            'message' => 'Heartbeat licence je na této lokální instalaci vypnutý (APPEK_HEARTBEAT_DISABLED) — dodavatel se nekontaktuje.',
            'full_lock' => (bool) (license_validity()['full_lock'] ?? false),
            'enforce_ok' => (bool) (license_enforce_check()['ok'] ?? true)];
    }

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
                // 🆕 v3.0.657 — z brány pokladny (bez přihlášení) se e-mail nepošle; dodavatel prázdný ignoruje
                'admin_email'        => (string) ($ctx['email'] ?? ''),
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
            return [
                'status'  => 'unreachable',
                'message' => 'Vendor server nedostupný — heartbeat odložen.',
                'http'    => $http,
                'error'   => $err,
            ];
        }

        $vendorReply = json_decode($resp, true);
        if (!is_array($vendorReply)) {
            return ['status' => 'unreachable', 'message' => 'Neplatná odpověď vendora.'];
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
            // 🆕 v3.0.655 (L1) — první kontakt LAN instalace s dodavatelem: grace nejdřív od něj (license_validity;
            //   🐛 v3.0.657 (N1) — veřejná adresa ho nepoužije, i když ho sem zapíše podvržený Host)
            $gf = (string) ($vendorReply['dev_first_seen'] ?? '');
            $validity['grace_from'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $gf) ? $gf : ($prevState['grace_from'] ?? null);
            // 🆕 v3.0.655 (L4) — záměrně odvolaná licence → placené balíčky vypnuté (včetně POS Kasy, pokud není
            //   balíčkem zdarma); core a balíček zdarma jedou dál. Odpověď bez pole (neznámý klíč, starší
            //   dodavatel) → předchozí hodnota.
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
        // Aktuální stav zámků PO uložení (license_state_save zvýšil epochu per-request cache) → klient podle toho
        //   pozná, jestli se appka odemkla (např. po zaplacení pronájmu) a může stránku obnovit.
        $valNow = license_validity();
        $enfNow = license_enforce_check();

        // Update timestamp posledního heartbeatu (pro client-side detekci)
        @file_put_contents(__DIR__ . '/.heartbeat-last', date('c'));

        return [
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
        ];

    } catch (Throwable $e) {
        error_log('license_heartbeat: ' . $e->getMessage());
        return ['_http' => 500, 'error' => 'Server error', 'message' => $e->getMessage()];
    }
}

// ════════════════════════════════════════════════════════════
// 🆕 v3.0.657 (H4) — BRÁNA POKLADNY + ZÁMKOVÁ STRÁNKA
// ════════════════════════════════════════════════════════════

/**
 * Druh zámku pro zámkovou stránku — STEJNÉ pořadí a druhy jako licenseLockInfo() v admin/pos.js a pos/pos.js
 * (měnit všechna tři místa): offline / error / disabled / key / blocked / unpaid / expired / revoked / locked.
 */
function license_pos_lock_kind(array $res, int $httpStatus = 402): string {
    $status = (string) ($res['status'] ?? '');
    if ($status === 'unreachable' || ($status === 'throttled' && ($res['last_status'] ?? '') === 'unreachable')) return 'offline';
    if (!empty($res['error'])) return 'error';
    if ($status === 'disabled') return 'disabled';
    if ($status === 'superseded' || !empty($res['key_superseded'])) return 'key';
    if ($status === 'pirate' || $httpStatus === 423 || ($res['enforce_ok'] ?? true) === false) return 'blocked';
    $pl = $res['pos_lock'] ?? null;
    if (!empty($res['full_lock']) || $pl === 'rental') return 'unpaid';
    if ($pl === 'expired') return 'expired';
    if ($pl === 'revoked') return 'revoked';
    return 'locked';
}

/** Nadpis, text a odkaz pro druh zámku — znění shodné s overlayem v pos.js. */
function license_pos_lock_texts(string $kind, array $res): array {
    $retry = 'klepněte na „Zkusit znovu“';
    switch ($kind) {
        case 'offline': return ['title' => 'Licenci teď nejde ověřit (offline)', 'link' => false, 'admin' => false,
            'text' => 'Pokladna je zamčená podle posledního ověření licence a licenční server teď není dostupný. Zkontrolujte připojení k internetu a ' . $retry . '. Je-li licence zaplacená, pokladna se po spojení sama odemkne.'];
        case 'error': return ['title' => 'Ověření licence selhalo', 'link' => false, 'admin' => false,
            'text' => (string) (($res['message'] ?? '') !== '' ? $res['message'] : ($res['error'] ?? 'Chyba serveru.'))];
        case 'disabled': return ['title' => 'Ověřování licence je vypnuté', 'link' => false, 'admin' => false,
            'text' => 'Na této lokální instalaci je heartbeat vypnutý (APPEK_HEARTBEAT_DISABLED), stav licence se proto nemění.'];
        case 'key': return ['title' => 'Starý licenční klíč', 'link' => false, 'admin' => true,
            'text' => 'Dodavatel vydal nový licenční klíč. Vložte ho v administraci (Nastavení → Balíčky → Aktualizovat klíč) a pak ' . $retry . '. Nemáte-li do administrace přístup, požádejte administrátora.'];
        case 'blocked': return ['title' => 'Licence je zablokovaná', 'link' => false, 'admin' => true,
            'text' => (($res['message'] ?? '') !== '' ? (string) $res['message'] : 'Licence APPEK je zablokovaná.') . ' Kontaktujte dodavatele nebo vložte platný klíč v administraci.'];
        case 'unpaid': return ['title' => 'Pronájem není zaplacený', 'link' => true, 'admin' => false,
            'text' => 'Licenční server potvrdil, že pronájem APPEK vypršel a není uhrazený (nezaplaceno). Prodlužte ho na my.appek.cz a pak ' . $retry . '.'];
        case 'expired': return ['title' => 'Licence vypršela', 'link' => true, 'admin' => false,
            'text' => 'Roční licence APPEK vypršela — placené balíčky jsou vypnuté, včetně POS Kasy. Core a balíček zdarma běží dál. Obnovte licenci (my.appek.cz nebo u dodavatele) a pak ' . $retry . '.'];
        case 'revoked': return ['title' => 'Licence byla odvolána', 'link' => false, 'admin' => false,
            'text' => 'Dodavatel licenci odvolal — placené balíčky jsou vypnuté, včetně POS Kasy. Core a balíček zdarma běží dál. Kontaktujte dodavatele a pak ' . $retry . '.'];
        default: return ['title' => 'Pokladna je zamčená', 'link' => true, 'admin' => false,
            'text' => 'Licence APPEK teď neumožňuje prodej. Klepněte na „Zkusit znovu“.'];
    }
}

/** Stavový řádek pod tlačítkem: kdy se naposledy ověřovalo a s jakým výsledkem. */
function license_pos_lock_status_line(array $res): string {
    $status = (string) ($res['status'] ?? '');
    $hm = date('H:i', (int) ($res['checked_at'] ?? time()));
    if ($status === 'disabled') return 'Ověřování licence je na této instalaci vypnuté.';
    if ($status === 'throttled') {
        if (!empty($res['busy'])) return 'Licence se právě ověřuje z jiného zařízení — výsledek za pár sekund.';
        $last = (string) ($res['last_status'] ?? '');
        $prev = $last === 'unreachable' ? 'Zkoušeno v ' . $hm . ' — server nedostupný.'
            : ($last === 'error' ? 'Zkoušeno v ' . $hm . ' — ověření selhalo.' : 'Ověřeno v ' . $hm . '.');
        return $prev . ' Další ověření za ' . max(1, (int) ($res['retry_in'] ?? 0)) . ' s.';
    }
    if ($status === 'unreachable') return 'Zkoušeno v ' . $hm . ' — server nedostupný.';
    if (!empty($res['error'])) return 'Zkoušeno v ' . $hm . ' — ověření selhalo.';
    return 'Ověřeno v ' . $hm . ' — pokladna je pořád zamčená.';
}

/**
 * Brána POS stránky. Když licence pokladně nebrání, nic nedělá (žádné volání dodavatele). Jinak licenci ověří
 * u dodavatele (throttle per instalace) a po odemčení pustí požadavek dál — stačí jeden reload; jinak vykreslí
 * zámkovou stránku a skončí. $opts['admin'] = URL administrace (odkaz pro vložení klíče).
 */
function license_pos_gate(array $opts = []): void {
    if (license_pos_lock() === null) return;
    $auto = !empty($_GET['lic_auto']);
    $res = license_recheck($auto, null);
    unset($res['_http']);
    if (($res['pos_lock'] ?? null) === null) return;   // ověřeno a odemčeno → pokračuj (PIN / pokladna)
    license_pos_lock_page($res, $auto, $opts);
    exit;
}

/** Zámková stránka pokladny (402, u blokace 423) — vzhled i prvky jako overlay #pos-license-lock v pos.js. */
function license_pos_lock_page(array $res, bool $auto, array $opts): void {
    $kind = license_pos_lock_kind($res);
    $t = license_pos_lock_texts($kind, $res);
    $line = license_pos_lock_status_line($res);
    $adminUrl = (string) ($opts['admin'] ?? '/admin/');
    // ruční načtení, které narazilo na throttle → po jeho konci se stránka jednou sama obnoví (ověří znovu)
    $retryIn = (!$auto && ($res['status'] ?? '') === 'throttled') ? max(1, (int) ($res['retry_in'] ?? 0)) : 0;
    $at = (int) ($res['checked_at'] ?? 0);
    if (!headers_sent()) {
        http_response_code($kind === 'blocked' ? 423 : 402);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
    }
    $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $btn = 'display:inline-block;margin:0 6px 8px;padding:10px 16px;border-radius:10px;font-weight:600;font-size:14px;text-decoration:none';
    ?><!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0f172a">
<title>APPEK POS — <?= $h($t['title']) ?></title>
<style>
  html,body{margin:0;height:100%}
  body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#0f172a}
  #pos-license-lock{position:fixed;inset:0;background:rgba(15,23,42,.94);display:flex;align-items:center;justify-content:center;padding:16px}
  #pos-license-lock .card{background:#fff;color:#111827;max-width:460px;width:100%;border-radius:14px;padding:22px 20px;box-shadow:0 20px 50px rgba(0,0,0,.35);text-align:center;box-sizing:border-box}
  #pos-license-lock-title{font-size:19px;font-weight:700;margin-bottom:10px}
  #pos-license-lock-text{font-size:14.5px;line-height:1.5;color:#374151;margin-bottom:16px}
  #pos-license-lock-retry{border:1px solid #d1d5db;background:#f9fafb;color:#111827;cursor:pointer}
  #pos-license-lock-retry:disabled{opacity:.6;cursor:default}
  #pos-license-lock-msg{font-size:12.5px;color:#6b7280;min-height:16px}
</style>
</head>
<body>
<div id="pos-license-lock" role="alertdialog" aria-modal="true" aria-labelledby="pos-license-lock-title" data-kind="<?= $h($kind) ?>">
  <div class="card">
    <div id="pos-license-lock-title"><?= $h($t['title']) ?></div>
    <div id="pos-license-lock-text"><?= $h($t['text']) ?></div>
    <?php if ($t['link']): ?><a id="pos-license-lock-link" href="https://my.appek.cz" target="_blank" rel="noopener" style="<?= $btn ?>;background:#0071e3;color:#fff">Prodloužit na my.appek.cz →</a><?php endif; ?>
    <?php if ($t['admin']): ?><a id="pos-license-lock-admin" href="<?= $h($adminUrl) ?>#nastaveni" style="<?= $btn ?>;background:#eef2ff;color:#3730a3">Otevřít administraci →</a><?php endif; ?>
    <button id="pos-license-lock-retry" type="button" style="<?= $btn ?>">Zkusit znovu</button>
    <div id="pos-license-lock-msg" data-at="<?= $at ?>"><?= $h($line) ?></div>
  </div>
</div>
<script>
(function () {
  // lic_auto = automatické ověření (časovač) — z adresy pryč, ať ruční reload je zase ruční
  var u = new URL(location.href);
  if (u.searchParams.has('lic_auto')) { u.searchParams.delete('lic_auto'); try { history.replaceState(null, '', u.pathname + u.search + u.hash); } catch (e) {} }
  function go(auto) {
    var t = new URL(u.href);
    if (auto) t.searchParams.set('lic_auto', '1');
    location.replace(t.pathname + t.search + t.hash);
  }
  var msg = document.getElementById('pos-license-lock-msg');
  // čas posledního ověření v místním čase zařízení (server ho vypsal ve svém)
  var at = parseInt(msg.getAttribute('data-at') || '0', 10);
  if (at > 0) {
    try {
      var hm = new Date(at * 1000).toLocaleTimeString('cs-CZ', { hour: '2-digit', minute: '2-digit' });
      msg.textContent = msg.textContent.replace(/\b\d{2}:\d{2}\b/, hm);
    } catch (e) {}
  }
  document.getElementById('pos-license-lock-retry').onclick = function () {
    this.disabled = true;
    msg.textContent = 'Ověřuji licenci…';
    go(false);
  };
  // po zaplacení na jiném zařízení se pokladna odemkne sama — jen když je karta vidět
  setInterval(function () { if (document.visibilityState === 'visible') go(true); }, 120000);
  var retryIn = <?= (int) $retryIn ?>;
  if (retryIn > 0) setTimeout(function () { if (document.visibilityState === 'visible') go(false); }, (retryIn + 1) * 1000);
})();
</script>
</body>
</html>
<?php
}
