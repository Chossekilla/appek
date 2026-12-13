<?php
/**
 * 🆕 v3.0.671 — doklady jako SKUTEČNÉ PDF (server-side, A4) pro přílohu e-mailu.
 *
 * Tiskové náhledy (faktura.php / dodaci_list.php) jsou HTML pro prohlížeč; do e-mailu ale patří
 * soubor. Data čte ze stejných funkcí jako náhled (_doklad_data_lib.php) → shodný obsah, jazyk
 * i měna dokladu. Kreslí tFPDF (UTF-8, vložené DejaVu → plná čeština), QR Platba vektorově.
 *
 *   doklad_pdf_faktura(PDO, int $faId)          → ['bytes' => string, 'nazev' => 'Faktura-FA-….pdf'] | null
 *   doklad_pdf_dodaci_list(PDO, int $dlId)      → … | null
 *   doklad_pdf_objednavka(PDO, int $objId)      → … | null
 *
 * Vyžaduje config.php, _i18n.php, _mena_lib.php, _doklad_data_lib.php.
 */

require_once __DIR__ . '/_lib/tfpdf/tFPDF.php';

if (!class_exists('AppekDokladPdf')) {
    class AppekDokladPdf extends tFPDF {
        public string $paticka = '';
        public function Footer(): void {
            $this->SetY(-11);
            $this->SetFont('DejaVu', '', 7.5);
            $this->SetTextColor(142, 142, 147);
            $this->Cell(0, 4, $this->paticka, 0, 0, 'L');
            $this->SetX(-40);
            $this->Cell(25, 4, $this->PageNo() . ' / {nb}', 0, 0, 'R');
        }
    }
}

/** Text pro PDF: bez emoji (DejaVu je nemá → prázdné čtverečky), bez řídicích znaků. */
function doklad_pdf_txt($s): string {
    $s = (string) $s;
    $s = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]/u', '', $s) ?? $s;
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? $s;
    return trim(preg_replace('/[ \t]{2,}/', ' ', $s) ?? $s);
}

/** Bezpečný název souboru přílohy (ASCII, bez lomítek). */
function doklad_pdf_nazev(string $druh, string $cislo): string {
    $c = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $druh . '-' . $cislo) ?: ($druh . '-' . $cislo);
    $c = preg_replace('/[^A-Za-z0-9._-]+/', '-', $c);
    return trim((string) $c, '-') . '.pdf';
}

