<?php
/**
 * 🧾 POS — Účty per stůl, split/merge, KDS, QR self-order.
 *
 * Workflow:
 *   1. Provoz klikne na stůl → `?action=ucet&stul_id=N`
 *      → vrátí existující open ucet nebo vytvoří nový + nastaví stůl jako 'occupied'
 *   2. Přidává položky: POST `?action=item` { ucet_id, vyrobek_id, mnozstvi }
 *   3. Tisk pro kuchyni: GET `?action=print_kitchen&ucet_id=N` (HTML pro thermal 80mm)
 *   4. Zaplaceno: POST `?action=pay` { ucet_id, platby: [{castka, zpusob}] } → close + free stůl
 *   5. Split:    POST `?action=split` { ucet_id, parts: [{nazev, polozky:[id]}] }
 *   6. Merge:    POST `?action=merge` { source_ucet_ids: [], target_stul_id }
 *   7. KDS:      GET  `?action=kds` → live položky napříč všemi otevřenými účty
 *   8. QR:       POST `?action=qr_approve` { qr_order_id } → přidá do ucetu
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/_admin_auth.php';
require_once __DIR__ . '/_packages_lib.php';
require_once __DIR__ . '/_sklad_lib.php';

cors_headers();
require_admin();
header('Content-Type: application/json; charset=UTF-8');

if (!package_enabled('restaurace')) {
    // 🐛 v3.0.657 — dřív http_response_code(402) přebil json_response výchozím 200 a chyběl license_lock →
    //   pokladna nepoznala, že ji vypnula LICENCE (vypršelá / odvolaná → placené balíčky vypnuté), a neukázala
    //   zámek s „Zkusit znovu“. Teď 402 + license_lock → pos.js ověří licenci u dodavatele a ukáže zámek.
    //   (Pronájem po grace = 402 a blokace = 423 vrací už require_admin.) Admin tyto dva druhy za zámek celé
    //   appky nebere (api helper ve 0210) — balíčky po vypršení hlásí jeho banner.
    $posLock = function_exists('license_pos_lock') ? license_pos_lock() : null;
    if ($posLock !== null) {
        json_response(['error' => $posLock === 'revoked'
            ? 'Licence APPEK byla odvolána — placené balíčky jsou vypnuté, včetně POS Kasy.'
            : ($posLock === 'rental' ? 'Pronájem APPEK vypršel — obnov přístup na https://my.appek.cz'
                : 'Licence APPEK vypršela — placené balíčky jsou vypnuté, včetně POS Kasy.'),
            'license_lock' => $posLock], 402);
    }
    json_response(['error' => 'Vyžaduje balíček 🍕 Restaurace'], 402);
}

$pdo = db();

// 🆕 v2.9.39 — Idempotent migrace POS sloupců v objednavky (běží při každém requestu)
// 🆕 v2.9.270 — Performance indexy (hot queries: dashboard, quick_history)
(function() use ($pdo) {
    try {
        $cols = $pdo->query("
            SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'objednavky'
        ")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('puvod', $cols, true)) {
            try { $pdo->exec("ALTER TABLE objednavky ADD COLUMN puvod VARCHAR(20) DEFAULT 'interni' AFTER stav"); } catch (Throwable $e) {}
            try { $pdo->exec("CREATE INDEX idx_puvod ON objednavky (puvod)"); } catch (Throwable $e) {}
        }
        if (!in_array('pos_typ', $cols, true))      try { $pdo->exec("ALTER TABLE objednavky ADD COLUMN pos_typ VARCHAR(20) DEFAULT NULL"); } catch (Throwable $e) {}
        if (!in_array('pos_payment', $cols, true))  try { $pdo->exec("ALTER TABLE objednavky ADD COLUMN pos_payment VARCHAR(20) DEFAULT NULL"); } catch (Throwable $e) {}
        if (!in_array('pos_tip', $cols, true))      try { $pdo->exec("ALTER TABLE objednavky ADD COLUMN pos_tip DECIMAL(10,2) DEFAULT 0"); } catch (Throwable $e) {}
        if (!in_array('pos_uzivatel', $cols, true)) try { $pdo->exec("ALTER TABLE objednavky ADD COLUMN pos_uzivatel VARCHAR(100) DEFAULT NULL"); } catch (Throwable $e) {}
        if (!in_array('pokladna', $cols, true))     try { $pdo->exec("ALTER TABLE objednavky ADD COLUMN pokladna VARCHAR(40) DEFAULT NULL"); } catch (Throwable $e) {} // 🆕 pokladna per stanice
        // 🆕 v2.9.270 — kompozitní indexy pro hot queries (dashboard provoz, quick_history)
        try { $pdo->exec("CREATE INDEX idx_puvod_datum ON objednavky (puvod, datum_objednani)"); } catch (Throwable $e) {}
        try { $pdo->exec("CREATE INDEX idx_pos_payment ON objednavky (pos_payment, datum_objednani)"); } catch (Throwable $e) {}
        try { $pdo->exec("CREATE INDEX idx_pos_stav ON restaurant_pos_polozky (stav, cas_objednavky)"); } catch (Throwable $e) {}
        try { $pdo->exec("CREATE INDEX idx_pos_ucet_stav ON restaurant_pos_ucty (stav, otevreno_v)"); } catch (Throwable $e) {}
        try { $pdo->exec("CREATE INDEX idx_kitchen_stav_pridani ON kitchen_queue (stav, cas_pridani)"); } catch (Throwable $e) {}
        try { $pdo->exec("CREATE INDEX idx_courier_stav_planovany ON courier_deliveries (stav, cas_planovany)"); } catch (Throwable $e) {}
    } catch (Throwable $e) { /* ignore — staci diagnostika v adminu */ }
})();

