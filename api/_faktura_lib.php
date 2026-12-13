<?php
/**
 * 🐛 v3.0.644 — sdílené pomocníky pro vystavování faktur (z objednávky / z DL / hromadně).
 *
 *   faktura_soucty_z_dl()          — hlavička faktury (bez DPH / DPH / celkem) ze SKUTEČNÝCH řádků DL,
 *                                    které faktura tiskne (dřív se brala castka_* z objednávky →
 *                                    po úpravě DL faktura účtovala nedodané zboží, rekapitulace DPH
 *                                    neseděla s řádky).
 *   faktura_ulozit_snapshot_odb()  — údaje odběratele platné ke dni vystavení (adresa/IČO/DIČ);
 *                                    PDF/ISDOC/účetní export je pak berou ze snapshotu, ne z aktuálního
 *                                    záznamu odběratele (vydaný daňový doklad se zpětně nemění).
 *   faktura_sql_dobropisy()        — SQL podvýraz: součet dobropisů k faktuře (záporné číslo, 0 = žádný)
 *                                    → saldo pohledávky = castka_celkem + dobropisy − castka_uhrazeno.
 */

if (!function_exists('faktura_soucty_z_dl')) {
    /**
     * Součty z položek dodacích listů — STEJNÝ výpočet jako admin_faktura_z_dl.php
     * (Σ mnozstvi×cena a Σ DPH po řádcích, zaokrouhleno až na konci).
     * Řádky čte zamykacím čtením (LOCK IN SHARE MODE), aby uvnitř transakce viděl poslední
     * potvrzený stav i po dřívějším čtení (REPEATABLE READ snapshot). Mimo transakci je zámek okamžitě uvolněn.
     * @return array{bez: float, dph: float, celkem: float}|null  null = DL nemají žádné položky
     */
    function faktura_soucty_z_dl(PDO $pdo, array $dlIds): ?array {
        $dlIds = array_values(array_unique(array_filter(array_map('intval', $dlIds))));
        if (!$dlIds) return null;
        $ph = implode(',', array_fill(0, count($dlIds), '?'));
        $st = $pdo->prepare("SELECT mnozstvi, cena_bez_dph, sazba_dph FROM dodaci_list_polozky
                             WHERE dodaci_list_id IN ($ph) LOCK IN SHARE MODE");
        $st->execute($dlIds);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return null;
        $bez = 0.0; $dph = 0.0;
        foreach ($rows as $p) {
            $b = (float) $p['cena_bez_dph'] * (float) $p['mnozstvi'];
            $bez += $b;
            $dph += $b * ((float) ($p['sazba_dph'] ?? 0) / 100);
        }
        $bez = round($bez, 2);
        $dph = round($dph, 2);
        return ['bez' => $bez, 'dph' => $dph, 'celkem' => round($bez + $dph, 2)];
    }
}

if (!function_exists('faktura_ulozit_snapshot_odb')) {
    /** Uloží na fakturu snapshot údajů odběratele (stav ke dni vystavení). Tichý no-op na staré DB bez sloupců. */
    function faktura_ulozit_snapshot_odb(PDO $pdo, int $faId): void {
        try {
            $pdo->prepare("
                UPDATE faktury f JOIN odberatele od ON od.id = f.odberatel_id
                SET f.odb_nazev_snapshot = od.nazev, f.odb_ico_snapshot = od.ico, f.odb_dic_snapshot = od.dic,
                    f.odb_ulice_snapshot = od.ulice, f.odb_mesto_snapshot = od.mesto, f.odb_psc_snapshot = od.psc
                WHERE f.id = :id
            ")->execute(['id' => $faId]);
        } catch (Throwable $e) {
            error_log('faktura_ulozit_snapshot_odb: ' . $e->getMessage());
        }
    }
}

if (!function_exists('faktura_sql_dobropisy')) {
    /** SQL: součet dobropisů (≤ 0) k faktuře s aliasem $a. Využívá index idx_puvodni_faktura. */
    function faktura_sql_dobropisy(string $a = 'f'): string {
        return "(SELECT COALESCE(SUM(dbx.castka_celkem), 0) FROM faktury dbx
                 WHERE dbx.puvodni_faktura_id = $a.id AND dbx.je_dobropis = 1)";
    }
}

if (!function_exists('faktura_pregenerovat_z_dl')) {
    /**
     * 🆕 v3.0.670 — „Přegenerovat fakturu": přepočte hlavičku faktury vystavené z DL podle AKTUÁLNÍCH
     * řádků jejích dodacích listů (stejné číslo, VS, data i odběratel). Jen když je v Nastavení → Doklady
     * zapnuté `dl_uprava_po_fakturaci` (volající to hlídá). Volat UVNITŘ transakce.
     *
     *  - Ruční faktura a dobropis se nepřegenerovávají (nemají DL jako zdroj řádků).
     *  - Vlastní řádky faktury (faktura_polozky — upravené položky / materializace) se zahodí, PDF pak
     *    tiskne živé řádky DL = shoda řádků a součtu. Výjimka: když na ně odkazuje dobropis (vraci_polozku_id),
     *    přegenerování odmítne (409) — smazáním by se rozbila vazba dobropisu a hlídání zbytku k vrácení.
     *  - Úhrady se nemění; stav (uhrazena / částečně / přeplatek) se dopočte živě z castka_uhrazeno,
     *    datum_uhrazeni se srovná se saldem po dobropisech.
     *
     * @return array{cislo: string, pred: float, po: float}
     * @throws RuntimeException (code 404/409) — obchodní důvod odmítnutí, text pro uživatele
     */
    function faktura_pregenerovat_z_dl(PDO $pdo, int $faId): array {
        $st = $pdo->prepare("SELECT id, cislo, rucni, je_dobropis, castka_celkem FROM faktury WHERE id = :id FOR UPDATE");
        $st->execute(['id' => $faId]);
        $fa = $st->fetch(PDO::FETCH_ASSOC);
        if (!$fa) throw new RuntimeException('Faktura nenalezena', 404);
        if ((int) $fa['je_dobropis'] === 1) throw new RuntimeException('Dobropis nelze přegenerovat', 409);
        if ((int) $fa['rucni'] === 1) throw new RuntimeException('Ruční faktura nemá dodací list jako zdroj — uprav ji přímo', 409);

        $d = $pdo->prepare("SELECT dodaci_list_id FROM faktury_dodaci_listy WHERE faktura_id = :id");
        $d->execute(['id' => $faId]);
        $dlIds = array_map('intval', $d->fetchAll(PDO::FETCH_COLUMN));
        if (!$dlIds) throw new RuntimeException('Faktura ' . $fa['cislo'] . ' nemá navázaný dodací list', 409);

        $s = faktura_soucty_z_dl($pdo, $dlIds);
        if ($s === null) throw new RuntimeException('Dodací listy faktury ' . $fa['cislo'] . ' nemají žádné položky', 409);

        // vlastní řádky faktury: odkazuje na ně dobropis? (sloupec vraci_polozku_id nemusí na staré DB existovat)
        $ref = 0;
        try {
            $r = $pdo->prepare("SELECT COUNT(*) FROM faktura_polozky fp JOIN faktury db ON db.id = fp.faktura_id
                                WHERE db.puvodni_faktura_id = :id AND db.je_dobropis = 1 AND fp.vraci_polozku_id IS NOT NULL");
            $r->execute(['id' => $faId]);
            $ref = (int) $r->fetchColumn();
        } catch (Throwable $e) { $ref = 0; }
        if ($ref > 0) {
            throw new RuntimeException('K faktuře ' . $fa['cislo'] . ' existuje dobropis na konkrétní řádky — přegenerování by rozbilo jeho vazbu. Rozdíl dorovnejte dalším dobropisem.', 409);
        }
        $pdo->prepare("DELETE FROM faktura_polozky WHERE faktura_id = :id")->execute(['id' => $faId]);

        $pdo->prepare("UPDATE faktury SET castka_bez_dph = :b, castka_dph = :d, castka_celkem = :c WHERE id = :id")
            ->execute(['b' => $s['bez'], 'd' => $s['dph'], 'c' => $s['celkem'], 'id' => $faId]);
        try { $pdo->prepare("UPDATE faktury SET obsah_upraveno = NOW() WHERE id = :id")->execute(['id' => $faId]); } catch (Throwable $e) {}

        if (!function_exists('mena_ulozit_castku')) require_once __DIR__ . '/_mena_lib.php';
        mena_ulozit_castku($pdo, 'faktury', $faId);

        // datum úhrady podle nového salda (celkem + dobropisy); bez poddotazu na tutéž tabulku (MySQL 1093)
        $dq = $pdo->prepare("SELECT COALESCE(SUM(castka_celkem), 0) FROM faktury WHERE puvodni_faktura_id = :id AND je_dobropis = 1");
        $dq->execute(['id' => $faId]);
        $dob = round((float) $dq->fetchColumn(), 2);
        $pdo->prepare("UPDATE faktury SET datum_uhrazeni = CASE
                WHEN castka_uhrazeno >= castka_celkem + CAST(:dob AS DECIMAL(12,2)) THEN COALESCE(datum_uhrazeni, CURDATE())
                ELSE NULL END
            WHERE id = :id")->execute(['id' => $faId, 'dob' => $dob]);

        return ['cislo' => (string) $fa['cislo'], 'pred' => round((float) $fa['castka_celkem'], 2), 'po' => $s['celkem']];
    }
}
