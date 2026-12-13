<?php
/**
 * 🆕 v3.0.671 — načtení dat dokladů (faktura, dodací list, objednávka) pro tisk i PDF přílohu.
 * Přesunuto beze změny logiky z faktura.php a dodaci_list.php, aby server-side PDF
 * (_doklad_pdf_lib.php → příloha e-mailu) četl PŘESNĚ stejná data jako tiskový náhled.
 * Vyžaduje config.php, _i18n.php, _mena_lib.php.
 */

if (!function_exists('nacti_fakturu')) {
function nacti_fakturu(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare("
        SELECT f.*, od.nazev AS odb_nazev_aktualni, od.ico AS odb_ico_aktualni,
               od.dic AS odb_dic_aktualni, od.ulice AS odb_ulice_aktualni,
               od.mesto AS odb_mesto_aktualni, od.psc AS odb_psc_aktualni
        FROM faktury f JOIN odberatele od ON od.id = f.odberatel_id WHERE f.id = :id
    ");
    $stmt->execute(['id' => $id]);
    $f = $stmt->fetch();
    if (!$f) return null;

    // 🐛 v3.0.644 — snapshot údajů odběratele (stav ke dni vystavení) má přednost u KAŽDÉ faktury,
    //   nejen u ruční: dřív automatická faktura (z objednávky/DL) tiskla AKTUÁLNÍ adresu/IČO/DIČ
    //   → po změně odběratele se vydaný daňový doklad zpětně měnil. Aktuální údaje jen jako
    //   fallback pro staré faktury bez snapshotu (per pole, stejně jako dodaci_list.php).
    $f['odb_nazev'] = ($f['odb_nazev_snapshot'] ?? '') ?: $f['odb_nazev_aktualni'];
    $f['ico']       = ($f['odb_ico_snapshot']   ?? '') ?: $f['odb_ico_aktualni'];
    $f['dic']       = ($f['odb_dic_snapshot']   ?? '') ?: $f['odb_dic_aktualni'];
    $f['ulice']     = ($f['odb_ulice_snapshot'] ?? '') ?: $f['odb_ulice_aktualni'];
    $f['mesto']     = ($f['odb_mesto_snapshot'] ?? '') ?: $f['odb_mesto_aktualni'];
    $f['psc']       = ($f['odb_psc_snapshot']   ?? '') ?: $f['odb_psc_aktualni'];

    // Položky - rozdílné zdroje pro ruční vs automatickou fakturu
    // 🐛 v3.0.644 — automatická faktura s VLASTNÍMI řádky (faktura_polozky: upravené položky faktury,
    //   materializované pro dobropis, synchronizované z objednávky) tiskne je — stejná kaskáda jako
    //   účetní export (_ucetni_lib) a ISDOC. Dřív PDF četlo dál řádky DL → po úpravě položek faktury
    //   PDF ukazovalo původní množství, ale „K úhradě" už novou částku.
    $stmt = $pdo->prepare("
        SELECT vyrobek_cislo, vyrobek_nazev, jednotka, mnozstvi,
               cena_bez_dph, sazba_dph, poznamka,
               NULL AS dl_cislo, NULL AS objednavka_cislo, NULL AS datum_dodani
        FROM faktura_polozky
        WHERE faktura_id = :id
        ORDER BY poradi, id
    ");
    $stmt->execute(['id' => $id]);
    $polozky = $stmt->fetchAll();
    if (!empty($f['rucni']) || $polozky) {
        // ruční faktura / vlastní řádky faktury — hotovo
    } else {
        $stmt = $pdo->prepare("
            SELECT dlp.*,
                   dl.cislo AS dl_cislo,
                   o.cislo AS objednavka_cislo,
                   o.datum_dodani
            FROM faktury_dodaci_listy fdl
            JOIN dodaci_listy dl ON dl.id = fdl.dodaci_list_id
            LEFT JOIN objednavky o ON o.id = dl.objednavka_id
            JOIN dodaci_list_polozky dlp ON dlp.dodaci_list_id = dl.id
            WHERE fdl.faktura_id = :id
            ORDER BY o.datum_dodani, dlp.vyrobek_nazev
        ");
        $stmt->execute(['id' => $id]);
        $polozky = $stmt->fetchAll();

        if (empty($polozky)) {
            error_log("faktura.php: DL nemá snapshot, fallback pro fakturu $id");
            $stmt = $pdo->prepare("
                SELECT p.cena_bez_dph, p.mnozstvi, p.sazba_dph, p.poznamka,
                       v.cislo AS vyrobek_cislo, v.nazev AS vyrobek_nazev,
                       j.kod AS jednotka,
                       o.cislo AS objednavka_cislo, o.datum_dodani
                FROM faktury_dodaci_listy fdl
                JOIN dodaci_listy dl ON dl.id = fdl.dodaci_list_id
                JOIN objednavky o ON o.id = dl.objednavka_id
                JOIN objednavky_polozky p ON p.objednavka_id = o.id
                JOIN vyrobky v ON v.id = p.vyrobek_id
                LEFT JOIN jednotky j ON j.id = v.jednotka_id
                WHERE fdl.faktura_id = :id ORDER BY o.datum_dodani, v.nazev
            ");
            $stmt->execute(['id' => $id]);
            $polozky = $stmt->fetchAll();
        }
    }

    $dph_rozpis = [];
    foreach ($polozky as $p) {
        $bez = $p['cena_bez_dph'] * $p['mnozstvi'];
        $sazba = (float) $p['sazba_dph'];
        $dph = $bez * $sazba / 100;
        if (!isset($dph_rozpis[$sazba])) $dph_rozpis[$sazba] = ['bez' => 0, 'dph' => 0];
        $dph_rozpis[$sazba]['bez'] += $bez;
        $dph_rozpis[$sazba]['dph'] += $dph;
    }
    // 🆕 v3.0.356 — zaokrouhli rozpis per sazba a haléřový zbytek vlož do sazby s největším
    // základem → Σ rozpisu sedí PŘESNĚ na hlavičkové castka_* (rozpis == „K úhradě") i u
    // vícesazbových faktur. Bez toho mohl Σ(zaokrouhlených sazeb) ≠ uložená castka_* o haléř
    // = vnitřně nekonzistentní daňový doklad.
    if ($dph_rozpis) {
        foreach ($dph_rozpis as $s => &$r) { $r['bez'] = round($r['bez'], 2); $r['dph'] = round($r['dph'], 2); }
        unset($r);
        $maxKey = null; $maxBez = -INF;
        foreach ($dph_rozpis as $s => $r) { if (abs($r['bez']) > $maxBez) { $maxBez = abs($r['bez']); $maxKey = $s; } }
        if ($maxKey !== null) {
            $resBez = round((float) $f['castka_bez_dph'], 2) - array_sum(array_column($dph_rozpis, 'bez'));
            $resDph = round((float) $f['castka_dph'], 2)    - array_sum(array_column($dph_rozpis, 'dph'));
            $dph_rozpis[$maxKey]['bez'] = round($dph_rozpis[$maxKey]['bez'] + $resBez, 2);
            $dph_rozpis[$maxKey]['dph'] = round($dph_rozpis[$maxKey]['dph'] + $resDph, 2);
        }
    }
    // 💱 v3.0.640 — měna dokladu (snapshot) + rozpis/celkem přepočtené do ní; v cizí měně i rozpis v Kč (§29 ZDPH)
    //   Cizí měna = „nativní" doklad v ní (cena/ks na centy, DPH po řádcích) → sedí s POHODOU/FlexiBee.
    $mena = mena_doklad($pdo, 'faktury', $f);
    $f['_mena'] = $mena['mena'];
    if ($mena['mena'] === 'CZK') {
        $rozpisDoc = $dph_rozpis; $rozpisCzk = [];
        $f['_celkem_doc'] = round((float) $f['castka_celkem'], 2);
    } else {
        $calc = mena_doklad_polozky(array_map(fn($p) => [$p['mnozstvi'], $p['cena_bez_dph'], $p['sazba_dph']], $polozky), $mena);
        foreach ($polozky as $i => $p) $polozky[$i]['_doc'] = $calc['polozky'][$i];
        $rozpisDoc = $calc['rozpis']; $rozpisCzk = $calc['rozpis_czk'];
        $f['_celkem_doc'] = $calc['celkem'];
    }
    $lang = doc_lang_resolve($pdo, (int) $f['odberatel_id'], $_GET['lang'] ?? null);
    return ['f' => $f, 'polozky' => $polozky, 'dph_rozpis' => $dph_rozpis, 'dph_rozpis_doc' => $rozpisDoc,
            'dph_rozpis_czk' => $rozpisCzk, 'mena' => $mena, 'lang' => $lang];
}
}

// 💸 v3.0.287 — QR Platba (SPD — český standard „QR Platba", spec SPAYD 1.0).
//   IBAN: 1) platby config (payment_methods_config_json → libovolný ucet_iban),
//         2) fallback z firma_banka (IBAN přímo nebo CZ účet [předčíslí-]číslo/kód → IBAN).
//   QR se renderuje client-side (qrcode.min.js) — faktura je vždy v prohlížeči (tisk/e-mail link).
if (!function_exists('faktura_cz_ucet_to_iban')) {
    function faktura_cz_ucet_to_iban(string $ucet): string {
        $compact = strtoupper(preg_replace('/\s+/', '', $ucet));
        if (preg_match('/^CZ\d{22}$/', $compact)) return $compact;           // už IBAN
        if (!preg_match('#^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$#', $compact, $m)) return '';
        $prefix = str_pad($m[1] ?? '', 6, '0', STR_PAD_LEFT);
        $number = str_pad($m[2], 10, '0', STR_PAD_LEFT);
        $bban   = $m[3] . $prefix . $number;                                  // 20 číslic: banka+předčíslí+číslo
        // IBAN kontrolní číslice: BBAN + "CZ00" (C=12,Z=35) → mod 97 → 98-mod
        $check = $bban . '123500';
        $mod = 0;
        for ($i = 0, $n = strlen($check); $i < $n; $i++) $mod = ($mod * 10 + (int) $check[$i]) % 97;
        return 'CZ' . str_pad((string) (98 - $mod), 2, '0', STR_PAD_LEFT) . $bban;
    }
    /** Sestaví SPD řetězec; vrátí '' pokud chybí IBAN nebo nekladná částka / dobropis. */
    function faktura_spd_string(array $f, PDO $pdo): string {
        if (!empty($f['je_dobropis'])) return '';                             // dobropis = vratka, ne platba
        $castka = round((float) ($f['_celkem_doc'] ?? $f['castka_celkem'] ?? 0), 2);   // 💱 v měně dokladu
        if ($castka <= 0) return '';
        // 💱 v3.0.643 — faktura v EUR → EUR účet (Nastavení → měna → EUR IBAN); bez něj QR NEVZNIKNE
        //   (dřív šla EUR částka na Kč účet). Jiné cizí měny QR nemají.
        $menaQr = strtoupper((string) ($f['_mena'] ?? 'CZK'));
        if ($menaQr !== 'CZK') {
            if ($menaQr !== 'EUR') return '';
            require_once __DIR__ . '/_mena_lib.php';
            $iban = mena_iban_eur($pdo);
            if ($iban === '') return '';
            goto spd_sestav;
        }
        // 1) IBAN z platby configu
        $iban = '';
        try {
            $raw = nastaveni_get($pdo, 'payment_methods_config_json', '');
            $cfg = $raw ? json_decode($raw, true) : null;
            if (is_array($cfg)) foreach ($cfg as $m) {
                if (!empty($m['ucet_iban'])) { $iban = faktura_cz_ucet_to_iban((string) $m['ucet_iban']); if ($iban) break; }
            }
        } catch (Throwable $e) { /* ignore */ }
        if ($iban === '') $iban = faktura_cz_ucet_to_iban(firma('banka', ''));  // 2) fallback z bankovního spojení
        if ($iban === '') return '';
        spd_sestav:
        $vs  = preg_replace('/\D/', '', (string) ($f['variabilni_symbol'] ?? ''));
        $am  = number_format($castka, 2, '.', '');
        // MSG: bez diakritiky a hvězdiček, max 60 znaků (SPAYD limit)
        $msg = _t('Faktura') . ' ' . ($f['cislo'] ?? '');
        $msg = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $msg) ?: $msg;
        $msg = mb_substr(str_replace('*', ' ', $msg), 0, 60);
        $spd = 'SPD*1.0*ACC:' . $iban . '*AM:' . $am . '*CC:' . preg_replace('/[^A-Z]/', '', strtoupper((string) ($f['_mena'] ?? 'CZK')));
        if ($vs !== '') $spd .= '*X-VS:' . $vs;
        $spd .= '*MSG:' . $msg;
        return $spd;
    }
}

if (!function_exists('nacti_dl_primo')) {
// =============================================================
// Helpery — načtení DL (single) podle dl_id NEBO objednávka_id
// =============================================================
/**
 * @param bool $jakoObjednavka 🆕 v3.0.671 — doklad „Objednávka" (e-mail typu obj): vždy řádky OBJEDNÁVKY
 *   (dřív se při existujícím DL ukázaly řádky prvního DL — u dílčích dodávek jen jejich část).
 */
function nacti_dl_z_objednavky(PDO $pdo, int $id, bool $jakoObjednavka = false): ?array {
    $stmt = $pdo->prepare("
        SELECT o.*, od.nazev AS odb_nazev, od.ico, od.dic,
               od.ulice AS odb_ulice, od.mesto AS odb_mesto, od.psc AS odb_psc,
               md.nazev AS misto_nazev, md.ulice AS misto_ulice,
               md.mesto AS misto_mesto, md.psc AS misto_psc,
               md.kontaktni_osoba AS misto_kontakt, md.telefon AS misto_tel,
               dl.id AS dl_id, dl.cislo AS dl_cislo, dl.datum_vystaveni AS dl_vystaveni
        FROM objednavky o
        JOIN odberatele od ON od.id = o.odberatel_id
        LEFT JOIN mista_dodani md ON md.id = o.misto_dodani_id
        LEFT JOIN dodaci_listy dl ON dl.objednavka_id = o.id
        WHERE o.id = :id
        ORDER BY dl.id
        LIMIT 1
    ");
    $stmt->execute(['id' => $id]);
    $o = $stmt->fetch();
    if (!$o) return null;

    if (!$jakoObjednavka && !empty($o['dl_id'])) {
        $stmt = $pdo->prepare("
            SELECT vyrobek_cislo, vyrobek_nazev, jednotka, mnozstvi, cena_bez_dph, sazba_dph
            FROM dodaci_list_polozky
            WHERE dodaci_list_id = :id
            ORDER BY vyrobek_nazev
        ");
        $stmt->execute(['id' => $o['dl_id']]);
        $polozky = $stmt->fetchAll();
        $cislo_dl = $o['dl_cislo'];
    } else {
        // 🆕 v3.0.274 — LEFT JOIN (dřív INNER) + COALESCE: volné řádky příplatků
        //   (doprava/poplatek, vyrobek_id=NULL) se MUSÍ objevit na náhledu DL i v Kč součtu.
        //   p.vyrobek_id → ks-count je sčítá jen u reálných produktů (ne u poplatků).
        $stmt = $pdo->prepare("
            SELECT p.vyrobek_id,
                   COALESCE(v.cislo, '') AS vyrobek_cislo,
                   COALESCE(v.nazev, p.vyrobek_nazev) AS vyrobek_nazev,
                   COALESCE(j.kod, p.jednotka) AS jednotka, p.mnozstvi, p.cena_bez_dph, p.sazba_dph
            FROM objednavky_polozky p
            LEFT JOIN vyrobky v ON v.id = p.vyrobek_id
            LEFT JOIN jednotky j ON j.id = v.jednotka_id
            WHERE p.objednavka_id = :id
            ORDER BY (p.vyrobek_id IS NULL), COALESCE(v.nazev, p.vyrobek_nazev)
        ");
        $stmt->execute(['id' => $id]);
        $polozky = $stmt->fetchAll();
        $cislo_dl = $jakoObjednavka ? (string) $o['cislo'] : 'DL-' . date('Y', strtotime($o['datum_dodani'])) . '-XXXX (' . _t_lang(doc_lang_resolve($pdo, (int) $o['odberatel_id'], $_GET['lang'] ?? null), 'náhled') . ')';
    }
    $mena = mena_doklad($pdo, 'objednavky', $o);   // 💱 DL k objednávce = měna objednávky
    return ['o' => $o, 'polozky' => $polozky, 'cislo_dl' => $cislo_dl, 'mena' => $mena,
            'lang' => doc_lang_resolve($pdo, (int) $o['odberatel_id'], $_GET['lang'] ?? null)];
}

function nacti_dl_primo(PDO $pdo, int $dl_id): ?array {
    $stmt = $pdo->prepare("
        SELECT dl.*,
               od.nazev AS odb_nazev, od.ico, od.dic,
               od.ulice AS odb_ulice, od.mesto AS odb_mesto, od.psc AS odb_psc,
               md.nazev AS misto_nazev, md.ulice AS misto_ulice,
               md.mesto AS misto_mesto, md.psc AS misto_psc,
               md.kontaktni_osoba AS misto_kontakt, md.telefon AS misto_tel,
               o.cislo AS objednavka_cislo
        FROM dodaci_listy dl
        JOIN odberatele od ON od.id = dl.odberatel_id
        LEFT JOIN mista_dodani md ON md.id = dl.misto_dodani_id
        LEFT JOIN objednavky o ON o.id = dl.objednavka_id
        WHERE dl.id = :id
    ");
    $stmt->execute(['id' => $dl_id]);
    $dl = $stmt->fetch();
    if (!$dl) return null;

    $stmt = $pdo->prepare("
        SELECT vyrobek_id, vyrobek_cislo, vyrobek_nazev, jednotka, mnozstvi, cena_bez_dph, sazba_dph
        FROM dodaci_list_polozky
        WHERE dodaci_list_id = :id
        ORDER BY id
    ");
    $stmt->execute(['id' => $dl_id]);
    $polozky = $stmt->fetchAll();

    $cislo_dl = $dl['cislo'];
    $o = [
        'cislo'        => $dl['objednavka_cislo'] ?? '',
        'datum_dodani' => $dl['datum_dodani'],
        'odb_nazev'    => $dl['odb_nazev_snapshot'] ?: $dl['odb_nazev'],
        'ico'          => $dl['odb_ico_snapshot']   ?: $dl['ico'],
        'dic'          => $dl['odb_dic_snapshot']   ?: $dl['dic'],
        'odb_ulice'    => $dl['odb_ulice_snapshot'] ?: $dl['odb_ulice'],
        'odb_mesto'    => $dl['odb_mesto_snapshot'] ?: $dl['odb_mesto'],
        'odb_psc'      => $dl['odb_psc_snapshot']   ?: $dl['odb_psc'],
        'misto_nazev'  => $dl['misto_nazev'],
        'misto_ulice'  => $dl['misto_ulice'],
        'misto_mesto'  => $dl['misto_mesto'],
        'misto_psc'    => $dl['misto_psc'],
        'misto_kontakt'=> $dl['misto_kontakt'],
        'misto_tel'    => $dl['misto_tel'],
        'poznamka'     => $dl['poznamka'] ?? null,
    ];
    // 💱 DL s objednávkou dědí její měnu, ruční DL má vlastní snapshot
    if (!empty($dl['objednavka_id'])) {
        $oq = $pdo->prepare("SELECT id, mena, mena_kurz, mena_zaklad FROM objednavky WHERE id = ?");
        $oq->execute([(int) $dl['objednavka_id']]);
        $mena = mena_doklad($pdo, 'objednavky', $oq->fetch() ?: ['id' => 0]);
    } else {
        $mena = mena_doklad($pdo, 'dodaci_listy', $dl);
    }
    return ['o' => $o, 'polozky' => $polozky, 'cislo_dl' => $cislo_dl, 'mena' => $mena,
            'lang' => doc_lang_resolve($pdo, (int) $dl['odberatel_id'], $_GET['lang'] ?? null)];
}

function pripravit_dl_render(array $data): array {
    $o = $data['o'];
    $polozky = $data['polozky'];
    $cislo_dl = $data['cislo_dl'];

    $datum = $o['datum_dodani'];   // formátuje šablona podle jazyka dokladu
    $misto = $o['misto_nazev']
        ? $o['misto_nazev'] . ', ' . trim($o['misto_ulice'] . ', ' . $o['misto_mesto'] . ' ' . $o['misto_psc'], ' ,')
        : trim($o['odb_ulice'] . ', ' . $o['odb_mesto'] . ' ' . $o['odb_psc'], ' ,');

    $celkem_ks = 0; $celkem_kc = 0;
    foreach ($polozky as $p) {
        // Příplatkové řádky (doprava/poplatek, vyrobek_id=NULL) se počítají do Kč, ne do „kusů"
        if (!array_key_exists('vyrobek_id', $p) || $p['vyrobek_id'] !== null) $celkem_ks += $p['mnozstvi'];
        $celkem_kc += $p['cena_bez_dph'] * $p['mnozstvi'];
    }
    return [
        'o' => $o, 'polozky' => $polozky, 'cislo_dl' => $cislo_dl,
        'datum' => $datum, 'misto' => $misto,
        'celkem_ks' => $celkem_ks, 'celkem_kc' => $celkem_kc,
        'mena' => $data['mena'], 'lang' => $data['lang'],
    ];
}
}
