<?php
/**
 * 🧾 FAKTURA → REGULÉRNÍ PDF (server-side, A4).
 *
 * Nahrazuje browserový `window.print()` („zmetek" s URL/datem v okraji) skutečným
 * PDF dokladem — stejný vizuál jako on-screen náhled (faktury.php?view=N), ale
 * generovaný v PHP přes tFPDF (UTF-8, embedovaný DejaVu → plná čeština) a QR Platba
 * (SPAYD) vykreslená vektorově. Stejné PDF se přikládá i k e-mailu.
 *
 *   faktury_pdf_build(array $inv, array $biz): string   → syrové PDF bajty
 *
 * Pozn.: žije jen ve vendoru (vendor/* je z krabicového ZIPu vyloučeno), takže
 * nezvyšuje inode/velikost zákaznické instalace.
 */

require_once __DIR__ . '/lib/tfpdf/tFPDF.php';

/** SPAYD (QR Platba) matice '1'/'0' řádky, nebo [] když QR nedává smysl / lib chybí. */
function faktury_pdf_qr_matrix(string $spayd): array {
    if ($spayd === '') return [];
    $lib = __DIR__ . '/lib/phpqrcode/qrlib.php';
    if (!is_file($lib)) return [];
    require_once $lib;
    try {
        // QRcode::text → pole řetězců '1'/'0' (jedna buňka = jeden znak). Žádný GD, žádný zápis cache.
        $m = QRcode::text($spayd, false, QR_ECLEVEL_M);
        return is_array($m) && !empty($m) ? $m : [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Kolik řádků zabere text v buňce dané šířky (pro výšku řádku tabulky). */
function faktury_pdf_nb_lines(tFPDF $pdf, float $w, string $txt): int {
    $cw = &$pdf->CurrentFont['cw'];
    if ($w == 0) $w = $pdf->w - $pdf->rMargin - $pdf->x;
    $wmax = ($w - 2 * $pdf->cMargin);
    $txt = str_replace("\r", '', (string) $txt);
    $nb = mb_strlen($txt, 'UTF-8');
    if ($nb > 0 && mb_substr($txt, -1, 1, 'UTF-8') == "\n") $nb--;
    $sep = -1; $i = 0; $j = 0; $l = 0; $nl = 1;
    while ($i < $nb) {
        $c = mb_substr($txt, $i, 1, 'UTF-8');
        if ($c == "\n") { $i++; $sep = -1; $j = $i; $l = 0; $nl++; continue; }
        if ($c == ' ') $sep = $i;
        $l += $pdf->GetStringWidth($c);
        if ($l > $wmax) {
            if ($sep == -1) { if ($i == $j) $i++; }
            else $i = $sep + 1;
            $sep = -1; $j = $i; $l = 0; $nl++;
        } else {
            $i++;
        }
    }
    return $nl;
}

function faktury_pdf_build(array $inv, array $biz): string {
    $kc = fn($n) => number_format((float) $n, 2, ',', ' ');
    $mnoz = fn($n) => rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ',');
    $d = fn($s) => $s ? date('d.m.Y', strtotime((string) $s)) : '';
    $polozky = json_decode((string) ($inv['polozky'] ?? ''), true) ?: [];
    $mena = (string) ($inv['mena'] ?? 'CZK');

    // ── Barvy (shodné s on-screen náhledem) ──
    $cDark = [29, 29, 31];      // #1d1d1f
    $cGray = [142, 142, 147];   // #8e8e93
    $cBody = [58, 58, 60];      // #3a3a3c
    $cLine = [229, 229, 231];   // #e5e5e7
    $cRow  = [240, 240, 243];   // #f0f0f3
    $payBg = [250, 247, 241];   // #FAF7F1
    $payBd = [235, 223, 201];   // #EBDFC9
    $stavMap = [
        'vystaveno' => [[178, 94, 0],  [251, 237, 220], 'Vystaveno'],
        'zaplaceno' => [[39, 80, 10],  [234, 243, 222], 'Zaplaceno'],
        'storno'    => [[163, 45, 45], [252, 235, 235], 'Storno'],
    ];
    $stav = $stavMap[$inv['stav'] ?? 'vystaveno'] ?? $stavMap['vystaveno'];

    // ── Identita dodavatele ──
    $dodavatel = ($inv['dodavatel_nazev'] ?? '') !== '' ? $inv['dodavatel_nazev'] : ($biz['business_name'] ?? 'APPEK');
    $_psc = preg_replace('/^(\d{3})(\d{2})$/', '$1 $2', preg_replace('/\s+/', '', (string) ($biz['business_zip'] ?? '')));
    $sidlo = trim(implode(', ', array_filter([
        (string) ($biz['business_street'] ?? ''),
        trim($_psc . ' ' . ($biz['business_city'] ?? '')),
    ], fn($x) => trim($x) !== '')));

    // ── SPAYD (QR Platba) — jen vystavená faktura s IBANem ──
    $iban = preg_replace('/\s+/', '', (string) ($biz['business_bank_iban'] ?? ''));
    $qr = [];
    if ($iban !== '' && ($inv['stav'] ?? '') === 'vystaveno') {
        $msg = 'Faktura ' . ($inv['cislo'] ?? '');
        $msg = preg_replace('/[*]/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $msg) ?: $msg);
        $spd = 'SPD*1.0*ACC:' . $iban . '*AM:' . number_format((float) ($inv['celkem'] ?? 0), 2, '.', '') . '*CC:' . $mena
             . (!empty($inv['vs']) ? '*X-VS:' . preg_replace('/\D/', '', (string) $inv['vs']) : '')
             . '*MSG:' . mb_substr($msg, 0, 60);
        $qr = faktury_pdf_qr_matrix($spd);
    }

    // ───────────────────────────── PDF ─────────────────────────────
    $pdf = new tFPDF('P', 'mm', 'A4');
    $pdf->SetTitle('Faktura ' . (string) ($inv['cislo'] ?? ''));
    $pdf->SetAutoPageBreak(true, 16);
    $pdf->AddPage();
    $pdf->AddFont('DejaVu', '', 'DejaVuSans.ttf', true);
    $pdf->AddFont('DejaVu', 'B', 'DejaVuSans-Bold.ttf', true);

    $L = 18; $R = 18; $pageW = 210; $W = $pageW - $L - $R; // 174mm
    $pdf->SetMargins($L, 16, $R);
    $pdf->SetXY($L, 16);

    // ── Hlavička: „Faktura" + číslo (vlevo) · stav badge (vpravo) ──
    $topY = $pdf->GetY();
    $pdf->SetTextColor(...$cDark);
    $pdf->SetFont('DejaVu', 'B', 24);
    $pdf->SetXY($L, $topY);
    $pdf->Cell(110, 11, 'Faktura', 0, 2);
    $pdf->SetFont('DejaVu', '', 11);
    $pdf->SetTextColor(...$cGray);
    $pdf->Cell(110, 6, 'č. ' . (string) ($inv['cislo'] ?? ''), 0, 0);

    // stav badge (pilulka) vpravo nahoře
    $badgeTxt = $stav[2];
    $pdf->SetFont('DejaVu', 'B', 9);
    $bw = $pdf->GetStringWidth(mb_strtoupper($badgeTxt)) + 10;
    $bx = $pageW - $R - $bw; $by = $topY + 1;
    $pdf->SetFillColor(...$stav[1]);
    faktury_pdf_round_rect($pdf, $bx, $by, $bw, 7, 3.5, 'F');
    $pdf->SetTextColor(...$stav[0]);
    $pdf->SetXY($bx, $by);
    $pdf->Cell($bw, 7, mb_strtoupper($badgeTxt), 0, 0, 'C');

    // dělicí linka
    $y = max($pdf->GetY(), $topY + 17) + 4;
    $pdf->SetDrawColor(...$cDark);
    $pdf->SetLineWidth(0.5);
    $pdf->Line($L, $y, $pageW - $R, $y);
    $y += 8;

    // ── Dodavatel / Odběratel (dva sloupce) ──
    $colW = ($W - 10) / 2; $cx1 = $L; $cx2 = $L + $colW + 10;
    $labelLine = function (float $x, float $yy, string $label) use ($pdf, $cGray) {
        $pdf->SetFont('DejaVu', 'B', 8);
        $pdf->SetTextColor(...$cGray);
        $pdf->SetXY($x, $yy);
        $pdf->Cell(0, 4, mb_strtoupper($label), 0, 0);
    };
    $block = function (float $x, float $yy, string $name, array $lines) use ($pdf, $cDark, $cBody, $colW) {
        $pdf->SetXY($x, $yy + 5);
        $pdf->SetFont('DejaVu', 'B', 12);
        $pdf->SetTextColor(...$cDark);
        $pdf->MultiCell($colW, 5.4, $name, 0, 'L');
        $pdf->SetFont('DejaVu', '', 10);
        $pdf->SetTextColor(...$cBody);
        foreach ($lines as $ln) {
            if ($ln === '') continue;
            $pdf->SetX($x);
            $pdf->MultiCell($colW, 5, $ln, 0, 'L');
        }
        return $pdf->GetY();
    };
    $labelLine($cx1, $y, 'Dodavatel');
    $labelLine($cx2, $y, 'Odběratel');
    $dodLines = array_values(array_filter([
        $sidlo,
        !empty($biz['business_ico']) ? 'IČO: ' . $biz['business_ico'] : '',
        'Neplátce DPH',
    ], fn($x) => $x !== ''));
    $odbLines = array_values(array_filter([
        (string) ($inv['klient_adresa'] ?? ''),
        !empty($inv['klient_ico']) ? 'IČO: ' . $inv['klient_ico'] : '',
        !empty($inv['klient_dic']) ? 'DIČ: ' . $inv['klient_dic'] : '',
    ], fn($x) => $x !== ''));
    $y1 = $block($cx1, $y, $dodavatel, $dodLines);
    $y2 = $block($cx2, $y, (string) ($inv['klient_nazev'] ?? ''), $odbLines);
    $y = max($y1, $y2) + 7;

    // ── Meta: data + VS ──
    $metas = [
        ['Vystaveno', $d($inv['datum_vystaveni'] ?? '')],
        ['Splatnost', $d($inv['datum_splatnosti'] ?? '')],
    ];
    if (!empty($inv['datum_uhrady'])) $metas[] = ['Uhrazeno', $d($inv['datum_uhrady'])];
    if (!empty($inv['vs'])) $metas[] = ['Var. symbol', (string) $inv['vs']];
    $mx = $L;
    foreach ($metas as $m) {
        $pdf->SetFont('DejaVu', 'B', 8);
        $pdf->SetTextColor(...$cGray);
        $pdf->SetXY($mx, $y);
        $pdf->Cell(42, 4, mb_strtoupper($m[0]), 0, 2);
        $pdf->SetFont('DejaVu', '', 11);
        $pdf->SetTextColor(...$cDark);
        $pdf->Cell(42, 6, $m[1], 0, 0);
        $mx += 42;
    }
    $y += 14;

    // ── Tabulka položek ──
    $wPopis = 92; $wMn = 28; $wCj = 27; $wCelk = $W - $wPopis - $wMn - $wCj; // = 27
    $pdf->SetXY($L, $y);
    $pdf->SetFont('DejaVu', 'B', 8);
    $pdf->SetTextColor(...$cGray);
    $pdf->SetDrawColor(...$cLine);
    $pdf->SetLineWidth(0.4);
    $pdf->Cell($wPopis, 7, mb_strtoupper('Popis'), 'B', 0, 'L');
    $pdf->Cell($wMn, 7, mb_strtoupper('Množství'), 'B', 0, 'R');
    $pdf->Cell($wCj, 7, mb_strtoupper('Cena/j.'), 'B', 0, 'R');
    $pdf->Cell($wCelk, 7, mb_strtoupper('Celkem'), 'B', 1, 'R');

    $pdf->SetFont('DejaVu', '', 10);
    $pdf->SetTextColor(...$cBody);
    $pdf->SetDrawColor(...$cRow);
    foreach ($polozky as $p) {
        $popis = (string) ($p['popis'] ?? '');
        $mnTxt = $mnoz($p['mnozstvi'] ?? 0) . ' ' . (string) ($p['jednotka'] ?? '');
        $cj = $kc($p['cena'] ?? 0);
        $cel = $kc(((float) ($p['mnozstvi'] ?? 0)) * ((float) ($p['cena'] ?? 0)));
        $lines = faktury_pdf_nb_lines($pdf, $wPopis, $popis);
        $rh = max(6.5, $lines * 5);
        if ($pdf->GetY() + $rh > 297 - 16) { $pdf->AddPage(); }
        $x0 = $L; $y0 = $pdf->GetY();
        $pdf->SetXY($x0, $y0);
        $pdf->MultiCell($wPopis, 5, $popis, 0, 'L');
        $pdf->SetXY($x0 + $wPopis, $y0);
        $pdf->Cell($wMn, $rh, $mnTxt, 0, 0, 'R');
        $pdf->Cell($wCj, $rh, $cj, 0, 0, 'R');
        $pdf->Cell($wCelk, $rh, $cel, 0, 0, 'R');
        $pdf->Line($L, $y0 + $rh, $pageW - $R, $y0 + $rh);
        $pdf->SetXY($L, $y0 + $rh);
    }
    $y = $pdf->GetY() + 4;

    // ── Celkem k úhradě ──
    $boxW = 108; $bx = $pageW - $R - $boxW; $lblW = 52;
    if ($pdf->GetY() + 12 > 297 - 16) { $pdf->AddPage(); $y = $pdf->GetY(); }
    $pdf->SetDrawColor(...$cDark);
    $pdf->SetLineWidth(0.5);
    $pdf->Line($bx, $y, $pageW - $R, $y);
    $pdf->SetXY($bx, $y + 2.5);
    $pdf->SetFont('DejaVu', 'B', 13);
    $pdf->SetTextColor(...$cDark);
    $pdf->Cell($lblW, 10, 'Celkem k úhradě', 0, 0, 'L');
    $pdf->SetFont('DejaVu', 'B', 15);
    $pdf->Cell($boxW - $lblW, 10, $kc($inv['celkem'] ?? 0) . ' ' . $mena, 0, 1, 'R');
    $y = $pdf->GetY() + 8;

    // ── Platební box (QR Platba / převod) ──
    $acct = (string) ($biz['business_bank_account'] ?? '');
    if ($y > 230) { $pdf->AddPage(); $y = $pdf->GetY(); }
    if (!empty($qr)) {
        $boxH = 44;
        $pdf->SetFillColor(...$payBg);
        $pdf->SetDrawColor(...$payBd);
        $pdf->SetLineWidth(0.3);
        faktury_pdf_round_rect($pdf, $L, $y, $W, $boxH, 3, 'DF');
        // QR vektorově vlevo
        $qn = count($qr); $qpx = 32; $mod = $qpx / $qn; $qx = $L + 7; $qy = $y + 6;
        $pdf->SetFillColor(0, 0, 0);
        for ($r = 0; $r < $qn; $r++) {
            $row = $qr[$r];
            for ($c = 0, $cc = strlen($row); $c < $cc; $c++) {
                if ($row[$c] === '1') $pdf->Rect($qx + $c * $mod, $qy + $r * $mod, $mod, $mod, 'F');
            }
        }
        // info vpravo
        $ix = $qx + $qpx + 10; $iy = $y + 7; $iw = $W - ($ix - $L) - 7;
        $pdf->SetXY($ix, $iy);
        $pdf->SetFont('DejaVu', 'B', 11);
        $pdf->SetTextColor(...$cDark);
        $pdf->Cell($iw, 6, 'QR Platba', 0, 2);
        $pdf->SetFont('DejaVu', '', 10);
        $pay = array_values(array_filter([
            $acct !== '' ? ['Účet', $acct] : null,
            $iban !== '' ? ['IBAN', (string) $biz['business_bank_iban']] : null,
            !empty($inv['vs']) ? ['VS', (string) $inv['vs']] : null,
            ['Částka', $kc($inv['celkem'] ?? 0) . ' ' . $mena],
        ]));
        foreach ($pay as $pr) {
            $pdf->SetX($ix);
            $pdf->SetTextColor(...$cGray);
            $pdf->Cell(22, 5.4, $pr[0] . ':', 0, 0);
            $pdf->SetTextColor(...$cBody);
            $pdf->Cell($iw - 22, 5.4, $pr[1], 0, 2);
        }
        $y += $boxH + 6;
    } elseif ($acct !== '') {
        $boxH = 18;
        $pdf->SetFillColor(...$payBg);
        $pdf->SetDrawColor(...$payBd);
        $pdf->SetLineWidth(0.3);
        faktury_pdf_round_rect($pdf, $L, $y, $W, $boxH, 3, 'DF');
        $pdf->SetXY($L + 7, $y + 4);
        $pdf->SetFont('DejaVu', 'B', 11);
        $pdf->SetTextColor(...$cDark);
        $pdf->Cell(0, 5, 'Platba převodem', 0, 2);
        $pdf->SetFont('DejaVu', '', 10);
        $pdf->SetX($L + 7);
        $pdf->SetTextColor(...$cBody);
        $pdf->Cell(0, 5.4, 'Účet: ' . $acct . (!empty($inv['vs']) ? '   ·   VS: ' . $inv['vs'] : ''), 0, 0);
        $y += $boxH + 6;
    }

    // ── Poznámka + patička ──
    if (!empty($inv['poznamka'])) {
        if ($y > 262) { $pdf->AddPage(); $y = $pdf->GetY(); }
        $pdf->SetXY($L, $y);
        $pdf->SetFont('DejaVu', 'B', 9);
        $pdf->SetTextColor(...$cGray);
        $pdf->Cell(0, 5, 'Poznámka', 0, 2);
        $pdf->SetFont('DejaVu', '', 9.5);
        $pdf->SetTextColor(...$cBody);
        $pdf->SetX($L);
        $pdf->MultiCell($W, 4.8, (string) $inv['poznamka'], 0, 'L');
        $y = $pdf->GetY() + 4;
    }
    if ($y > 278) { $pdf->AddPage(); $y = $pdf->GetY(); }
    $pdf->SetXY($L, $y);
    $pdf->SetFont('DejaVu', '', 8.5);
    $pdf->SetTextColor(...$cGray);
    $pdf->MultiCell($W, 4.2, 'Dodavatel není plátcem DPH. Fyzická osoba zapsaná v živnostenském rejstříku.', 0, 'L');

    return $pdf->Output('faktura.pdf', 'S');
}

/** Zaoblený obdélník (FPDF nemá nativně) — styl 'F'|'D'|'DF'. */
function faktury_pdf_round_rect(tFPDF $pdf, float $x, float $y, float $w, float $h, float $r, string $style = 'D'): void {
    $k = $pdf->k; $hp = $pdf->h;
    $op = ($style === 'F') ? 'f' : (($style === 'DF' || $style === 'FD') ? 'B' : 'S');
    $MyArc = 4 / 3 * (sqrt(2) - 1);
    $pdf->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
    $xc = $x + $w - $r; $yc = $y + $r;
    $pdf->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - $y) * $k));
    faktury_pdf_arc($pdf, $xc + $r * $MyArc, $yc - $r, $xc + $r, $yc - $r * $MyArc, $xc + $r, $yc);
    $xc = $x + $w - $r; $yc = $y + $h - $r;
    $pdf->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - $yc) * $k));
    faktury_pdf_arc($pdf, $xc + $r, $yc + $r * $MyArc, $xc + $r * $MyArc, $yc + $r, $xc, $yc + $r);
    $xc = $x + $r; $yc = $y + $h - $r;
    $pdf->_out(sprintf('%.2F %.2F l', $xc * $k, ($hp - ($y + $h)) * $k));
    faktury_pdf_arc($pdf, $xc - $r * $MyArc, $yc + $r, $xc - $r, $yc + $r * $MyArc, $xc - $r, $yc);
    $xc = $x + $r; $yc = $y + $r;
    $pdf->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - $yc) * $k));
    faktury_pdf_arc($pdf, $xc - $r, $yc - $r * $MyArc, $xc - $r * $MyArc, $yc - $r, $xc, $yc - $r);
    $pdf->_out($op);
}
function faktury_pdf_arc(tFPDF $pdf, float $x1, float $y1, float $x2, float $y2, float $x3, float $y3): void {
    $k = $pdf->k; $h = $pdf->h;
    $pdf->_out(sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c',
        $x1 * $k, ($h - $y1) * $k, $x2 * $k, ($h - $y2) * $k, $x3 * $k, ($h - $y3) * $k));
}