/** Kolik řádků zabere text v buňce dané šířky (výška řádku tabulky). */
function doklad_pdf_radku(tFPDF $pdf, float $w, string $txt): int {
    $wmax = $w - 2 * $pdf->cMargin;
    $nl = 0;
    foreach (explode("\n", str_replace("\r", '', $txt)) as $odst) {
        $nl++;
        $l = 0.0;
        foreach (preg_split('/(\s+)/u', $odst, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $slovo) {
            $sw = $pdf->GetStringWidth($slovo);
            if ($l + $sw > $wmax && $l > 0) { $nl++; $l = trim($slovo) === '' ? 0 : $sw; }
            else $l += $sw;
            while ($l > $wmax) { $nl++; $l -= $wmax; }   // velmi dlouhé slovo bez mezer
        }
    }
    return max(1, $nl);
}

/** QR (SPAYD) jako matice '1'/'0'; [] když knihovna chybí nebo selže. */
function doklad_pdf_qr(string $spd): array {
    if ($spd === '') return [];
    $lib = __DIR__ . '/_lib/phpqrcode/qrlib.php';
    if (!is_file($lib)) return [];
    try {
        require_once $lib;
        $m = QRcode::text($spd, false, QR_ECLEVEL_M);
        return is_array($m) ? $m : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Lokální soubor loga (firma_logo_url je URL v rámci instalace) nebo null. */
function doklad_pdf_logo(PDO $pdo): ?string {
    if (nastaveni_get($pdo, 'firma_logo_na_dokladech', '1') !== '1') return null;
    $url = trim((string) nastaveni_get($pdo, 'firma_logo_url', ''));
    if ($url === '' || str_starts_with($url, 'data:')) return null;
    $path = (string) parse_url($url, PHP_URL_PATH);
    if ($path === '' || strpos($path, '..') !== false) return null;
    $root = dirname(__DIR__);
    $base = (string) parse_url(function_exists('app_public_base') ? (string) app_public_base() : '', PHP_URL_PATH);
    $kandidati = [$root . '/' . ltrim($path, '/')];
    if ($base !== '' && $base !== '/' && str_starts_with($path, rtrim($base, '/') . '/')) {
        $kandidati[] = $root . '/' . ltrim(substr($path, strlen(rtrim($base, '/'))), '/');
    }
    $kandidati[] = $root . '/uploads/' . basename($path);
    foreach ($kandidati as $k) {
        $real = realpath($k);
        if ($real && str_starts_with($real, $root . DIRECTORY_SEPARATOR) && preg_match('/\.(png|jpe?g)$/i', $real) && is_file($real)) return $real;
    }
    return null;
}

/** Nový dokument s fonty a okraji. */
function doklad_pdf_novy(string $titul): AppekDokladPdf {
    $pdf = new AppekDokladPdf('P', 'mm', 'A4');
    $pdf->SetTitle($titul, true);
    $pdf->SetCreator('APPEK', true);
    $pdf->AliasNbPages();
    $pdf->AddFont('DejaVu', '', 'DejaVuSans.ttf', true);
    $pdf->AddFont('DejaVu', 'B', 'DejaVuSans-Bold.ttf', true);
    $pdf->SetMargins(16, 15, 16);
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->paticka = doklad_pdf_txt($titul . ' · ' . firma('nazev', 'APPEK B2B'));
    $pdf->AddPage();
    return $pdf;
}

/** Hlavička: nadpis + číslo vlevo, logo vpravo; vrací Y pod linkou. */
function doklad_pdf_hlavicka(AppekDokladPdf $pdf, PDO $pdo, string $nadpis, string $cislo, string $podtitul = ''): float {
    $L = 16; $R = 16; $W = 210 - $L - $R;
    $y0 = 15;
    $logo = doklad_pdf_logo($pdo);
    if ($logo) {
        try { $pdf->Image($logo, 210 - $R - 50, $y0, 0, 16); } catch (Throwable $e) { /* poškozené logo = bez loga */ }
    }
    $pdf->SetXY($L, $y0);
    $pdf->SetTextColor(29, 29, 31);
    $pdf->SetFont('DejaVu', 'B', 20);
    $pdf->MultiCell($W - 56, 9, doklad_pdf_txt($nadpis), 0, 'L');
    $pdf->SetX($L);
    $pdf->SetFont('DejaVu', '', 11);
    $pdf->SetTextColor(90, 90, 95);
    $pdf->Cell($W - 56, 6, doklad_pdf_txt(_t('č.') . ' ' . $cislo), 0, 1);
    if ($podtitul !== '') {
        $pdf->SetX($L);
        $pdf->SetFont('DejaVu', '', 9);
        $pdf->Cell($W - 56, 5, doklad_pdf_txt($podtitul), 0, 1);
    }
    $y = max($pdf->GetY(), $y0 + ($logo ? 18 : 0)) + 3;
    $pdf->SetDrawColor(29, 29, 31);
    $pdf->SetLineWidth(0.5);
    $pdf->Line($L, $y, 210 - $R, $y);
    return $y + 6;
}

/** Sloupce stran (Dodavatel / Odběratel / Místo dodání); vrací Y pod nimi. */
function doklad_pdf_strany(AppekDokladPdf $pdf, float $y, array $sloupce): float {
    $L = 16; $W = 178; $gap = 10; $colW = count($sloupce) > 1 ? ($W - $gap) / 2 : $W;
    $maxY = $y;
    foreach (array_values($sloupce) as $i => [$label, $nazev, $radky]) {
        $x = $L + $i * ($colW + $gap);
        $pdf->SetXY($x, $y);
        $pdf->SetFont('DejaVu', 'B', 7.5);
        $pdf->SetTextColor(142, 142, 147);
        $pdf->Cell($colW, 4, mb_strtoupper(doklad_pdf_txt($label)), 0, 2);
        $pdf->SetX($x);
        if ($nazev !== '') {
            $pdf->SetFont('DejaVu', 'B', 11);
            $pdf->SetTextColor(29, 29, 31);
            $pdf->MultiCell($colW, 5.2, doklad_pdf_txt($nazev), 0, 'L');
        }
        $pdf->SetFont('DejaVu', '', 9.5);
        $pdf->SetTextColor(58, 58, 60);
        foreach ($radky as $r) {
            $r = doklad_pdf_txt($r);
            if ($r === '') continue;
            $pdf->SetX($x);
            $pdf->MultiCell($colW, 4.8, $r, 0, 'L');
        }
        $maxY = max($maxY, $pdf->GetY());
    }
    return $maxY + 6;
}

/** Řádek údajů (popisek nad hodnotou) v rámečku; vrací Y pod ním. */
function doklad_pdf_udaje(AppekDokladPdf $pdf, float $y, array $udaje, int $naRadek = 3): float {
    $L = 16; $W = 178; $cellW = $W / $naRadek; $rowH = 11;
    $rows = (int) ceil(count($udaje) / $naRadek);
    $h = $rows * $rowH + 4;
    $pdf->SetFillColor(247, 247, 249);
    $pdf->SetDrawColor(229, 229, 231);
    $pdf->SetLineWidth(0.2);
    $pdf->Rect($L, $y, $W, $h, 'DF');
    foreach (array_values($udaje) as $i => [$lbl, $val]) {
        $cx = $L + ($i % $naRadek) * $cellW + 4;
        $cy = $y + 2.5 + intdiv($i, $naRadek) * $rowH;
        $pdf->SetXY($cx, $cy);
        $pdf->SetFont('DejaVu', 'B', 7);
        $pdf->SetTextColor(142, 142, 147);
        $pdf->Cell($cellW - 6, 4, mb_strtoupper(doklad_pdf_txt($lbl)), 0, 2);
        $pdf->SetFont('DejaVu', 'B', 10);
        $pdf->SetTextColor(29, 29, 31);
        $v = doklad_pdf_txt($val);
        while ($v !== '' && $pdf->GetStringWidth($v) > $cellW - 6) $v = mb_substr($v, 0, -1);
        $pdf->Cell($cellW - 6, 5.5, $v === '' ? '—' : $v, 0, 0);
    }
    return $y + $h + 6;
}

/**
 * Tabulka položek. $sloupce = [[hlavička, šířka (0 = popis, zalamuje se), 'L'|'R', tučně?], …],
 * $radky = [[buňky…], …]; buňka popisu je ['text', 'podtext'].
 */
function doklad_pdf_tabulka(AppekDokladPdf $pdf, float $y, array $sloupce, array $radky): float {
    $L = 16; $W = 178;
    $flexIdx = null; $pevne = 0.0;
    foreach ($sloupce as $i => $s) { if ($s[1] === 0) $flexIdx = $i; else $pevne += $s[1]; }
    if ($flexIdx !== null) $sloupce[$flexIdx][1] = $W - $pevne;

    $hlavicka = function (float $yy) use ($pdf, $sloupce, $L): float {
        $pdf->SetXY($L, $yy);
        $pdf->SetFont('DejaVu', 'B', 7.5);
        $pdf->SetTextColor(142, 142, 147);
        $pdf->SetDrawColor(29, 29, 31);
        $pdf->SetLineWidth(0.3);
        foreach ($sloupce as $s) $pdf->Cell($s[1], 7, mb_strtoupper(doklad_pdf_txt($s[0])), 0, 0, $s[2]);
        $pdf->Line($L, $yy + 7, $L + 178, $yy + 7);
        $pdf->SetDrawColor(229, 229, 231);
        $pdf->SetLineWidth(0.2);
        return $yy + 7;
    };
    $y = $hlavicka($y);
    foreach ($radky as $r) {
        $popis = ''; $pod = '';
        if ($flexIdx !== null) {
            $c = $r[$flexIdx];
            [$popis, $pod] = is_array($c) ? [doklad_pdf_txt($c[0]), doklad_pdf_txt($c[1] ?? '')] : [doklad_pdf_txt($c), ''];
        }
        $wFlex = $flexIdx !== null ? $sloupce[$flexIdx][1] : 0;
        $pdf->SetFont('DejaVu', 'B', 9);
        $n1 = $popis !== '' ? doklad_pdf_radku($pdf, $wFlex, $popis) : 1;
        $pdf->SetFont('DejaVu', '', 7.5);
        $n2 = $pod !== '' ? doklad_pdf_radku($pdf, $wFlex, $pod) : 0;
        $rh = max(7.0, $n1 * 4.6 + $n2 * 3.8 + 2.6);
        if ($y + $rh > 297 - 18) { $pdf->AddPage(); $y = $hlavicka(15); }
        $x = $L;
        foreach ($sloupce as $i => $s) {
            if ($i === $flexIdx) {
                $pdf->SetXY($x, $y + 1.3);
                $pdf->SetFont('DejaVu', 'B', 9);
                $pdf->SetTextColor(29, 29, 31);
                $pdf->MultiCell($s[1], 4.6, $popis, 0, 'L');
                if ($pod !== '') {
                    $pdf->SetX($x);
                    $pdf->SetFont('DejaVu', '', 7.5);
                    $pdf->SetTextColor(120, 120, 125);
                    $pdf->MultiCell($s[1], 3.8, $pod, 0, 'L');
                }
            } else {
                $pdf->SetXY($x, $y);
                $tuc = !empty($s[3]);
                $kod = ($i === 0 && $s[2] === 'L');           // kód produktu: menší a oříznutý, ať nenaráží na název
                $pdf->SetFont('DejaVu', $tuc ? 'B' : '', $kod ? 7.5 : 9);
                if ($tuc) $pdf->SetTextColor(29, 29, 31); else $pdf->SetTextColor($kod ? 110 : 58, $kod ? 110 : 58, $kod ? 115 : 60);
                $txt = doklad_pdf_txt($r[$i]);
                while ($kod && $txt !== '' && $pdf->GetStringWidth($txt) > $s[1] - 3) $txt = mb_substr($txt, 0, -1);
                $pdf->Cell($s[1], $kod ? 7 : $rh, $txt, 0, 0, $s[2]);
            }
            $x += $s[1];
        }
        $y += $rh;
        $pdf->Line($L, $y, $L + $W, $y);
    }
    return $y + 5;
}

/** Patička dokladu: kontakty + vlastní text firmy. */
function doklad_pdf_kontakty(AppekDokladPdf $pdf, float $y): void {
    $L = 16; $W = 178;
    $kont = array_values(array_filter([
        firma('telefon', '') !== '' ? _t('Telefon') . ': ' . firma('telefon', '') : '',
        firma('email', '') !== '' ? _t('E-mail') . ': ' . firma('email', '') : '',
        firma('web', '') !== '' ? _t('Web') . ': ' . firma('web', '') : '',
    ]));
    $pati = doklad_pdf_txt(firma('paticka_dokladu', ''));
    if (!$kont && $pati === '') return;
    if ($y > 297 - 34) { $pdf->AddPage(); $y = 15; }
    $pdf->SetDrawColor(229, 229, 231);
    $pdf->Line($L, $y, $L + $W, $y);
    $pdf->SetXY($L, $y + 2.5);
    $pdf->SetFont('DejaVu', '', 8.5);
    $pdf->SetTextColor(90, 90, 95);
    if ($kont) $pdf->MultiCell($W, 4.4, doklad_pdf_txt(implode('   ·   ', $kont)), 0, 'L');
    if ($pati !== '') { $pdf->SetX($L); $pdf->MultiCell($W, 4.4, $pati, 0, 'L'); }
}

function doklad_pdf_firma_radky(): array {
    return [
        firma('ulice'),
        trim(firma('psc') . ' ' . firma('mesto')),
        firma('ico') !== '' ? _t('IČO') . ': ' . firma('ico') : '',
        firma('dic') !== '' ? _t('DIČ') . ': ' . firma('dic') : '',
    ];
}

// ═══════════════════════════════ FAKTURA ═══════════════════════════════
function doklad_pdf_faktura(PDO $pdo, int $faId): ?array {
    $fr = nacti_fakturu($pdo, $faId);
    if (!$fr) return null;
    $f = $fr['f']; $polozky = $fr['polozky']; $mena = $fr['mena'];
    $predLang = doc_lang();
    doc_lang_set($fr['lang']);
    doc_mena_set($mena);
    try {
        $jeDobropis = !empty($f['je_dobropis']);
        $nadpis = _t($jeDobropis ? 'Opravný daňový doklad (dobropis)' : 'Faktura');
        $podtitul = '';
        if ($jeDobropis && !empty($f['puvodni_faktura_id'])) {
            $q = $pdo->prepare("SELECT cislo FROM faktury WHERE id = ?");
            $q->execute([(int) $f['puvodni_faktura_id']]);
            $pc = (string) $q->fetchColumn();
            if ($pc !== '') $podtitul = _t('k faktuře') . ' ' . $pc;
        }
        $pdf = doklad_pdf_novy($nadpis . ' ' . $f['cislo']);
        $y = doklad_pdf_hlavicka($pdf, $pdo, $nadpis, (string) $f['cislo'], $podtitul);
        $y = doklad_pdf_strany($pdf, $y, [
            [_t('Dodavatel'), firma('nazev', 'APPEK B2B'), doklad_pdf_firma_radky()],
            [_t('Odběratel'), (string) $f['odb_nazev'], [
                (string) $f['ulice'], trim($f['psc'] . ' ' . $f['mesto']),
                $f['ico'] ? _t('IČO') . ': ' . $f['ico'] : '', $f['dic'] ? _t('DIČ') . ': ' . $f['dic'] : '',
            ]],
        ]);
        $y = doklad_pdf_udaje($pdf, $y, [
            [_t('Datum vystavení'), _fmt_date_loc($f['datum_vystaveni'])],
            [_t('Datum splatnosti'), _fmt_date_loc($f['datum_splatnosti'])],
            [_t('Datum zd. plnění'), _fmt_date_loc($f['datum_dph'] ?? '')],
            [_t('Bankovní spojení'), firma('banka', '—')],
            [_t('Variabilní symbol'), (string) ($f['variabilni_symbol'] ?? '')],
            [_t('Forma úhrady'), _t('Bankovní převod')],
        ]);

        $radky = [];
        foreach ($polozky as $p) {
            $bez = (float) $p['cena_bez_dph'] * (float) $p['mnozstvi'];
            $sazba = (float) $p['sazba_dph'];
            $pod = !empty($p['datum_dodani']) ? _t('DL z') . ' ' . _fmt_date_loc($p['datum_dodani']) : '';
            if (!empty($p['poznamka'])) $pod = trim($pod . ($pod !== '' ? ' · ' : '') . $p['poznamka']);
            $radky[] = [
                (string) ($p['vyrobek_cislo'] ?? ''),
                [(string) $p['vyrobek_nazev'], $pod],
                _fmt_qty_loc($p['mnozstvi']) . ' ' . _unit_loc($p['jednotka'] ?? 'ks'),
                isset($p['_doc']) ? doc_money_raw($p['_doc']['cena']) : doc_money($p['cena_bez_dph']),
                number_format($sazba, 0) . ' %',
                isset($p['_doc']) ? doc_money_raw($p['_doc']['zaklad'] + $p['_doc']['dph']) : doc_money($bez + $bez * $sazba / 100),
            ];
        }
        $y = doklad_pdf_tabulka($pdf, $y, [
            [_t('Kód'), 20, 'L'], [_t('Položka'), 0, 'L'], [_t('Množství'), 24, 'R'],
            [_t('Cena'), 26, 'R'], [_t('DPH'), 14, 'R'], [_t('Celkem s DPH'), 30, 'R', true],
        ], $radky);

        // ── Rekapitulace DPH (vlevo) + K úhradě a QR (vpravo) ──
        $rozpis = $fr['dph_rozpis_doc']; $rozpisCzk = $fr['dph_rozpis_czk'];
        $qr = doklad_pdf_qr(faktura_spd_string($f, $pdo));
        $potreba = 14 + 6 * count($rozpis) + ($rozpisCzk ? 12 + 6 * count($rozpisCzk) : 0);
        $potreba = max($potreba, $qr ? 64 : 26);
        if ($y + $potreba > 297 - 18) { $pdf->AddPage(); $y = 15; }
        $L = 16; $y0 = $y;
        $tw = [16, 26, 22, 28];
        $radekDph = function (float $yy, string $s, string $a, string $b, string $c) use ($pdf, $L, $tw) {
            $pdf->SetXY($L, $yy);
            $pdf->Cell($tw[0], 6, $s, 'B', 0, 'L');
            $pdf->Cell($tw[1], 6, $a, 'B', 0, 'R');
            $pdf->Cell($tw[2], 6, $b, 'B', 0, 'R');
            $pdf->Cell($tw[3], 6, $c, 'B', 0, 'R');
        };
        $pdf->SetFont('DejaVu', 'B', 7.5);
        $pdf->SetTextColor(142, 142, 147);
        $pdf->SetDrawColor(229, 229, 231);
        $radekDph($y, mb_strtoupper(_t('Sazba')), mb_strtoupper(_t('Bez DPH')), mb_strtoupper(_t('DPH')), mb_strtoupper(_t('Celkem')));
        $y += 6;
        $pdf->SetFont('DejaVu', '', 8.5);
        $pdf->SetTextColor(58, 58, 60);
        foreach ($rozpis as $sazba => $r) {
            $radekDph($y, number_format((float) $sazba, 0) . ' %', doc_money_raw($r['bez']), doc_money_raw($r['dph']), doc_money_raw($r['bez'] + $r['dph']));
            $y += 6;
        }
        if ($rozpisCzk) {
            $y += 3;
            $pdf->SetXY($L, $y);
            $pdf->SetFont('DejaVu', 'B', 7.5);
            $pdf->SetTextColor(136, 85, 85);
            $pdf->Cell(array_sum($tw), 5, doklad_pdf_txt(_t('Rekapitulace DPH v Kč') . ' · ' . _t('kurz') . ' ' . _fmt_num_loc($mena['mena_kurz'], 3) . ' CZK/' . $mena['mena']), 0, 0);
            $y += 5;
            $pdf->SetFont('DejaVu', '', 8.5);
            $pdf->SetTextColor(58, 58, 60);
            foreach ($rozpisCzk as $sazba => $r) {
                $radekDph($y, number_format((float) $sazba, 0) . ' %', _fmt_money_loc($r['bez']), _fmt_money_loc($r['dph']), _fmt_money_loc($r['bez'] + $r['dph']));
                $y += 6;
            }
        }
        // K úhradě
        $bw = 74; $bx = $L + 178 - $bw;
        $pdf->SetFillColor(250, 247, 241);
        $pdf->SetDrawColor(235, 223, 201);
        $pdf->Rect($bx, $y0, $bw, 20, 'DF');
        $pdf->SetXY($bx + 4, $y0 + 2.5);
        $pdf->SetFont('DejaVu', 'B', 8);
        $pdf->SetTextColor(136, 85, 85);
        $pdf->Cell($bw - 8, 4, mb_strtoupper(doklad_pdf_txt(_t('K úhradě'))), 0, 2, 'R');
        $pdf->SetFont('DejaVu', 'B', 15);
        $pdf->SetTextColor(29, 29, 31);
        $pdf->Cell($bw - 8, 9, doklad_pdf_txt(doc_money_raw($f['_celkem_doc'])), 0, 2, 'R');
        $yR = $y0 + 20;
        if ($qr) {
            $qn = count($qr); $qmm = 34; $mod = $qmm / $qn;
            $qx = $bx + $bw - $qmm - 2; $qy = $yR + 4;
            $pdf->SetFillColor(0, 0, 0);
            for ($ri = 0; $ri < $qn; $ri++) {
                $row = $qr[$ri];
                for ($ci = 0, $cc = strlen($row); $ci < $cc; $ci++) {
                    if ($row[$ci] === '1') $pdf->Rect($qx + $ci * $mod, $qy + $ri * $mod, $mod, $mod, 'F');
                }
            }
            $pdf->SetXY($bx, $qy + $qmm + 1);
            $pdf->SetFont('DejaVu', 'B', 7.5);
            $pdf->SetTextColor(136, 85, 85);
            $pdf->Cell($bw - 2, 4, doklad_pdf_txt(_t('QR Platba')), 0, 0, 'R');
            $yR = $qy + $qmm + 6;
        }
        doklad_pdf_kontakty($pdf, max($y, $yR) + 8);
        return ['bytes' => $pdf->Output('', 'S'), 'nazev' => doklad_pdf_nazev($jeDobropis ? 'Dobropis' : 'Faktura', (string) $f['cislo'])];
    } finally {
        doc_lang_set($predLang);
    }
}

// ═══════════════════════ DODACÍ LIST / OBJEDNÁVKA ═══════════════════════
function doklad_pdf_dl_render(PDO $pdo, array $d, bool $jakoObjednavka): array {
    $r = pripravit_dl_render($d);
    $o = $r['o'];
    $predLang = doc_lang();
    doc_lang_set($r['lang']);
    doc_mena_set($r['mena']);
    try {
        $nadpis = _t($jakoObjednavka ? 'Objednávka' : 'Dodací list');
        $cislo = $jakoObjednavka ? (string) ($o['cislo'] ?: $r['cislo_dl']) : (string) $r['cislo_dl'];
        $pdf = doklad_pdf_novy($nadpis . ' ' . $cislo);
        $y = doklad_pdf_hlavicka($pdf, $pdo, $nadpis, $cislo);
        $mistoRadky = [(string) $r['misto']];
        if (!empty($o['misto_kontakt'])) $mistoRadky[] = _t('Kontakt') . ': ' . $o['misto_kontakt'] . (!empty($o['misto_tel']) ? ', ' . _t('tel.') . ' ' . $o['misto_tel'] : '');
        $y = doklad_pdf_strany($pdf, $y, [
            [_t('Dodavatel'), firma('nazev', 'APPEK B2B'), doklad_pdf_firma_radky()],
            [_t('Odběratel'), (string) $o['odb_nazev'], [
                (string) $o['odb_ulice'], trim($o['odb_psc'] . ' ' . $o['odb_mesto']),
                $o['ico'] ? _t('IČO') . ': ' . $o['ico'] : '', $o['dic'] ? _t('DIČ') . ': ' . $o['dic'] : '',
            ]],
        ]);
        $y = doklad_pdf_udaje($pdf, $y, [
            [_t('Datum dodání'), _fmt_date_loc($r['datum'])],
            [_t('Č. objednávky'), (string) ($o['cislo'] ?? '')],
            [_t('Počet kusů'), _fmt_qty_loc($r['celkem_ks']) . ' ' . _unit_loc('ks')],
        ]);
        if (trim(implode('', $mistoRadky)) !== '') $y = doklad_pdf_strany($pdf, $y - 2, [[_t('Místo dodání'), '', $mistoRadky]]);
        $mDl = doc_mena();
        $calc = $mDl['mena'] !== 'CZK'
            ? mena_doklad_polozky(array_map(fn($p) => [$p['mnozstvi'], $p['cena_bez_dph'], $p['sazba_dph'] ?? 0], $r['polozky']), $mDl) : null;
        $radky = [];
        foreach ($r['polozky'] as $i => $p) {
            $radky[] = [
                (string) ($p['vyrobek_cislo'] ?? ''),
                [(string) $p['vyrobek_nazev'], ''],
                _fmt_qty_loc($p['mnozstvi']) . ' ' . _unit_loc($p['jednotka'] ?? 'ks'),
                $calc ? doc_money_raw($calc['polozky'][$i]['cena']) : doc_money($p['cena_bez_dph']),
                $calc ? doc_money_raw($calc['polozky'][$i]['zaklad']) : doc_money((float) $p['cena_bez_dph'] * (float) $p['mnozstvi']),
            ];
        }
        $y = doklad_pdf_tabulka($pdf, $y, [
            [_t('Kód'), 22, 'L'], [_t('Výrobek'), 0, 'L'], [_t('Množství'), 26, 'R'],
            [_t('Cena/ks'), 28, 'R'], [_t('Celkem'), 32, 'R', true],
        ], $radky);
        if ($y + 30 > 297 - 18) { $pdf->AddPage(); $y = 15; }
        $pdf->SetXY(16 + 178 - 90, $y);
        $pdf->SetFont('DejaVu', 'B', 11);
        $pdf->SetTextColor(29, 29, 31);
        $pdf->Cell(45, 7, doklad_pdf_txt(_t('Celkem bez DPH')), 0, 0, 'L');
        $pdf->Cell(45, 7, doklad_pdf_txt($calc ? doc_money_raw($calc['bez']) : doc_money($r['celkem_kc'])), 0, 1, 'R');
        $y += 12;
        // interní metadata pokladny (POS-META: {...}) nepatří zákazníkovi
        $pozn = trim(implode("\n", array_filter(array_map('trim', explode("\n", (string) preg_replace('/^POS-META:.*$/m', '', (string) ($o['poznamka'] ?? '')))), 'strlen')));
        if ($pozn !== '') {
            $pdf->SetXY(16, $y);
            $pdf->SetFont('DejaVu', 'B', 8.5);
            $pdf->SetTextColor(90, 90, 95);
            $pdf->Cell(0, 5, doklad_pdf_txt(_t('Poznámka')), 0, 2);
            $pdf->SetFont('DejaVu', '', 9);
            $pdf->SetTextColor(58, 58, 60);
            $pdf->MultiCell(178, 4.6, doklad_pdf_txt($pozn), 0, 'L');
            $y = $pdf->GetY() + 6;
        }
        // podpisy
        if ($y + 26 > 297 - 18) { $pdf->AddPage(); $y = 15; }
        $y += 14;
        $pdf->SetDrawColor(58, 58, 60);
        $pdf->SetLineWidth(0.2);
        $pdf->SetFont('DejaVu', '', 8);
        $pdf->SetTextColor(90, 90, 95);
        foreach ([[16, _t('Vystavil (dodavatel)')], [16 + 98, _t($jakoObjednavka ? 'Objednatel (odběratel)' : 'Převzal (odběratel)')]] as [$sx, $lbl]) {
            $pdf->Line($sx, $y, $sx + 80, $y);
            $pdf->SetXY($sx, $y + 1);
            $pdf->Cell(80, 4, doklad_pdf_txt($lbl), 0, 0, 'C');
        }
        doklad_pdf_kontakty($pdf, $y + 12);
        return ['bytes' => $pdf->Output('', 'S'), 'nazev' => doklad_pdf_nazev($jakoObjednavka ? 'Objednavka' : 'Dodaci-list', $cislo)];
    } finally {
        doc_lang_set($predLang);
    }
}

function doklad_pdf_dodaci_list(PDO $pdo, int $dlId): ?array {
    $d = nacti_dl_primo($pdo, $dlId);
    return $d ? doklad_pdf_dl_render($pdo, $d, false) : null;
}

function doklad_pdf_objednavka(PDO $pdo, int $objId): ?array {
    $d = nacti_dl_z_objednavky($pdo, $objId, true);
    return $d ? doklad_pdf_dl_render($pdo, $d, true) : null;
}