// =============================================================
// 📐 SCHEMA (idempotentní)
// =============================================================
$pdo->exec("
    CREATE TABLE IF NOT EXISTS restaurant_pos_ucty (
        id INT AUTO_INCREMENT PRIMARY KEY,
        stul_id INT NOT NULL,
        otevreno_v DATETIME DEFAULT CURRENT_TIMESTAMP,
        zaplaceno_v DATETIME NULL,
        otevrel_id INT NULL,
        otevrel_jmeno VARCHAR(120) NULL,
        stav ENUM('open','awaiting_payment','paid','cancelled','merged','split') NOT NULL DEFAULT 'open',
        suma_kc DECIMAL(10,2) NOT NULL DEFAULT 0,
        suma_zaplaceno DECIMAL(10,2) NOT NULL DEFAULT 0,
        pocet_hostu INT DEFAULT 1,
        poznamka TEXT NULL,
        parent_ucet_id INT NULL,
        objednavka_typ ENUM('inhouse','takeaway','delivery') DEFAULT 'inhouse',
        cislo_dokladu VARCHAR(40) NULL,
        INDEX idx_stul (stul_id),
        INDEX idx_stav (stav),
        INDEX idx_otevreno (otevreno_v),
        FOREIGN KEY (stul_id) REFERENCES restaurant_tables(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS restaurant_pos_polozky (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ucet_id INT NOT NULL,
        vyrobek_id INT NULL,
        nazev VARCHAR(200) NOT NULL,
        jednotkova_cena DECIMAL(10,2) NOT NULL,
        mnozstvi DECIMAL(8,2) NOT NULL DEFAULT 1,
        kategorie VARCHAR(60) NULL,
        kurz INT DEFAULT 1,
        cas_objednavky DATETIME DEFAULT CURRENT_TIMESTAMP,
        cas_vari_se DATETIME NULL,
        cas_pripraveno DATETIME NULL,
        cas_servirovano DATETIME NULL,
        stav ENUM('objednano','vari_se','hotovo','servirovano','storno') NOT NULL DEFAULT 'objednano',
        kuchyne_tisk TINYINT(1) DEFAULT 0,
        poznamka VARCHAR(300) NULL,
        objednal_kdo VARCHAR(120) NULL,
        zdroj ENUM('staff','qr','app') DEFAULT 'staff',
        INDEX idx_ucet (ucet_id),
        INDEX idx_stav (stav),
        INDEX idx_kurz (ucet_id, kurz),
        FOREIGN KEY (ucet_id) REFERENCES restaurant_pos_ucty(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS restaurant_pos_platby (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ucet_id INT NOT NULL,
        castka DECIMAL(10,2) NOT NULL,
        zpusob ENUM('hotovost','karta','qr','online','poukaz','prevod') NOT NULL DEFAULT 'hotovost',
        zaplaceno_v DATETIME DEFAULT CURRENT_TIMESTAMP,
        doklad_cislo VARCHAR(40) NULL,
        poznamka VARCHAR(200) NULL,
        INDEX idx_ucet (ucet_id),
        FOREIGN KEY (ucet_id) REFERENCES restaurant_pos_ucty(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS restaurant_qr_sessions (
        token VARCHAR(64) PRIMARY KEY,
        stul_id INT NOT NULL,
        ip VARCHAR(45) NULL,
        ua VARCHAR(200) NULL,
        vytvoreno DATETIME DEFAULT CURRENT_TIMESTAMP,
        expires_at DATETIME NOT NULL,
        host_jmeno VARCHAR(120) NULL,
        host_telefon VARCHAR(40) NULL,
        INDEX idx_stul (stul_id),
        INDEX idx_expires (expires_at),
        FOREIGN KEY (stul_id) REFERENCES restaurant_tables(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$pdo->exec("
    CREATE TABLE IF NOT EXISTS restaurant_qr_orders (
        id INT AUTO_INCREMENT PRIMARY KEY,
        stul_id INT NOT NULL,
        session_token VARCHAR(64) NULL,
        ucet_id INT NULL,
        vyrobek_id INT NULL,
        nazev VARCHAR(200) NOT NULL,
        jednotkova_cena DECIMAL(10,2) NOT NULL,
        mnozstvi DECIMAL(8,2) NOT NULL DEFAULT 1,
        poznamka VARCHAR(300) NULL,
        stav ENUM('pending','approved','rejected','duplicated') DEFAULT 'pending',
        vytvoreno DATETIME DEFAULT CURRENT_TIMESTAMP,
        approved_v DATETIME NULL,
        approved_by VARCHAR(120) NULL,
        host_jmeno VARCHAR(120) NULL,
        host_telefon VARCHAR(40) NULL,
        INDEX idx_stul (stul_id),
        INDEX idx_stav (stav),
        FOREIGN KEY (stul_id) REFERENCES restaurant_tables(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// 💱 v3.0.643 (balík A) — migrace balíku 0 (měna účtu, sazba_dph položek, ledger platby_doklad …)
//   MUSÍ běžet až po CREATE TABLE restaurant_pos_* výše a MIMO transakci (DDL = implicitní commit).
//   Marker v nastaveni → po prvním doběhnutí jen 1 levný dotaz.
require_once __DIR__ . '/_mena_lib.php';
try { mena_ensure_schema($pdo); } catch (Throwable $e) { error_log('admin_pos mena_ensure_schema: ' . $e->getMessage()); }

// QR token na stůl (persistent, regenerated only on demand)
function pos_table_qr_token(PDO $pdo, int $stulId): string {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM restaurant_tables")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('qr_token', $cols, true)) {
            $pdo->exec("ALTER TABLE restaurant_tables ADD COLUMN qr_token VARCHAR(64) NULL UNIQUE");
        }
    } catch (Throwable $e) { /* ignore */ }
    $tok = $pdo->prepare("SELECT qr_token FROM restaurant_tables WHERE id = :id");
    $tok->execute(['id' => $stulId]);
    $existing = $tok->fetchColumn();
    if ($existing) return (string) $existing;
    $new = bin2hex(random_bytes(12));
    $pdo->prepare("UPDATE restaurant_tables SET qr_token = :t WHERE id = :id")->execute(['t' => $new, 'id' => $stulId]);
    return $new;
}

// 🆕 v3.0.601 — po zaplacení dokonči jen položky, které kuchyň nepřipravuje (nápoje apod. — výrobek
//   bez kuchyňské stanice, když stanice existují). Jídla pro kuchyň zůstanou v KDS do vydání.
//   Bez nastavených stanic nelze kuchyňské položky poznat → vše zůstane v KDS (zaplacené účty KDS skryje po 6 h).
function pos_finalize_paid_items(PDO $pdo, int $ucetId): void {
    $hasStations = false;
    try { $hasStations = (int) $pdo->query("SELECT COUNT(*) FROM kitchen_stations WHERE aktivni = 1")->fetchColumn() > 0; }
    catch (Throwable $e) {}
    if (!$hasStations) return;
    try {
        $pdo->prepare("UPDATE restaurant_pos_polozky p LEFT JOIN vyrobky v ON v.id = p.vyrobek_id
            SET p.stav = 'servirovano', p.cas_servirovano = COALESCE(p.cas_servirovano, NOW())
            WHERE p.ucet_id = :u AND p.stav IN ('objednano','vari_se','hotovo') AND v.kitchen_station_id IS NULL")
            ->execute(['u' => $ucetId]);
    } catch (Throwable $e) {}
}

// Recalc + ulož sumu úctu (po každé změně položek)
function recalc_ucet_total(PDO $pdo, int $ucetId): float {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(jednotkova_cena * mnozstvi), 0)
        FROM restaurant_pos_polozky
        WHERE ucet_id = :u AND stav != 'storno'
    ");
    $stmt->execute(['u' => $ucetId]);
    $total = (float) $stmt->fetchColumn();
    $pdo->prepare("UPDATE restaurant_pos_ucty SET suma_kc = :s WHERE id = :id")
        ->execute(['s' => $total, 'id' => $ucetId]);
    return $total;
}

function get_ucet_with_polozky(PDO $pdo, int $ucetId): ?array {
    $stmt = $pdo->prepare("SELECT * FROM restaurant_pos_ucty WHERE id = :id");
    $stmt->execute(['id' => $ucetId]);
    $ucet = $stmt->fetch();
    if (!$ucet) return null;
    $st = $pdo->prepare("SELECT * FROM restaurant_pos_polozky WHERE ucet_id = :u ORDER BY kurz, id");
    $st->execute(['u' => $ucetId]);
    $ucet['polozky'] = $st->fetchAll();
    $st2 = $pdo->prepare("SELECT * FROM restaurant_pos_platby WHERE ucet_id = :u ORDER BY zaplaceno_v");
    $st2->execute(['u' => $ucetId]);
    $ucet['platby'] = $st2->fetchAll();
    return $ucet;
}

/**
 * 🆕 v3.0.212 — Atomické číslo POS dokladu: POS-YYYYMMDD-NNNN.
 * Dine-in i rychlý prodej sdílí JEDEN denní čítač (cislovani typ='POS', rok=Ymd),
 * číslo NIKDY = ID účtu → konec kolizí v UNIQUE objednavky.cislo.
 */
function pos_next_doklad(PDO $pdo, ?string $ymd = null): string {
    $ymd = $ymd ?: date('Ymd');
    return dalsi_cislo($pdo, 'POS', (int) $ymd);
}

/**
 * 🆕 v3.0.212 — SQL fragment "puvod IN (...)" pro pokladní kanály (Účtenky/uzávěrka).
 * Klíče pocházejí z pevné sady kanaly_defaults() → sanitizováno, bezpečné do SQL.
 */
function pos_pokladni_sql(PDO $pdo, string $col = 'puvod'): string {
    $safe = [];
    foreach (kanaly_pokladni($pdo) as $k) {
        $k = preg_replace('/[^a-z0-9_]/', '', (string) $k);
        if ($k !== '') $safe[] = "'" . $k . "'";
    }
    if (!$safe) $safe = ["'pos'"];
    // 🐛 v3.0.214 PERF — single-value: '=' (optimalizátor vezme idx_puvod_datum range).
    //   Dříve i 1 hodnota → IN(...), a 2-hodnotový IN na POS-heavy DB padal do full scanu.
    if (count($safe) === 1) return $col . ' = ' . $safe[0];
    return $col . ' IN (' . implode(',', $safe) . ')';
}

function aktualni_admin(PDO $pdo): array {
    return [
        'id' => $_SESSION['admin_id'] ?? null,
        'jmeno' => $_SESSION['admin_jmeno'] ?? ($_SESSION['admin_email'] ?? 'staff'),
    ];
}

/**
 * 🆕 v3.0.156 — POS → kuchyně (KDS). Položky se vkládají do kitchen_queue se stanicí
 * a dobou přípravy načtenou z výrobku. Volá se SOFT-FAIL (try/catch na call-site), aby
 * výpadek kuchyně nikdy neshodil objednávku/účet.
 */
function kitchen_auto_fire(PDO $pdo): bool {
    try {
        $v = $pdo->query("SELECT auto_fire FROM kitchen_settings WHERE id=1")->fetchColumn();
        return $v === false ? true : (bool) $v; // default ZAP; chybí-li tabulka → catch → ne
    } catch (Throwable $e) { return false; }
}

function pos_kitchen_insert(PDO $pdo, array $items, ?int $objId, string $pozn): int {
    if (!$items) return 0;
    $ins = $pdo->prepare("INSERT INTO kitchen_queue
        (objednavka_id, polozka_id, station_id, vyrobek_nazev, mnozstvi, priprava_min, stav, cas_pridani, poznamka)
        VALUES (:o,:p,:s,:n,:m,:pm,'queued',NOW(),:pozn)");
    $vget = $pdo->prepare("SELECT priprava_min, kitchen_station_id FROM vyrobky WHERE id = :id");
    $n = 0;
    foreach ($items as $it) {
        $pm = 10; $sid = null;
        if (!empty($it['vyrobek_id'])) {
            $vget->execute(['id' => (int) $it['vyrobek_id']]);
            $v = $vget->fetch(PDO::FETCH_ASSOC);
            if ($v) {
                $pm  = (int) ($v['priprava_min'] ?? 10);
                $sid = ($v['kitchen_station_id'] ?? null) !== null ? (int) $v['kitchen_station_id'] : null;
            }
        }
        $ins->execute([
            'o' => $objId, 'p' => $it['polozka_id'] ?? null, 's' => $sid,
            'n' => $it['nazev'] ?? '?', 'm' => (float) ($it['mnozstvi'] ?? 1), 'pm' => $pm, 'pozn' => $pozn,
        ]);
        $n++;
    }
    return $n;
}

/** Vystřelí nevystřelené (ne-storno) položky stolního účtu do kuchyně. Idempotentní (dle polozka_id). Vrací počet. */
function pos_fire_ucet_to_kitchen(PDO $pdo, int $ucetId): int {
    // 🐛 fix v3.0.164 — dine-in položky se v kuchyni (Kapacita + KDS) zobrazují PŘÍMO
    // z restaurant_pos_polozky (viz admin_kitchen.php + admin_pos.php?action=kds).
    // Samostatná kitchen_queue se proto pro dine-in už neplní (dřív hromadila stale,
    // nesynchronizované řádky bez stanice). Položka je „v kuchyni" automaticky, jakmile
    // je na otevřeném účtu. No-op zachováno kvůli volajícím (auto-fire + ruční tlačítko
    // „Odeslat do kuchyně") → KDS pokryt. Rozvoz/s sebou se plní dál přes pos_kitchen_insert().
    //
    // 🆕 v3.0.203 — navíc rozešle kuchyňské bony na SÍŤOVÉ tiskárny stanic (pokud jsou
    //   nastavené v Nastavení → Tiskárny + pos_print_kitchen_mode != 'off'). Stoly tak tisknou
    //   per stanici jako takeaway. Soft-fail — tisk NIKDY neblokuje POS.
    try {
        require_once __DIR__ . '/_printer_lib.php';
        $mode = (string) setting_get($pdo, 'pos_print_kitchen_mode', 'auto');
        if ($mode !== 'off') {
            $ctx = [];
            try {
                $st = $pdo->prepare("SELECT t.nazev, u.otevrel_jmeno FROM restaurant_pos_ucty u JOIN restaurant_tables t ON t.id = u.stul_id WHERE u.id = :id");
                $st->execute(['id' => $ucetId]);
                if ($row = $st->fetch()) {
                    $ctx['stul_nazev']   = $row['nazev'] ?? ('Účet #' . $ucetId);
                    $ctx['cislo']        = (string) $ucetId;
                    if (!empty($row['otevrel_jmeno'])) $ctx['pos_uzivatel'] = $row['otevrel_jmeno'];
                }
            } catch (Throwable $e) {}
            $res = printer_dispatch_pos_ucet($pdo, $ucetId, $ctx);
            return is_array($res) ? count($res) : 0;
        }
    } catch (Throwable $e) { /* tisk nesmí blokovat POS */ }
    return 0;
}

/**
 * 🆕 v3.0.143 — POS prodej → odpis surovin dle receptury ze skladu.
 * Fix díry: POS/stolní prodej dříve neodepisoval suroviny (sklad ingrediencí nepřesný).
 *
 * @param array $items  [{vyrobek_id, mnozstvi}, ...] — prodané položky (jen s vyrobek_id + recepturou se odepíše)
 * @param string $label do poznámky pohybu (např. "účet #12" / "POS-2026...")
 * @return array ['deducted'=>počet surovin, 'items'=>[surovina_id=>mnozstvi]]
 *
 * Pozn.: povolí záporný stav (prodej se NEBLOKUJE — jídlo je už vydané). Soft-fail.
 * Idempotence: voláno 1× per uzavřený účet / vytvořenou quick objednávku.
 */
function pos_deduct_ingredients(PDO $pdo, array $items, string $label, string $kdo = 'POS'): array {
    // 🐛 v3.0.336 — VÍCEÚROVŇOVÝ BOM: dřív se četl recept přímo z vyrobek_suroviny a braly
    //   se jen řádky se surovina_id → výrobek z polotovarů (slozka_vyrobek_id) neodepsal NIC.
    //   Teď přes bom_explode (stejně jako výroba): $sur = suroviny (sklad_polozky 'surovina'),
    //   $pol = stockované polotovary (sleduje_sklad=1 → item_typ='vyrobek').
    require_once __DIR__ . '/_bom_lib.php';
    $sur = [];  // surovina_id => mnozstvi
    $pol = [];  // vyrobek_id (polotovar) => mnozstvi
    foreach ($items as $it) {
        $vid = (int) ($it['vyrobek_id'] ?? 0);
        $qty = (float) ($it['mnozstvi'] ?? 0);
        if ($vid <= 0 || $qty <= 0) continue;
        // 🐛 v3.0.644 — prodaný výrobek, který SÁM sleduje sklad (polotovar vyrobený „Vyrobit dávku" — suroviny
        //   už odepsal a naskladnil kusy), se odepíše jako hotový kus. Dřív bom_explode rozložil i jeho recept →
        //   suroviny 2× a hotový kus nikdy neubyl (vratka přes stock_restock_products ho přitom přidává).
        if (bom_vyrobek_meta($pdo, $vid)['sleduje_sklad']) { $pol[$vid] = ($pol[$vid] ?? 0) + $qty; continue; }
        bom_explode($pdo, $vid, $qty, $sur, $pol);
    }
    if (!$sur && !$pol) return ['deducted' => 0, 'items' => []];

    // 🐛 v3.0.168 — odpis ze systému B (sklad_polozky domovského skladu) + log sklad_pohyby_v2.
    // Běží post-commit (soft-fail per položka). Atomický odečet `stav = stav - :mn`
    // (žádný read-then-write race) → stav_pred/po dopočítáme po odečtu.
    $done = 0;
    foreach ($sur as $sid => $mn) {
        if ($mn <= 0) continue;
        try {
            $sid   = (int) $sid;
            $home  = surovina_home_sklad($pdo, $sid);
            $rowId = sklad_polozky_ensure($pdo, $home, 'surovina', $sid);
            $pdo->prepare("UPDATE sklad_polozky SET stav = stav - :mn WHERE id = :r")->execute(['mn' => $mn, 'r' => $rowId]);
            $po   = (float) $pdo->query("SELECT stav FROM sklad_polozky WHERE id = " . $rowId)->fetchColumn();
            $pred = $po + $mn;
            $pdo->prepare("INSERT INTO sklad_pohyby_v2 (sklad_id,item_typ,item_id,typ,mnozstvi,stav_pred,stav_po,poznamka,kdo,kdy)
                           VALUES (:s,'surovina',:i,'vydej',:mn,:pr,:po,:pz,:kdo,NOW())")
                ->execute(['s' => $home, 'i' => $sid, 'mn' => $mn, 'pr' => $pred, 'po' => $po, 'pz' => 'POS prodej — ' . $label, 'kdo' => $kdo]);
            surovina_recompute_total($pdo, $sid);
            $done++;
        } catch (Throwable $e) { /* soft-fail per surovina — prodej nesmí spadnout */ }
    }
    // 🆕 v3.0.336 — odpis STOCKOVANÝCH polotovarů (sleduje_sklad=1) ze skladu výrobku (item_typ='vyrobek'),
    //   vzor admin_vyroba.php (sklad_default_id). Soft-fail per polotovar.
    foreach ($pol as $pvid => $mn) {
        if ($mn <= 0) continue;
        try {
            $pvid  = (int) $pvid;
            $sklad = sklad_default_id($pdo);
            $rowId = sklad_polozky_ensure($pdo, $sklad, 'vyrobek', $pvid);
            $pdo->prepare("UPDATE sklad_polozky SET stav = stav - :mn WHERE id = :r")->execute(['mn' => $mn, 'r' => $rowId]);
            $po   = (float) $pdo->query("SELECT stav FROM sklad_polozky WHERE id = " . $rowId)->fetchColumn();
            $pred = $po + $mn;
            $pdo->prepare("INSERT INTO sklad_pohyby_v2 (sklad_id,item_typ,item_id,typ,mnozstvi,stav_pred,stav_po,poznamka,kdo,kdy)
                           VALUES (:s,'vyrobek',:i,'vydej',:mn,:pr,:po,:pz,:kdo,NOW())")
                ->execute(['s' => $sklad, 'i' => $pvid, 'mn' => $mn, 'pr' => $pred, 'po' => $po, 'pz' => 'POS prodej — ' . $label . ' (polotovar)', 'kdo' => $kdo]);
            $done++;
        } catch (Throwable $e) { /* soft-fail per polotovar — prodej nesmí spadnout */ }
    }
    return ['deducted' => $done, 'items' => $sur + $pol];
}

// ══════════════════════════════════════════════════════════════════════════════
// 💱 v3.0.643 (balík A) — PLATBA V KČ I V CIZÍ MĚNĚ V POKLADNĚ
//   Ceník a uložené částky zůstávají v Kč. Měnu platby volí prodavač (přepínač Kč | €),
//   kurz určuje SERVER (mena_volba_platby), doklad dostane snapshot měny + castka_mena
//   (autoritativní částka v měně dokladu) a každá přijatá/vydaná platba jde do ledgeru
//   platby_doklad (uzávěrka po měnách, šuplík). Při platba.aktivni=false se volba měny
//   chová jako dřív (legacy měna), ledger se jen navíc zapisuje.
// ══════════════════════════════════════════════════════════════════════════════

/** Klíč platební metody pokladny (pos_payment / zpusob) → metoda ledgeru platby_doklad. */
function pos_ledger_metoda(string $pay): string {
    static $map = [
        'hotove' => 'hotovost', 'hotovost' => 'hotovost', 'cash' => 'hotovost', 'dobirka' => 'hotovost',
        'karta' => 'karta', 'card' => 'karta', 'terminal' => 'karta', 'mobile' => 'karta',
        'qr_platba' => 'qr', 'qr' => 'qr',
        'stripe' => 'online', 'gopay' => 'online', 'paypal' => 'online', 'online' => 'online',
        'gift_card' => 'poukaz', 'voucher' => 'poukaz', 'poukaz' => 'poukaz',
        'prevod' => 'prevod', 'faktura' => 'prevod', 'bankovni_prevod' => 'prevod',
    ];
    return $map[strtolower(trim($pay))] ?? 'hotovost';
}

/** Volba měny platby — MenaException se vrátí klientovi jako JSON s kódem (409/503/400). */
function pos_mena_volba(PDO $pdo, ?string $volba, string $kanal): array {
    try {
        return mena_volba_platby($pdo, ($volba !== null && trim($volba) !== '') ? $volba : null, $kanal);
    } catch (MenaException $e) {
        json_response(['error' => $e->getMessage(), 'kod' => $e->kod, 'platba_info' => mena_platebni_info($pdo, $kanal)], $e->http);
    }
    return [];
}

/** Platby ve více měnách zapnuté? (jinak se nic z UI balíku A neukazuje a chování je jako dřív) */
function pos_platba_aktivni(PDO $pdo): bool {
    return !empty(mena_config_load($pdo)['platba']['aktivni']);
}

/**
 * Kontroly před platbou v cizí měně: kurz klienta = kurz serveru (jinak 409 → kasa přepočítá)
 * a karta jen v měnách, které umí terminál (platba.terminal_meny).
 */
function pos_mena_kontrola(PDO $pdo, array $m, string $metoda, $kurzKlient, string $kanal): void {
    if (($m['mena'] ?? 'CZK') === 'CZK' || !pos_platba_aktivni($pdo)) return;
    $kp = (float) (($m['mena_kurz_prodej'] ?? 0) ?: $m['mena_kurz']);
    if ($kurzKlient !== null && $kurzKlient !== '' && abs((float) $kurzKlient - $kp) > 0.0000005) {
        json_response(['error' => 'Kurz ' . $m['mena'] . ' se mezitím změnil (teď 1 ' . $m['mena'] . ' = ' . number_format($kp, 3, ',', ' ') . ' Kč). Částka se přepočítala — zkontroluj ji a potvrď znovu.',
                       'kod' => 'kurz_zmenen', 'platba_info' => mena_platebni_info($pdo, $kanal)], 409);
    }
    if ($metoda === 'karta') {
        $term = mena_config_load($pdo)['platba']['terminal_meny'] ?? ['CZK'];
        if (!in_array($m['mena'], $term, true)) {
            json_error('Platební terminál neumí účtovat v ' . $m['mena'] . ' (Nastavení → Přístupy, ceny & měna → Měny platebního terminálu). Zaplať kartou v Kč nebo hotově.', 400);
        }
    }
}

/**
 * Hotovost: přijato (v měně platby) → kolik vrátit a v jaké měně (podle platba.vraceni).
 * → ['prijato' => ?float, 'vraceno' => ?float (v měně platby), 'vraceno_mena' => kód, 'vraceno_czk' => ?float]
 *    vraceno_czk = drobné vrácené v Kč (jen když se vrací v Kč za platbu v cizí měně; zaokrouhleno na celé Kč).
 */
function pos_hotovost(PDO $pdo, array $m, float $castka, $prijato, $vraceniVolba): array {
    $mena = $m['mena'] ?? 'CZK';
    $out = ['prijato' => null, 'vraceno' => null, 'vraceno_mena' => $mena, 'vraceno_czk' => null];
    if ($prijato === null || $prijato === '' || !is_numeric($prijato)) return $out;
    $prijato = round((float) $prijato, 2);
    if ($prijato < 0 || $prijato > 10000000) json_error('Přijatá částka mimo rozsah', 400);
    if ($prijato + 0.005 < $castka) {
        json_error('Přijato ' . mena_fmt($prijato, $mena) . ' je méně než k úhradě ' . mena_fmt($castka, $mena) . '.', 400);
    }
    $vraceno = round($prijato - $castka, 2);
    $rezim = mena_config_load($pdo)['platba']['vraceni'] ?? 'mena_platby';
    $vMena = $mena;
    if ($mena !== 'CZK' && pos_platba_aktivni($pdo)) {
        if ($rezim === 'czk') $vMena = 'CZK';
        elseif ($rezim === 'volba' && strtoupper((string) $vraceniVolba) === 'CZK') $vMena = 'CZK';
    }
    $out = ['prijato' => $prijato, 'vraceno' => $vraceno, 'vraceno_mena' => $vMena, 'vraceno_czk' => null];
    if ($vMena === 'CZK' && $mena !== 'CZK') {
        $kp = (float) (($m['mena_kurz_prodej'] ?? 0) ?: $m['mena_kurz']);
        $out['vraceno_czk'] = round($vraceno * $kp, 0);   // drobné v Kč — celé koruny
    }
    return $out;
}

/**
 * Zápis přijaté platby do ledgeru (v transakci volajícího).
 * $r = [zdroj, metoda, objednavka_id?, ucet_id?, pokladna?, uzivatel?, idem], $m = snapshot měny,
 * $hot = výstup pos_hotovost (nebo null). Vrácení drobných v Kč za cizí měnu = výměna v šuplíku:
 * cizí měna +vráceno (zůstala v šuplíku) a Kč −drobné (idem „…:smena-*"; uzávěrka je počítá
 * jen do šuplíku, ne do tržeb).
 */
function pos_ledger_zapis(PDO $pdo, array $r, array $m, float $castkaMena, ?array $hot = null): void {
    if (abs($castkaMena) < 0.005) return;   // 100% voucher/sleva → žádná platba
    $mena = $m['mena'] ?? 'CZK';
    $kurz = $mena === 'CZK' ? 1.0 : (float) $m['mena_kurz'];
    $base = array_intersect_key($r, array_flip(['zdroj', 'metoda', 'objednavka_id', 'ucet_id', 'pokladna', 'uzivatel']));
    $smena = $hot && $hot['vraceno_czk'] !== null && $hot['vraceno'] > 0;
    mena_platba_zapis($pdo, $base + [
        'mena' => $mena, 'castka_mena' => $castkaMena, 'kurz' => $kurz,
        'prijato_mena' => $hot['prijato'] ?? null,
        'vraceno_mena' => $hot ? ($smena ? 0 : $hot['vraceno']) : null,
        'idem' => $r['idem'] ?? null,
    ]);
    if ($smena) {
        mena_platba_zapis($pdo, $base + ['metoda' => 'hotovost', 'mena' => $mena, 'castka_mena' => $hot['vraceno'], 'kurz' => $kurz,
                                         'idem' => isset($r['idem']) ? $r['idem'] . ':smena-' . strtolower($mena) : null]);
        mena_platba_zapis($pdo, $base + ['metoda' => 'hotovost', 'mena' => 'CZK', 'castka_mena' => -$hot['vraceno_czk'], 'kurz' => 1.0,
                                         'idem' => isset($r['idem']) ? $r['idem'] . ':smena-czk' : null]);
    }
}

/** Sazba DPH položky účtu stolu: z výrobku (sazby_dph), jinak zadaná, jinak NULL (= 21 %, jako dřív). */
function pos_polozka_sazba(PDO $pdo, ?int $vyrobekId, $zadana): ?float {
    if ($vyrobekId) {
        try {
            $st = $pdo->prepare("SELECT s.sazba FROM vyrobky v LEFT JOIN sazby_dph s ON s.id = v.sazba_dph_id WHERE v.id = ?");
            $st->execute([$vyrobekId]);
            $v = $st->fetchColumn();
            if ($v !== false && $v !== null) return (float) $v;
        } catch (Throwable $e) { /* starší schéma bez sazby_dph */ }
    }
    if ($zadana !== null && $zadana !== '' && is_numeric($zadana) && (float) $zadana >= 0 && (float) $zadana <= 100) return (float) $zadana;
    return null;
}

/**
 * 🐛 v3.0.644 — katalogová cena výrobku S DPH pro účet stolu.
 *   restaurant_pos_polozky.jednotkova_cena drží cenu VČETNĚ DPH (pokladna posílá cena_bez_dph × (1+sazba),
 *   prodej účtu z ní dopočítává základ cena/(1+sazba)). Fallbacky (QR menu hosta, skener, ?action=item
 *   jen s vyrobek_id) dřív braly holou cena_bez_dph → host zaplatil o DPH méně. Sazba stejně jako
 *   pos_polozka_sazba / pos_ucet_create_sale (chybí → 21 %). Null = výrobek neexistuje.
 */
function pos_vyrobek_cena_s_dph(PDO $pdo, int $vyrobekId): ?array {
    if ($vyrobekId <= 0) return null;
    try {
        $st = $pdo->prepare("SELECT v.nazev, v.cena_bez_dph, v.kategorie_id, s.sazba FROM vyrobky v LEFT JOIN sazby_dph s ON s.id = v.sazba_dph_id WHERE v.id = ?");
        $st->execute([$vyrobekId]);
    } catch (Throwable $e) {
        $st = $pdo->prepare("SELECT v.nazev, v.cena_bez_dph, v.kategorie_id, NULL AS sazba FROM vyrobky v WHERE v.id = ?");
        $st->execute([$vyrobekId]);
    }
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $sazba = ($r['sazba'] !== null && $r['sazba'] !== '') ? (float) $r['sazba'] : 21.0;
    return [
        'nazev' => $r['nazev'],
        'kategorie_id' => $r['kategorie_id'],
        'sazba' => $sazba,
        'cena_bez_dph' => (float) $r['cena_bez_dph'],
        'cena_s_dph' => round((float) $r['cena_bez_dph'] * (1 + $sazba / 100), 2),
    ];
}

/**
 * 🐛 v3.0.644 — smí se k účtence vystavit vratka? Vratka = výdej peněz (ledger, šuplík), takže jen u dokladu,
 *   za který peníze opravdu přišly. Dřív šlo vrátit i nezaplacené vyzvednutí ('pri_vyzvednuti') nebo zrušenou
 *   objednávku → fiktivní výdej hotovosti a původní doklad zůstal aktivní. Vrací text důvodu, nebo null = OK.
 *   Nezaplaceno = stav 'nova' (rozvoz/vyzvednutí čekající na úhradu) bez online úhrady a bez příjmu v ledgeru.
 */
function pos_refund_blokace(PDO $pdo, array $o): ?string {
    $stav = (string) ($o['stav'] ?? '');
    if ($stav === 'zrusena') return 'Objednávka je zrušená — není co vracet';
    if ((string) ($o['pos_payment'] ?? '') === 'pri_vyzvednuti') return 'Objednávka ještě není zaplacená (platba při vyzvednutí) — místo vratky ji zrušte';
    if ($stav === 'nova') {
        if ((string) ($o['pay_status'] ?? '') === 'paid') return null;
        try {
            $q = $pdo->prepare("SELECT COUNT(*) FROM platby_doklad WHERE objednavka_id = :id AND castka_mena > 0");
            $q->execute(['id' => (int) $o['id']]);
            if ((int) $q->fetchColumn() > 0) return null;
        } catch (Throwable $e) { /* ledger nemusí existovat (stará instalace) */ }
        return 'Objednávka ještě není zaplacená — místo vratky ji zrušte';
    }
    return null;
}

/**
 * 🔒 Allowlist zařízení (opt-in nastavení 'stanice_allowlist'): když je zapnutý, jen SCHVÁLENÉ zařízení
 *   (stanice.approved=1 podle station_token) smí účtovat. 🐛 v3.0.644 — vytaženo z quick_order do helperu
 *   a voláno i u zaplacení účtu stolu (pay), placení při výdeji (pickup_complete) a vratky (refund_order);
 *   dřív tam neschválené zařízení s platným PINem dál inkasovalo. Vypnuto = beze změny.
 */
function pos_require_approved_station(PDO $pdo, $stationToken): void {
    $allowOn = false;
    try { $allowOn = (string) nastaveni_get($pdo, 'stanice_allowlist', '0') === '1'; } catch (Throwable $e) {}
    if (!$allowOn) return;
    $tok = preg_replace('/[^a-zA-Z0-9]/', '', (string) $stationToken);
    $appr = 0;
    if ($tok !== '') {
        try {
            $aq = $pdo->prepare("SELECT approved FROM stanice WHERE token = :t LIMIT 1");
            $aq->execute([':t' => $tok]);
            $appr = (int) $aq->fetchColumn();
        } catch (Throwable $e) { $appr = 0; }
    }
    if ($appr !== 1) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error('Zařízení není schválené pro prodej. Schval ho v Admin → Nástroje → Stanice (nebo vypni vyžadování schválení).', 403);
    }
}

/** Datum vyhlášení kurzu dokladu (pro účtenku „Kurz ČNB … (datum)") — null = vlastní/neznámý. */
function pos_kurz_datum(PDO $pdo, string $mena, float $kurz, ?string $ke): ?string {
    try {
        $st = $pdo->prepare("SELECT datum FROM mena_kurzy WHERE mena = ? AND zdroj = 'cnb' AND datum <= ? AND ABS(kurz - ?) < 0.0000005 ORDER BY datum DESC LIMIT 1");
        $st->execute([$mena, substr((string) ($ke ?: date('Y-m-d')), 0, 10), $kurz]);
        $d = $st->fetchColumn();
        return $d ? (string) $d : null;
    } catch (Throwable $e) { return null; }
}

/**
 * 🎟️ Uplatnění voucheru UVNITŘ transakce prodeje (spec 2.5 — dřív samostatný redeem PO prodeji:
 * když selhal, sleva na účtence zůstala a zůstatek se neodečetl). Stejná pravidla jako
 * admin_vouchers.php?action=redeem. Chyba → RuntimeException (volající rollbackne, 409).
 */
function pos_voucher_redeem_tx(PDO $pdo, string $kod, float $castka, string $doklad, string $kdo): float {
    require_once __DIR__ . '/_voucher_lib.php';
    $kod = strtoupper(trim($kod));
    $castka = round($castka, 2);
    if ($kod === '' || $castka <= 0) throw new RuntimeException('Neplatný voucher');
    $st = $pdo->prepare("SELECT * FROM vouchery WHERE kod = :k LIMIT 1 FOR UPDATE");
    $st->execute(['k' => $kod]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v) throw new RuntimeException('Voucher „' . $kod . '" neexistuje');
    if ($v['stav'] === 'zruseny') throw new RuntimeException('Voucher je zrušený');
    if (!empty($v['platnost_do']) && $v['platnost_do'] < date('Y-m-d')) throw new RuntimeException('Voucher expiroval ' . $v['platnost_do']);
    if (!in_array('pos', voucher_kanaly($v), true)) throw new RuntimeException('Tento voucher nelze uplatnit na pokladně');
    if ($v['typ'] === 'sleva') {
        if ($v['stav'] === 'vycerpany') throw new RuntimeException('Slevový voucher už byl použit');
        $upl = round($castka * (float) $v['sleva_pct'] / 100, 2);
        if (!empty($v['sleva_max_kc'])) $upl = min($upl, (float) $v['sleva_max_kc']);
        $upl = round(min($upl, $castka), 2);
        $pdo->prepare("UPDATE vouchery SET stav='vycerpany', posledni_pouziti=NOW() WHERE id=:id")->execute(['id' => $v['id']]);
        $pdo->prepare("INSERT INTO voucher_pohyby (voucher_id, typ, castka, zustatek_po, doklad, kdo) VALUES (:v,'uplatneni',:c,0,:dok,:kdo)")
            ->execute(['v' => $v['id'], 'c' => -$upl, 'dok' => $doklad, 'kdo' => $kdo]);
        return $upl;
    }
    $zust = (float) $v['zustatek'];
    if ($zust <= 0.001) throw new RuntimeException('Voucher je již vyčerpaný');
    if ($castka - $zust > 0.005) throw new RuntimeException('Na voucheru zbývá jen ' . number_format($zust, 2, ',', ' ') . ' Kč');
    $upl = min($castka, $zust);
    $novy = round($zust - $upl, 2);
    $pdo->prepare("UPDATE vouchery SET zustatek=:z, stav=:s, posledni_pouziti=NOW() WHERE id=:id")
        ->execute(['z' => $novy, 's' => $novy <= 0.001 ? 'vycerpany' : 'aktivni', 'id' => $v['id']]);
    $pdo->prepare("INSERT INTO voucher_pohyby (voucher_id, typ, castka, zustatek_po, doklad, kdo) VALUES (:v,'uplatneni',:c,:z,:dok,:kdo)")
        ->execute(['v' => $v['id'], 'c' => -$upl, 'z' => $novy, 'dok' => $doklad, 'kdo' => $kdo]);
    return round($upl, 2);
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// 🆕 v3.0.325 — self-heal QR plateb u stolu: účet zaplacený ONLINE (pay_status='paid', ale
//   ještě nefinalizovaný) se doúčtuje při načtení POS — odpis surovin / prodejní záznam /
//   uvolnění stolu. Pokrývá i případ, kdy u toho číšník zrovna nekoukal. Idempotentní (no-op
//   když nic nečeká). Jen na čtecích akcích (floorplan/účty), ať nezdržuje hot-path.
if ($method === 'GET' && in_array($action, ['', 'ucet', 'open_ucty', 'kds', 'launcher_summary'], true)) {
    try {
        pos_ucet_ensure_pay_schema($pdo);
        $qrPaid = $pdo->query("SELECT id FROM restaurant_pos_ucty WHERE pay_status='paid' AND stav IN ('open','awaiting_payment')")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($qrPaid as $uid) { try { pos_finalize_ucet_payment($pdo, (int) $uid, 'online'); } catch (Throwable $e) {} }
    } catch (Throwable $e) {}
}

// =============================================================
// ENDPOINTS
// =============================================================

// 🟢 GET ?action=ucet&stul_id=N → otevři/vrať otevřený účet
if ($method === 'GET' && $action === 'ucet') {
    $stulId = (int) ($_GET['stul_id'] ?? 0);
    if (!$stulId) json_error('Chybí stul_id', 400);
    $stmt = $pdo->prepare("
        SELECT * FROM restaurant_pos_ucty
        WHERE stul_id = :s AND stav = 'open'
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute(['s' => $stulId]);
    $ucet = $stmt->fetch();
    if (!$ucet) {
        // Vytvoř nový + nastav stůl jako occupied
        $admin = aktualni_admin($pdo);
        $pdo->prepare("
            INSERT INTO restaurant_pos_ucty (stul_id, otevrel_id, otevrel_jmeno, pocet_hostu)
            VALUES (:s, :uid, :uname, 1)
        ")->execute([
            's' => $stulId, 'uid' => $admin['id'], 'uname' => $admin['jmeno'],
        ]);
        $newId = (int) $pdo->lastInsertId();
        $pdo->prepare("
            UPDATE restaurant_tables
            SET stav = 'occupied', stav_od = NOW(), hostu_aktual = 1, obsluhuje = :obs
            WHERE id = :id
        ")->execute(['obs' => $admin['jmeno'], 'id' => $stulId]);
        $ucet = get_ucet_with_polozky($pdo, $newId);
    } else {
        $ucet = get_ucet_with_polozky($pdo, (int) $ucet['id']);
    }
    // Připoj info o stole
    $st = $pdo->prepare("SELECT id, nazev, mist FROM restaurant_tables WHERE id = :id");
    $st->execute(['id' => $stulId]);
    $ucet['stul'] = $st->fetch();
    json_response($ucet);
}

// 🆕 POST ?action=item → přidat položku
if ($method === 'POST' && $action === 'item') {
    $d = json_input();
    $ucetId = (int) ($d['ucet_id'] ?? 0);
    if (!$ucetId) json_error('Chybí ucet_id', 400);

    // 🆕 v3.0.154 BUG E — nelze přidávat položky na uzavřený (ani neexistující) účet
    $uStav = $pdo->prepare("SELECT stav FROM restaurant_pos_ucty WHERE id = :id");
    $uStav->execute(['id' => $ucetId]);
    $uStavVal = $uStav->fetchColumn();
    if ($uStavVal === false) json_error('Účet neexistuje', 404);
    if (in_array($uStavVal, ['paid','cancelled','merged','split'], true)) json_error('Účet je uzavřený (' . $uStavVal . '), nelze přidávat položky', 409);

    $vyrobekId = !empty($d['vyrobek_id']) ? (int) $d['vyrobek_id'] : null;
    $nazev = trim($d['nazev'] ?? '');
    $cenaZadana = array_key_exists('jednotkova_cena', $d) && $d['jednotkova_cena'] !== null && $d['jednotkova_cena'] !== '';
    $cena  = (float) ($d['jednotkova_cena'] ?? 0);
    $kategorie = $d['kategorie'] ?? null;

    // Pokud vyrobek_id, načti data z vyrobky
    // 🐛 v3.0.644 — chybějící cena se doplní S DPH (dřív holá cena_bez_dph → účet o DPH nižší; skener posílá jen vyrobek_id)
    if ($vyrobekId && (!$nazev || !$cenaZadana)) {
        $vd = pos_vyrobek_cena_s_dph($pdo, $vyrobekId);
        if ($vd) {
            if (!$nazev) $nazev = $vd['nazev'];
            if (!$cenaZadana || !$cena) $cena = $vd['cena_s_dph'];
        }
    }
    if (!$nazev) json_error('Chybí název', 400);

    // 💱 v3.0.643 (balík A) — sazba DPH položky účtu (konec plošných 21 % v prodejním záznamu / EUR dokladu)
    $sazbaPol = pos_polozka_sazba($pdo, $vyrobekId, $d['sazba_dph'] ?? null);

    $admin = aktualni_admin($pdo);
    $pdo->prepare("
        INSERT INTO restaurant_pos_polozky
          (ucet_id, vyrobek_id, nazev, jednotkova_cena, mnozstvi, kategorie, kurz, poznamka, objednal_kdo, zdroj, sazba_dph)
        VALUES
          (:u, :v, :n, :c, :m, :k, :ku, :p, :ob, 'staff', :sz)
    ")->execute([
        'u' => $ucetId, 'v' => $vyrobekId,
        'n' => $nazev, 'c' => $cena,
        'm' => (float) ($d['mnozstvi'] ?? 1),
        'k' => $kategorie,
        'ku' => (int) ($d['kurz'] ?? 1),
        'p' => $d['poznamka'] ?? null,
        'ob' => $admin['jmeno'],
        'sz' => $sazbaPol,
    ]);
    $itemId = (int) $pdo->lastInsertId();
    recalc_ucet_total($pdo, $ucetId);

    // 🆕 v3.0.156 — auto-fire do kuchyně (KDS), pokud je v nastavení zapnuto. Soft-fail.
    $fired = 0;
    try { if (kitchen_auto_fire($pdo)) $fired = pos_fire_ucet_to_kitchen($pdo, $ucetId); }
    catch (Throwable $e) { /* kuchyně ne-fatal */ }

    json_response(['ok' => true, 'id' => $itemId, 'kitchen_fired' => $fired]);
}

// 🆕 v3.0.156 POST ?action=fire_kitchen → ručně vystřelí nevystřelené položky účtu do kuchyně (KDS)
//   Použití v ručním režimu (kitchen_settings.auto_fire = 0) tlačítkem v POS.
if ($method === 'POST' && $action === 'fire_kitchen') {
    $d = json_input();
    $ucetId = (int) ($d['ucet_id'] ?? 0);
    if (!$ucetId) json_error('Chybí ucet_id', 400);
    $stEx = $pdo->prepare("SELECT 1 FROM restaurant_pos_ucty WHERE id = :id");
    $stEx->execute(['id' => $ucetId]);
    if (!$stEx->fetchColumn()) json_error('Účet neexistuje', 404);
    try {
        $n = pos_fire_ucet_to_kitchen($pdo, $ucetId);
        json_response(['ok' => true, 'fired' => $n]);
    } catch (Throwable $e) {
        json_error_safe('Odeslání do kuchyně selhalo', $e, 500);
    }
}

// 🔄 POST ?action=item_state → změna stavu položky (KDS workflow)
if ($method === 'POST' && $action === 'item_state') {
    $d = json_input();
    $itemId = (int) ($d['id'] ?? 0);
    $stav = $d['stav'] ?? '';
    $allowed = ['objednano','vari_se','hotovo','servirovano','storno'];
    if (!$itemId || !in_array($stav, $allowed, true)) json_error('Neplatné', 400);
    // 🐛 v3.0.598 — položka zaplaceného/uzavřeného účtu se už nemění (storno by zpětně snížilo útratu
    //   zaplaceného účtu → nesedí tržba; smoke kitchen_bom C6b). Stejné pravidlo jako item_qty.
    $own = $pdo->prepare("SELECT u.stav FROM restaurant_pos_polozky p JOIN restaurant_pos_ucty u ON u.id = p.ucet_id WHERE p.id = :id");
    $own->execute(['id' => $itemId]);
    $ownStav = $own->fetchColumn();
    if ($ownStav === false) json_error('Položka nenalezena', 404);
    // 🆕 v3.0.601 — zaplacený účet: kuchyň smí položku jen posunout dál (vaří/hotovo/vydáno), ne stornovat
    $kitchenForward = $ownStav === 'paid' && in_array($stav, ['vari_se','hotovo','servirovano'], true);
    if ($ownStav !== 'open' && !$kitchenForward) json_error('Účet je uzavřený — položku už nelze měnit', 409);
    $timeCol = match($stav) {
        'vari_se' => 'cas_vari_se',
        'hotovo' => 'cas_pripraveno',
        'servirovano' => 'cas_servirovano',
        default => null,
    };
    $sql = "UPDATE restaurant_pos_polozky SET stav = :s";
    if ($timeCol) $sql .= ", $timeCol = NOW()";
    $sql .= " WHERE id = :id";
    $pdo->prepare($sql)->execute(['s' => $stav, 'id' => $itemId]);

    // Pokud storno, recalc total
    if ($stav === 'storno') {
        $u = $pdo->prepare("SELECT ucet_id FROM restaurant_pos_polozky WHERE id = :id");
        $u->execute(['id' => $itemId]);
        $uid = (int) $u->fetchColumn();
        if ($uid) recalc_ucet_total($pdo, $uid);
    }
    json_response(['ok' => true]);
}

// 🆕 v3.0.204 — změna množství položky otevřeného účtu (+/− přímo v účtu stolu)
if ($method === 'POST' && $action === 'item_qty') {
    $d = json_input();
    $itemId   = (int) ($d['id'] ?? 0);
    $mnozstvi = (float) ($d['mnozstvi'] ?? 0);
    if (!$itemId) json_error('Chybí id', 400);
    if ($mnozstvi < 0.01) json_error('Množství musí být ≥ 0.01', 400);
    $q = $pdo->prepare("
        SELECT p.ucet_id, p.stav AS p_stav, u.stav AS u_stav
        FROM restaurant_pos_polozky p JOIN restaurant_pos_ucty u ON u.id = p.ucet_id
        WHERE p.id = :id
    ");
    $q->execute(['id' => $itemId]);
    $row = $q->fetch();
    if (!$row) json_error('Položka nenalezena', 404);
    if (($row['u_stav'] ?? '') !== 'open') json_error('Účet je uzavřený — množství nelze měnit', 409);
    if (($row['p_stav'] ?? '') === 'storno') json_error('Stornovanou položku nelze měnit', 409);
    $pdo->prepare("UPDATE restaurant_pos_polozky SET mnozstvi = :m WHERE id = :id")->execute(['m' => $mnozstvi, 'id' => $itemId]);
    recalc_ucet_total($pdo, (int) $row['ucet_id']);
    json_response(['ok' => true, 'mnozstvi' => $mnozstvi]);
}

// ❌ DELETE ?action=item&id=N → smaž (nebo storno)
if ($method === 'DELETE' && $action === 'item') {
    $id = (int) ($_GET['id'] ?? 0);
    $u = $pdo->prepare("SELECT p.ucet_id, p.stav, u.stav AS u_stav FROM restaurant_pos_polozky p JOIN restaurant_pos_ucty u ON u.id = p.ucet_id WHERE p.id = :id");
    $u->execute(['id' => $id]);
    $row = $u->fetch();
    if (!$row) json_error('Položka nenalezena', 404);
    // 🐛 v3.0.598 — mazat/stornovat položku zaplaceného účtu nejde (viz item_state)
    if (($row['u_stav'] ?? '') !== 'open') json_error('Účet je uzavřený — položku už nelze měnit', 409);
    if ($row['stav'] === 'objednano') {
        // Nezačala se vařit → reálné smazání
        $pdo->prepare("DELETE FROM restaurant_pos_polozky WHERE id = :id")->execute(['id' => $id]);
    } else {
        $pdo->prepare("UPDATE restaurant_pos_polozky SET stav = 'storno' WHERE id = :id")->execute(['id' => $id]);
    }
    recalc_ucet_total($pdo, (int) $row['ucet_id']);
    json_response(['ok' => true]);
}

// 💰 POST ?action=pay → zaplaceno (close ucet, free stůl)
//   💱 v3.0.643 (balík A) — { ucet_id, mena?, kurz_klient?, platby:[{castka, zpusob, mena?, prijato?, vraceni_mena?}] }
//   Jedna platba = jedna měna: všechny platby[] v měně `mena` (smíšené → 400, plátci v různých měnách
//   rozdělí účet). Při zapnutých platbách ve více měnách a mena≠CZK jsou castky v té měně, server
//   je převede na Kč (restaurant_pos_platby.castka zůstává v Kč) a zapíše měnu účtu + ledger.
if ($method === 'POST' && $action === 'pay') {
    $d = json_input();
    $ucetId = (int) ($d['ucet_id'] ?? 0);
    $platby = $d['platby'] ?? [];

    // Měna platby: explicitní `mena` nebo z platby[].mena; víc měn v jedné platbě = 400
    $menyPl = [];
    if (is_array($platby)) foreach ($platby as $p) { $x = strtoupper(trim((string) ($p['mena'] ?? ''))); if ($x !== '') $menyPl[$x] = true; }
    $menaReq = strtoupper(trim((string) ($d['mena'] ?? '')));
    if (count($menyPl) > 1 || ($menaReq !== '' && $menyPl && !isset($menyPl[$menaReq]))) {
        json_error('Jedna platba = jedna měna. Když host platí část v Kč a část v €, rozdělte účet (✂️ Rozdělit) a každá část zaplatí zvlášť.', 400);
    }
    if ($menaReq === '' && $menyPl) $menaReq = array_key_first($menyPl);
    $mPay = pos_mena_volba($pdo, $menaReq !== '' ? $menaReq : null, 'stul');
    $vMene = pos_platba_aktivni($pdo) && $mPay['mena'] !== 'CZK';   // castky v cizí měně
    $kpPay = (float) (($mPay['mena_kurz_prodej'] ?? 0) ?: ($mPay['mena_kurz'] ?? 1));

    // 🆕 v3.0.206 — fallback „zaplatit a zavřít" jedním klikem: když volající nepošle pole `platby`
    //   (jen `payment`/`zpusob`), vytvoř jednu platbu na CELOU částku účtu. Fix: floor-plan POS
    //   (admin/pos.js posTableCloseUcet) posílal `payment:'hotove'` → pay vracel 400 → modal se
    //   nezavřel (účtenka se přesto otevřela). Zpětně kompatibilní s callery, co posílají `platby`.
    if (!is_array($platby) || empty($platby)) {
        if ($ucetId) {
            $tot = (float) $pdo->query("SELECT suma_kc FROM restaurant_pos_ucty WHERE id = " . (int)$ucetId)->fetchColumn();
            $zp  = (string) ($d['payment'] ?? $d['zpusob'] ?? 'hotove');
            if ($tot > 0) {
                $castkaFb = round($tot, 2);
                if ($vMene) { try { $castkaFb = mena_doc_castka($pdo, 'restaurant_pos_ucty', $ucetId, $mPay)['celkem']; } catch (Throwable $e) {} }
                $platby = [['zpusob' => $zp, 'castka' => $castkaFb, 'prijato' => $d['prijato'] ?? null, 'vraceni_mena' => $d['vraceni_mena'] ?? null]];
            }
        }
    }
    if (!$ucetId || !is_array($platby) || empty($platby)) json_error('Chybí ucet_id nebo platby', 400);

    // 🆕 v3.0.154 BUG F — žádná platba ≤ 0 (záporná/nulová částka korumpuje tržbu)
    foreach ($platby as $p) {
        if ((float) ($p['castka'] ?? 0) <= 0) json_error('Částka platby musí být kladná', 400);
    }
    // 🆕 v3.0.206 — normalizace způsobu platby na ENUM(hotovost,karta,qr,online,poukaz,prevod).
    //   Klient (POS) posílá 'hotove' → dřív „Data truncated for column 'zpusob'" → celá platba
    //   spadla (500) a modal se nezavřel. Mapuje aliasy, neznámé → 'hotovost' (nikdy netruncuje).
    $ZPUSOB_MAP = [
        'hotove' => 'hotovost', 'hotovost' => 'hotovost', 'cash' => 'hotovost', 'hotove_platba' => 'hotovost',
        'karta' => 'karta', 'card' => 'karta', 'terminal' => 'karta',
        'qr' => 'qr', 'online' => 'online', 'poukaz' => 'poukaz', 'voucher' => 'poukaz',
        'prevod' => 'prevod', 'faktura' => 'prevod', 'bankovni_prevod' => 'prevod',
    ];
    $norm = [];
    foreach ($platby as $p) {
        $zRaw = strtolower(trim((string) ($p['zpusob'] ?? 'hotovost')));
        $norm[] = ['z' => $ZPUSOB_MAP[$zRaw] ?? 'hotovost', 'c' => round((float) ($p['castka'] ?? 0), 2), 'p' => $p];
    }
    // Kurz klienta + terminál (karta v € jen když ji terminál umí)
    foreach ($norm as $n) pos_mena_kontrola($pdo, $mPay, $n['z'], $d['kurz_klient'] ?? null, 'stul');
    pos_require_approved_station($pdo, $d['station_token'] ?? '');   // 🐛 v3.0.644 — allowlist i pro účty stolů
    pos_ucet_ensure_pay_schema($pdo);   // 🐛 v3.0.644 — pay_status (DDL mimo transakci)

    try {
        $pdo->beginTransaction();
        // 🆕 v3.0.154 BUG D — zamkni účet + ověř, že není už uzavřený (double-pay → duplicitní tržba)
        $lock = $pdo->prepare("SELECT * FROM restaurant_pos_ucty WHERE id = :id FOR UPDATE");
        $lock->execute(['id' => $ucetId]);
        $lockRow = $lock->fetch(PDO::FETCH_ASSOC);
        $payStav = $lockRow ? $lockRow['stav'] : false;
        if ($payStav === false) { $pdo->rollBack(); json_error('Účet neexistuje', 404); }
        if (!in_array($payStav, ['open','awaiting_payment'], true)) { $pdo->rollBack(); json_error('Účet už je uzavřený (' . $payStav . ')', 409); }
        // 🐛 v3.0.644 — rozjetá QR platba hosta: zavřít účet hotově/kartou jen s výslovným zrušením QR platby
        //   (zrusit_qr). Dřív se účet tiše zavřel a pozdější potvrzení brány skončilo jako „uz_zaplaceno" bez
        //   upozornění → host zaplatil 2×. Token necháváme (brána ho potřebuje k dohledání účtu → upozornění).
        if (($lockRow['pay_status'] ?? '') === 'paid') { $pdo->rollBack(); json_error('Účet je už zaplacený QR platbou — obnov stránku, uzavře se sám.', 409); }
        if (($lockRow['pay_status'] ?? '') === 'pending') {
            if (empty($d['zrusit_qr'])) { $pdo->rollBack(); json_error('Host má rozpracovanou QR platbu tohoto účtu. Zrušte ji (a ověřte, že host na bráně nezaplatil), pak zaplaťte jinak.', 409); }
            $pdo->prepare("UPDATE restaurant_pos_ucty SET pay_status = 'none' WHERE id = :id")->execute(['id' => $ucetId]);
        }

        // 💱 Měna účtu (snapshot) — create_sale ji zkopíruje na prodejní záznam (ne dnešní globál)
        try { mena_nastav_doklad($pdo, 'restaurant_pos_ucty', $ucetId, $mPay, true); }
        catch (MenaException $e) { $pdo->rollBack(); json_response(['error' => $e->getMessage(), 'kod' => $e->kod], $e->http); }
        $celkemMena = null;
        if ($vMene) {
            $celkemMena = mena_doc_castka($pdo, 'restaurant_pos_ucty', $ucetId, $mPay)['celkem'];
            // Kč za každou platbu = castka × prodejní kurz; zaplatí-li se přesně celý účet v měně,
            //   poslední platba dostane zbytek, aby Σ Kč = suma účtu (žádný haléř navíc/méně v tržbě)
            $sumM = round(array_sum(array_column($norm, 'c')), 2);
            $sumaKc = round((float) $lockRow['suma_kc'], 2);
            $acc = 0.0;
            foreach ($norm as $i => &$n) {
                $n['kc'] = round($n['c'] * $kpPay, 2);
                if ($i === count($norm) - 1 && abs($sumM - $celkemMena) < 0.005) $n['kc'] = round($sumaKc - $acc, 2);
                $acc += $n['kc'];
            }
            unset($n);
        } else {
            foreach ($norm as &$n) $n['kc'] = $n['c'];
            unset($n);
        }

        // Insert platby
        $sumPaid = 0;
        // 🆕 v3.0.212 — atomický denní čítač (ne ID účtu) → konec kolizí s rychlým prodejem
        $cislo = pos_next_doklad($pdo);
        $st = $pdo->prepare("
            INSERT INTO restaurant_pos_platby (ucet_id, castka, zpusob, doklad_cislo, poznamka, mena, castka_mena, kurz)
            VALUES (:u, :c, :z, :d, :p, :mena, :cm, :k)
        ");
        $admin = aktualni_admin($pdo);
        $stTok0 = preg_replace('/[^a-zA-Z0-9]/', '', (string) ($d['station_token'] ?? ''));
        $pkPay = null;
        if ($stTok0 !== '') { try { $pq = $pdo->prepare("SELECT pokladna FROM stanice WHERE token = :t LIMIT 1"); $pq->execute([':t' => $stTok0]); $pv = $pq->fetchColumn(); if ($pv) $pkPay = mb_substr((string) $pv, 0, 40); } catch (Throwable $e) {} }
        $menaPl = $vMene ? $mPay['mena'] : 'CZK';
        $kurzPl = $vMene ? (float) $mPay['mena_kurz'] : 1.0;
        $hotOut = null;
        foreach ($norm as $i => $n) {
            $st->execute(['u' => $ucetId, 'c' => $n['kc'], 'z' => $n['z'], 'd' => $cislo, 'p' => $n['p']['poznamka'] ?? null,
                          'mena' => $menaPl, 'cm' => $n['c'], 'k' => $kurzPl]);
            $sumPaid += $n['kc'];
            // Ledger přijatých peněz (hotovost: přijato/vráceno v měně platby nebo drobné v Kč)
            $mL = $vMene ? $mPay : ['mena' => 'CZK', 'mena_kurz' => 1.0, 'mena_kurz_prodej' => 1.0];
            $hot = $n['z'] === 'hotovost' ? pos_hotovost($pdo, $mL, $n['c'], $n['p']['prijato'] ?? null, $n['p']['vraceni_mena'] ?? null) : null;
            if ($hot && $hot['prijato'] !== null) $hotOut = $hot;
            pos_ledger_zapis($pdo, ['zdroj' => 'stul', 'metoda' => $n['z'], 'ucet_id' => $ucetId, 'pokladna' => $pkPay,
                                    'uzivatel' => $admin['jmeno'], 'idem' => 'stul:' . $ucetId . ':' . ($i + 1)], $mL, $n['c'], $hot);
        }
        // Update ucet
        $pdo->prepare("
            UPDATE restaurant_pos_ucty
            SET stav = 'paid', zaplaceno_v = NOW(), suma_zaplaceno = :s, cislo_dokladu = :d
            WHERE id = :id
        ")->execute(['s' => $sumPaid, 'd' => $cislo, 'id' => $ucetId]);

        // 🆕 v3.0.145 — finalizuj nedovařené položky (nápoje apod.) na 'servirovano' při platbě.
        //   Předtím zůstávaly 'objednano' navždy (KDS je sice skrývá, ale data-hygiene).
        // 🆕 v3.0.601 — jídla pro kuchyň zůstávají v KDS i po zaplacení, dokud je kuchyň nevydá
        //   (dřív zaplacení položky „vydalo" a kuchařům zmizely z obrazovky).
        pos_finalize_paid_items($pdo, $ucetId);

        // Get stul_id pak uvolni
        $st = $pdo->prepare("SELECT stul_id FROM restaurant_pos_ucty WHERE id = :id");
        $st->execute(['id' => $ucetId]);
        $stulId = (int) $st->fetchColumn();

        // Check if other open ucet for this stůl (např. merged variant)
        $o = $pdo->prepare("SELECT COUNT(*) FROM restaurant_pos_ucty WHERE stul_id = :s AND stav = 'open'");
        $o->execute(['s' => $stulId]);
        $hasOther = (int) $o->fetchColumn() > 0;

        if (!$hasOther && $stulId) {
            // 🆕 v3.0.189 — po zaplacení stůl rovnou UVOLNI (free), ne 'cleaning'.
            //   User: „zaplatit a zavřít" → stůl má být zavřený/volný hned, ne viset v úklidu.
            $pdo->prepare("
                UPDATE restaurant_tables
                SET stav = 'free', stav_od = NULL, hostu_aktual = 0, obsluhuje = NULL
                WHERE id = :id
            ")->execute(['id' => $stulId]);
        }
        $pdo->commit();

        // 🆕 v3.0.143 — Odpis surovin dle receptury za prodané (ne-storno) položky účtu.
        //   Po commitu + soft-fail (vlastní transakce uvnitř) → platba nikdy nespadne kvůli skladu.
        try {
            $polUcet = $pdo->prepare("SELECT vyrobek_id, mnozstvi FROM restaurant_pos_polozky WHERE ucet_id = :u AND stav != 'storno' AND vyrobek_id IS NOT NULL");
            $polUcet->execute(['u' => $ucetId]);
            $sold = $polUcet->fetchAll(PDO::FETCH_ASSOC);
            if ($sold) pos_deduct_ingredients($pdo, $sold, 'účet #' . $ucetId, aktualni_admin($pdo)['jmeno']);
        } catch (Throwable $e) { /* sklad odpis ne-fatal */ }

        // 🆕 v3.0.211 — prodejní záznam (objednávka puvod='pos') z paid účtu → Účtenky/Statistiky/Přehledy.
        //   🆕 dine-in dědí pokladnu z platícího zařízení (station_token) → per-kasa uzávěrka/tržby.
        $objSale = null;
        try { $objSale = pos_ucet_create_sale($pdo, $ucetId, $pkPay); } catch (Throwable $e) { /* reporting ne-fatal */ }

        $resp = ['ok' => true, 'doklad' => $cislo, 'sum_paid' => $sumPaid,
                 'cislo' => $cislo, 'celkem' => round($sumPaid, 2), 'objednavka_id' => $objSale,
                 'mena' => $menaPl, 'celkem_mena' => $vMene ? round(array_sum(array_column($norm, 'c')), 2) : round($sumPaid, 2),
                 'kurz' => $kurzPl, 'kurz_prodej' => $vMene ? $kpPay : 1.0, 'kurz_datum' => $mPay['kurz_datum'] ?? null];
        if ($hotOut) $resp += ['prijato' => $hotOut['prijato'], 'vraceno' => $hotOut['vraceno'], 'vraceno_mena' => $hotOut['vraceno_mena'], 'vraceno_czk' => $hotOut['vraceno_czk']];
        json_response($resp);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error_safe('Platba selhala', $e, 500);
    }
}

// 🆕 v3.0.325 POST ?action=qr_pay_init { ucet_id } — vygeneruj QR pay token pro OTEVŘENÝ účet.
//   Host pak naskenuje QR → /pay/?t=TOKEN → zaplatí → účet se sám finalizuje (pos_finalize_ucet_payment).
//   Účet → 'awaiting_payment' (zůstane viditelný, číšník může zrušit/doúčtovat).
if ($method === 'POST' && $action === 'qr_pay_init') {
    $d = json_input();
    $ucetId = (int) ($d['ucet_id'] ?? 0);
    if (!$ucetId) json_error('Chybí ucet_id', 400);
    pos_ucet_ensure_pay_schema($pdo);
    $u = $pdo->prepare("SELECT stav, suma_kc, pay_token, pay_status FROM restaurant_pos_ucty WHERE id = :id");
    $u->execute(['id' => $ucetId]);
    $row = $u->fetch(PDO::FETCH_ASSOC);
    if (!$row) json_error('Účet neexistuje', 404);
    if ($row['stav'] === 'paid' || $row['pay_status'] === 'paid') json_error('Účet je již zaplacený', 409);
    if (!in_array($row['stav'], ['open', 'awaiting_payment'], true)) json_error('Účet je uzavřený (' . $row['stav'] . ')', 409);   // 🐛 v3.0.644
    if ((float) $row['suma_kc'] <= 0) json_error('Účet je prázdný (0 Kč) — přidej položky', 400);
    $token = $row['pay_token'] ?: bin2hex(random_bytes(16));
    // Necháváme stav='open' (účet zůstane plně viditelný na floorplanu + číšník ho může kdykoli
    // i hotově zavřít). QR-pending sleduje jen pay_status; self-heal finalizuje po online platbě.
    $pdo->prepare("UPDATE restaurant_pos_ucty SET pay_token=:t, pay_status='pending' WHERE id=:id")
        ->execute(['t' => $token, 'id' => $ucetId]);
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $base   = app_public_base();   // 🐛 v3.0.644 — vč. podsložky instalace (dřív /pay/ → 404)
    json_response(['ok' => true, 'token' => $token, 'pay_url' => $base . '/pay/?t=' . $token, 'castka' => (float) $row['suma_kc']]);
}

// 🐛 v3.0.644 POST ?action=qr_pay_cancel { ucet_id } — zruš rozjetou QR platbu účtu (pak jde dělit / platit jinak).
//   Token zůstává: kdyby host na bráně přesto dokončil platbu, online_platba_potvrd účet dohledá a založí upozornění.
if ($method === 'POST' && $action === 'qr_pay_cancel') {
    $d = json_input();
    $ucetId = (int) ($d['ucet_id'] ?? 0);
    if (!$ucetId) json_error('Chybí ucet_id', 400);
    pos_ucet_ensure_pay_schema($pdo);
    $c = $pdo->prepare("UPDATE restaurant_pos_ucty SET pay_status = 'none' WHERE id = :id AND pay_status = 'pending'");
    $c->execute(['id' => $ucetId]);
    json_response(['ok' => true, 'zruseno' => $c->rowCount() > 0]);
}

// ✂️ POST ?action=split → rozděl účet na N pod-účtů
// Payload: { ucet_id, parts: [ { nazev, polozka_ids: [ids] }, ... ] }
if ($method === 'POST' && $action === 'split') {
    $d = json_input();
    $ucetId = (int) ($d['ucet_id'] ?? 0);
    $parts  = $d['parts'] ?? [];
    if (!$ucetId || !is_array($parts) || count($parts) < 2) json_error('Min 2 části', 400);

    try {
        $pdo->beginTransaction();
        $origStmt = $pdo->prepare("SELECT * FROM restaurant_pos_ucty WHERE id = :id");
        $origStmt->execute(['id' => $ucetId]);
        $orig = $origStmt->fetch();
        if (!$orig) throw new Exception('Účet nenalezen');
        // 🐛 v3.0.196 — nedělit UZAVŘENÝ účet. Dřív split na 'paid' vytvořil otevřené
        //   pod-účty z už zaplacených položek → šly zaplatit znovu (dvojí tržba).
        //   Odhaleno race testem. Jen 'open' lze dělit.
        if (($orig['stav'] ?? '') !== 'open') { $pdo->rollBack(); json_error('Účet je uzavřený (' . ($orig['stav'] ?? '?') . ') — nelze rozdělit', 409); }
        // 🐛 v3.0.644 — jako merge: účet s rozjetou QR platbou nedělit (brána by potvrdila platbu účtu,
        //   který už neexistuje → peníze mimo tržbu a podúčty by se platily znovu)
        if (in_array((string) ($orig['pay_status'] ?? ''), ['pending', 'paid'], true)) {
            $pdo->rollBack();
            json_error('Účet má rozpracovanou QR platbu — nejdřív ji dokončete nebo zrušte, pak dělte.', 409);
        }

        $newIds = [];
        foreach ($parts as $i => $p) {
            $polozkaIds = array_map('intval', $p['polozka_ids'] ?? []);
            if (empty($polozkaIds)) continue;
            // Nový sub-ucet
            $pdo->prepare("
                INSERT INTO restaurant_pos_ucty
                  (stul_id, otevreno_v, otevrel_jmeno, parent_ucet_id, poznamka)
                VALUES
                  (:s, :ov, :on, :p, :pz)
            ")->execute([
                's'  => $orig['stul_id'],
                'ov' => $orig['otevreno_v'],
                'on' => trim($p['nazev'] ?? 'Část ' . ($i + 1)),
                'p'  => $ucetId,
                'pz' => 'Split z účtu #' . $ucetId,
            ]);
            $newId = (int) $pdo->lastInsertId();
            $newIds[] = $newId;
            // Re-link položky
            $place = implode(',', array_fill(0, count($polozkaIds), '?'));
            $args = array_merge([$newId, $ucetId], $polozkaIds);
            $pdo->prepare("
                UPDATE restaurant_pos_polozky
                SET ucet_id = ?
                WHERE ucet_id = ? AND id IN ($place)
            ")->execute($args);
            recalc_ucet_total($pdo, $newId);
        }
        // Pokud zůstaly nějaké polozky u original, recalc & zachovej
        $left = $pdo->prepare("SELECT COUNT(*) FROM restaurant_pos_polozky WHERE ucet_id = :u");
        $left->execute(['u' => $ucetId]);
        if ((int) $left->fetchColumn() > 0) {
            recalc_ucet_total($pdo, $ucetId);
        } else {
            // Vše rozděleno → original mark 'split' a zavři
            $pdo->prepare("UPDATE restaurant_pos_ucty SET stav = 'split' WHERE id = :id")->execute(['id' => $ucetId]);
        }
        $pdo->commit();
        json_response(['ok' => true, 'new_ucet_ids' => $newIds]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error_safe('Split selhal', $e, 500);
    }
}

// 🔗 POST ?action=merge → sluč 2+ účtů do prvního
// Payload: { target_ucet_id, source_ucet_ids: [ids] }
if ($method === 'POST' && $action === 'merge') {
    $d = json_input();
    $target = (int) ($d['target_ucet_id'] ?? 0);
    $sources = array_map('intval', $d['source_ucet_ids'] ?? []);
    if (!$target || empty($sources)) json_error('Chybí target nebo sources', 400);

    try {
        $pdo->beginTransaction();
        // 🐛 v3.0.196 — slučovat lze jen OTEVŘENÉ účty (target i zdroje). Dřív šly
        //   re-linkovat položky z už zaplaceného účtu → korupce tržby. Odhaleno race testem.
        $allIds = array_merge([$target], $sources);
        $ph0 = implode(',', array_fill(0, count($allIds), '?'));
        $chk = $pdo->prepare("SELECT COUNT(*) FROM restaurant_pos_ucty WHERE id IN ($ph0) AND stav = 'open'");
        $chk->execute($allIds);
        if ((int) $chk->fetchColumn() !== count($allIds)) { $pdo->rollBack(); json_error('Sloučit lze jen otevřené účty (některý je uzavřený)', 409); }
        // 💱 v3.0.643 — účet s rozjetou QR platbou nesmí změnit obsah (brána by potvrdila jinou částku)
        try {
            $pq = $pdo->prepare("SELECT COUNT(*) FROM restaurant_pos_ucty WHERE id IN ($ph0) AND pay_status = 'pending'");
            $pq->execute($allIds);
            if ((int) $pq->fetchColumn() > 0) { $pdo->rollBack(); json_error('Některý účet má rozpracovanou QR platbu — nejdřív ji dokončete nebo zrušte, pak slučujte.', 409); }
        } catch (PDOException $e) { /* bez sloupce pay_status (QR nikdy nepoužito) */ }
        // Re-link položky a platby
        $place = implode(',', array_fill(0, count($sources), '?'));
        $args = array_merge([$target], $sources);
        $pdo->prepare("UPDATE restaurant_pos_polozky SET ucet_id = ? WHERE ucet_id IN ($place)")->execute($args);
        $pdo->prepare("UPDATE restaurant_pos_platby  SET ucet_id = ? WHERE ucet_id IN ($place)")->execute($args);
        // Source účty mark merged
        $pdo->prepare("UPDATE restaurant_pos_ucty SET stav = 'merged' WHERE id IN ($place)")->execute($sources);
        // Recalc target
        recalc_ucet_total($pdo, $target);
        // Uvolni stoly source (pokud na nich není jiný open ucet)
        $sStmt = $pdo->prepare("SELECT DISTINCT stul_id FROM restaurant_pos_ucty WHERE id IN ($place)");
        $sStmt->execute($sources);
        $sourceStuly = $sStmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($sourceStuly as $sid) {
            $o = $pdo->prepare("SELECT COUNT(*) FROM restaurant_pos_ucty WHERE stul_id = :s AND stav = 'open'");
            $o->execute(['s' => $sid]);
            if ((int) $o->fetchColumn() === 0) {
                $pdo->prepare("UPDATE restaurant_tables SET stav = 'free', stav_od = NULL, hostu_aktual = 0 WHERE id = :id")->execute(['id' => $sid]);
            }
        }
        $pdo->commit();
        json_response(['ok' => true, 'merged_count' => count($sources), 'target_total' => recalc_ucet_total($pdo, $target)]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error_safe('Merge selhal', $e, 500);
    }
}

// 🚚 POST ?action=move → přesuň ucet na jiný stůl
if ($method === 'POST' && $action === 'move') {
    $d = json_input();
    $ucetId = (int) ($d['ucet_id'] ?? 0);
    $novyStulId = (int) ($d['novy_stul_id'] ?? 0);
    if (!$ucetId || !$novyStulId) json_error('Chybí', 400);
    try {
        $pdo->beginTransaction();
        $old = $pdo->prepare("SELECT stul_id, stav FROM restaurant_pos_ucty WHERE id = :id");
        $old->execute(['id' => $ucetId]);
        $oldRow = $old->fetch();
        // 🐛 v3.0.196 — přesouvat lze jen OTEVŘENÝ účet (ne paid/merged/split). Odhaleno race testem.
        if (!$oldRow) { $pdo->rollBack(); json_error('Účet nenalezen', 404); }
        if (($oldRow['stav'] ?? '') !== 'open') { $pdo->rollBack(); json_error('Účet je uzavřený (' . ($oldRow['stav'] ?? '?') . ') — nelze přesunout', 409); }
        // 🐛 v3.0.217 — cílový stůl musí existovat/být aktivní a NESMÍ mít jiný otevřený účet.
        //   Jinak vzniknou 2 open účty na 1 stole → `ucet` GET vrátí jen poslední → první se skryje
        //   z mapy = obsluha o něm neví → ztracená/nezaplacená tržba.
        $tgt = $pdo->prepare("SELECT COALESCE(aktivni,1) FROM restaurant_tables WHERE id = :id");
        $tgt->execute(['id' => $novyStulId]);
        $tgtAkt = $tgt->fetchColumn();
        if ($tgtAkt === false) { $pdo->rollBack(); json_error('Cílový stůl neexistuje', 404); }
        if ((int) $tgtAkt === 0) { $pdo->rollBack(); json_error('Cílový stůl není aktivní', 409); }
        $busy = $pdo->prepare("SELECT COUNT(*) FROM restaurant_pos_ucty WHERE stul_id = :s AND stav = 'open' AND id <> :u");
        $busy->execute(['s' => $novyStulId, 'u' => $ucetId]);
        if ((int) $busy->fetchColumn() > 0) { $pdo->rollBack(); json_error('Cílový stůl má otevřený účet — nejdřív účty slučte (merge)', 409); }
        $oldStul = (int) $oldRow['stul_id'];
        $pdo->prepare("UPDATE restaurant_pos_ucty SET stul_id = :s WHERE id = :id")->execute(['s' => $novyStulId, 'id' => $ucetId]);
        // Uvolni starý stůl pokud žádný open ucet
        $o = $pdo->prepare("SELECT COUNT(*) FROM restaurant_pos_ucty WHERE stul_id = :s AND stav = 'open'");
        $o->execute(['s' => $oldStul]);
        if ((int) $o->fetchColumn() === 0) {
            $pdo->prepare("UPDATE restaurant_tables SET stav = 'free', stav_od = NULL WHERE id = :id")->execute(['id' => $oldStul]);
        }
        // Označ nový stůl occupied
        $pdo->prepare("UPDATE restaurant_tables SET stav = 'occupied', stav_od = NOW() WHERE id = :id")->execute(['id' => $novyStulId]);
        $pdo->commit();
        json_response(['ok' => true]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error_safe('Move selhal', $e, 500);
    }
}

// 👨‍🍳 GET ?action=kds → kitchen display data (všechny aktivní položky)
if ($method === 'GET' && $action === 'kds') {
    $stmt = $pdo->query("
        SELECT p.*, p.nazev AS vyrobek_nazev, u.stul_id, u.id AS ucet_id, u.stav AS ucet_stav,
               t.nazev AS stul_nazev, t.zone_id
        FROM restaurant_pos_polozky p
        INNER JOIN restaurant_pos_ucty u ON u.id = p.ucet_id
        INNER JOIN restaurant_tables t   ON t.id = u.stul_id
        WHERE (u.stav = 'open' OR (u.stav = 'paid' AND u.zaplaceno_v >= NOW() - INTERVAL 6 HOUR))
          AND p.stav IN ('objednano','vari_se','hotovo')
        ORDER BY p.cas_objednavky ASC
    ");
    $items = $stmt->fetchAll();
    // Group by ucet/stůl
    $grouped = [];
    foreach ($items as $i) {
        $key = (int) $i['ucet_id'];
        $grouped[$key] ??= [
            'ucet_id' => (int) $i['ucet_id'],
            'stul_id' => (int) $i['stul_id'],
            'stul_nazev' => $i['stul_nazev'],
            'zone_id' => $i['zone_id'],
            'zaplaceno' => ($i['ucet_stav'] ?? '') === 'paid',
            'polozky' => [],
            'first_objednavka' => $i['cas_objednavky'],
        ];
        $grouped[$key]['polozky'][] = $i;
    }
    json_response(['orders' => array_values($grouped), 'total_items' => count($items)]);
}

// 📜 GET ?action=open_ucty → seznam všech open účtů (pro shift dashboard)
if ($method === 'GET' && $action === 'open_ucty') {
    $rows = $pdo->query("
        SELECT u.*, t.nazev AS stul_nazev, t.zone_id,
               (SELECT COUNT(*) FROM restaurant_pos_polozky WHERE ucet_id = u.id AND stav != 'storno') AS pocet_polozek
        FROM restaurant_pos_ucty u
        INNER JOIN restaurant_tables t ON t.id = u.stul_id
        WHERE u.stav = 'open'
        ORDER BY u.otevreno_v
    ")->fetchAll();
    json_response(['ucty' => $rows]);
}

// 📲 POST ?action=qr_generate → vrať QR token + URL pro stůl
if ($method === 'POST' && $action === 'qr_generate') {
    $d = json_input();
    $stulId = (int) ($d['stul_id'] ?? 0);
    $reset = !empty($d['reset']);
    if (!$stulId) json_error('Chybí stul_id', 400);
    if ($reset) {
        $new = bin2hex(random_bytes(12));
        $pdo->prepare("UPDATE restaurant_tables SET qr_token = :t WHERE id = :id")->execute(['t' => $new, 'id' => $stulId]);
        $token = $new;
    } else {
        $token = pos_table_qr_token($pdo, $stulId);
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $url = app_public_base() . '/qr/?t=' . $token;   // 🐛 v3.0.644 — vč. podsložky (tištěný QR stolu dřív 404)
    json_response(['token' => $token, 'url' => $url, 'stul_id' => $stulId]);
}

// 📋 GET ?action=qr_pending → seznam QR objednávek čekajících na schválení
if ($method === 'GET' && $action === 'qr_pending') {
    $rows = $pdo->query("
        SELECT q.*, t.nazev AS stul_nazev
        FROM restaurant_qr_orders q
        INNER JOIN restaurant_tables t ON t.id = q.stul_id
        WHERE q.stav = 'pending'
        ORDER BY q.vytvoreno
    ")->fetchAll();
    json_response(['orders' => $rows]);
}

// ✅ POST ?action=qr_approve → schvál QR order → přidá do otevřeného účtu
if ($method === 'POST' && $action === 'qr_approve') {
    $d = json_input();
    $qrId = (int) ($d['qr_order_id'] ?? 0);
    if (!$qrId) json_error('Chybí ID', 400);

    $stmt = $pdo->prepare("SELECT * FROM restaurant_qr_orders WHERE id = :id");
    $stmt->execute(['id' => $qrId]);
    $qr = $stmt->fetch();
    if (!$qr) json_error('Objednávka nenalezena', 404);
    if ($qr['stav'] !== 'pending') json_error('Už zpracováno', 400);

    try {
        $pdo->beginTransaction();
        // 🐛 v3.0.644 — atomické převzetí: dřív SELECT mimo transakci + UPDATE bez podmínky → dva číšníci
        //   na dvou zařízeních schválili tutéž QR objednávku současně → položka na účtu 2×. Teď si objednávku
        //   „zamkneme" podmíněným UPDATE (stav='pending'); kdo prohraje, dostane 409 a nic nevloží.
        $admin = aktualni_admin($pdo);
        $claim = $pdo->prepare("UPDATE restaurant_qr_orders SET stav = 'approved', approved_v = NOW(), approved_by = :by WHERE id = :id AND stav = 'pending'");
        $claim->execute(['by' => $admin['jmeno'], 'id' => $qrId]);
        if ($claim->rowCount() === 0) {
            $pdo->rollBack();
            json_error('Už zpracováno', 409);
        }
        // Najdi/vytvoř ucet
        $stulId = (int) $qr['stul_id'];
        $u = $pdo->prepare("SELECT id FROM restaurant_pos_ucty WHERE stul_id = :s AND stav = 'open' LIMIT 1");
        $u->execute(['s' => $stulId]);
        $ucetId = (int) $u->fetchColumn();
        if (!$ucetId) {
            $pdo->prepare("INSERT INTO restaurant_pos_ucty (stul_id, otevrel_jmeno) VALUES (:s, 'QR self-order')")
                ->execute(['s' => $stulId]);
            $ucetId = (int) $pdo->lastInsertId();
            $pdo->prepare("UPDATE restaurant_tables SET stav = 'occupied', stav_od = NOW() WHERE id = :id")
                ->execute(['id' => $stulId]);
        }
        // 🐛 v3.0.644 — cena na účet stolu VŽDY S DPH ze serverového katalogu. QR objednávky založené
        //   před opravou nesou v restaurant_qr_orders holou cena_bez_dph → přepočet tady pokryje i je.
        $qrCena = (float) $qr['jednotkova_cena'];
        if (!empty($qr['vyrobek_id'])) {
            $vd = pos_vyrobek_cena_s_dph($pdo, (int) $qr['vyrobek_id']);
            if ($vd) $qrCena = $vd['cena_s_dph'];
        }
        // Add položku
        $pdo->prepare("
            INSERT INTO restaurant_pos_polozky
              (ucet_id, vyrobek_id, nazev, jednotkova_cena, mnozstvi, poznamka, objednal_kdo, zdroj, sazba_dph)
            VALUES (:u, :v, :n, :c, :m, :p, :o, 'qr', :sz)
        ")->execute([
            'u' => $ucetId,
            'v' => $qr['vyrobek_id'] ?: null,
            'n' => $qr['nazev'],
            'c' => $qrCena,
            'm' => $qr['mnozstvi'],
            'p' => $qr['poznamka'],
            'o' => $qr['host_jmeno'] ?: 'QR host',
            'sz' => pos_polozka_sazba($pdo, $qr['vyrobek_id'] ? (int) $qr['vyrobek_id'] : null, null),   // 💱 v3.0.643 — skutečná sazba
        ]);
        $pdo->prepare("UPDATE restaurant_qr_orders SET ucet_id = :u, jednotkova_cena = :c WHERE id = :id")
            ->execute(['u' => $ucetId, 'c' => $qrCena, 'id' => $qrId]);
        recalc_ucet_total($pdo, $ucetId);
        $pdo->commit();
        json_response(['ok' => true, 'ucet_id' => $ucetId]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error_safe('Approve selhal', $e, 500);
    }
}

// ❌ POST ?action=qr_reject → odmítni QR order
if ($method === 'POST' && $action === 'qr_reject') {
    $d = json_input();
    $qrId = (int) ($d['qr_order_id'] ?? 0);
    if (!$qrId) json_error('Chybí ID', 400);
    // 🐛 v3.0.644 — odmítnout jde jen čekající (dřív i schválenou → stav 'rejected', ale položka zůstala na účtu)
    $rj = $pdo->prepare("UPDATE restaurant_qr_orders SET stav = 'rejected' WHERE id = :id AND stav = 'pending'");
    $rj->execute(['id' => $qrId]);
    if ($rj->rowCount() === 0) json_error('Už zpracováno', 409);
    json_response(['ok' => true]);
}

// 📊 GET ?action=ucet_detail&id=N → detail účtu (pro historie a recovery)
if ($method === 'GET' && $action === 'ucet_detail') {
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) json_error('Chybí ID', 400);
    $u = get_ucet_with_polozky($pdo, $id);
    if (!$u) json_error('Nenalezeno', 404);
    json_response($u);
}

// ═════════════════════════════════════════════════════════════════
// 🆕 v2.9.25 — TOUCH-GRID POS (Quick Register)
// Bezstolový POS pro pultový prodej / take-away.
// ═════════════════════════════════════════════════════════════════

// 📦 GET ?action=catalog — kategorie + výrobky pro POS touch grid
if ($method === 'GET' && $action === 'catalog') {
    try {
        // Auto-migrace POS sloupců v objednavky (jen jednou)
        (function() use ($pdo) {
            try {
                $cols = $pdo->query("
                    SELECT COLUMN_NAME FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'objednavky'
                ")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('puvod', $cols, true)) {
                    $pdo->exec("ALTER TABLE objednavky ADD COLUMN puvod VARCHAR(20) DEFAULT 'interni' AFTER stav, ADD INDEX idx_puvod (puvod)");
                }
                if (!in_array('pos_typ', $cols, true)) {
                    $pdo->exec("ALTER TABLE objednavky ADD COLUMN pos_typ VARCHAR(20) DEFAULT NULL AFTER puvod");
                }
                if (!in_array('pos_payment', $cols, true)) {
                    $pdo->exec("ALTER TABLE objednavky ADD COLUMN pos_payment VARCHAR(20) DEFAULT NULL AFTER pos_typ");
                }
                if (!in_array('pos_tip', $cols, true)) {
                    $pdo->exec("ALTER TABLE objednavky ADD COLUMN pos_tip DECIMAL(10,2) DEFAULT 0 AFTER pos_payment");
                }
                if (!in_array('pos_uzivatel', $cols, true)) {
                    $pdo->exec("ALTER TABLE objednavky ADD COLUMN pos_uzivatel VARCHAR(100) DEFAULT NULL AFTER pos_tip");
                }
            } catch (Throwable $e) {}
        })();

        // Detekuj jestli kategorie_vyrobku má sloupec barva (může chybět ve starších DB)
        $hasBarva = (function() use ($pdo) {
            try {
                $cols = $pdo->query("
                    SELECT COLUMN_NAME FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kategorie_vyrobku'
                ")->fetchAll(PDO::FETCH_COLUMN);
                return in_array('barva', $cols, true);
            } catch (Throwable $e) { return false; }
        })();
        $hasObrazek = (function() use ($pdo) {
            try {
                $cols = $pdo->query("
                    SELECT COLUMN_NAME FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kategorie_vyrobku'
                ")->fetchAll(PDO::FETCH_COLUMN);
                return in_array('obrazek_url', $cols, true);
            } catch (Throwable $e) { return false; }
        })();
        $barvaCol   = $hasBarva   ? 'k.barva'       : 'NULL AS barva';
        $obrazekCol = $hasObrazek ? 'k.obrazek_url' : 'NULL AS obrazek_url';

        // 🆕 v3.0.335 — parent_id (subkategorie) + počet vč. produktů v subkategoriích (jinak by se hlavní kat. skryla)
        $cats = $pdo->query("
            SELECT k.id, k.nazev, k.parent_id,
                   COALESCE(NULLIF(k.ikona, ''), '📦') AS ikona,
                   {$barvaCol}, {$obrazekCol},
                   COALESCE(k.poradi, 999) AS poradi,
                   (SELECT COUNT(*) FROM vyrobky v WHERE v.aktivni = 1
                      AND (v.kategorie_id = k.id OR v.kategorie_id IN (SELECT s.id FROM kategorie_vyrobku s WHERE s.parent_id = k.id))) AS pocet
            FROM kategorie_vyrobku k
            WHERE COALESCE(k.aktivni, 1) = 1
            ORDER BY poradi ASC, k.nazev ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        // Detekuj které sloupce vyrobky existují (oblibeny/je_akce/atd. mohly chybět ve starších DB)
        $vyrCols = (function() use ($pdo) {
            try {
                return $pdo->query("
                    SELECT COLUMN_NAME FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vyrobky'
                ")->fetchAll(PDO::FETCH_COLUMN);
            } catch (Throwable $e) { return []; }
        })();
        $col = function($name, $default = 'NULL') use ($vyrCols) {
            return in_array($name, $vyrCols, true) ? "v.{$name}" : "{$default} AS {$name}";
        };
        // DPH sazba: vyrobky má FK sazba_dph_id → sazby_dph.sazba (skutečná %)
        // Fallback pokud sazby_dph tabulka neexistuje nebo FK chybí → použij 21
        $hasSazbyDph = (function() use ($pdo) {
            try {
                $t = $pdo->query("SHOW TABLES LIKE 'sazby_dph'")->fetchColumn();
                return !empty($t);
            } catch (Throwable $e) { return false; }
        })();
        $sazbaSelect = (in_array('sazba_dph_id', $vyrCols, true) && $hasSazbyDph)
            ? "COALESCE(s.sazba, 21) AS sazba_dph"
            : "21 AS sazba_dph";
        $sazbaJoin = (in_array('sazba_dph_id', $vyrCols, true) && $hasSazbyDph)
            ? "LEFT JOIN sazby_dph s ON s.id = v.sazba_dph_id"
            : "";
        // 🆕 v3.0.213 — skryj výrobky vypnuté pro POS (zobrazit_na_pos=0). Guard: jen pokud sloupec existuje.
        $posFilter = in_array('zobrazit_na_pos', $vyrCols, true) ? "AND COALESCE(v.zobrazit_na_pos, 1) = 1" : "";

        $vyrobky = $pdo->query("
            SELECT v.id, v.nazev, v.kategorie_id, v.cislo,
                   {$col('ean')}, {$col('jednotka', "'ks'")},
                   v.cena_bez_dph, {$sazbaSelect},
                   {$col('obrazek_url')},
                   {$col('je_akce', '0')}, {$col('je_novinka', '0')}, {$col('je_doprodej', '0')}, {$col('oblibeny', '0')},
                   {$col('alergeny')}, {$col('sezona')},
                   k.nazev AS kategorie_nazev
            FROM vyrobky v
            LEFT JOIN kategorie_vyrobku k ON k.id = v.kategorie_id
            {$sazbaJoin}
            WHERE COALESCE(v.aktivni, 1) = 1 {$posFilter}
            ORDER BY " . (in_array('oblibeny', $vyrCols, true) ? 'v.oblibeny DESC, ' : '') . "v.nazev ASC
            LIMIT 500
        ")->fetchAll(PDO::FETCH_ASSOC);

        // 🍰 v3.0.406 — SEZÓNY v POS (dřív MEZERA: sezónní výrobek byl v POS celoročně
        //   a za základní cenu, zatímco B2B ho filtroval/zlevňoval). Filtr jen AKTIVNÍ
        //   sezóny (POS prodává TEĎ — předobjednávky sem nepatří) + sezónní cena PŘED
        //   výpočtem cena_s_dph níže + flag sezona_aktivni pro chip „🎄 Sezóna" v UI.
        try {
            require_once __DIR__ . '/_seasonal_lib.php';
            $posSeasonActive = seasonal_active_keys($pdo);
            $vyrobky = array_values(array_filter($vyrobky, fn($v) => seasonal_visible($v['sezona'] ?? null, $posSeasonActive)));
            foreach ($vyrobky as &$v) {
                if (!empty($v['sezona'])) {
                    $adj = seasonal_adjust_price($pdo, (float) $v['cena_bez_dph'], $v['sezona']);
                    $v['cena_bez_dph']     = $adj['cena'];
                    $v['sezona_sleva_pct'] = $adj['pct'];
                    $v['sezona_aktivni']   = 1;
                }
            }
            unset($v);
        } catch (Throwable $e) { /* starší instalace bez lib — bez sezónní logiky */ }

        foreach ($vyrobky as &$v) {
            $v['cena_bez_dph']  = (float)$v['cena_bez_dph'];
            $v['sazba_dph']     = (float)($v['sazba_dph'] ?? 0);
            $v['cena_s_dph']    = round($v['cena_bez_dph'] * (1 + $v['sazba_dph']/100), 2);
            $v['je_akce']       = (int)($v['je_akce'] ?? 0);
            $v['je_novinka']    = (int)($v['je_novinka'] ?? 0);
            $v['je_doprodej']   = (int)($v['je_doprodej'] ?? 0);
            $v['oblibeny']      = (int)($v['oblibeny'] ?? 0);
        }
        unset($v);

        json_response([
            'ok'        => true,
            'kategorie' => $cats,
            'vyrobky'   => $vyrobky,
            'pocet'     => count($vyrobky),
        ]);
    } catch (Throwable $e) {
        json_error_safe('Chyba načtení katalogu', $e, 500);
    }
}

// 👥 GET ?action=customers — seznam odběratelů pro výběr "+ Customer"
if ($method === 'GET' && $action === 'customers') {
    try {
        $q = trim($_GET['q'] ?? '');

        // Detekuj existující sloupce (různé hostingy mají různé schémy)
        $odbCols = $pdo->query("
            SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'odberatele'
        ")->fetchAll(PDO::FETCH_COLUMN);

        $select = ['id', 'nazev'];
        foreach (['ico', 'telefon', 'email'] as $c) {
            if (in_array($c, $odbCols, true)) $select[] = $c;
            else $select[] = "NULL AS {$c}";
        }
        $sql = "SELECT " . implode(', ', $select) . " FROM odberatele";

        $wheres = [];
        // Filtr aktivni jen pokud sloupec existuje
        if (in_array('aktivni', $odbCols, true)) {
            $wheres[] = "COALESCE(aktivni, 1) = 1";
        }
        // Exclude POS Walk-in z user-facing listu — to je interní fallback
        $wheres[] = "nazev != 'POS Walk-in'";

        $params = [];
        if ($q !== '') {
            $wheres[] = "(nazev LIKE :q"
                     . (in_array('ico', $odbCols, true) ? " OR ico LIKE :q" : "")
                     . (in_array('telefon', $odbCols, true) ? " OR telefon LIKE :q" : "")
                     . (in_array('email', $odbCols, true) ? " OR email LIKE :q" : "")
                     . ")";
            $params['q'] = "%{$q}%";
        }
        if ($wheres) $sql .= " WHERE " . implode(' AND ', $wheres);
        $sql .= " ORDER BY nazev ASC LIMIT 100";

        $st = $pdo->prepare($sql);
        $st->execute($params);
        json_response(['ok' => true, 'odberatele' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (Throwable $e) {
        json_error_safe('Chyba načtení zákazníků', $e, 500);
    }
}

// 📦 v3.0.623 — VYZVEDNUTÍ (objednávka předem → zákazník si přijde později).
//   Dřív se „Vyzvednutí" chovalo jako „S sebou" (hned zaplaceno, v kuchyni „S sebou").
//   Teď: čas + jméno/tel/e-mail, volitelně zaplatit až při vyzvednutí (pos_payment='pri_vyzvednuti',
//   stav='nova' → mimo tržbu/uzávěrku), seznam čekajících, vydání (+platba), připraveno (+e-mail), zrušení.
function pos_pickup_ensure(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    try {
        $have = $pdo->query("SHOW COLUMNS FROM objednavky")->fetchAll(PDO::FETCH_COLUMN);
        $add = [
            'vyzvednuti_cas'        => 'DATETIME NULL',
            'vyzvednuti_jmeno'      => 'VARCHAR(80) NULL',
            'vyzvednuti_tel'        => 'VARCHAR(30) NULL',
            'vyzvednuti_email'      => 'VARCHAR(120) NULL',
            'vyzvednuti_pripraveno' => 'DATETIME NULL',
            'vyzvednuto_kdy'        => 'DATETIME NULL',
            'objednano_puvodne'     => 'DATETIME NULL',
        ];
        foreach ($add as $col => $def) {
            if (!in_array($col, $have, true)) $pdo->exec("ALTER TABLE objednavky ADD COLUMN `$col` $def");
        }
    } catch (Throwable $e) { /* migrace soft-fail */ }
}

// GET ?action=pickup_list → čekající vyzvednutí (nevydaná, nezrušená, posl. 14 dní), seřazeno dle času
if ($method === 'GET' && $action === 'pickup_list') {
    pos_pickup_ensure($pdo);
    try {
        $rows = $pdo->query("
            SELECT id, cislo, castka_celkem, stav, pos_payment, datum_objednani,
                   vyzvednuti_cas, vyzvednuti_jmeno, vyzvednuti_tel, vyzvednuti_email, vyzvednuti_pripraveno
            FROM objednavky
            WHERE puvod IN ('pos','web') AND pos_typ = 'vyzvednuti' AND stav <> 'zrusena' AND vyzvednuto_kdy IS NULL
              AND datum_objednani >= NOW() - INTERVAL 14 DAY
            ORDER BY COALESCE(vyzvednuti_cas, datum_objednani) ASC
            LIMIT 100
        ")->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $ids = array_map(fn($r) => (int) $r['id'], $rows);
            $pq = $pdo->query("SELECT objednavka_id, vyrobek_nazev, mnozstvi FROM objednavky_polozky
                               WHERE objednavka_id IN (" . implode(',', $ids) . ") AND vyrobek_id IS NOT NULL ORDER BY id");
            $pol = [];
            foreach ($pq as $x) $pol[(int) $x['objednavka_id']][] = ['nazev' => $x['vyrobek_nazev'], 'mnozstvi' => (float) $x['mnozstvi']];
            foreach ($rows as &$r) { $r['polozky'] = $pol[(int) $r['id']] ?? []; $r['zaplaceno'] = $r['pos_payment'] !== 'pri_vyzvednuti'; }
            unset($r);
            mena_doc_pole($pdo, 'objednavky', $rows);   // 💱 v3.0.643 — doc_mena/doc_celkem (karta ukáže částku v měně objednávky)
            unset($r);
        }
        json_response(['ok' => true, 'items' => $rows, 'count' => count($rows)]);
    } catch (Throwable $e) {
        json_error_safe('Chyba načtení vyzvednutí', $e, 500);
    }
}

// POST ?action=pickup_complete { id, pos_payment? } → vydáno (a zaplaceno, pokud se platilo až teď)
if ($method === 'POST' && $action === 'pickup_complete') {
    pos_pickup_ensure($pdo);
    $d  = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int) ($d['id'] ?? 0);
    $o  = $pdo->prepare("SELECT id, cislo, stav, pos_payment, castka_celkem FROM objednavky WHERE id = :id AND puvod IN ('pos','web') AND pos_typ = 'vyzvednuti'");
    $o->execute(['id' => $id]);
    $ord = $o->fetch(PDO::FETCH_ASSOC);
    if (!$ord) json_error('Objednávka k vyzvednutí nenalezena', 404);
    if ($ord['stav'] === 'zrusena') json_error('Objednávka je zrušená', 409);
    if ($ord['pos_payment'] === 'pri_vyzvednuti') {
        $pay = (string) ($d['pos_payment'] ?? '');
        $okPay = ['hotove', 'karta', 'qr_platba', 'gift_card', 'voucher', 'mobile', 'paypal', 'stripe', 'gopay', 'prevod', 'faktura'];
        if (!in_array($pay, $okPay, true)) json_error('Vyber způsob platby', 400);
        // 💱 v3.0.643 — měna se volí až při placení u výdeje → přepis snapshotu (doklad do teď nezaplacený)
        $metodaP = pos_ledger_metoda($pay);
        // bez výslovné volby = měna, ve které objednávku zvolil zákazník (web /objednat), ne výchozí měna pokladny
        $volbaP = isset($d['platba_mena']) && (string) $d['platba_mena'] !== '' ? (string) $d['platba_mena'] : null;
        if ($volbaP === null && pos_platba_aktivni($pdo)) {
            $mo = (string) $pdo->query("SELECT mena FROM objednavky WHERE id = " . (int) $id)->fetchColumn();
            if ($mo !== '') $volbaP = $mo;
        }
        $mPick = pos_mena_volba($pdo, $volbaP, 'pos');
        pos_mena_kontrola($pdo, $mPick, $metodaP, $d['kurz_klient'] ?? null, 'pos');
        pos_require_approved_station($pdo, $d['station_token'] ?? '');   // 🐛 v3.0.644 — allowlist i pro platbu při výdeji
        $pdo->beginTransaction();
        try {
            // vypnuto = jako v3.0.642: doklad drží měnu z vytvoření (žádný přepis); zapnuto = měna zvolená u výdeje
            if (pos_platba_aktivni($pdo)) {
                try { mena_nastav_doklad($pdo, 'objednavky', $id, $mPick, true); }
                catch (MenaException $e) { $pdo->rollBack(); json_response(['error' => $e->getMessage(), 'kod' => $e->kod], $e->http); }
            } else {
                mena_snapshot_doklad($pdo, 'objednavky', $id);
                $rowM = $pdo->query("SELECT mena, mena_kurz, mena_zaklad FROM objednavky WHERE id = " . (int) $id)->fetch(PDO::FETCH_ASSOC) ?: [];
                if (!empty($rowM['mena'])) $mPick = ['mena' => $rowM['mena'], 'mena_kurz' => (float) $rowM['mena_kurz'], 'mena_kurz_prodej' => null, 'mena_zaklad' => $rowM['mena_zaklad'] ?: 'CZK', 'kurz_datum' => null] + $mPick;
            }
            // tržba patří do dne, kdy peníze přišly → datum_objednani = teď, původní čas do objednano_puvodne
            $pdo->prepare("UPDATE objednavky SET pos_payment = :p, stav = 'zaplaceno', objednano_puvodne = COALESCE(objednano_puvodne, datum_objednani),
                           datum_objednani = NOW(), vyzvednuto_kdy = NOW() WHERE id = :id")->execute(['p' => $pay, 'id' => $id]);
            $castkaP = mena_ulozit_castku($pdo, 'objednavky', $id);
            $hotP = $metodaP === 'hotovost' ? pos_hotovost($pdo, $mPick, $castkaP, $d['prijato'] ?? null, $d['vraceni_mena'] ?? null) : null;
            $admP = aktualni_admin($pdo);
            // pokladna z tokenu stanice (jako u stolu) → uzávěrka po kasách započítá i platby při výdeji
            $pkP = null;
            $stTokP = preg_replace('/[^a-zA-Z0-9]/', '', (string) ($d['station_token'] ?? ''));
            if ($stTokP !== '') { try { $pq = $pdo->prepare("SELECT pokladna FROM stanice WHERE token = :t LIMIT 1"); $pq->execute([':t' => $stTokP]); $pv = $pq->fetchColumn(); if ($pv) $pkP = mb_substr((string) $pv, 0, 40); } catch (Throwable $e) {} }
            if ($pkP !== null) { try { $pdo->prepare("UPDATE objednavky SET pokladna = :p WHERE id = :id")->execute(['p' => $pkP, 'id' => $id]); } catch (Throwable $e) {} }
            pos_ledger_zapis($pdo, ['zdroj' => 'pickup', 'metoda' => $metodaP, 'objednavka_id' => $id, 'uzivatel' => $admP['jmeno'] ?? null, 'pokladna' => $pkP,
                                    'idem' => 'pickup:' . $id], $mPick, $castkaP, $hotP);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            json_error_safe('Platba při výdeji selhala', $e, 500);
        }
        $respP = ['ok' => true, 'id' => $id, 'cislo' => $ord['cislo'], 'celkem' => (float) $ord['castka_celkem'],
                  'mena' => $mPick['mena'], 'celkem_mena' => $castkaP, 'kurz_datum' => $mPick['kurz_datum'] ?? null];
        if ($hotP && $hotP['prijato'] !== null) $respP += ['prijato' => $hotP['prijato'], 'vraceno' => $hotP['vraceno'], 'vraceno_mena' => $hotP['vraceno_mena'], 'vraceno_czk' => $hotP['vraceno_czk']];
        json_response($respP);
    } else {
        $pdo->prepare("UPDATE objednavky SET vyzvednuto_kdy = NOW() WHERE id = :id")->execute(['id' => $id]);
    }
    json_response(['ok' => true, 'id' => $id, 'cislo' => $ord['cislo'], 'celkem' => (float) $ord['castka_celkem']]);
}

// POST ?action=pickup_ready { id } → připraveno (+ e-mail zákazníkovi, pokud ho zadal)
if ($method === 'POST' && $action === 'pickup_ready') {
    pos_pickup_ensure($pdo);
    $d  = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int) ($d['id'] ?? 0);
    $o  = $pdo->prepare("SELECT id, cislo, castka_celkem, pos_payment, vyzvednuti_email, vyzvednuti_jmeno FROM objednavky WHERE id = :id AND puvod IN ('pos','web') AND pos_typ = 'vyzvednuti'");
    $o->execute(['id' => $id]);
    $ord = $o->fetch(PDO::FETCH_ASSOC);
    if (!$ord) json_error('Objednávka k vyzvednutí nenalezena', 404);
    $pdo->prepare("UPDATE objednavky SET vyzvednuti_pripraveno = NOW() WHERE id = :id")->execute(['id' => $id]);
    $mailed = false;
    $email = trim((string) ($ord['vyzvednuti_email'] ?? ''));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        try {
            require_once __DIR__ . '/_smtp_lib.php';
            $firma = '';
            try { $firma = (string) nastaveni_get($pdo, 'firma_nazev', ''); } catch (Throwable $e) {}
            // 🌍💱 v3.0.643 — zákazník bez odběratele → výchozí jazyk dokladů firmy; částka v měně objednávky
            $L = email_lang_odberatele($pdo, null);
            $tv = fn(string $k, array $x = []) => _t_lang($L, $k, $x);
            $mRows = [['id' => $id]];
            mena_doc_pole($pdo, 'objednavky', $mRows);
            $mena = $mRows[0]['doc_mena'] ?? 'CZK';
            $kUhrade = ($L === 'cs' && $mena === 'CZK')
                ? number_format((float) $ord['castka_celkem'], 2, ',', ' ') . ' Kč'
                : _fmt_money_loc($mena === 'CZK' ? (float) $ord['castka_celkem'] : (float) $mRows[0]['doc_celkem'], $L, $mena);
            $subj = $tv('Vaše objednávka {cislo} je připravena k vyzvednutí', ['cislo' => $ord['cislo']]);
            $body = ($ord['vyzvednuti_jmeno'] ? $tv('Dobrý den, {jmeno},', ['jmeno' => $ord['vyzvednuti_jmeno']]) : $tv('Dobrý den,')) . "\n\n"
                  . $tv('vaše objednávka {cislo} je připravena k vyzvednutí.', ['cislo' => $ord['cislo']]) . "\n"
                  . ($ord['pos_payment'] === 'pri_vyzvednuti' ? $tv('K úhradě při vyzvednutí:') . ' ' . $kUhrade . "\n" : '')
                  . "\n" . $tv('Děkujeme') . ($firma ? ",\n" . $firma : '') . "\n";
            $mailed = (bool) appek_mail_raw($email, '=?UTF-8?B?' . base64_encode($subj) . '?=', $body, "Content-Type: text/plain; charset=UTF-8");
        } catch (Throwable $e) { $mailed = false; }
    }
    json_response(['ok' => true, 'id' => $id, 'emailed' => $mailed]);
}

// POST ?action=pickup_cancel { id } → zrušit NEZAPLACENÉ vyzvednutí (zaplacené = vratka přes refund)
if ($method === 'POST' && $action === 'pickup_cancel') {
    pos_pickup_ensure($pdo);
    $d  = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int) ($d['id'] ?? 0);
    $o  = $pdo->prepare("SELECT id, pos_payment FROM objednavky WHERE id = :id AND puvod IN ('pos','web') AND pos_typ = 'vyzvednuti'");
    $o->execute(['id' => $id]);
    $ord = $o->fetch(PDO::FETCH_ASSOC);
    if (!$ord) json_error('Objednávka k vyzvednutí nenalezena', 404);
    if ($ord['pos_payment'] !== 'pri_vyzvednuti') json_error('Objednávka je zaplacená — zruš ji jako vratku (Účtenky → Vratka)', 409);
    // 🎟️ v3.0.633 — online objednávka mohla mít voucher (zadal ho zákazník) → při zrušení vrátit
    require_once __DIR__ . '/_voucher_lib.php';
    voucher_ensure_schema($pdo);   // DDL mimo transakci
    $pdo->beginTransaction();
    try {
        voucher_objednavka_sync($pdo, $id, 'pokladna (zrušené vyzvednutí)', true);
        $pdo->prepare("UPDATE objednavky SET stav = 'zrusena' WHERE id = :id")->execute(['id' => $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error_safe('Zrušení se nepodařilo', $e, 500);
    }
    json_response(['ok' => true, 'id' => $id]);
}

// 🧾 POST ?action=quick_order — vytvoří POS objednávku z košíku (bez stolu)
// 🆕 v2.9.270 — Idempotence: idempotency_key (klient generuje UUID) →
//   pokud stejný klíč přijde dvakrát (síťový retry, dvojklik), vrátíme původní výsledek.
//   Bez tohoto by retry vytvořilo 2× účtenku.
if ($method === 'POST' && $action === 'quick_order') {
    $data         = json_decode(file_get_contents('php://input'), true) ?? [];
    $polozky      = $data['polozky']      ?? [];
    $odberatel_id = $data['odberatel_id'] ?? null;
    $pos_typ      = $data['pos_typ']      ?? 'sebou';
    $pos_payment  = $data['pos_payment']  ?? 'hotove';
    $pos_tip      = (float)($data['pos_tip']   ?? 0);
    $sleva_pct    = (float)($data['sleva_pct'] ?? 0);
    $poznamka     = trim((string)($data['poznamka'] ?? ''));
    $idempKey     = trim((string)($data['idempotency_key'] ?? ''));
    // 📦 v3.0.623 — údaje vyzvednutí (jen pos_typ=vyzvednuti)
    $vyzCas   = trim((string)($data['vyzvednuti_cas'] ?? ''));       // 'YYYY-MM-DDTHH:MM' | 'YYYY-MM-DD HH:MM'
    $vyzJmeno = mb_substr(trim((string)($data['vyzvednuti_jmeno'] ?? '')), 0, 80);
    $vyzTel   = mb_substr(preg_replace('/[^0-9+ ]/', '', (string)($data['vyzvednuti_tel'] ?? '')), 0, 30);
    $vyzEmail = mb_substr(trim((string)($data['vyzvednuti_email'] ?? '')), 0, 120);
    if ($vyzEmail !== '' && !filter_var($vyzEmail, FILTER_VALIDATE_EMAIL)) $vyzEmail = '';
    $vyzCasSql = null;
    if ($vyzCas !== '') { $ts = strtotime(str_replace('T', ' ', $vyzCas)); if ($ts) $vyzCasSql = date('Y-m-d H:i:s', $ts); }

    $allowed_typy     = ['sebou', 'na_miste', 'rozvoz', 'vyzvednuti'];
    // 🆕 v3.0.160 — sjednoceno se zdrojem pravdy payment_methods.php (dřív chybělo 'qr_platba'
    //   → POS ji nabídl, ale quick_order ji odmítl 400; 'paypal' byl naopak b2b-only).
    //   Celý katalog metod → žádná zapnutá metoda nepadne na „Neplatná platební metoda".
    $allowed_payments = ['hotove', 'karta', 'qr_platba', 'gift_card', 'voucher', 'mobile',
                         'paypal', 'stripe', 'gopay', 'prevod', 'dobirka', 'faktura', 'pri_vyzvednuti'];
    if (!in_array($pos_typ, $allowed_typy, true))         json_error('Neplatný typ objednávky', 400);
    if ($pos_payment === 'pri_vyzvednuti' && $pos_typ !== 'vyzvednuti') json_error('Platba při vyzvednutí jen u typu Vyzvednutí', 400);
    if (!in_array($pos_payment, $allowed_payments, true)) json_error('Neplatná platební metoda', 400);
    if (empty($polozky) || !is_array($polozky))           json_error('Prázdný košík', 400);

    // 🐛 v2.9.313 — Input bounds (DoS / overflow guard). Předtím se přijal libovolný tip
    // (1e18 by přetekl DECIMAL(10,2)) nebo 100k položek (DoS přes 100k INSERTů v transakci).
    if (count($polozky) > 200)                            json_error('Max 200 položek na účtenku', 400);
    if ($pos_tip < 0 || $pos_tip > 100000)                json_error('Spropitné mimo rozsah (0–100000)', 400);
    if ($sleva_pct < 0 || $sleva_pct > 100)               json_error('Sleva mimo rozsah (0–100%)', 400);
    // Per-položka validace (záporné množství by kombinací se slevou udělalo větší slevu než 100%)
    foreach ($polozky as $i => $p) {
        $mn = (float)($p['mnozstvi'] ?? 0);
        $cena = (float)($p['cena_bez_dph'] ?? 0);
        if ($mn <= 0 || $mn > 9999)                       json_error('Položka #' . ($i + 1) . ': množství mimo rozsah (0–9999)', 400);
        // 🆕 v3.0.153 BUG A — záporná cena dřív prošla (abs() validoval jen velikost) → záporná tržba.
        //   🆕 v3.0.281 — záporná cena povolená JEN u volných řádků (vyrobek_id=NULL = voucher / sleva-řádek),
        //   reálné produkty (s vyrobek_id) dál nesmí mít zápornou cenu.
        if ($cena > 1000000 || ($cena < 0 && !empty($p['vyrobek_id']))) json_error('Položka #' . ($i + 1) . ': cena mimo rozsah (0–1000000)', 400);
    }
    // 🆕 v3.0.153 BUG B — ověř existenci vyrobek_id PŘED insertem (jinak FK violation → 500 + leak schématu)
    $reqVids = [];
    foreach ($polozky as $p) { if (!empty($p['vyrobek_id'])) $reqVids[(int) $p['vyrobek_id']] = true; }
    if ($reqVids) {
        $ids = array_keys($reqVids);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stEx = $pdo->prepare("SELECT id FROM vyrobky WHERE id IN ($ph)");
        $stEx->execute($ids);
        $missing = array_values(array_diff($ids, array_map('intval', $stEx->fetchAll(PDO::FETCH_COLUMN))));
        if ($missing) json_error('Neznámý výrobek (id ' . implode(', ', $missing) . ')', 400);
    }

    // 💱 v3.0.643 — měna platby (Kč | cizí měna dle Nastavení). Kurz určuje SERVER; kurz klienta se
    //   jen porovná (změnil-li se mezi zobrazením a platbou → 409, kasa přepočítá). Vypnuto = jako dřív.
    $metodaLedger = pos_ledger_metoda($pos_payment);
    $mPay = pos_mena_volba($pdo, isset($data['platba_mena']) ? (string) $data['platba_mena'] : null, 'pos');
    if ($pos_payment !== 'pri_vyzvednuti') pos_mena_kontrola($pdo, $mPay, $metodaLedger, $data['kurz_klient'] ?? null, 'pos');

    // 🆕 Idempotence — pokud klient pošle stejný key 2×, vrátíme předchozí výsledek
    if ($idempKey !== '' && strlen($idempKey) <= 80) {
        try {
            // Idempotency tabulka (idempotent CREATE)
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS pos_idempotency (
                    idempotency_key VARCHAR(80) PRIMARY KEY,
                    objednavka_id INT NULL,
                    response_json TEXT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX idx_created (created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $st = $pdo->prepare("SELECT response_json FROM pos_idempotency WHERE idempotency_key = :k LIMIT 1");
            $st->execute(['k' => $idempKey]);
            $existing = $st->fetchColumn();
            if ($existing) {
                // Vrátíme původní response — žádná duplikace
                $cached = json_decode($existing, true);
                if (is_array($cached)) {
                    $cached['idempotent_replay'] = true;
                    json_response($cached);
                }
            }
        } catch (Throwable $e) { /* soft-fail — pokračujeme bez idempotence */ }
    }

    // 🎟️ v3.0.643 (spec 2.5) — voucher se odečítá UVNITŘ transakce prodeje; DDL musí proběhnout před ní
    $vchIn = (is_array($data['voucher'] ?? null) && trim((string) ($data['voucher']['kod'] ?? '')) !== '') ? $data['voucher'] : null;
    if ($vchIn) { require_once __DIR__ . '/_voucher_lib.php'; voucher_ensure_schema($pdo); }

    try {
        $pdo->beginTransaction();

        // 🆕 v3.0.212 — atomický denní čítač (dine-in i rychlý prodej sdílí cislovani 'POS').
        //   Dříve MAX+1 nad objednavky kolidoval s dine-in číslem (= ID účtu) → přebíjení.
        $today = date('Ymd');
        $cislo = pos_next_doklad($pdo);

        // Spočítej částky
        // 🐛 v3.0.643 (spec 2.1) — sleva se ukládá jako řádek PO SAZBÁCH (základ bez DPH, záporný)
        //   a hlavička = součet řádků. Dřív byl jeden řádek s částkou VČETNĚ DPH v cena_bez_dph →
        //   DPH se započítalo podruhé: účtenka ≠ zaplaceno, plná vratka vrátila o koruny méně.
        $bezDph = 0.0;
        $dphSum = 0.0;
        $zakladSazby = [];
        foreach ($polozky as $p) {
            $mn   = (float)($p['mnozstvi']     ?? 1);
            $cena = (float)($p['cena_bez_dph'] ?? 0);
            $saz  = (float)($p['sazba_dph']    ?? 21);
            $line = $mn * $cena;
            $bezDph += $line;
            $dphSum += $line * ($saz / 100);
            $zakladSazby[(string) $saz] = ($zakladSazby[(string) $saz] ?? 0) + $line;
        }
        $slevaRadky = [];   // [sazba => záporný základ]
        if ($sleva_pct > 0 && $sleva_pct <= 100) {
            foreach ($zakladSazby as $sz => $z) {
                $sb = round($z * $sleva_pct / 100, 2);
                if ($sb <= 0) continue;
                $slevaRadky[$sz] = -$sb;
                $bezDph -= $sb;
                $dphSum -= $sb * ((float) $sz / 100);
            }
        }
        $celkem = round($bezDph + $dphSum + $pos_tip, 2);
        $bezDph = round($bezDph, 2);
        $dphSum = round($dphSum, 2);

        // 🆕 v3.0.279 — POPLATEK PLATBY (karta-fee) z configu metody → do součtu i jako řádek.
        //   Frontend (recalc) ho ukazuje pokladnímu PŘED zaplacením, server je autoritativní.
        require_once __DIR__ . '/_platby_lib.php';
        $sur = platby_surcharges($pdo, $pos_payment, '', $bezDph + $dphSum);
        $poplatek = (float) $sur['platba_poplatek'];
        $poplatekBez = 0.0;
        if ($poplatek > 0) {
            $poplatekBez = round($poplatek / 1.21, 2); // poplatek vč. 21% DPH → rozpad
            $bezDph = round($bezDph + $poplatekBez, 2);
            $dphSum = round($dphSum + ($poplatek - $poplatekBez), 2);
            $celkem = round($celkem + $poplatek, 2);
        }

        // POS metadata
        $meta_arr = [
            'typ'       => $pos_typ,
            'payment'   => $pos_payment,
            'tip'       => $pos_tip,
            'sleva_pct' => $sleva_pct,
        ];
        $meta_json = json_encode($meta_arr, JSON_UNESCAPED_UNICODE);

        // Stav: na místě/sebou/vyzvednutí → zaplaceno; rozvoz → nova (čeká na kurýra)
        $stav = ($pos_typ === 'rozvoz' || $pos_payment === 'pri_vyzvednuti') ? 'nova' : 'zaplaceno';  // 📦 nezaplacené vyzvednutí čeká

        // 🆕 v2.9.39 — Walk-in customer fallback
        // `objednavky.odberatel_id` je NOT NULL + FK → "Neznámý zákazník" nelze
        // poslat jako NULL. Auto-vytvoříme "POS Walk-in" odběratele a použijeme jeho ID.
        if (!$odberatel_id) {
            $walkin = $pdo->query("SELECT id FROM odberatele WHERE nazev = 'POS Walk-in' LIMIT 1")->fetchColumn();
            if (!$walkin) {
                // Detekuj které sloupce odberatele má (různé hostingy mají různé sloupce)
                $odbCols = $pdo->query("
                    SELECT COLUMN_NAME FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'odberatele'
                ")->fetchAll(PDO::FETCH_COLUMN);
                $cols = ['nazev'];
                $vals = [':n'];
                $params = ['n' => 'POS Walk-in'];
                if (in_array('aktivni', $odbCols, true)) { $cols[] = 'aktivni'; $vals[] = '1'; }
                if (in_array('typ', $odbCols, true))     { $cols[] = 'typ';     $vals[] = "'pos_walkin'"; }
                $sql = "INSERT INTO odberatele (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")";
                $pdo->prepare($sql)->execute($params);
                $walkin = $pdo->lastInsertId();
            }
            $odberatel_id = (int)$walkin;
        }

        // 🆕 Pokladna per stanice — z tokenu zařízení dohledej přiřazenou pokladnu (volitelné)
        //   POZOR: tělo quick_order je v $data (ne $d) — $d je z jiného handleru.
        $pokladna = null;
        $stTok = preg_replace('/[^a-zA-Z0-9]/', '', (string) ($data['station_token'] ?? ''));
        if ($stTok !== '') {
            try {
                $ps = $pdo->prepare("SELECT pokladna FROM stanice WHERE token = :t LIMIT 1");
                $ps->execute([':t' => $stTok]);
                $pk = $ps->fetchColumn();
                if ($pk !== false && $pk !== null && $pk !== '') $pokladna = mb_substr((string) $pk, 0, 40);
            } catch (Throwable $e) { /* tabulka stanice nemusí existovat */ }
        }

        // 🔒 Allowlist (opt-in): když je zapnutý, jen SCHVÁLENÉ zařízení smí prodávat.
        //   Chrání kasu před cizím zařízením na stejné síti (i s platným PINem).
        pos_require_approved_station($pdo, $stTok);

        // Hlavička
        $st = $pdo->prepare("
            INSERT INTO objednavky (
                cislo, typ, odberatel_id, datum_objednani, datum_dodani,
                castka_bez_dph, castka_dph, castka_celkem, stav, puvod,
                pos_typ, pos_payment, pos_tip, pos_uzivatel, poznamka, pokladna
            ) VALUES (
                :cislo, 'pos', :ob, NOW(), CURDATE(),
                :bd, :d, :c, :stav, 'pos',
                :pt, :pp, :tip, :uziv, :poz, :pokladna
            )
        ");
        $admin_login = $_SESSION['admin_login'] ?? ($_SESSION['admin_user']['login'] ?? null);
        $headerParams = [
            'ob'    => $odberatel_id,
            'bd'    => $bezDph,
            'd'     => $dphSum,
            'c'     => $celkem,
            'stav'  => $stav,
            'pt'    => $pos_typ,
            'pp'    => $pos_payment,
            'tip'   => $pos_tip,
            'uziv'  => $admin_login,
            'poz'   => $poznamka . ($poznamka ? "\n\n" : '') . "POS-META: " . $meta_json,
            'pokladna' => $pokladna,
        ];
        // 🆕 v3.0.212 — číslo z atomického čítače (pos_next_doklad). Retry je už jen pojistka:
        //   na nepravděpodobnou duplicitu vezme další atomické číslo (dříve MAX+1 race ~2%).
        $objId = 0;
        for ($attempt = 0; $attempt < 8; $attempt++) {
            try {
                $st->execute(array_merge(['cislo' => $cislo], $headerParams));
                $objId = (int)$pdo->lastInsertId();
                mena_nastav_doklad($pdo, 'objednavky', $objId, $mPay);   // 💱 v3.0.643 — měna ZVOLENÁ u platby (dřív globální)
                break;
            } catch (PDOException $e) {
                $dup = ($e->getCode() === '23000') || (isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062);
                if ($dup && $attempt < 7) {
                    // atomický čítač by neměl kolidovat; pro jistotu vezmi další číslo
                    $cislo = pos_next_doklad($pdo);
                    usleep(mt_rand(500, 4000));
                    continue;
                }
                throw $e;
            }
        }

        // Položky
        $stItem = $pdo->prepare("
            INSERT INTO objednavky_polozky
                (objednavka_id, vyrobek_id, vyrobek_nazev, jednotka, mnozstvi, cena_bez_dph, sazba_dph)
            VALUES
                (:o, :vid, :n, :j, :m, :c, :s)
        ");
        // Pre-discount totals (před aplikací slevy) — pro výpočet sleva polozky
        $bezDph_orig = 0.0;
        $dphSum_orig = 0.0;
        $zaklad_dle_sazby = [];  // 🆕 v3.0.336 — sazba_dph => SUM(základ) → sazba s největším základem pro slevový řádek
        foreach ($polozky as $p) {
            $mn   = (float)($p['mnozstvi']     ?? 1);
            $cena = (float)($p['cena_bez_dph'] ?? 0);
            $saz  = (float)($p['sazba_dph']    ?? 21);
            $bezDph_orig += $mn * $cena;
            $dphSum_orig += $mn * $cena * ($saz / 100);
            $zaklad_dle_sazby[(string)$saz] = ($zaklad_dle_sazby[(string)$saz] ?? 0) + $mn * $cena;
            $stItem->execute([
                'o'   => $objId,
                'vid' => isset($p['vyrobek_id']) ? (int)$p['vyrobek_id'] : null,
                'n'   => substr((string)($p['nazev'] ?? '—'), 0, 200),
                'j'   => substr((string)($p['jednotka'] ?? 'ks'), 0, 10),
                'm'   => $mn,
                'c'   => $cena,
                's'   => $saz,
            ]);
        }

        // 🆕 v2.9.309 — sleva + spropitné JAKO POLOZKY (vidí je admin v detailu objednávky)
        // Důvod: user "nepropisuje volný řádek-korkovné-sleva-diško do objednávek v adminu"
        // Vlastní položky (Korkovné apod.) už šly přes hlavní foreach (vyrobek_id=null).
        // Sleva + tip se ukládaly jen do POS-META poznámky → admin je neviděl jako řádky.
        // Teď je vložíme jako pseudo-polozky s vyrobek_id=NULL a popisným názvem.
        // 💰 Sleva — řádek za každou sazbu (záporný ZÁKLAD bez DPH) → Σ řádků = hlavička (v3.0.643)
        foreach ($slevaRadky as $sz => $zakladSleva) {
            $stItem->execute([
                'o'   => $objId,
                'vid' => null,
                'n'   => sprintf('💰 Sleva %s%%', rtrim(rtrim(number_format($sleva_pct, 1, '.', ''), '0'), '.')) . (count($slevaRadky) > 1 ? ' (DPH ' . rtrim(rtrim(number_format((float) $sz, 1, '.', ''), '0'), '.') . ' %)' : ''),
                'j'   => 'ks',
                'm'   => 1,
                'c'   => $zakladSleva,
                's'   => (float) $sz,
            ]);
        }
        if ($pos_tip > 0) {
            $stItem->execute([
                'o'   => $objId,
                'vid' => null,
                'n'   => '🎁 Spropitné',
                'j'   => 'ks',
                'm'   => 1,
                'c'   => $pos_tip,
                's'   => 0,
            ]);
        }
        // 🆕 v3.0.279 — poplatek platby jako řádek (vyrobek_id=NULL, sazba 21) → vidí ho admin i účtenka
        if ($poplatek > 0) {
            $stItem->execute([
                'o'   => $objId,
                'vid' => null,
                'n'   => '➕ Poplatek za platbu (' . $pos_payment . ')',
                'j'   => 'ks',
                'm'   => 1,
                'c'   => $poplatekBez,
                's'   => 21,
            ]);
        }

        // 💱 v3.0.643 — autoritativní částka v měně dokladu (= účtenka/displej), hotovost a ledger plateb
        $castkaMena = mena_ulozit_castku($pdo, 'objednavky', $objId);
        $hotQ = null;
        if ($stav === 'zaplaceno') {
            if ($metodaLedger === 'hotovost') $hotQ = pos_hotovost($pdo, $mPay, $castkaMena, $data['prijato'] ?? null, $data['vraceni_mena'] ?? null);
            pos_ledger_zapis($pdo, ['zdroj' => 'quick', 'metoda' => $metodaLedger, 'objednavka_id' => $objId, 'pokladna' => $pokladna,
                                    'uzivatel' => $admin_login, 'idem' => 'quick:' . $objId], $mPay, $castkaMena, $hotQ);
        }

        $vchOk = false;
        if ($vchIn) {
            try {
                pos_voucher_redeem_tx($pdo, (string) $vchIn['kod'], (float) ($vchIn['castka'] ?? 0), (string) $cislo, (string) $admin_login);
                $vchOk = true;
            } catch (RuntimeException $e) {
                $pdo->rollBack();
                json_error('Voucher: ' . $e->getMessage() . ' — prodej nebyl uložen.', 409);
            }
        }

        $pdo->commit();

        // 📦 v3.0.623 — údaje vyzvednutí (samostatně po commitu, migrace soft)
        if ($pos_typ === 'vyzvednuti') {
            try {
                pos_pickup_ensure($pdo);
                $pdo->prepare("UPDATE objednavky SET vyzvednuti_cas = :c, vyzvednuti_jmeno = :j, vyzvednuti_tel = :t, vyzvednuti_email = :e WHERE id = :id")
                    ->execute(['c' => $vyzCasSql, 'j' => ($vyzJmeno !== '' ? $vyzJmeno : null), 't' => ($vyzTel !== '' ? $vyzTel : null), 'e' => ($vyzEmail !== '' ? $vyzEmail : null), 'id' => $objId]);
            } catch (Throwable $e) { /* soft-fail */ }
        }

        // 🆕 v3.0.143 — Odpis surovin dle receptury za walk-in/rozvoz prodej (po commitu, soft-fail).
        try {
            $sold = [];
            foreach ($polozky as $p) {
                if (!empty($p['vyrobek_id'])) $sold[] = ['vyrobek_id' => (int) $p['vyrobek_id'], 'mnozstvi' => (float) ($p['mnozstvi'] ?? 1)];
            }
            if ($sold) pos_deduct_ingredients($pdo, $sold, $cislo, 'POS');
        } catch (Throwable $e) { /* sklad odpis ne-fatal */ }

        // 🆕 v3.0.156 — auto-fire do kuchyně (KDS): s sebou/rozvoz = hotová objednávka → vždy poslat
        //   (jen reálné výrobky s vyrobek_id; sleva/tip/free-text se nevystřelují). Po commitu, soft-fail.
        try {
            if (kitchen_auto_fire($pdo)) {
                $kitchenItems = [];
                foreach ($polozky as $p) {
                    if (!empty($p['vyrobek_id'])) $kitchenItems[] = [
                        'vyrobek_id' => (int) $p['vyrobek_id'],
                        'nazev'      => $p['nazev'] ?? '?',
                        'mnozstvi'   => (float) ($p['mnozstvi'] ?? 1),
                        'polozka_id' => null,
                    ];
                }
                $poznKit = ($pos_typ === 'rozvoz' ? '🛵 Rozvoz'
                    : ($pos_typ === 'vyzvednuti'
                        ? '📦 Vyzvednutí' . ($vyzCasSql ? ' ' . date('j.n. H:i', strtotime($vyzCasSql)) : '') . ($vyzJmeno !== '' ? ' · ' . $vyzJmeno : '')
                        : '🥡 S sebou')) . ' · ' . $cislo;
                pos_kitchen_insert($pdo, $kitchenItems, $objId, $poznKit);
            }
        } catch (Throwable $e) { /* kuchyně ne-fatal */ }

        // Notifikace
        try {
            if (function_exists('notifikace_nova_objednavka')) {
                notifikace_nova_objednavka($pdo, $objId);
            }
        } catch (Throwable $e) {}

        $response = [
            'ok'      => true,
            'id'      => $objId,
            'cislo'   => $cislo,
            'celkem'  => $celkem,
            'bez_dph' => $bezDph,
            'dph'     => $dphSum,
            'stav'    => $stav,
            'message' => 'POS objednávka vytvořena',
            // 💱 v3.0.643
            'mena'        => $mPay['mena'] ?? 'CZK',
            'celkem_mena' => $castkaMena,
            'kurz'        => (float) ($mPay['mena_kurz'] ?? 1),
            'kurz_prodej' => (float) (($mPay['mena_kurz_prodej'] ?? 0) ?: ($mPay['mena_kurz'] ?? 1)),
            'kurz_datum'  => $mPay['kurz_datum'] ?? null,
        ];
        if ($vchIn) $response['voucher_ok'] = $vchOk;
        if ($hotQ && $hotQ['prijato'] !== null) $response += ['prijato' => $hotQ['prijato'], 'vraceno' => $hotQ['vraceno'], 'vraceno_mena' => $hotQ['vraceno_mena'], 'vraceno_czk' => $hotQ['vraceno_czk']];

        // 🆕 Ulož pro idempotence (pokud klient poslal key)
        if ($idempKey !== '') {
            try {
                $pdo->prepare("
                    INSERT INTO pos_idempotency (idempotency_key, objednavka_id, response_json)
                    VALUES (:k, :oid, :r)
                    ON DUPLICATE KEY UPDATE response_json = :r2
                ")->execute([
                    'k'   => $idempKey,
                    'oid' => $objId,
                    'r'   => json_encode($response, JSON_UNESCAPED_UNICODE),
                    'r2'  => json_encode($response, JSON_UNESCAPED_UNICODE),
                ]);
                // 🆕 v2.9.277 — Rate-limited cleanup (max 1× za hodinu)
                // Předtím se DELETE spouštělo při každém POS requestu (perf hit při peak).
                // Teď držíme last_run timestamp v nastaveni a skipneme pokud <60min.
                try {
                    $lastRun = (int) $pdo->query("SELECT hodnota FROM nastaveni WHERE klic = 'pos_idemp_cleanup_at'")->fetchColumn();
                    $now = time();
                    if (!$lastRun || ($now - $lastRun) >= 3600) {
                        $pdo->exec("DELETE FROM pos_idempotency WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
                        $pdo->prepare("
                            INSERT INTO nastaveni (klic, hodnota) VALUES ('pos_idemp_cleanup_at', :v)
                            ON DUPLICATE KEY UPDATE hodnota = :v2
                        ")->execute(['v' => $now, 'v2' => $now]);
                    }
                } catch (Throwable $e) { /* soft-fail */ }
            } catch (Throwable $e) { /* soft-fail */ }
        }

        // 🆕 v3.0.5 — Auto-dispatch bonů na kuchyň/bar/sklad podle kategorie
        //   pos_print_kitchen_mode: 'auto' (default) | 'manual' | 'off'
        //   Soft-fail (tisk se nesmí dotknout user-facing flow)
        try {
            require_once __DIR__ . '/_printer_lib.php';
            $kitchen_mode = (string) setting_get($pdo, 'pos_print_kitchen_mode', 'auto');
            if ($kitchen_mode === 'auto') {
                $context = [
                    'cislo'         => $cislo,
                    'pos_uzivatel'  => $admin_login,
                    'poznamka'      => $poznamka,
                ];
                $dispatch = printer_dispatch_order($pdo, $objId, $context);
                $response['printer_dispatch'] = $dispatch;
            }
            // Vrátíme klientovi co dělat s účtenkou
            $response['print_receipt_mode'] = ($pos_payment === 'pri_vyzvednuti') ? 'never' : (string) setting_get($pdo, 'pos_print_receipt_mode', 'ask');
            $response['nezaplaceno'] = ($pos_payment === 'pri_vyzvednuti');
        } catch (Throwable $e) {
            // Soft-fail — tisk nesmí blokovat POS
            $response['printer_dispatch_error'] = $e->getMessage();
        }

        json_response($response);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error_safe('Chyba vytvoření POS objednávky', $e, 500);
    }
}

// 🆕 v3.0.5 POST ?action=print_receipt { objednavka_id } — vytištění účtenky na kasa
if ($method === 'POST' && $action === 'print_receipt') {
    require_once __DIR__ . '/_printer_lib.php';
    $d = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = (int)($d['objednavka_id'] ?? $d['id'] ?? 0);
    if (!$id) json_error('Chybí objednavka_id', 400);
    $stTok = preg_replace('/[^a-zA-Z0-9]/', '', (string)($d['station_token'] ?? ''));
    $res = printer_print_receipt($pdo, $id, $stTok !== '' ? $stTok : null);
    json_response($res);
}

// 📜 GET ?action=quick_history — POS quick objednávky pro daný den (s detaily)
// 💱 v3.0.643 — GET ?action=platba_info → měny platby + aktuální kurzy pro pokladnu (přepínač Kč | €)
if ($method === 'GET' && $action === 'platba_info') {
    // kanál: pos (rychlý prodej, výchozí) | stul (účet stolu)
    json_response(mena_platebni_info($pdo, ($_GET['kanal'] ?? '') === 'stul' ? 'stul' : 'pos'));
}

// 💱 v3.0.643 — GET ?action=ucet_castka&ucet_id=N&mena=EUR → přesná částka účtu v měně (po řádcích jako doklad)
if ($method === 'GET' && $action === 'ucet_castka') {
    $uid = (int) ($_GET['ucet_id'] ?? 0);
    if (!$uid) json_error('Chybí ucet_id', 400);
    try {
        $m = pos_mena_volba($pdo, (string) ($_GET['mena'] ?? 'CZK'), 'stul');
        $dc = mena_doc_castka($pdo, 'restaurant_pos_ucty', $uid, $m);
        json_response(['ok' => true, 'mena' => $dc['mena'], 'celkem' => $dc['celkem'], 'celkem_czk' => $dc['celkem_czk'], 'kurz_prodej' => $dc['kurz_prodej']]);
    } catch (MenaException $e) { json_error($e->getMessage(), $e->http); }
}

if ($method === 'GET' && $action === 'quick_history') {
    try {
        $date = $_GET['date'] ?? date('Y-m-d');
        $limit = max(10, min(200, (int)($_GET['limit'] ?? 50)));
        $offset = max(0, (int)($_GET['offset'] ?? 0)); // 🆕 v3.0.219 — paging Účtenek
        pos_backfill_sales($pdo, $date); // 🆕 v3.0.211 — dine-in paid účty → objednávky, ať jsou v Účtenkách/Statistikách
        // 🚀 v2.9.314 — range scan místo DATE(datum_objednani)=:d. Předtím DATE() wrap
        // znemožnil použití idx_puvod_datum (puvod, datum_objednani) → full table scan.
        // Teď klasický range — index funguje, 5-50× rychlejší při >10k řádků/měsíc.
        $date_next = date('Y-m-d', strtotime($date . ' +1 day'));
        $pokIn  = pos_pokladni_sql($pdo);          // 🆕 v3.0.212 — puvod IN (pokladní kanály)
        $pokInO = pos_pokladni_sql($pdo, 'o.puvod');

        $st = $pdo->prepare("
            SELECT o.id, o.cislo, o.datum_objednani, o.created_at, o.castka_celkem, o.castka_bez_dph, o.castka_dph, o.stav,
                   o.pos_typ, o.pos_payment, o.pos_tip, o.pos_uzivatel, o.poznamka,
                   o.odberatel_id, COALESCE(od.nazev, '—') AS odberatel_nazev,
                   (SELECT COUNT(*) FROM objednavky_polozky p WHERE p.objednavka_id = o.id) AS pocet_polozek
            FROM objednavky o
            LEFT JOIN odberatele od ON od.id = o.odberatel_id
            WHERE {$pokInO} AND o.datum_objednani >= :d AND o.datum_objednani < :d_next
            ORDER BY o.datum_objednani DESC
            LIMIT {$limit} OFFSET {$offset}
        ");
        $st->execute(['d' => $date, 'd_next' => $date_next]);
        $orders = $st->fetchAll(PDO::FETCH_ASSOC);
        // 💱 v3.0.642 — částka účtenky v měně DOKLADU, stejný výpočet jako PDF/seznamy/tištěná účtenka
        //   (mena_doc_pole → mena_doklad_polozky). Stará Kč účtenka zůstane v Kč. Souhrn dne zůstává v Kč.
        try {
            require_once __DIR__ . '/_mena_lib.php';
            mena_doc_pole($pdo, 'objednavky', $orders);
        } catch (Throwable $e) { error_log('quick_history doc_mena: ' . $e->getMessage()); }

        // Souhrn dne — 🐛 v3.0.230: částky (tržby/tip/hotově/karta) NEPOČÍTAJÍ zrušené;
        // počet a typy zůstávají vč. zrušených (provozní přehled, storno je vidět v seznamu).
        $sum = $pdo->prepare("
            SELECT
                COUNT(*) AS pocet,
                COALESCE(SUM(CASE WHEN stav <> 'zrusena' AND COALESCE(pos_payment,'') <> 'pri_vyzvednuti' THEN castka_celkem ELSE 0 END), 0) AS tržby,
                COALESCE(SUM(CASE WHEN stav <> 'zrusena' THEN pos_tip ELSE 0 END), 0) AS tip_sum,
                COALESCE(SUM(CASE WHEN pos_payment='hotove' AND stav <> 'zrusena' THEN castka_celkem ELSE 0 END), 0) AS hotove,
                COALESCE(SUM(CASE WHEN pos_payment='karta'  AND stav <> 'zrusena' THEN castka_celkem ELSE 0 END), 0) AS karta,
                COALESCE(SUM(CASE WHEN pos_typ='sebou'      THEN 1 ELSE 0 END), 0) AS pocet_sebou,
                COALESCE(SUM(CASE WHEN pos_typ='na_miste'   THEN 1 ELSE 0 END), 0) AS pocet_na_miste,
                COALESCE(SUM(CASE WHEN pos_typ='rozvoz'     THEN 1 ELSE 0 END), 0) AS pocet_rozvoz,
                COALESCE(SUM(CASE WHEN pos_typ='vyzvednuti' THEN 1 ELSE 0 END), 0) AS pocet_vyzvednuti
            FROM objednavky
            WHERE {$pokIn} AND datum_objednani >= :d AND datum_objednani < :d_next
        ");
        $sum->execute(['d' => $date, 'd_next' => $date_next]);
        $souhrn = $sum->fetch(PDO::FETCH_ASSOC) ?: [];

        $total = (int) ($souhrn['pocet'] ?? count($orders));
        json_response([
            'ok'         => true,
            'date'       => $date,
            'objednavky' => $orders,
            'souhrn'     => $souhrn,
            'total'      => $total,                                  // 🆕 v3.0.219 — paging
            'offset'     => $offset,
            'limit'      => $limit,
            'has_more'   => ($offset + count($orders)) < $total,
        ]);
    } catch (Throwable $e) {
        json_error_safe('Chyba načtení historie', $e, 500);
    }
}

// 🆕 v3.0.210 — DENNÍ UZÁVĚRKA na stanice (= obsluha). Sčítá OBA zdroje POS prodeje:
//   dine-in (restaurant_pos_ucty paid + restaurant_pos_platby, obsluha=otevrel_jmeno)
//   + takeaway (objednavky puvod='pos', obsluha=pos_uzivatel, pos_payment).
// 🆕 v3.0.211 — dine-in účet (paid) → objednávka (puvod='pos'), aby prodej tekl do
//   Účtenek / Statistik / launcheru / detailu (jednotná POS pipeline). Dřív dine-in žil
//   jen v restaurant_pos_ucty → v Účtenkách/Historii „nic". Idempotentní (marker
//   [POS účet #X] v poznámce). Volá pay (forward) + pos_backfill_sales (self-heal).
function pos_ucet_create_sale(PDO $pdo, int $ucetId, ?string $pokladna = null): ?int {
    try {
        $u = $pdo->prepare("SELECT u.*, t.nazev AS stul_nazev FROM restaurant_pos_ucty u LEFT JOIN restaurant_tables t ON t.id = u.stul_id WHERE u.id = :id");
        $u->execute(['id' => $ucetId]);
        $ucet = $u->fetch(PDO::FETCH_ASSOC);
        if (!$ucet || ($ucet['stav'] ?? '') !== 'paid') return null;
        $marker = '[POS účet #' . $ucetId . ']';
        $ex = $pdo->prepare("SELECT id FROM objednavky WHERE puvod='pos' AND poznamka LIKE :m LIMIT 1");
        $ex->execute(['m' => '%' . $marker . '%']);
        $had = $ex->fetchColumn();
        if ($had) return (int) $had;
        // 💱 v3.0.643 — skutečná sazba DPH položky (dřív plošně 21 % i u jídla) — stejný vzorec jako
        //   mena_ucet_polozky (round(cena s DPH / (1+s), 2) — jako uložené řádky), aby EUR doklad seděl s platbou na cent.
        $sazSel = mena_ma_sloupec($pdo, 'restaurant_pos_polozky', 'sazba_dph') ? 'COALESCE(sazba_dph, 21)' : '21';
        $pol = $pdo->prepare("SELECT vyrobek_id, nazev, mnozstvi, jednotkova_cena, $sazSel AS sazba FROM restaurant_pos_polozky WHERE ucet_id = :u AND stav <> 'storno' ORDER BY id");
        $pol->execute(['u' => $ucetId]);
        $items = $pol->fetchAll(PDO::FETCH_ASSOC);
        if (!$items) return null;
        $celkem = 0.0; $bezRaw = 0.0;
        foreach ($items as $it) {
            $celkem += (float) $it['mnozstvi'] * (float) $it['jednotkova_cena'];
            $bezRaw += (float) $it['mnozstvi'] * round((float) $it['jednotkova_cena'] / (1 + (float) $it['sazba'] / 100), 4);
        }
        $celkem = round($celkem, 2);
        $bez = round($bezRaw, 2); $dph = round($celkem - $bez, 2);
        $zp = $pdo->prepare("SELECT zpusob FROM restaurant_pos_platby WHERE ucet_id = :u ORDER BY castka DESC LIMIT 1");
        $zp->execute(['u' => $ucetId]);
        $zpusob = strtolower((string) ($zp->fetchColumn() ?: 'hotovost'));
        // 🐛 v3.0.644 — QR/online/převod/poukaz se už nepřevádí na kartu/hotovost (uzávěrka je pak ukazovala
        //   jako platby terminálem / hotovost v šuplíku). Hodnoty zná pos_ledger_metoda i normalizace uzávěrky.
        //   Rozpad účtu placeného víc metodami počítá uzávěrka z restaurant_pos_platby (pos_uzaverka_data).
        $payMap = ['hotovost'=>'hotove','karta'=>'karta','qr'=>'qr','online'=>'online','prevod'=>'prevod','poukaz'=>'poukaz'];
        $pos_payment = $payMap[$zpusob] ?? 'hotove';
        $walkin = $pdo->query("SELECT id FROM odberatele WHERE nazev = 'POS Walk-in' LIMIT 1")->fetchColumn();
        if (!$walkin) { $pdo->exec("INSERT INTO odberatele (nazev, aktivni) VALUES ('POS Walk-in', 1)"); $walkin = $pdo->lastInsertId(); }
        $datum = $ucet['zaplaceno_v'] ?: date('Y-m-d H:i:s');
        $cislo = $ucet['cislo_dokladu'] ?: pos_next_doklad($pdo, date('Ymd', strtotime($datum)));
        $poz = '🍽️ ' . ($ucet['stul_nazev'] ?? ('Stůl #' . $ucet['stul_id'])) . ' ' . $marker;
        $ins = $pdo->prepare("
            INSERT INTO objednavky (cislo, typ, odberatel_id, datum_objednani, datum_dodani, castka_bez_dph, castka_dph, castka_celkem, stav, puvod, pos_typ, pos_payment, pos_tip, pos_uzivatel, poznamka, pokladna)
            VALUES (:c, 'pos', :ob, :dt, :dd, :bd, :d, :cel, 'zaplaceno', 'pos', 'na_miste', :pp, 0, :uz, :poz, :pk)
        ");
        $objId = 0;
        for ($a = 0; $a < 5; $a++) {
            try {
                $ins->execute(['c'=>$cislo,'ob'=>(int)$walkin,'dt'=>$datum,'dd'=>date('Y-m-d', strtotime($datum)),'bd'=>$bez,'d'=>$dph,'cel'=>$celkem,'pp'=>$pos_payment,'uz'=>($ucet['otevrel_jmeno'] ?: 'POS'),'poz'=>$poz,'pk'=>$pokladna]);
                $objId = (int) $pdo->lastInsertId();
                // 💱 v3.0.643 — měna z ÚČTU (zvolená při platbě), ne dnešní globál (self-heal/backfill může běžet později)
                $mUcet = !empty($ucet['mena'])
                    ? ['mena' => $ucet['mena'], 'mena_kurz' => (float) ($ucet['mena_kurz'] ?: 1), 'mena_kurz_prodej' => isset($ucet['mena_kurz_prodej']) && $ucet['mena_kurz_prodej'] !== null ? (float) $ucet['mena_kurz_prodej'] : null, 'mena_zaklad' => 'CZK']
                    : ['mena' => 'CZK', 'mena_kurz' => 1.0, 'mena_zaklad' => 'CZK'];
                mena_nastav_doklad($pdo, 'objednavky', $objId, $mUcet);
                break;
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) === 1062 && $a < 4) {
                    // 🐛 v3.0.336 — ROOT CAUSE „Duplicate entry 'POS-…'": check-then-insert race.
                    //   pos_ucet_create_sale běží z víc cest (?action=pay + GET self-heal finalize +
                    //   backfill); marker-guard nahoře NENÍ atomický → souběh INSERTne stejné cislo
                    //   (= cislo_dokladu účtu) 2×. Dřív se slepě připojovala přípona → DUPLICITNÍ
                    //   prodejní záznam. Teď: na kolizi znovu ověř marker — jiný proces už řádek
                    //   vložil → vrať JEHO id (idempotence), jinak až poté zkus jiné číslo.
                    $ex2 = $pdo->prepare("SELECT id FROM objednavky WHERE puvod='pos' AND poznamka LIKE :m LIMIT 1");
                    $ex2->execute(['m' => '%' . $marker . '%']);
                    $dup = $ex2->fetchColumn();
                    if ($dup) return (int) $dup;
                    $cislo = pos_next_doklad($pdo, date('Ymd', strtotime($datum)));
                    continue;
                }
                throw $e;
            }
        }
        if (!$objId) return null;
        $ip = $pdo->prepare("INSERT INTO objednavky_polozky (objednavka_id, vyrobek_id, vyrobek_nazev, mnozstvi, jednotka, cena_bez_dph, sazba_dph, poznamka) VALUES (:o,:v,:n,:m,'ks',:c,:s,NULL)");
        foreach ($items as $it) {
            $sz = (float) $it['sazba'];
            $cbez = round(((float) $it['jednotkova_cena']) / (1 + $sz / 100), 2);   // = mena_ucet_polozky (sloupec má 2 místa)
            $ip->execute(['o'=>$objId,'v'=>($it['vyrobek_id'] ?: null),'n'=>$it['nazev'],'m'=>$it['mnozstvi'],'c'=>$cbez,'s'=>$sz]);
        }
        try { mena_ulozit_castku($pdo, 'objednavky', $objId); } catch (Throwable $e) { error_log('create_sale castka_mena: ' . $e->getMessage()); }
        return $objId;
    } catch (Throwable $e) { error_log('pos_ucet_create_sale #' . $ucetId . ': ' . $e->getMessage()); return null; }
}
// Self-heal: pro daný den dotvoř chybějící prodejní záznamy z paid dine-in účtů (idempotentní).
function pos_backfill_sales(PDO $pdo, string $date): void {
    try {
        $dn = date('Y-m-d', strtotime($date . ' +1 day'));
        $ids = $pdo->prepare("SELECT id FROM restaurant_pos_ucty WHERE stav='paid' AND zaplaceno_v >= :d AND zaplaceno_v < :dn");
        $ids->execute(['d' => $date . ' 00:00:00', 'dn' => $dn . ' 00:00:00']);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $uid) pos_ucet_create_sale($pdo, (int) $uid);
    } catch (Throwable $e) {}
}

// 🆕 v3.0.325 — QR platba u stolu: pay_token/pay_status na účtu (idempotentní ensure).
function pos_ucet_ensure_pay_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM restaurant_pos_ucty")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('pay_token', $cols, true)) {
            $pdo->exec("ALTER TABLE restaurant_pos_ucty ADD COLUMN pay_token VARCHAR(48) NULL");
            try { $pdo->exec("ALTER TABLE restaurant_pos_ucty ADD UNIQUE KEY uq_pos_pay_token (pay_token)"); } catch (Throwable $e) {}
        }
        if (!in_array('pay_status', $cols, true)) {
            $pdo->exec("ALTER TABLE restaurant_pos_ucty ADD COLUMN pay_status ENUM('none','pending','paid','failed') NOT NULL DEFAULT 'none'");
        }
    } catch (Throwable $e) {}
    $done = true;
}

// 🆕 v3.0.325 — finalizace POS účtu po ONLINE platbě (QR u stolu). Mirror ?action=pay, ale pro
//   jednu online platbu na celou částku. IDEMPOTENTNÍ: už-paid účet → no-op (vrátí doklad).
//   Záměrně samostatné od ?action=pay → nulové riziko na ruční (split) platbě.
function pos_finalize_ucet_payment(PDO $pdo, int $ucetId, string $zpusob = 'online'): array {
    pos_ucet_ensure_pay_schema($pdo);
    $zMap = ['qr'=>'qr','online'=>'online','karta'=>'karta','card'=>'karta','gopay'=>'online','stripe'=>'karta'];
    $z = $zMap[strtolower($zpusob)] ?? 'online';
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare("SELECT * FROM restaurant_pos_ucty WHERE id = :id FOR UPDATE");
        $lock->execute(['id' => $ucetId]);
        $row = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $pdo->rollBack(); return ['ok' => false, 'error' => 'ucet_not_found']; }
        if ($row['stav'] === 'paid') { $pdo->commit(); return ['ok' => true, 'doklad' => $row['cislo_dokladu'], 'already' => true]; }
        if (!in_array($row['stav'], ['open','awaiting_payment'], true)) { $pdo->rollBack(); return ['ok' => false, 'error' => 'ucet_closed_' . $row['stav']]; }
        // 💱 v3.0.643 — brána potvrdila pay_castka v pay_mena; účet se mezitím změnil → nefinalizovat
        $payMena = strtoupper((string) ($row['pay_mena'] ?? '')) ?: 'CZK';
        if (isset($row['pay_suma_kc']) && $row['pay_suma_kc'] !== null && abs((float) $row['suma_kc'] - (float) $row['pay_suma_kc']) > 0.005) {
            $pdo->prepare("UPDATE restaurant_pos_ucty SET pay_status = 'failed' WHERE id = :id")->execute(['id' => $ucetId]);
            // peníze u brány přijaté, ale účet se mezitím změnil → účet zůstává otevřený, obsluha MUSÍ vědět
            try {
                $pdo->prepare("INSERT INTO notifications (kind, title, msg, link, severity) VALUES ('platba_nesedi', ?, ?, '#/pos', 'error')")
                    ->execute(['⚠️ QR platba účtu #' . $ucetId . ' — účet se změnil',
                               sprintf('Host zaplatil přes bránu %s %s, ale účet se mezitím změnil (%s → %s Kč). Účet NENÍ uzavřen — u stolu dorovnej rozdíl (zaplacenou částku odečti).',
                                   number_format((float) ($row['pay_castka'] ?? 0), 2, ',', ' '), $payMena,
                                   number_format((float) $row['pay_suma_kc'], 2, ',', ' '), number_format((float) $row['suma_kc'], 2, ',', ' '))]);
            } catch (Throwable $e) { error_log('finalize notif: ' . $e->getMessage()); }
            $pdo->commit();
            return ['ok' => false, 'error' => 'ucet_zmenen'];
        }
        $sumPaid = round((float) $row['suma_kc'], 2);
        $castkaMena = ($payMena !== 'CZK' && $row['pay_castka'] !== null) ? round((float) $row['pay_castka'], 2) : $sumPaid;
        $kurzQ = ($payMena !== 'CZK') ? (float) ($row['mena_kurz'] ?? 0) : 1.0;
        $cislo   = pos_next_doklad($pdo);
        $pdo->prepare("INSERT INTO restaurant_pos_platby (ucet_id, castka, zpusob, doklad_cislo, poznamka, mena, castka_mena, kurz)
                       VALUES (:u, :c, :z, :d, 'QR platba u stolu', :m, :cm, :k)")
            ->execute(['u' => $ucetId, 'c' => $sumPaid, 'z' => $z, 'd' => $cislo, 'm' => $payMena, 'cm' => $castkaMena, 'k' => $kurzQ ?: 1.0]);
        try { pos_ledger_zapis($pdo, ['zdroj' => 'qr', 'metoda' => pos_ledger_metoda($z), 'ucet_id' => $ucetId, 'uzivatel' => 'QR',
                                      'idem' => 'qrucet:' . $ucetId], ['mena' => $payMena, 'mena_kurz' => $kurzQ ?: 1.0], $castkaMena); }
        catch (Throwable $e) { error_log('QR ledger ucet ' . $ucetId . ': ' . $e->getMessage()); }
        $pdo->prepare("UPDATE restaurant_pos_ucty SET stav='paid', zaplaceno_v=NOW(), suma_zaplaceno=:s,
                       cislo_dokladu=:d, pay_status='paid' WHERE id=:id")
            ->execute(['s' => $sumPaid, 'd' => $cislo, 'id' => $ucetId]);
        pos_finalize_paid_items($pdo, $ucetId);
        $stulId = (int) $pdo->query("SELECT stul_id FROM restaurant_pos_ucty WHERE id=" . (int)$ucetId)->fetchColumn();
        if ($stulId) {
            $oc = $pdo->prepare("SELECT COUNT(*) FROM restaurant_pos_ucty WHERE stul_id=:s AND stav='open'");
            $oc->execute(['s' => $stulId]);
            if ((int) $oc->fetchColumn() === 0) {
                $pdo->prepare("UPDATE restaurant_tables SET stav='free', stav_od=NULL, hostu_aktual=0, obsluhuje=NULL WHERE id=:id")
                    ->execute(['id' => $stulId]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    // Post-commit (ne-fatal): odpis surovin + prodejní záznam (objednávka puvod='pos')
    try {
        $pol = $pdo->prepare("SELECT vyrobek_id, mnozstvi FROM restaurant_pos_polozky WHERE ucet_id=:u AND stav!='storno' AND vyrobek_id IS NOT NULL");
        $pol->execute(['u' => $ucetId]);
        $sold = $pol->fetchAll(PDO::FETCH_ASSOC);
        if ($sold) pos_deduct_ingredients($pdo, $sold, 'QR účet #' . $ucetId, 'QR platba');
    } catch (Throwable $e) {}
    try { pos_ucet_create_sale($pdo, $ucetId); } catch (Throwable $e) {}
    return ['ok' => true, 'doklad' => $cislo, 'sum_paid' => $sumPaid];
}

function pos_uzaverka_data(PDO $pdo, string $date, ?string $pokladna = null): array {
    $dNext = date('Y-m-d', strtotime($date . ' +1 day'));
    $METODY = ['hotovost','karta','qr','online','poukaz','prevod','ostatni'];
    $normZ = function ($z) {
        $z = strtolower(trim((string) $z));
        $map = [
            'hotove'=>'hotovost','hotovost'=>'hotovost','cash'=>'hotovost',
            'karta'=>'karta','card'=>'karta','terminal'=>'karta',
            'qr'=>'qr','online'=>'online','poukaz'=>'poukaz','voucher'=>'poukaz',
            'prevod'=>'prevod','faktura'=>'prevod','bankovni_prevod'=>'prevod',
        ];
        return $map[$z] ?? 'ostatni';
    };
    $stanice = [];
    $touch = function (&$st, $jmeno) use ($METODY) {
        if (!isset($st[$jmeno])) $st[$jmeno] = ['obsluha'=>$jmeno,'pocet'=>0,'trzba'=>0.0,'tip'=>0.0,'metody'=>array_fill_keys($METODY, 0.0)];
    };
    // 🆕 v3.0.211 — dine-in i takeaway jsou teď OBA v objednavky (puvod='pos'): dine-in se
    //   vytvoří z paid účtu (pos_ucet_create_sale / backfill). Čteme JEN objednavky → žádné
    //   dvojí počítání. (Volající spustí pos_backfill_sales($date) předem.)
    // POS prodeje (objednavky pokladních kanálů, datum dle datum_objednani)
    $pokIn = pos_pokladni_sql($pdo); // 🆕 v3.0.212
    $pkFilter = ($pokladna !== null && $pokladna !== '') ? ' AND pokladna = :pk' : '';
    try {
        $tw = $pdo->prepare("
            SELECT COALESCE(NULLIF(pos_uzivatel,''),'(bez obsluhy)') AS obsluha, pos_payment, castka_celkem, COALESCE(pos_tip,0) AS tip,
                   refund_of, poznamka
            FROM objednavky
            WHERE {$pokIn} AND stav <> 'zrusena' AND COALESCE(pos_payment,'') <> 'pri_vyzvednuti' AND datum_objednani >= :d AND datum_objednani < :dn{$pkFilter}
        ");
        $bind = ['d' => $date, 'dn' => $dNext];
        if ($pkFilter) $bind['pk'] = $pokladna;
        $tw->execute($bind);
        $rows = $tw->fetchAll();
        // 🐛 v3.0.644 — účet stolu zaplacený víc metodami (600 hotově + 400 kartou) má JEDEN prodejní záznam
        //   s jednou pos_payment → uzávěrka dřív připsala celou částku největší platbě (šuplík nesedí).
        //   Pro prodeje z účtu stolu (marker [POS účet #N]) teď rozpadneme částku podle skutečných plateb
        //   v restaurant_pos_platby (poměrem, haléř zbytku na poslední metodu); přeplatek nad účet = spropitné.
        $ucetIds = [];
        foreach ($rows as $r) {
            if (empty($r['refund_of']) && preg_match('/\[POS účet #(\d+)\]/u', (string) ($r['poznamka'] ?? ''), $mm)) $ucetIds[(int) $mm[1]] = true;
        }
        $platbyUctu = [];
        if ($ucetIds) {
            try {
                $ids = array_keys($ucetIds);
                $ph  = implode(',', array_fill(0, count($ids), '?'));
                $pq  = $pdo->prepare("SELECT ucet_id, zpusob, SUM(castka) AS castka FROM restaurant_pos_platby WHERE ucet_id IN ($ph) GROUP BY ucet_id, zpusob");
                $pq->execute($ids);
                foreach ($pq->fetchAll(PDO::FETCH_ASSOC) as $p) {
                    $c = (float) $p['castka'];
                    if ($c <= 0) continue;
                    $m = $normZ($p['zpusob']);
                    $platbyUctu[(int) $p['ucet_id']][$m] = ($platbyUctu[(int) $p['ucet_id']][$m] ?? 0) + $c;
                }
            } catch (Throwable $e) { $platbyUctu = []; }
        }
        foreach ($rows as $r) {
            $j = $r['obsluha']; $touch($stanice, $j);
            $cel = (float) $r['castka_celkem'];
            $tipRow = (float) $r['tip'];
            $uid = (empty($r['refund_of']) && preg_match('/\[POS účet #(\d+)\]/u', (string) ($r['poznamka'] ?? ''), $mm)) ? (int) $mm[1] : 0;
            $pl = $uid ? ($platbyUctu[$uid] ?? []) : [];
            $sumPl = array_sum($pl);
            if ($pl && $sumPl > 0 && $cel > 0) {
                $acc = 0.0; $n = count($pl); $i = 0;
                foreach ($pl as $m => $c) {
                    $i++;
                    $dil = ($i === $n) ? round($cel - $acc, 2) : round($cel * $c / $sumPl, 2);
                    $acc += $dil;
                    $stanice[$j]['metody'][$m] += $dil;
                }
                if ($sumPl - $cel > 0.009) $tipRow += round($sumPl - $cel, 2);
            } else {
                $stanice[$j]['metody'][$normZ($r['pos_payment'])] += $cel;
            }
            $stanice[$j]['trzba'] += $cel;
            $stanice[$j]['tip']   += $tipRow;
            $stanice[$j]['pocet']++;
        }
    } catch (Throwable $e) {}
    // Součty + zaokrouhlení
    $total = ['trzba'=>0.0,'pocet'=>0,'tip'=>0.0,'metody'=>array_fill_keys($METODY, 0.0)];
    foreach ($stanice as &$s) {
        $total['trzba'] += $s['trzba']; $total['pocet'] += $s['pocet']; $total['tip'] += $s['tip'];
        foreach ($METODY as $m) { $total['metody'][$m] += $s['metody'][$m]; $s['metody'][$m] = round($s['metody'][$m], 2); }
        $s['trzba'] = round($s['trzba'], 2); $s['tip'] = round($s['tip'], 2);
    }
    unset($s);
    $total['trzba'] = round($total['trzba'], 2); $total['tip'] = round($total['tip'], 2);
    foreach ($METODY as $m) $total['metody'][$m] = round($total['metody'][$m], 2);
    $arr = array_values($stanice);
    usort($arr, fn($a, $b) => $b['trzba'] <=> $a['trzba']);
    // Seznam pokladen s prodejem v daný den (pro filtr per kasa) — nezávisle na aktuálním filtru
    $pokladny = [];
    try {
        $pq = $pdo->prepare("SELECT DISTINCT pokladna FROM objednavky
            WHERE {$pokIn} AND stav <> 'zrusena' AND COALESCE(pos_payment,'') <> 'pri_vyzvednuti' AND datum_objednani >= :d AND datum_objednani < :dn
              AND pokladna IS NOT NULL AND pokladna <> '' ORDER BY pokladna");
        $pq->execute(['d' => $date, 'dn' => $dNext]);
        $pokladny = $pq->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {}
    // 💱 v3.0.643 — po měnách z ledgeru přijatých peněz (platby_doklad): tržby dle měny × metody
    //   a hotovost v šuplíku zvlášť pro každou měnu (výměny drobných „smena" jen v šuplíku, ne v tržbě).
    //   Stávající Kč údaje (stanice/total) se NEMĚNÍ.
    $dleMeny = []; $supl = [];
    try {
        // 🆕 v3.0.645 — úhrady faktur (zdroj 'faktura': převod/hotovost/karta zadané v adminu u faktury)
        //   NEjsou tržba pokladny ani peníze v šuplíku → z uzávěrky vyloučené (Kč údaje jdou z objednávek,
        //   kde faktury taky nejsou — dle_meny tak zůstává konzistentní s total).
        $lq = $pdo->prepare("SELECT mena, metoda, COALESCE(idem,'') AS idem, castka_mena, castka_czk FROM platby_doklad
                             WHERE created_at >= :d AND created_at < :dn AND zdroj <> 'faktura'" . ($pkFilter ? ' AND pokladna = :pk' : ''));
        $lb = ['d' => $date, 'dn' => $dNext];
        if ($pkFilter) $lb['pk'] = $pokladna;
        $lq->execute($lb);
        foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $mn = $r['mena']; $met = $r['metoda']; $cm = (float) $r['castka_mena'];
            if ($met === 'hotovost') $supl[$mn] = round(($supl[$mn] ?? 0) + $cm, 2);
            if (strpos($r['idem'], ':smena-') !== false) continue;          // výměna drobných ≠ tržba
            if (!isset($dleMeny[$mn])) $dleMeny[$mn] = ['celkem' => 0.0, 'celkem_czk' => 0.0, 'metody' => []];
            $dleMeny[$mn]['celkem'] = round($dleMeny[$mn]['celkem'] + $cm, 2);
            $dleMeny[$mn]['celkem_czk'] = round($dleMeny[$mn]['celkem_czk'] + (float) $r['castka_czk'], 2);
            $dleMeny[$mn]['metody'][$met] = round(($dleMeny[$mn]['metody'][$met] ?? 0) + $cm, 2);
        }
    } catch (Throwable $e) { /* ledger nemusí existovat na staré instalaci */ }
    return ['date' => $date, 'metody' => $METODY, 'stanice' => $arr, 'total' => $total,
            'pokladny' => $pokladny, 'pokladna' => ($pokladna !== null && $pokladna !== '') ? $pokladna : null,
            'dle_meny' => $dleMeny, 'supl' => $supl];
}
function pos_uzaverky_ensure(PDO $pdo): void {
    static $done = false; if ($done) return; $done = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pos_uzaverky (
            id INT AUTO_INCREMENT PRIMARY KEY,
            datum DATE NOT NULL,
            celkem DECIMAL(12,2) NOT NULL DEFAULT 0,
            pocet_dokladu INT NOT NULL DEFAULT 0,
            snapshot_json MEDIUMTEXT NOT NULL,
            kdo VARCHAR(120) NULL,
            vytvoreno DATETIME DEFAULT CURRENT_TIMESTAMP,
            pokladna VARCHAR(40) NULL,
            INDEX idx_datum (datum)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE pos_uzaverky ADD COLUMN pokladna VARCHAR(40) NULL"); } catch (Throwable $e) {} // 🆕 per-pokladna Z-uzávěrka
}

// GET ?action=uzaverka&date=YYYY-MM-DD → X-přehled (rozpad na obsluhu + platby + součty)
if ($method === 'GET' && $action === 'uzaverka') {
    $date = $_GET['date'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) json_error('Neplatné datum', 400);
    $pokladnaF = isset($_GET['pokladna']) ? mb_substr(trim((string) $_GET['pokladna']), 0, 40) : null;
    pos_uzaverky_ensure($pdo);
    pos_backfill_sales($pdo, $date); // dine-in účty → objednávky (než spočítáme)
    $data = pos_uzaverka_data($pdo, $date, $pokladnaF);
    $uz = $pdo->prepare("SELECT id, kdo, vytvoreno, celkem, pocet_dokladu FROM pos_uzaverky WHERE datum = :d AND (pokladna <=> :pk) ORDER BY id DESC LIMIT 1");
    $uz->execute(['d' => $date, 'pk' => ($pokladnaF !== null && $pokladnaF !== '') ? $pokladnaF : null]);
    $data['uzavreno'] = $uz->fetch(PDO::FETCH_ASSOC) ?: null;
    json_response($data);
}

// POST ?action=uzaverka_close { date } → Z-uzávěrka: ulož snapshot dne (audit + tisk)
if ($method === 'POST' && $action === 'uzaverka_close') {
    $d = json_input();
    $date = $d['date'] ?? date('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) json_error('Neplatné datum', 400);
    $pokladnaC = isset($d['pokladna']) ? mb_substr(trim((string) $d['pokladna']), 0, 40) : '';
    $pokladnaC = ($pokladnaC !== '') ? $pokladnaC : null;
    pos_uzaverky_ensure($pdo);
    pos_backfill_sales($pdo, $date); // dine-in účty → objednávky (než uložíme snapshot)
    $data = pos_uzaverka_data($pdo, $date, $pokladnaC);
    $kdo = $_SESSION['admin_jmeno'] ?? 'admin';
    $pdo->prepare("INSERT INTO pos_uzaverky (datum, celkem, pocet_dokladu, snapshot_json, kdo, pokladna) VALUES (:d,:c,:p,:s,:k,:pk)")
        ->execute([
            'd' => $date, 'c' => $data['total']['trzba'], 'p' => $data['total']['pocet'],
            's' => json_encode($data, JSON_UNESCAPED_UNICODE), 'k' => $kdo, 'pk' => $pokladnaC,
        ]);
    json_response(['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'celkem' => $data['total']['trzba'], 'pocet' => $data['total']['pocet'], 'kdo' => $kdo, 'pokladna' => $pokladnaC]);
}

// 🆕 v3.0.275 — GET ?action=refundovatelne&objednavka_id=X → řádky účtenky + už vráceno + zbývá (UI částečné vratky)
if ($method === 'GET' && $action === 'refundovatelne') {
    $oid = (int) ($_GET['objednavka_id'] ?? 0);
    if (!$oid) json_error('Chybí objednavka_id', 400);
    try { $pdo->exec("ALTER TABLE objednavky ADD COLUMN IF NOT EXISTS refund_of INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE objednavky_polozky ADD COLUMN IF NOT EXISTS vraci_polozku_id INT NULL"); } catch (Throwable $e) {}
    $pokIn = pos_pokladni_sql($pdo, 'puvod');
    $st = $pdo->prepare("SELECT * FROM objednavky WHERE id = :id AND {$pokIn}");
    $st->execute(['id' => $oid]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o) json_error('Účtenka nenalezena', 404);
    if ((float) $o['castka_celkem'] <= 0 || !empty($o['refund_of'])) json_error('Vratku nelze vracet', 400);
    if ($blk = pos_refund_blokace($pdo, $o)) json_error($blk, 409);   // 🐛 v3.0.644 — jen zaplacené doklady
    $lst = $pdo->prepare("SELECT id, vyrobek_nazev, jednotka, mnozstvi, cena_bez_dph, sazba_dph
                          FROM objednavky_polozky WHERE objednavka_id = :id");
    $lst->execute(['id' => $oid]);
    $lines = $lst->fetchAll(PDO::FETCH_ASSOC);
    $rf = $pdo->prepare("
        SELECT op.vraci_polozku_id AS pid, COALESCE(SUM(-op.mnozstvi), 0) AS qty
        FROM objednavky_polozky op JOIN objednavky vr ON vr.id = op.objednavka_id
        WHERE vr.refund_of = :oid AND op.vraci_polozku_id IS NOT NULL
        GROUP BY op.vraci_polozku_id");
    $rf->execute(['oid' => $oid]);
    $already = [];
    foreach ($rf->fetchAll(PDO::FETCH_ASSOC) as $r) $already[(int) $r['pid']] = (float) $r['qty'];
    $out = [];
    foreach ($lines as $l) {
        $id  = (int) $l['id'];
        $rem = (float) $l['mnozstvi'] - ($already[$id] ?? 0);
        $out[] = [
            'id' => $id, 'vyrobek_nazev' => $l['vyrobek_nazev'], 'jednotka' => $l['jednotka'],
            'mnozstvi' => (float) $l['mnozstvi'], 'cena_bez_dph' => (float) $l['cena_bez_dph'],
            'sazba_dph' => (float) $l['sazba_dph'],
            'jiz_vraceno' => round($already[$id] ?? 0, 3), 'zbyva' => round(max(0, $rem), 3),
        ];
    }
    // 💱 v3.0.643 — výměna dědí měnu a způsob platby originálu (nový prodej = stejná měna/metoda jako vratka)
    json_response(['uctenka' => $o['cislo'], 'castka_celkem' => (float) $o['castka_celkem'], 'polozky' => $out,
                   'mena' => $o['mena'] ?: 'CZK', 'pos_payment' => $o['pos_payment'] ?: 'hotove']);
}

// 🆕 v3.0.268 — VRATKY: refundace ZAPLACENÉ účtenky → záporná účtenka (VRA-…)
//   POST ?action=refund_order { objednavka_id, duvod?, polozky?:[{polozka_id,mnozstvi}] }
//   Vznikne zrcadlová objednávka se zápornými částkami + položkami (mnozstvi < 0),
//   stejný puvod/pos_payment → uzávěrka, dashboard i kanálové tržby ji odečtou
//   automaticky. Částečná = vybrané řádky/množství; více vratek dokud něco zbývá.
if ($method === 'POST' && $action === 'refund_order') {
    $d = json_input();
    $oid   = (int) ($d['objednavka_id'] ?? 0);
    $duvod = trim((string) ($d['duvod'] ?? ''));
    // POZN: GET ?action=refundovatelne (níže) vrací řádky účtenky + zbývá k vrácení (UI).
    // 🆕 v3.0.275 — částečná vratka: polozky:[{polozka_id, mnozstvi}]. Bez nich = plné vrácení zbytku.
    $reqPolozky = (isset($d['polozky']) && is_array($d['polozky']) && $d['polozky']) ? $d['polozky'] : null;
    if (!$oid) json_error('Chybí objednavka_id', 400);
    pos_require_approved_station($pdo, $d['station_token'] ?? '');   // 🐛 v3.0.644 — vratka = výdej peněz → jen schválené zařízení

    try { $pdo->exec("ALTER TABLE objednavky ADD COLUMN IF NOT EXISTS refund_of INT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE objednavky_polozky ADD COLUMN IF NOT EXISTS vraci_polozku_id INT NULL"); } catch (Throwable $e) {}

    $pokIn = pos_pokladni_sql($pdo, 'puvod');
    $st = $pdo->prepare("SELECT * FROM objednavky WHERE id = :id AND {$pokIn}");
    $st->execute(['id' => $oid]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o) json_error('Účtenka nenalezena', 404);
    if ((float) $o['castka_celkem'] <= 0 || !empty($o['refund_of'])) json_error('Vratku nelze vracet', 400);
    // 🐛 v3.0.644 — vratka jen u zaplaceného dokladu (ne nezaplacené vyzvednutí / rozvoz / zrušená objednávka)
    if ($blk = pos_refund_blokace($pdo, $o)) json_error($blk, 409);

    // 🆕 v3.0.278 — LHŮTA NA VRÁCENÍ: blokuj refundaci po uplynutí lhůty (override: vynutit).
    if (empty($d['vynutit']) && !empty($o['datum_objednani'])) {
        $lhuta = (int) ($pdo->query("SELECT hodnota FROM nastaveni WHERE klic='vratka_lhuta_dni' LIMIT 1")->fetchColumn() ?: 14);
        if ($lhuta > 0) {
            $dni = (int) floor((time() - strtotime($o['datum_objednani'])) / 86400);
            if ($dni > $lhuta) {
                json_error('Účtenka je ' . $dni . ' dní stará — lhůta na vrácení je ' . $lhuta . ' dní (vrátit šlo do ' . date('j.n.Y', strtotime($o['datum_objednani'] . " +{$lhuta} days")) . '). Pro vrácení i přesto pošli "vynutit": true.', 409);
            }
        }
    }

    // Původní řádky účtenky
    $lst = $pdo->prepare("SELECT id, vyrobek_id, vyrobek_nazev, jednotka, mnozstvi, cena_bez_dph, sazba_dph
                          FROM objednavky_polozky WHERE objednavka_id = :id");
    $lst->execute(['id' => $oid]);
    $origLines = $lst->fetchAll(PDO::FETCH_ASSOC);
    if (!$origLines) json_error('Účtenka nemá položky', 400);
    $origById = [];
    foreach ($origLines as $l) $origById[(int) $l['id']] = $l;

    // 🆕 v3.0.424 — SERIALIZUJ souběžné vratky téže účtenky: zamkni objednávku FOR UPDATE
    //   a čti „už vráceno" + validuj + zapiš v JEDNÉ transakci. Bez toho dva paralelní
    //   refund_order requesty oba přečtou stejné $already a oba projdou capem → vratka > prodej.
    $pdo->beginTransaction();
    $pdo->prepare("SELECT id FROM objednavky WHERE id = :id FOR UPDATE")->execute(['id' => $oid]);

    // Kolik z každého řádku už vráceno (napříč předchozími VRA- této účtenky)
    $rf = $pdo->prepare("
        SELECT op.vraci_polozku_id AS pid, COALESCE(SUM(-op.mnozstvi), 0) AS qty
        FROM objednavky_polozky op JOIN objednavky vr ON vr.id = op.objednavka_id
        WHERE vr.refund_of = :oid AND op.vraci_polozku_id IS NOT NULL
        GROUP BY op.vraci_polozku_id");
    $rf->execute(['oid' => $oid]);
    $already = [];
    foreach ($rf->fetchAll(PDO::FETCH_ASSOC) as $r) $already[(int) $r['pid']] = (float) $r['qty'];

    // Co vracet
    $want = [];
    if ($reqPolozky !== null) {
        foreach ($reqPolozky as $rp) {
            $pid = (int) ($rp['polozka_id'] ?? 0);
            $q   = (float) ($rp['mnozstvi'] ?? 0);
            if (!$pid || !isset($origById[$pid]) || $q <= 0) continue;
            $want[$pid] = ($want[$pid] ?? 0) + $q;
        }
        if (!$want) json_error('Nevybrány žádné platné položky k vrácení', 400);
    } else {
        foreach ($origLines as $l) {
            $rem = (float) $l['mnozstvi'] - ($already[(int) $l['id']] ?? 0);
            if ($rem > 0.0001) $want[(int) $l['id']] = $rem;
        }
    }

    // Validace proti zbytku + součty
    $refundLines = []; $bez = 0.0; $dph = 0.0;
    foreach ($want as $pid => $q) {
        $l   = $origById[$pid];
        $rem = (float) $l['mnozstvi'] - ($already[$pid] ?? 0);
        $nm  = $l['vyrobek_nazev'] ?: '?';
        if ($rem <= 0.0001) json_error('Položka „' . $nm . '" už byla celá vrácena', 409);
        if ($q - $rem > 0.0001) json_error('U „' . $nm . '" lze vrátit max ' . rtrim(rtrim(number_format($rem, 3, '.', ''), '0'), '.'), 400);
        $refundLines[] = ['orig' => $l, 'qty' => $q];
        $bez += $q * (float) $l['cena_bez_dph'];
        $dph += $q * (float) $l['cena_bez_dph'] * (float) $l['sazba_dph'] / 100;
    }
    if (!$refundLines) json_error('Účtenka už byla celá vrácena', 409);
    $bez = round($bez, 2); $dph = round($dph, 2); $cel = round($bez + $dph, 2);

    // transakce už běží (viz FOR UPDATE lock výše) — zápis vratky pod stejným zámkem
    try {
        $cislo = 'VRA-' . pos_next_doklad($pdo);
        $admin = aktualni_admin($pdo);
        $pdo->prepare("
            INSERT INTO objednavky (cislo, typ, odberatel_id, datum_objednani, datum_dodani,
                                    castka_bez_dph, castka_dph, castka_celkem, stav, puvod,
                                    pos_typ, pos_payment, pos_tip, pos_uzivatel, poznamka, refund_of, pokladna)
            VALUES (:c, :typ, :odb, NOW(), CURDATE(),
                    :bez, :dph, :cel, :stav, :puv,
                    :pt, :pp, 0, :u, :pozn, :ref, :pk)
        ")->execute([
            'c'   => $cislo, 'typ' => $o['typ'] ?: 'jednorazova', 'odb' => $o['odberatel_id'],
            'bez' => -$bez, 'dph' => -$dph, 'cel' => -$cel,
            'stav' => $o['stav'] ?: 'zaplaceno', 'puv' => $o['puvod'],
            'pt'  => $o['pos_typ'], 'pp' => $o['pos_payment'], 'u' => $admin['jmeno'],
            'pozn' => 'Vratka účtenky ' . $o['cislo'] . ($reqPolozky !== null ? ' (částečná)' : '') . ($duvod !== '' ? ' — důvod: ' . $duvod : ''),
            'ref' => $oid,
            'pk'  => $o['pokladna'] ?? null, // 🆕 vratka zdědí pokladnu původní účtenky → per-kasa uzávěrka nettuje refundy
        ]);
        $rid = (int) $pdo->lastInsertId();
        // 💱 v3.0.643 — vratka ve MĚNĚ A KURZU původní účtenky (dřív globální měna v okamžiku vratky)
        $mOrig = ['mena' => ($o['mena'] ?? '') ?: 'CZK', 'mena_kurz' => (float) (($o['mena_kurz'] ?? 0) ?: 1),
                  'mena_kurz_prodej' => isset($o['mena_kurz_prodej']) && $o['mena_kurz_prodej'] !== null ? (float) $o['mena_kurz_prodej'] : null,
                  'mena_zaklad' => ($o['mena_zaklad'] ?? '') ?: 'CZK'];
        mena_nastav_doklad($pdo, 'objednavky', $rid, $mOrig);
        $insP = $pdo->prepare("
            INSERT INTO objednavky_polozky (objednavka_id, vyrobek_id, vyrobek_nazev, jednotka, mnozstvi, cena_bez_dph, sazba_dph, vraci_polozku_id)
            VALUES (:o,:v,:n,:j,:m,:c,:s,:vp)");
        foreach ($refundLines as $rl) {
            $insP->execute([
                'o' => $rid, 'v' => $rl['orig']['vyrobek_id'], 'n' => $rl['orig']['vyrobek_nazev'],
                'j' => $rl['orig']['jednotka'] ?: 'ks', 'm' => -$rl['qty'],
                'c' => $rl['orig']['cena_bez_dph'], 's' => $rl['orig']['sazba_dph'], 'vp' => (int) $rl['orig']['id'],
            ]);
        }
        // 💱 částka vratky v měně dokladu: strop = zaplaceno − dřívější vratky; poslední (plná) vratka = přesně zbytek
        $cmV = mena_ulozit_castku($pdo, 'objednavky', $rid);
        $origCm = isset($o['castka_mena']) && $o['castka_mena'] !== null ? (float) $o['castka_mena'] : mena_doc_castka($pdo, 'objednavky', $oid)['celkem'];
        $pv = $pdo->prepare("SELECT COALESCE(SUM(-castka_mena), 0) FROM objednavky WHERE refund_of = :o AND id <> :r");
        $pv->execute(['o' => $oid, 'r' => $rid]);
        $zbyva = round($origCm - (float) $pv->fetchColumn(), 2);
        $vseVraceno = true;
        foreach ($origLines as $l) {
            $done = ($already[(int) $l['id']] ?? 0) + ($want[(int) $l['id']] ?? 0);
            if ((float) $l['mnozstvi'] - $done > 0.0001) { $vseVraceno = false; break; }
        }
        $cmNovy = $vseVraceno ? -$zbyva : -min(abs($cmV), max(0, $zbyva));
        if (abs($cmNovy - $cmV) > 0.0001) $pdo->prepare("UPDATE objednavky SET castka_mena = ? WHERE id = ?")->execute([round($cmNovy, 2), $rid]);
        pos_ledger_zapis($pdo, ['zdroj' => 'vratka', 'metoda' => pos_ledger_metoda((string) $o['pos_payment']), 'objednavka_id' => $rid,
                                'pokladna' => $o['pokladna'] ?? null, 'uzivatel' => $admin['jmeno'] ?? null, 'idem' => 'vratka:' . $rid],
                         $mOrig, round($cmNovy, 2), null);
        $pdo->commit();
        // 🆕 v3.0.395 — volitelný restock vrácených HOTOVÝCH výrobků na sklad (post-commit, soft-fail).
        $restocked = 0;
        if (!empty($d['vratit_na_sklad'])) {
            try {
                require_once __DIR__ . '/_sklad_lib.php';
                $rl = [];
                foreach ($refundLines as $x) if (!empty($x['orig']['vyrobek_id'])) $rl[] = ['vyrobek_id' => (int) $x['orig']['vyrobek_id'], 'mnozstvi' => $x['qty']];
                if ($rl) $restocked = stock_restock_products($pdo, $rl, 'vratka ' . $cislo . ' k ' . $o['cislo'], $admin['jmeno'] ?? 'POS');
            } catch (Throwable $e) { /* restock ne-fatal */ }
        }
        json_response(['ok' => true, 'id' => $rid, 'cislo' => $cislo,
                       'castka_celkem' => -$cel, 'mena' => $mOrig['mena'], 'castka_mena' => round($cmNovy, 2),
                       'puvodni' => $o['cislo'], 'restocked' => $restocked,
                       'castecna' => ($reqPolozky !== null), 'polozek' => count($refundLines)]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        json_error_safe('Vratku se nepodařilo vytvořit', $e, 500);
    }
}

// 🆕 v2.9.308 — GET ?action=quick_order_detail&id=X — detail jedné POS účtenky (modal)
// Vrací objednavku + polozky. LEFT JOIN odberatele aby fungovalo i pro POS quick orders
// bez zákazníka (puvod='pos', odberatel_id může být null nebo dummy).
// 🐛 v2.9.313 — security fix: přidáno AND o.puvod = 'pos' do WHERE — bez toho mohl POS-only
// user fetchnout libovolnou B2B objednávku iterací přes ?id=1,2,3 (privilege scope expansion).
if ($method === 'GET' && $action === 'quick_order_detail') {
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) json_error('Chybí ID', 400);
    try {
        $pokInO = pos_pokladni_sql($pdo, 'o.puvod'); // 🆕 v3.0.212 — detail jen pokladních kanálů
        $st = $pdo->prepare("
            SELECT o.id, o.cislo, o.datum_objednani, o.created_at, o.castka_celkem, o.castka_bez_dph, o.castka_dph,
                   o.stav, o.poznamka, o.puvod, o.pos_typ, o.pos_payment, o.pos_tip, o.pos_uzivatel,
                   o.odberatel_id, COALESCE(od.nazev, '—') AS odberatel_nazev
            FROM objednavky o
            LEFT JOIN odberatele od ON od.id = o.odberatel_id
            WHERE o.id = :id AND {$pokInO}
        ");
        $st->execute(['id' => $id]);
        $obj = $st->fetch(PDO::FETCH_ASSOC);
        if (!$obj) json_error('Účtenka nenalezena', 404);

        $p = $pdo->prepare("
            SELECT p.id, p.vyrobek_id,
                   COALESCE(NULLIF(p.vyrobek_nazev, ''), v.nazev, '?') AS vyrobek_nazev,
                   p.mnozstvi, COALESCE(p.jednotka, 'ks') AS jednotka,
                   p.cena_bez_dph, COALESCE(p.sazba_dph, 12) AS sazba_dph,
                   p.poznamka
            FROM objednavky_polozky p
            LEFT JOIN vyrobky v ON v.id = p.vyrobek_id
            WHERE p.objednavka_id = :id
            ORDER BY p.id ASC
        ");
        $p->execute(['id' => $id]);
        $obj['polozky'] = $p->fetchAll(PDO::FETCH_ASSOC);
        // 💱 v3.0.642 — měna dokladu shodně s PDF/seznamy/tištěnou účtenkou (+ řádky v měně dokladu ze serveru)
        try {
            require_once __DIR__ . '/_mena_lib.php';
            $tmp = [$obj]; mena_doc_pole($pdo, 'objednavky', $tmp); $obj = $tmp[0];
            if (($obj['doc_mena'] ?? 'CZK') !== 'CZK') {
                $mr = $pdo->prepare("SELECT mena, mena_kurz, mena_zaklad FROM objednavky WHERE id = ?");
                $mr->execute([$id]);
                $calc = mena_doklad_polozky(array_map(fn($p) => [(float) $p['mnozstvi'], (float) $p['cena_bez_dph'], (float) ($p['sazba_dph'] ?? 0)], $obj['polozky']),
                                            mena_doklad_ro($pdo, $mr->fetch(PDO::FETCH_ASSOC) ?: []));
                foreach ($obj['polozky'] as $i => &$p) { $p['doc_radek'] = round($calc['polozky'][$i]['zaklad'] + $calc['polozky'][$i]['dph'], 2); }
                unset($p);
            }
        } catch (Throwable $e) { /* bez měny dokladu → klient použije fmt() */ }

        // 🐛 v3.0.644 — UI ukáže Vrátit/Výměna jen u zaplacené účtenky (stejné pravidlo jako refund_order)
        try {
            $rq = $pdo->prepare("SELECT * FROM objednavky WHERE id = ?");
            $rq->execute([$id]);
            $ro = $rq->fetch(PDO::FETCH_ASSOC) ?: [];
            $obj['vratitelna'] = $ro && (float) ($ro['castka_celkem'] ?? 0) > 0 && empty($ro['refund_of']) && pos_refund_blokace($pdo, $ro) === null;
        } catch (Throwable $e) { $obj['vratitelna'] = (float) ($obj['castka_celkem'] ?? 0) > 0; }

        json_response($obj);
    } catch (Throwable $e) {
        json_error_safe('Chyba detailu účtenky', $e, 500);
    }
}

// 🆕 v2.9.303 — GET ?action=launcher_summary — pro POS Kasa hub stránku
// Vrací: souhrn dne (tržby, počet účtenek, hotově/karta split) + last 8 účtenek + TOP 8 prodaných položek
if ($method === 'GET' && $action === 'launcher_summary') {
    try {
        $date = $_GET['date'] ?? date('Y-m-d');
        $limit_orders = max(3, min(30, (int)($_GET['limit_orders'] ?? 8)));
        $limit_items  = max(3, min(30, (int)($_GET['limit_items']  ?? 8)));
        pos_backfill_sales($pdo, $date); // 🆕 v3.0.211 — dine-in paid účty → objednávky (do souhrnu)
        // 🚀 v2.9.314 — range scan (viz quick_history fix)
        $date_next = date('Y-m-d', strtotime($date . ' +1 day'));
        $pokIn  = pos_pokladni_sql($pdo);          // 🆕 v3.0.212
        $pokInO = pos_pokladni_sql($pdo, 'o.puvod');

        // Souhrn dne (kompaktní) — 🐛 v3.0.230: částky bez zrušených
        $sum = $pdo->prepare("
            SELECT
                COUNT(*) AS pocet,
                COALESCE(SUM(CASE WHEN stav <> 'zrusena' THEN castka_celkem ELSE 0 END), 0) AS trzby,
                COALESCE(SUM(CASE WHEN stav <> 'zrusena' THEN pos_tip ELSE 0 END), 0) AS tipy,
                COALESCE(SUM(CASE WHEN pos_payment='hotove' AND stav <> 'zrusena' THEN castka_celkem ELSE 0 END), 0) AS hotove,
                COALESCE(SUM(CASE WHEN pos_payment='karta'  AND stav <> 'zrusena' THEN castka_celkem ELSE 0 END), 0) AS karta
            FROM objednavky
            WHERE {$pokIn} AND datum_objednani >= :d AND datum_objednani < :d_next
        ");
        $sum->execute(['d' => $date, 'd_next' => $date_next]);
        $souhrn = $sum->fetch(PDO::FETCH_ASSOC) ?: [];

        // Posledních N účtenek
        $ord = $pdo->prepare("
            SELECT id, cislo, datum_objednani, castka_celkem, pos_typ, pos_payment, pos_uzivatel,
                   (SELECT COUNT(*) FROM objednavky_polozky p WHERE p.objednavka_id = o.id) AS pocet_polozek
            FROM objednavky o
            WHERE {$pokIn} AND datum_objednani >= :d AND datum_objednani < :d_next
            ORDER BY datum_objednani DESC
            LIMIT {$limit_orders}
        ");
        $ord->execute(['d' => $date, 'd_next' => $date_next]);
        $orders = $ord->fetchAll(PDO::FETCH_ASSOC);

        // TOP N prodaných položek (agregace dle vyrobek_nazev)
        $top = $pdo->prepare("
            SELECT p.vyrobek_nazev, COALESCE(p.vyrobek_id, 0) AS vyrobek_id,
                   SUM(p.mnozstvi) AS mnozstvi_sum,
                   SUM(p.mnozstvi * COALESCE(p.cena_bez_dph, 0) * (1 + COALESCE(p.sazba_dph, 0) / 100)) AS trzba_sum
            FROM objednavky_polozky p
            JOIN objednavky o ON o.id = p.objednavka_id
            WHERE {$pokInO} AND o.stav <> 'zrusena' AND o.datum_objednani >= :d AND o.datum_objednani < :d_next
              AND p.vyrobek_nazev IS NOT NULL
            GROUP BY p.vyrobek_nazev, p.vyrobek_id
            ORDER BY mnozstvi_sum DESC, trzba_sum DESC
            LIMIT {$limit_items}
        ");
        $top->execute(['d' => $date, 'd_next' => $date_next]);
        $top_items = $top->fetchAll(PDO::FETCH_ASSOC);

        json_response([
            'ok'        => true,
            'date'      => $date,
            'souhrn'    => $souhrn,
            'orders'    => $orders,
            'top_items' => $top_items,
        ]);
    } catch (Throwable $e) {
        json_error_safe('Chyba načtení dnešních prodejů', $e, 500);
    }
}

json_error('Neznámá akce: ' . $action, 404);
