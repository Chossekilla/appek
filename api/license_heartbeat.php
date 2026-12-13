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
 *
 * 🆕 v3.0.657 — vlastní ověření je v _license_recheck.php (license_heartbeat_run + license_recheck, sdílí ho
 *   i brána pokladny). Throttle PER INSTALACE pro všechny role: ručně 1× za 20 s, automaticky (tělo
 *   {"auto":1} posílá časovač zamčené pokladny) 1× za 110 s; pokus se zapíše i při nedostupném dodavateli.
 *   Odpověď „throttled" nese aktuální stav zámků (full_lock / enforce_ok / pos_lock) — odemčení z jiného
 *   zařízení se tak pozná hned. Endpoint sám jen ověří, kdo smí volat.
 * 🐛 v3.0.666 (R2) — bez plného admina (ne-admin role, PIN pokladna) jen z kanonické nebo lokální adresy, jinak bez
 *   dodavatele (foreign_host / host_unknown). Plný admin beze změny.
 * 🐛 v3.0.668 — totéž i pro plného admina (rozhodnutí uživatele „stejná brána"): z cizí adresy foreign_host bez
 *   dodavatele; výjimka jen dokud kanonická adresa není známá (jeho heartbeat ji zapíše jako ok_host).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_authz.php';
require_once __DIR__ . '/_license.php';
require_once __DIR__ . '/_license_enforce.php';
require_once __DIR__ . '/_license_recheck.php';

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
    // 🆕 v3.0.657 — i když licence vypnula pokladnu (license_pos_lock: vypršelá / odvolaná licence vypne
    //   balíček Restaurace). Throttle už není jen pro ne-admin role — je per instalace v license_recheck().
    $enf = license_enforce_check();
    $zamceno = license_full_lock() || empty($enf['ok']) || !empty($enf['soft_lock']) || license_pos_lock() !== null;
    if (!$zamceno) {
        http_response_code(403);
        echo json_encode(['error' => 'admin only']);
        exit;
    }
}

$in = json_decode((string) file_get_contents('php://input'), true);
$auto = is_array($in) && !empty($in['auto']);   // časovač zamčené pokladny → delší throttle

// 🐛 v3.0.666 (R2) — bez PLNÉHO admina (ne-admin role, PIN pokladna — i u účtu s rolí admin) se dodavatel volá jen
//   z kanonické adresy instalace nebo z lokální / LAN adresy (license_gate_host — stejně jako brána pokladny, F1/R3).
//   Dřív install_url i otisk z hlavičky Host požadavku: pokladní na alias adrese (zámek pokladny ji navíc ověřuje sám
//   — ping stanice 402 → licenseRecheck v pos.js, časovač po 120 s) → 3 neshody otisku u dodavatele = licence zamčená
//   na 90 dní. Z cizí adresy jen stav z posledního ověření + rada (foreign_host / host_unknown), HTTP 200.
// 🐛 v3.0.668 — STEJNÁ brána i pro plného admina (rozhodnutí uživatele): z cizí adresy (alias, „domena:443", dočasná
//   doména…) se dodavatel nevolá vůbec — žádný heartbeat ani otisk. Dřív pokladna, kterou měl admin otevřenou na aliasu
//   (časovač zámku po 120 s), nebo zámek adminu (402 / 423 → ověření po 60 s) nasbíraly 3 neshody za pár minut.
//   Na kanonické a LAN adrese beze změny (hlavička Host, $gateHost = null). Jediná výjimka: kanonická adresa ještě není
//   známá (dodavatel žádnou nepotvrdil a APP_URL není) — tehdy plný admin ověří jako dřív a jeho první přijatý heartbeat
//   zapíše ok_host (rada pokladně host_unknown: „správce se musí jednou přihlásit"); jinak by hlavní adresa nevznikla nikdy.
//   Otisk se pořád počítá z hlavičky Host, nikdy z kanonického hostu (kopie instalace by jinak posílala otisk originálu).
$plnyAdmin = ($ctx['role'] ?? '') === 'admin' && empty($_SESSION['pos_only_user']);
$gateHost = license_gate_host();
if ($gateHost === '') {
    $refusal = license_gate_refusal();
    if (!$plnyAdmin || ($refusal['status'] ?? '') !== 'host_unknown') {
        session_write_close();
        echo json_encode(license_recheck_snapshot($refusal, null), JSON_UNESCAPED_UNICODE);
        exit;
    }
}
if ($plnyAdmin) $gateHost = null;   // kanonická / LAN adresa, nebo kanonická zatím neznámá → hlavička Host jako dřív

// 🆕 v3.0.652 — session už nepotřebujeme → uvolni její zámek HNED. Volání dodavatele trvá až 10 s
//   (timeout) a souborová session by po tu dobu blokovala ostatní požadavky téhož admina — teď nově
//   i na LAN bez internetu, kde se dřív heartbeat vůbec neposílal.
session_write_close();

$res = license_recheck($auto, $ctx, $gateHost);
if (isset($res['_http'])) {
    http_response_code((int) $res['_http']);
    unset($res['_http']);
}
echo json_encode($res, JSON_UNESCAPED_UNICODE);
