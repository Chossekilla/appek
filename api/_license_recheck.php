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
 *
 * 🐛 v3.0.660 (nezávislá kontrola 3.0.657):
 *   F1 — brána (bez přihlášení) volá dodavatele JEN z kanonické adresy instalace (license_gate_host: host z APP_URL,
 *        jinak host, ze kterého dodavatel naposledy přijal otisk). Otisk i install_url se počítají z hlavičky Host →
 *        z cizí adresy („domena:443", alias, dočasná doména) dodavatel počítal neshody otisku a po 3 zamkl licenci
 *        na 90 dní (i po zaplacení). Přihlášená cesta (license_heartbeat.php) se nemění.
 *   F3 — chyba ověření: detail jen do error_log s kódem (license_recheck_error), ven obecná hláška + kód.
 *   F4 — bez volání curl_close (od PHP 8.0 nic nedělá, od 8.5 deprecated → obsluha chyb pokladny z toho dělala 500).
 *   Throttle — pokus se zapíše PŘED voláním dodavatele; brána bez zamčeného a zapsaného záznamu dodavatele nevolá.
 *
 * 🐛 v3.0.666 (nezávislá kontrola 3.0.660):
 *   R1 — kanonický host = ok_host (dodavatel na něj navázal otisk), APP_URL jen záloha, dokud ok_host není; ok_host
 *        zapíše jen heartbeat s otiskem z veřejné adresy (ne LAN).
 *   R2 — license_heartbeat.php bez plného admina (ne-admin role, PIN pokladna) volá dodavatele jen z kanonické nebo
 *        lokální adresy (license_gate_host) — dřív otisk z hlavičky Host i pro pokladní → neshody → zámek na 90 dní.
 *        Plný admin beze změny (otázka politiky pro uživatele → 3.0.668 „stejná brána", viz níž).
 *   R3 — lokální / LAN adresa bránou projde (dev heartbeat bez otisku); neznámá kanonická adresa = rada
 *        „správce se musí jednou přihlásit" (license_gate_refusal → host_unknown).
 *   R4 — APP_URL s diakritikou (IDN) → punycode přes idn_to_ascii (bez intl rozhoduje ok_host).
 *
 * 🐛 v3.0.668 (rozhodnutí uživatele po 3.0.666 „stejná brána"): license_heartbeat.php ani pro PLNÉHO admina z cizí adresy
 *   dodavatele nevolá (foreign_host) — pokladna otevřená adminem na aliasu (časovač 120 s) ani zámek adminu (ověření po
 *   60 s) už nenasbírají 3 neshody otisku. Kanonická a LAN adresa beze změny; dokud kanonická adresa není známá, plný admin
 *   ověří jako dřív (zapíše ok_host). Odmítnutí foreign_host nese hlavní adresu (main_host) pro radu „otevřete ji na …".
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

/** 🆕 v3.0.660 — přepíše záznam pokusu v otevřeném souboru; true = zapsaný celý a odeslaný na disk. */
function license_attempt_write($fh, array $rec): bool {
    $json = (string) json_encode($rec);
    if (!@ftruncate($fh, 0) || !@rewind($fh)) return false;
    return @fwrite($fh, $json) === strlen($json) && @fflush($fh);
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
 * $gateHost = adresa pro dodavatele z license_gate_host() (kanonický host, nebo lokální adresa — 🐛 v3.0.666 R3), ne
 *   surová hlavička Host. Posílá ji brána pokladny bez přihlášení (🐛 v3.0.660, $ctx = null) — ta zavolá dodavatele
 *   JEN se zamčeným a předem zapsaným záznamem pokusu (fail-closed) — a od 3.0.666 (R2) i license_heartbeat.php pro
 *   přihlášeného bez plného admina (ne-admin role, PIN pokladna; s $ctx → bez fail-closed, throttle jako dřív).
 *   null = plný admin (license_heartbeat.php): hlavička Host požadavku, ověří i bez záznamu. 🐛 v3.0.668 — endpoint ho sem
 *   pustí jen z kanonické nebo lokální adresy, případně dokud kanonická adresa není známá; z cizí adresy dodavatele
 *   nevolá ani pro něj (license_gate_refusal).
 * Vrací odpověď pro klienta; při chybě serveru obsahuje '_http' => 500 (volající ho odebere).
 */
function license_recheck(bool $auto, ?array $ctx, ?string $gateHost = null): array {
    $gate = $gateHost !== null && $ctx === null;   // brána pokladny bez přihlášení → fail-closed (viz níž)
    // vypnutý heartbeat (lokální vývoj) — dodavatel se nevolá, není co throttlovat
    if (license_heartbeat_disabled()) return license_recheck_snapshot(license_heartbeat_run($ctx, $gateHost), null);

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
        // 🆕 v3.0.660 — 'pending' bez zámku = předchozí pokus nedoběhl (pád / timeout uprostřed volání dodavatele;
        //   živé volání drží zámek → výš „busy") → hlásit jako selhané ověření („Zkoušeno v … — ověření selhalo").
        return license_recheck_snapshot(['status' => 'throttled', 'retry_in' => $wait,
            'last_status' => ($last['status'] ?? null) === 'pending' ? 'error' : ($last['status'] ?? null),
            'message' => 'Licence se ověřovala před chvílí — další ověření bude možné za ' . $wait . ' s.'], $last);
    }

    // 🐛 v3.0.660 — pokus se zapíše PŘED voláním dodavatele (dřív až po něm: pád, timeout nebo 500 uprostřed ho
    //   nezapsal a throttle nechránil). Brána pokladny bez přihlášení zavolá dodavatele jen se zamčeným a zapsaným
    //   záznamem (fail-closed); přihlášená cesta ověří i bez něj (jako dřív, ať admin licenci vždy obnoví).
    $rec = ['at' => time(), 'status' => 'pending', 'key' => license_attempt_key_fp()];
    $saved = $fh && license_attempt_write($fh, $rec);
    if ($saved) @chmod(license_attempt_path(), 0600);
    if ($gate && !($saved && $locked)) {
        if ($fh) {
            if ($locked) @flock($fh, LOCK_UN);
            @fclose($fh);
        }
        error_log('license_pos_gate: záznam pokusu o ověření licence nejde ' . (!$fh ? 'otevřít' : (!$locked ? 'zamknout' : 'zapsat'))
            . ' (' . license_attempt_path() . ') — brána pokladny dodavatele nevolá');
        return license_recheck_snapshot(['status' => 'record_failed'], $last ?: null);
    }

    $res = license_heartbeat_run($ctx, $gateHost);

    $rec['status'] = isset($res['_http']) ? 'error' : (string) ($res['status'] ?? 'ok');
    if ($fh) {
        license_attempt_write($fh, $rec);
        if ($locked) @flock($fh, LOCK_UN);
        @fclose($fh);
        @chmod(license_attempt_path(), 0600);
    }
    return license_recheck_snapshot($res, $rec);
}

/**
 * Jedno ověření u dodavatele (heartbeat) + uložení stavu licence — bez throttlu (ten je v license_recheck).
 * Přesunuto z license_heartbeat.php (≤ 3.0.655) beze změny chování; místo echo + exit vrací pole.
 * $gateHost = adresa z license_gate_host(): brána pokladny bez přihlášení (🐛 v3.0.660, F1) a od 3.0.666 (R2) i přihlášený
 *   ne-admin / PIN pokladna. Kanonický host → install_url / install_host z něj (hlavička Host se mu po normalizaci otisku
 *   přesně rovná, jinak volající dodavatele vůbec nevolá — i otisk z license_install_fingerprint je tak stejný jako
 *   z kanonické adresy); lokální / LAN adresa → dev heartbeat bez otisku (R3).
 *   null = plný admin (license_heartbeat.php): install_url z hlavičky Host požadavku. 🐛 v3.0.668 — jen z kanonické nebo
 *   lokální adresy, případně dokud kanonická adresa není známá (první přijatý heartbeat ji zapíše jako ok_host); z cizí
 *   adresy se sem nedostane nikdo (license_gate_refusal).
 * Otisk se VŽDY počítá z hlavičky Host požadavku (license_install_fingerprint), nikdy z kanonického hostu — kopie instalace
 *   na jiné adrese by jinak posílala otisk originálu.
 */
function license_heartbeat_run(?array $ctx, ?string $gateHost = null): array {
    // 🆕 v3.0.652 — LOKÁLNÍ / LAN instalace (license_is_dev_host: localhost, 127.x, 10.x, 192.168.x,
    //   172.16–31.x, *.local / *.lan / *.test): heartbeat se POSÍLÁ, ale jen kvůli PLATNOSTI licence
    //   (datum, pronájem, balíček zdarma, výzva k novému klíči). Příznak dev, BEZ otisku instalace a bez
    //   e-mailů/statistik → dodavatel nic neváže na instalaci (stejná LAN instalace má víc adres: localhost /
    //   192.168.x / název.local; hybrid jede se stejným klíčem i v cloudu) a nehlídá pirátství.
    //   Pirátství ani odvolání dev host dál NEzamyká (license_enforce_check), vypršelý pronájem ANO
    //   (license_validity). v3.0.437–3.0.651 se z dev hostu neposílalo vůbec → pronájem se na LAN nikdy
    //   nezamkl a dřív uložené datum se nikdy nesmazalo. Starší dodavatel (bez dev větve) bez otisku
    //   nepočítá neshody → nic nezamkne.
    // 🐛 v3.0.660 (F1) — brána: lokální, když je lokální hlavička Host NEBO kanonický host. Jinak by např. „www.kasa"
    //   (normalizací = kanonický „kasa") prošlo jako veřejná adresa a heartbeat z LAN by poslal otisk.
    $devHost = license_is_dev_host() || ($gateHost !== null && license_host_is_local($gateHost));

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

        // 🐛 v3.0.660 (F1) — z brány kanonický host (ok_host / APP_URL), nikdy surová hlavička Host požadavku bez přihlášení;
        //   🐛 v3.0.666 (R2/R3) — totéž pro přihlášeného bez plného admina, z LAN lokální adresa (dev heartbeat bez otisku)
        $host = $gateHost ?? ($_SERVER['HTTP_HOST'] ?? gethostname());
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
        // 🐛 v3.0.660 (F4) — bez volání curl_close: od PHP 8.0 nic nedělá (handle uvolní konec funkce), od 8.5 je deprecated
        //   a obsluha chyb pokladny (pos/index.php, admin/pos.php) z toho dělala 500 ještě před uložením stavu.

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
        // 🆕 v3.0.660 (F1) — host, ze kterého dodavatel naposledy PŘIJAL otisk a adresu (status ok / superseded) = kanonický
        //   host brány pokladny (license_gate_canonical_host; 🐛 v3.0.666 R1 — má přednost před APP_URL, otisk je vázaný
        //   na něj). Odpověď „pirate" (neshoda otisku, cizí doména, zámek…) ho nemění.
        // 🐛 v3.0.666 (R1) — zapíše ho JEN heartbeat s otiskem z veřejné adresy: dev heartbeat (lokální / LAN adresa) otisk
        //   nenese, dodavatel tedy adresu neověřil — dřív z LAN při prázdném ok_host vznikl „kanonický" 192.168.x a brána
        //   pak odmítala veřejnou doménu.
        $okHost = (string) ($prevState['ok_host'] ?? '');
        $hostNow = license_host_norm((string) ($gateHost ?? ($_SERVER['HTTP_HOST'] ?? '')));
        if (!$devHost && $hostNow !== '' && !license_host_is_local($hostNow)
            && in_array((string) ($vendorReply['status'] ?? ''), ['ok', 'superseded'], true)) {
            $okHost = $hostNow;
        }
        $validity['ok_host'] = $okHost !== '' ? $okHost : null;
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
        return license_recheck_error($e);
    }
}

/**
 * 🐛 v3.0.660 (F3) — chyba při ověření licence: detail (text výjimky, soubor, řádek) jen do error_log s kódem chyby,
 *   klient dostane obecnou hlášku + kód (request_id). Dřív zámková stránka pokladny ukázala návštěvníkovi bez
 *   přihlášení surový text výjimky (např. chybu databáze) a přihlášený klient ho dostal v JSON.
 */
function license_recheck_error(Throwable $e): array {
    $rid = bin2hex(random_bytes(4));
    error_log(sprintf('[APPEK][%s] license_heartbeat: %s @ %s:%d', $rid, $e->getMessage(), $e->getFile(), $e->getLine()));
    return ['_http' => 500, 'error' => 'Server error', 'request_id' => $rid,
        'message' => 'Licenci se nepodařilo ověřit kvůli chybě na serveru (kód chyby ' . $rid . ').'];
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
        // 🐛 v3.0.660 (F3) — jen obecná hláška + kód chyby (detail je v error_log serveru), nikdy text výjimky
        case 'error': return ['title' => 'Ověření licence selhalo', 'link' => false, 'admin' => false,
            'text' => 'Licenci se teď nepodařilo ověřit kvůli chybě na serveru. Zkuste to za chvíli.'
                . (preg_match('/^[0-9a-f]{8}$/', (string) ($res['request_id'] ?? ''))
                    ? ' Když potíž trvá, předejte administrátorovi kód chyby ' . $res['request_id'] . '.'
                    : ' Když potíž trvá, kontaktujte administrátora.')];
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
    // 🆕 v3.0.660 — brána dodavatele nevolala: cizí adresa (F1) / záznam pokusu nejde zamknout nebo zapsat (fail-closed)
    //   🐛 v3.0.668 — z cizí adresy neověřuje ani přihlášený administrátor → jen rada otevřít hlavní adresu (+ ta adresa)
    if ($status === 'foreign_host') return 'Z této adresy se licence u dodavatele neověřuje — otevřete pokladnu na hlavní adrese instalace'
        . ((string) ($res['main_host'] ?? '') !== '' ? ' (' . $res['main_host'] . ')' : '') . '.';
    // 🆕 v3.0.666 (R3) — kanonická adresa neznámá: dodavatel žádnou nepotvrdil (ok_host) a APP_URL není zadaná
    if ($status === 'host_unknown') return 'Hlavní adresa instalace zatím není ověřená — správce se musí jednou přihlásit do administrace na hlavní adrese, pak se pokladna po zaplacení odemkne sama.';
    if ($status === 'record_failed') return 'Licenci teď z pokladny nejde ověřit — zkuste to za chvíli, nebo ať se přihlásí administrátor.';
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
 * 🆕 v3.0.660 (F1) — kanonický host instalace pro bránu pokladny, normalizovaný jako otisk (license_host_norm):
 * 🐛 v3.0.666 (R1) — 1. host, ze kterého dodavatel naposledy PŘIJAL otisk (ok_host ve stavu licence, zapisuje
 *   license_heartbeat_run jen z veřejné adresy): otisk je vázaný na něj. Dřív měl přednost APP_URL — když mířil na jinou
 *   adresu téže instalace, než na jakou dodavatel otisk navázal, brána z ní posílala nesedící otisk → 3 neshody = zámek
 *   na 90 dní. Lokální ok_host (zapsaný z LAN verzí 3.0.660–3.0.665) se ignoruje.
 *   2. Záloha, dokud dodavatel žádnou adresu nepotvrdil: host z APP_URL zadaného v config.local.php (výchozí port
 *   schématu se vynechá — prohlížeč ho v Host neposílá). 🐛 R4 — doména s diakritikou (kavárna.cz) se převede na
 *   punycode (xn--…) jako v hlavičce Host z prohlížeče; bez rozšíření intl se APP_URL s diakritikou nepoužije (dřív
 *   normalizace diakritiku smazala → „kavrna.cz" neseděl nikdy) a platí ok_host.
 *   3. Jinak '' = neznámý → brána dodavatele z veřejné adresy nevolá („správce se musí jednou přihlásit").
 */
function license_gate_canonical_host(): string {
    $st = license_state_load();
    $ok = empty($st['tampered']) ? license_host_norm((string) ($st['ok_host'] ?? '')) : '';
    if ($ok !== '' && !license_host_is_local($ok)) return $ok;
    if (defined('APP_URL_EXPLICIT') && APP_URL_EXPLICIT && defined('APP_URL')) {
        $u = parse_url((string) APP_URL);
        $h = is_array($u) ? (string) ($u['host'] ?? '') : '';
        if ($h !== '' && preg_match('/[^\x21-\x7e]/', $h)) {
            $h = function_exists('idn_to_ascii') ? (string) @idn_to_ascii($h) : '';   // PHP ≥ 7.4: výchozí varianta UTS #46
        }
        if ($h !== '') {
            $port = (int) ($u['port'] ?? 0);
            $def = strtolower((string) ($u['scheme'] ?? '')) === 'https' ? 443 : 80;
            return license_host_norm($h . ($port > 0 && $port !== $def ? ':' . $port : ''));
        }
    }
    return '';
}

/**
 * 🆕 v3.0.660 (F1) — smí se z adresy tohoto požadavku volat dodavatele? Brána pokladny bez přihlášení, od 3.0.666 (R2)
 *   i přihlášený ne-admin / PIN pokladna, od 3.0.668 i plný admin (license_heartbeat.php ho navíc pustí, dokud kanonická
 *   adresa není známá). Vrací adresu pro dodavatele, nebo '' = dodavatele nevolat:
 * - hlavička Host po normalizaci otisku PŘESNĚ = kanonický host („firma.cz:443" ≠ „firma.cz", alias ≠ hlavní doména)
 *   → kanonický host. Otisk z hlavičky Host je pak stejný jako z kanonické adresy (stejná normalizace).
 * - 🐛 v3.0.666 (R3) — lokální / LAN adresa (tablet na http://192.168.x, kasa.local, „www.kasa") → ta adresa: heartbeat
 *   z ní je dev (bez otisku, jen platnost — stav zámku nemění, L6), nic nezamkne, a po zaplacení se pokladna odemkne
 *   i z LAN (3.0.660 ji odmítla, ač to nic nechránilo). Hlavička Host jen v čistém tvaru (zachová [IPv6]:port, podle
 *   kterého dodavatel adresu pozná jako lokální), jinak normalizovaná.
 */
function license_gate_host(): string {
    $cur = license_host_norm((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($cur === '') return '';
    if (license_host_is_local($cur)) {
        $raw = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
        return (preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9._-]+)(:\d{1,5})?$/', $raw) && license_host_is_local($raw)) ? $raw : $cur;
    }
    $canon = license_gate_canonical_host();
    return ($canon !== '' && hash_equals($canon, $cur)) ? $canon : '';
}

/**
 * 🆕 v3.0.666 — odpověď, když se z adresy požadavku dodavatel nevolá (license_gate_host = ''): kanonická adresa neznámá
 *   (dodavatel žádnou nepotvrdil a APP_URL není → správce se musí jednou přihlásit, R3) / cizí adresa instalace (F1).
 *   Brána pokladny i license_heartbeat.php (R2; 🐛 v3.0.668 i plný admin — kromě host_unknown); stavový řádek zámku podle
 *   'status' (license_pos_lock_status_line, pos.js). 🐛 v3.0.668 — foreign_host nese main_host = kanonický host (normalizovaný
 *   jako otisk, jen [a-z0-9.-:]): z cizí adresy neověří ani administrátor, rada proto říká, KAM jít (např. instalace dál
 *   vázaná na dočasnou doménu z doby instalace).
 */
function license_gate_refusal(): array {
    $canon = license_gate_canonical_host();
    return $canon === ''
        ? ['status' => 'host_unknown', 'message' => 'Hlavní adresa instalace zatím není ověřená — správce se musí jednou přihlásit do administrace na hlavní adrese.']
        : ['status' => 'foreign_host', 'main_host' => $canon,
           'message' => 'Z této adresy se licence u dodavatele neověřuje — hlavní adresa instalace je ' . $canon
               . '. Otevřete administraci nebo pokladnu tam; když se adresa instalace natrvalo změnila, kontaktujte dodavatele.'];
}

/**
 * Brána POS stránky. Když licence pokladně nebrání, nic nedělá (žádné volání dodavatele). Jinak licenci ověří
 * u dodavatele (throttle per instalace) a po odemčení pustí požadavek dál — stačí jeden reload; jinak vykreslí
 * zámkovou stránku a skončí. $opts['admin'] = URL administrace (odkaz pro vložení klíče).
 * 🐛 v3.0.660 — dodavatele volá jen z kanonické adresy (F1) a jen se zapsaným záznamem pokusu (license_recheck $gate).
 */
function license_pos_gate(array $opts = []): void {
    if (license_pos_lock() === null) return;
    $auto = !empty($_GET['lic_auto']);
    // 🐛 v3.0.660 (F1) — jiná než kanonická adresa → dodavatel se NEvolá; zámek ukáže stav z posledního ověření a radu
    //   otevřít pokladnu na hlavní adrese / přihlásit admina. Dřív otisk + install_url z cizí hlavičky Host (např.
    //   „domena:443") → 3 neshody otisku u dodavatele → licence zamčená na 90 dní, i po zaplacení.
    //   🐛 v3.0.666 — lokální / LAN adresa projde (dev heartbeat, R3); neznámá kanonická adresa = vlastní rada (host_unknown)
    $gateHost = license_gate_host();
    if ($gateHost === '') {
        license_pos_lock_page(license_recheck_snapshot(license_gate_refusal(), null), $auto, $opts);
        exit;
    }
    // 🐛 v3.0.660 (F3/F4) — obsluha chyb pokladny (pos/index.php, admin/pos.php) dělá z každého varování 500 se surovým
    //   textem a cestou k souboru, ještě před uložením stavu. Při ověření proto: deprecated jen do logu, ostatní varování
    //   → výjimka → obecná hláška s kódem chyby na zámkové stránce (detail v error_log, license_recheck_error).
    set_error_handler(function (int $no, string $str, string $file = '', int $line = 0): bool {
        if (!(error_reporting() & $no)) return false;
        if ($no === E_DEPRECATED || $no === E_USER_DEPRECATED) {
            error_log("license_pos_gate (deprecated): $str @ $file:$line");
            return true;
        }
        throw new ErrorException($str, 0, $no, $file, $line);
    });
    try {
        $res = license_recheck($auto, null, $gateHost);
    } catch (Throwable $e) {
        $res = license_recheck_snapshot(license_recheck_error($e), license_attempt_load() ?: null);
    } finally {
        restore_error_handler();
    }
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
