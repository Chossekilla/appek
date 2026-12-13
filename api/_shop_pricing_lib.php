<?php
/**
 * 💰 SHOP PRICING LIB — autoritativní výpočet ceny prodeje APPEK licence.
 *
 * Prodejní model (od v3.0.647): ke CORE je v ceně JEDEN balíček zdarma, vybere si ho zákazník.
 * Když v košíku víc placených balíčků, zdarma je ten NEJDRAŽŠÍ (pro zákazníka nejvýhodnější).
 * Platí pro koupi i pronájem i prodloužení — vždy jen když je v licenci/košíku core.
 *
 * Používají: api/shop_buy.php (objednávka), my/index.php (prodloužení), checkout.html (stejné
 * pravidlo v JS — `freePackageKey`). Cena z klienta se NIKDY nebere (dřív šel total_kc podvrhnout).
 *
 * v3.0.650 — i VYSTAVENÍ licence po platbě: shop_claim_paid() + shop_issue_licence() pro všechny
 * 4 cesty (gopay_callback, stripe_webhook, stripe_session_verify, vendor/shop.php). Koupě = navždy.
 * v3.0.654 — ty 4 cesty volají shop_fulfil_order(): zabrání + vystavení v JEDNÉ transakci (dřív mohla
 * zůstat „zaplacená objednávka bez licence", kterou další pokusy přeskočily), maily až po COMMITu
 * (shop_fulfil_notify), selhání → upozornění dodavateli (shop_fulfil_failure), nepřiřazená platba →
 * poznámka + upozornění jednou (shop_payment_problem).
 */

/**
 * Čisté pravidlo (bez DB): vstup = položky [['key'=>..,'is_core'=>bool,'price'=>float], ...]
 * v pořadí eshopu. Vrací ['subtotal','free_key','free_kc','total'].
 */
function shop_apply_free_package(array $items): array {
    $subtotal = 0.0;
    $hasCore  = false;
    $freeKey  = null;
    $freeKc   = 0.0;
    foreach ($items as $it) {
        $price = max(0.0, (float) ($it['price'] ?? 0));
        $subtotal += $price;
        if (!empty($it['is_core'])) { $hasCore = true; continue; }
        // nejdražší vyhrává; při shodě první v pořadí eshopu (striktní >)
        if ($price > $freeKc) { $freeKc = $price; $freeKey = (string) $it['key']; }
    }
    if (!$hasCore) { $freeKey = null; $freeKc = 0.0; }
    return [
        'subtotal' => round($subtotal, 2),
        'free_key' => $freeKey,
        'free_kc'  => round($freeKc, 2),
        'total'    => round(max(0.0, $subtotal - $freeKc), 2),
        // v3.0.650 — vydaný klíč obsahuje core VŽDY → košík bez core shop_buy odmítne
        //   (jinak by šel core navždy koupit za cenu add-onu podvrženým požadavkem)
        'has_core' => $hasCore,
    ];
}

/** Cena jednoho balíčku pro eshop: pronájem = měsíční × N (zaokrouhleno jako checkout), jinak roční/napořád. */
function shop_package_price(array $row, int $rentalMonths): float {
    if ($rentalMonths > 0) return (float) round(((float) ($row['price_month_kc'] ?? 0)) * $rentalMonths);
    return (float) ($row['price_kc'] ?? 0);
}

/**
 * Načte prodejné balíčky z vendor DB a spočítá cenu košíku.
 * Neznámé/neaktivní/neprodejné klíče se zahodí. Vrací breakdown + 'packages' (platné klíče).
 */
function shop_price_cart(PDO $pdo, array $keys, int $rentalMonths): array {
    $keys = array_values(array_unique(array_filter(array_map(
        fn($k) => strtolower(trim((string) $k)), $keys))));
    // v3.0.588 — catering (v Lahůdkách) a sezona (zdarma) se samostatně neprodávají
    $keys = array_values(array_diff($keys, ['catering', 'sezona']));
    if (!$keys) return ['subtotal' => 0.0, 'free_key' => null, 'free_kc' => 0.0, 'total' => 0.0, 'has_core' => false, 'packages' => []];

    $in = implode(',', array_fill(0, count($keys), '?'));
    $st = $pdo->prepare("SELECT `key`, is_core, price_kc, price_month_kc FROM vendor_packages
                          WHERE is_active = 1 AND LOWER(`key`) IN ($in) ORDER BY sort_order, id");
    $st->execute($keys);
    $items = [];
    $valid = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $items[] = ['key' => $r['key'], 'is_core' => (bool) $r['is_core'], 'price' => shop_package_price($r, $rentalMonths)];
        $valid[] = $r['key'];
    }
    return shop_apply_free_package($items) + ['packages' => $valid];
}

/** Idempotentní migrace: objednávka i licence si pamatují, který balíček byl zdarma. */
function shop_pricing_ensure_cols(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!$pdo->query("SHOW COLUMNS FROM vendor_shop_orders LIKE 'free_package'")->fetchAll()) {
            $pdo->exec("ALTER TABLE vendor_shop_orders ADD COLUMN free_package VARCHAR(32) DEFAULT NULL, ADD COLUMN free_kc DECIMAL(10,2) NOT NULL DEFAULT 0");
        }
    } catch (Throwable $e) { error_log('shop_pricing_ensure_cols orders: ' . $e->getMessage()); }
    try {
        if (!$pdo->query("SHOW COLUMNS FROM vendor_licenses LIKE 'free_package'")->fetchAll()) {
            $pdo->exec("ALTER TABLE vendor_licenses ADD COLUMN free_package VARCHAR(32) DEFAULT NULL");
        }
    } catch (Throwable $e) { error_log('shop_pricing_ensure_cols licenses: ' . $e->getMessage()); }
}

/**
 * 🔒 v3.0.659 (F1, kontrola 656) — systémové stavy objednávky ve VLASTNÍCH sloupcích. Dřív to byly značky v poznámce —
 *   jenže poznámku píše i zákazník (shop_buy): jeho „⚠️ PLATBA PŘIJATA – LICENCE NEVYSTAVENA [pi_…]" ukázal ve vendoru
 *   červený box a „Označit jako zaplaceno → Vygenerovat licenci" i u zrušené objednávky = licence navždy bez platby.
 *   Pravidlo: o penězích ani licenci se nerozhoduje podle textu, který může napsat zákazník. Poznámka nese jen čitelnou kopii.
 *     fulfil_failed_payment_id, fulfil_failed_at — N2: brána platbu potvrdila, vystavení spadlo (jen shop_fulfil_failure)
 *     payment_problem_ids, payment_problem_at    — platba k vyřešení (shop_payment_problem; ids = jednou na platbu)
 *     renewal_skipped                             — zaplacená obnova se neprovedla, důvod (vendor_apply_renewal)
 *     detached_payment_id                         — v3.0.663 (F-1): pokus o platbu, který odpojilo ruční „zaplaceno"
 *   Idempotentní, jednou za spojení. DDL v MySQL commitne otevřenou transakci → uvnitř transakce jen zjistí, jestli sloupce
 *   jsou (SHOW necommituje), a ALTER zkusí příště. Čistá instalace je má rovnou z vendor/_schema.sql (v3.0.663, F-5).
 *   Starší značky z poznámek se NEpřevádějí (převod by vrátil podvrh) — produkce je 13. 12. 2026 neměla žádnou.
 * 🔒 v3.0.663 (F-2, kontrola 659) — vrací, jestli sloupce JSOU; zapisovače podle toho volí zápis. Když ALTER selže (chybí
 *   právo ALTER, zamčená tabulka…), zapisuje se jen čitelná kopie do poznámky jako před 3.0.659 (jen zápis, nikdy čtení),
 *   do logu jde hlášení a dodavatel dostane upozornění (shop_order_flags_alarm). Dřív zápis do chybějícího sloupce shodil
 *   transakci: Stripe dostával 500 a opakoval doručení, upozornění odcházelo s každým opakováním.
 */
const SHOP_ORDER_FLAG_COLS = [   // _bin: id plateb se porovnávají přesně (Stripe rozlišuje velikost písmen)
    'fulfil_failed_payment_id' => 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL',
    'fulfil_failed_at'         => 'DATETIME NULL',
    'payment_problem_ids'      => 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL',
    'payment_problem_at'       => 'DATETIME NULL',
    'renewal_skipped'          => 'VARCHAR(16) NULL',
    'detached_payment_id'      => 'VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL',
];
function shop_order_flags_ensure_cols(PDO $pdo): bool {
    static $state = null;
    $state ??= new WeakMap();   // podle spojení; WeakMap = záznam zmizí se spojením (spl_object_id se po uvolnění recykluje)
    if (isset($state[$pdo])) return $state[$pdo];
    try {
        $missing = array_values(array_diff(array_keys(SHOP_ORDER_FLAG_COLS),
                                           $pdo->query("SHOW COLUMNS FROM vendor_shop_orders")->fetchAll(PDO::FETCH_COLUMN)));
        if (!$missing) return $state[$pdo] = true;
        if ($pdo->inTransaction()) return false;   // ALTER až mimo transakci (nic se nezapamatuje → zkusí se příště)
        $pdo->exec('ALTER TABLE vendor_shop_orders '
                 . implode(', ', array_map(fn(string $c) => "ADD COLUMN $c " . SHOP_ORDER_FLAG_COLS[$c], $missing)));
        return $state[$pdo] = true;
    } catch (Throwable $e) {
        try {   // souběh: sloupce mezitím přidal jiný požadavek (jeho ALTER vyhrál, náš hlásí „Duplicate column") → v pořádku
            if (!array_diff(array_keys(SHOP_ORDER_FLAG_COLS), $pdo->query("SHOW COLUMNS FROM vendor_shop_orders")->fetchAll(PDO::FETCH_COLUMN))) {
                return $state[$pdo] = true;
            }
        } catch (Throwable $e2) { /* tabulka nejde ani přečíst → poplach níže */ }
        shop_order_flags_alarm($pdo, $e);
        return $state[$pdo] = false;            // v tomto spojení už ALTER nezkoušet (každá platba by ho opakovala)
    }
}

/**
 * 🔔 v3.0.663 (F-2) — sloupce stavů plateb chybí a přidat nejdou. Platby i licence jdou dál (zapisovače píšou jen čitelnou
 *   kopii do poznámky), ale vendor neukáže odznaky, červený box N2 ani nepozná odpojený pokus o platbu → hlasitě do logu
 *   (každé spojení) a dodavateli upozornění max. 1× za 6 h (podle auditu — tabulka sloupce nepotřebuje).
 */
function shop_order_flags_alarm(PDO $pdo, Throwable $e): void {
    error_log('🔴 APPEK shop_order_flags_ensure_cols: sloupce stavů plateb ve vendor_shop_orders chybí a nejdou přidat ('
              . $e->getMessage() . ') — platby jdou dál, stav se ukládá jen do poznámky');
    try {
        $q = $pdo->query("SELECT COUNT(*) FROM vendor_audit_log WHERE action = 'shop_flags_missing'
                           AND created_at > DATE_SUB(NOW(), INTERVAL 6 HOUR)");
        if ((int) $q->fetchColumn() > 0) return;
        if (function_exists('vendor_audit')) vendor_audit($pdo, ['username' => 'system'], 'shop_flags_missing', null, mb_substr($e->getMessage(), 0, 250));
        $sent = function_exists('vendor_send_admin_alert') && vendor_send_admin_alert(
            'APPEK — databáze: chybí sloupce stavů plateb (vendor_shop_orders)',
            "Do tabulky vendor_shop_orders nejdou přidat sloupce se stavy plateb:\n" . $e->getMessage() . "\n\n"
            . 'Platby a licence fungují dál. Stav „platba přijata – licence nevystavena", „platba k vyřešení" a neprovedená obnova '
            . 'se ale ukládá jen jako text do poznámky objednávky: vendor u nich neukáže odznak, červený box ani „Označit jako '
            . 'zaplaceno" u zrušené objednávky a pozdní platbu k ručně zaplacené objednávce nepozná. Kontroluj proto upozornění '
            . "e-mailem a poznámky objednávek.\n\n"
            . 'Oprava: dej databázovému uživateli právo ALTER na tabulku vendor_shop_orders, nebo sloupce přidej ručně podle '
            . 'vendor/_schema.sql (' . implode(', ', array_keys(SHOP_ORDER_FLAG_COLS)) . '). Pak se při dalším otevření '
            . 'Objednávek ve vendoru přidají samy.');
        if (!$sent) error_log('shop_order_flags_alarm: upozornění dodavateli se NEodeslalo');
    } catch (Throwable $e2) { error_log('shop_order_flags_alarm: ' . $e2->getMessage()); }
}

/**
 * 🔒 v3.0.650 — atomicky „zabere" objednávku při přijetí platby (cokoli kromě 'paid' → 'paid').
 *   true dostane JEN volání, které stav opravdu přepnulo. Souběžná notifikace téže platby
 *   (GoPay posílá notifikaci na každou změnu, Stripe smí event doručit víckrát) dostane false
 *   a nevystaví druhou licenci (od v3.0.648 by obě platily navždy).
 */
function shop_claim_paid(PDO $pdo, int $orderId, ?string $paymentId = null): bool {
    // Jen z NEvyřízených stavů: 'refunded' se znovu nezabere (Stripe session zůstává po vrácení
    //   „paid" → opakovaný webhook / návrat na děkovnou stránku by jinak vystavil novou licenci).
    $sql = "UPDATE vendor_shop_orders SET payment_status = 'paid', paid_at = NOW()"
         . ($paymentId !== null ? ', payment_id = :pid' : '')
         . " WHERE id = :id AND payment_status IN ('pending', 'failed', 'cancelled')";
    $par = ['id' => $orderId];
    if ($paymentId !== null) $par['pid'] = $paymentId;
    $st = $pdo->prepare($sql);
    $st->execute($par);
    return $st->rowCount() === 1;
}

/**
 * 🔒 v3.0.650 — dá se objednávka zaplatit? null = ano, jinak kód důvodu (pro JSON chybu brány):
 *   'already_paid' | 'refunded' | 'renewal_not_needed' = prodloužení licence, která platí navždy
 *   (bez data), je odvolaná nebo neexistuje — platba by nic neprodloužila (stejné pravidlo jako
 *   vendor_apply_renewal a portál my_renewal_unneeded). Volají gopay_init / stripe_init.
 * 🔒 v3.0.656 — 'license_exists' = objednávka (typicky zrušená po vystavení) už licenci má: další platba by ji jen
 *   znovu zabrala bez nové licence a dodavatel by peníze vracel (kontrola 654, N1).
 */
function shop_order_unpayable(PDO $pdo, array $order): ?string {
    $st = (string) ($order['payment_status'] ?? '');
    if ($st === 'paid')     return 'already_paid';
    if ($st === 'refunded') return 'refunded';
    if (!empty($order['license_id'])) return 'license_exists';
    $rid = (int) ($order['renew_license_id'] ?? 0);
    if ($rid > 0) {
        $q = $pdo->prepare("SELECT status, expires_at FROM vendor_licenses WHERE id = :id");
        $q->execute(['id' => $rid]);
        $l = $q->fetch(PDO::FETCH_ASSOC);
        if (!$l || $l['status'] === 'revoked' || $l['expires_at'] === null) return 'renewal_not_needed';
    }
    return null;
}

/**
 * 🔑 v3.0.650 — vystaví licenci pro ZAPLACENOU objednávku. Jediné místo pro všechny cesty
 *   (GoPay callback, Stripe webhook, Stripe ověření po návratu, vendor „Vygenerovat licenci"):
 *   • KOUPĚ (rental_months = 0) = licence NAVŽDY → expires_at NULL rovnou při vložení
 *     (dřív +1 rok a teprve pak přepis — když přepis selhal, zůstala licence roční);
 *   • PRONÁJEM (rental_months > 0) → rental = 1, platí do dnes + N měsíců (Stripe cesty dřív
 *     pronájem ignorovaly → vznikla roční licence bez hard-locku);
 *   • balíček zdarma ke core se uloží na licenci (prodloužení pronájmu ho pak neúčtuje);
 *   • objednávka se sváže s licencí (license_id, license_key).
 * Prodloužení (renew_license_id) sem NEPATŘÍ — to řeší vendor_apply_renewal(); tady výjimka.
 * Potřebuje license_generate_with_packages() z vendor/_license.php. Vrací ['id' => int, 'key' => string].
 */
function shop_issue_licence(PDO $pdo, array $order, string $note, ?int $issuedById = null): array {
    if ((int) ($order['renew_license_id'] ?? 0) > 0) {
        throw new RuntimeException('Objednávka ' . ($order['order_no'] ?? '') . ' je prodloužení — nová licence se nevystavuje.');
    }
    // jedna objednávka = jedna licence (i když volající drží starší kopii řádku)
    $has = $pdo->prepare("SELECT license_id FROM vendor_shop_orders WHERE id = :id");
    $has->execute(['id' => $order['id']]);
    if ((int) $has->fetchColumn() > 0) {
        throw new RuntimeException('Objednávka ' . ($order['order_no'] ?? '') . ' už licenci má.');
    }
    $packages = json_decode($order['packages_json'] ?? '[]', true) ?: [];
    $packages = array_values(array_filter($packages, fn($k) => $k !== 'core'));  // core je v klíči vždy
    $key = license_generate_with_packages($packages);

    $months   = (int) ($order['rental_months'] ?? 0);
    $isRental = $months > 0;
    $pdo->prepare("
        INSERT INTO vendor_licenses
          (license_key, customer_name, customer_company, customer_email, customer_phone,
           install_url, note, expires_at, status, price_kc, paid, issued_by_id, rental)
        VALUES (:k, :n, :c, :e, :p, :u, :note, :exp, 'active', :pr, 1, :uid, :rt)
    ")->execute([
        'k'    => $key,
        'n'    => $order['customer_name'],
        'c'    => $order['customer_company'] ?? null,
        'e'    => $order['customer_email'],
        'p'    => $order['customer_phone'] ?? null,
        'u'    => $order['install_url'] ?? null,
        'note' => ($isRental ? "Pronájem {$months} měs. · " : '') . $note,
        'exp'  => $isRental ? date('Y-m-d', strtotime("+{$months} months")) : null,
        'pr'   => $order['total_kc'],
        'uid'  => $issuedById,
        'rt'   => $isRental ? 1 : 0,
    ]);
    $licenseId = (int) $pdo->lastInsertId();

    // 🎁 balíček zdarma ke core → na licenci (best-effort: sloupec přidává runtime migrace)
    $free = strtolower(trim((string) ($order['free_package'] ?? '')));
    if ($free !== '') {
        try {
            shop_pricing_ensure_cols($pdo);   // v transakci shop_fulfil_order už proběhla PŘED BEGIN → tady nic nemění
            $pdo->prepare("UPDATE vendor_licenses SET free_package = :f WHERE id = :id")
                ->execute(['f' => $free, 'id' => $licenseId]);
        } catch (Throwable $e) {
            // v3.0.654 — v transakci chybu NEspolknout: deadlock / timeout v MySQL vrací celou transakci
            //   a pokračovat by znamenalo zapsat objednávce licenci, která neexistuje
            if ($pdo->inTransaction()) throw $e;
            error_log('shop_issue_licence free_package: ' . $e->getMessage());
        }
    }

    $pdo->prepare("UPDATE vendor_shop_orders SET license_id = :lid, license_key = :lk WHERE id = :id")
        ->execute(['lid' => $licenseId, 'lk' => $key, 'id' => $order['id']]);
    return ['id' => $licenseId, 'key' => $key];
}

/**
 * 🔒 v3.0.654 — ZAPLACENÁ objednávka → licence ATOMICKY: zabrání i vystavení v JEDNÉ transakci.
 *   Dřív shop_claim_paid() zapsal „paid" hned (autocommit) a licence se vkládala až potom. Když vložení
 *   spadlo (výpadek DB, timeout, zabitý proces), zůstala objednávka zaplacená BEZ licence: Stripe retry,
 *   ověření po návratu i GoPay ji pak přeskočily jako „already paid", zákazník klíč nedostal a nikdo to nevěděl.
 *   Teď je objednávka buď zaplacená I s licencí, nebo se nezměnilo nic a další pokus brány ji dokončí.
 *   Dokončí i starší „zaplaceno bez licence" (výpadek před 3.0.654, ruční „zaplaceno" bez vygenerování).
 *
 * Volat AŽ po ověření platby (podpis, objednávka, částka, měna). Prodloužení (renew_license_id) jde přes
 * vendor_apply_renewal() se zabráním ve stejné transakci. E-maily, GA4 a notifikace tady NEjsou — ty pošle
 * shop_fulfil_notify() až po COMMITu. Výjimku propouští (nic se nezapsalo) → volající: shop_fulfil_failure().
 *
 * $actor = kdo platbu potvrdil (stripe_webhook | stripe_session_verify | gopay_callback | login dodavatele).
 * Vrací ['status', 'order' (řádek po změně), 'claimed' (TOHLE volání přepnulo na zaplaceno → GA4 jen jednou),
 *        'repaired' (dokončeno „zaplaceno bez licence"), …]; status:
 *   'issued'          — vystavená licence (+ 'license_id', 'license_key')
 *   'license_exists'  — objednávka licenci už měla (zrušená po vystavení a znovu zaplacená) → jen zaplaceno
 *   'renewed'         — prodloužení provedeno (+ 'renewal' = výsledek vendor_apply_renewal)
 *   'renewal_skipped' — prodloužit nejde (licence navždy / odvolaná / smazaná) → dodavatel vrátí platbu
 *   'done'            — není co dokončit (zaplacená s licencí, vrácená, vyřízená jinou cestou)
 *   'missing'         — objednávka neexistuje
 */
function shop_fulfil_order(PDO $pdo, int $orderId, ?string $paymentId, string $note, string $actor, ?int $issuedById = null): array {
    $out = ['status' => 'done', 'order' => null, 'claimed' => false, 'repaired' => false];
    // DDL (runtime migrace sloupců) v MySQL implicitně COMMITne otevřenou transakci → vždy PŘED BEGIN
    shop_pricing_ensure_cols($pdo);
    shop_order_flags_ensure_cols($pdo);   // v3.0.659 — renewal_skipped zapisuje vendor_apply_renewal v transakci níže

    $rd = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE id = :id");
    $rd->execute(['id' => $orderId]);
    $order = $rd->fetch(PDO::FETCH_ASSOC);
    if (!$order) return ['status' => 'missing'] + $out;

    // ── prodloužení: zabrání + prodloužení v transakci vendor_apply_renewal (zamyká objednávku i licenci)
    if ((int) ($order['renew_license_id'] ?? 0) > 0) {
        if (!function_exists('vendor_apply_renewal')) require_once dirname(__DIR__) . '/vendor/_renewal.php';
        $res = vendor_apply_renewal($pdo, $order, $actor, ['payment_id' => $paymentId]);
        $rd->execute(['id' => $orderId]);
        $order = $rd->fetch(PDO::FETCH_ASSOC) ?: $order;
        if (!$res) return ['order' => $order] + $out;          // už provedeno jinou cestou / vrácená objednávka
        return ['status' => !empty($res['skipped']) ? 'renewal_skipped' : 'renewed', 'order' => $order, 'renewal' => $res,
                'claimed' => !empty($res['claimed']), 'repaired' => empty($res['claimed'])];
    }

    $pdo->beginTransaction();
    try {
        // zámek objednávky — souběžná notifikace téže platby (Stripe retry, webhook ∥ ověření, GoPay) čeká tady
        $lk = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE id = :id FOR UPDATE");
        $lk->execute(['id' => $orderId]);
        $order  = $lk->fetch(PDO::FETCH_ASSOC) ?: [];
        $status = (string) ($order['payment_status'] ?? '');
        $claim  = in_array($status, ['pending', 'failed', 'cancelled'], true);   // 'refunded' se znovu nezabere
        $repair = $status === 'paid' && empty($order['license_id']);
        // 🔒 v3.0.659 (NF1, kontrola 656) — TÁŽ platba znovu (Stripe i GoPay doručení opakují) k objednávce, která licenci už
        //   má (zrušená po vystavení) = idempotentní no-op: žádná změna stavu, žádné upozornění. 3.0.656 ji zabral zpět na
        //   „zaplaceno" a shop_fulfil_notify poslal falešné „platba navíc (vrátit?)" (3.0.655 měl ve webhooku `!$same`).
        //   Kontrola je tady pod zámkem řádku → platí pro webhook, ověření po návratu i GoPay a neobejde ji ani souběh.
        //   JINÁ platba se dál zabere a nahlásí (N1).
        $samePaid = $claim && !empty($order['license_id']) && $paymentId !== null && $paymentId !== ''
                 && hash_equals((string) ($order['payment_id'] ?? ''), $paymentId);
        if ((!$claim && !$repair) || $samePaid) {
            $pdo->commit();
            return ['order' => $order ?: null] + $out;
        }
        if ($claim) {
            $pdo->prepare("UPDATE vendor_shop_orders SET payment_status = 'paid', paid_at = NOW()"
                        . ($paymentId !== null ? ', payment_id = :pid' : '') . ' WHERE id = :id')
                ->execute(['id' => $orderId] + ($paymentId !== null ? ['pid' => $paymentId] : []));
            $order['payment_status'] = 'paid';
            if ($paymentId !== null) $order['payment_id'] = $paymentId;
        }
        if (!empty($order['license_id'])) {           // jen u zabrání: zrušená po vystavení a znovu zaplacená
            $pdo->commit();
            return ['status' => 'license_exists', 'order' => $order, 'claimed' => true, 'repaired' => false];
        }
        $lic = shop_issue_licence($pdo, $order, $note, $issuedById);   // INSERT licence + svázání — v TÉTO transakci
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $order['license_id']  = $lic['id'];
    $order['license_key'] = $lic['key'];
    return ['status' => 'issued', 'order' => $order, 'claimed' => $claim, 'repaired' => $repair,
            'license_id' => $lic['id'], 'license_key' => $lic['key']];
}

/**
 * 📬 v3.0.654 — po COMMITu shop_fulfil_order(): GA4 (jen když TOHLE volání objednávku zabralo), e-mail s klíčem,
 *   notifikace dodavateli a audit (jen u nově vystavené licence; prodloužení posílá e-maily samo ve vendor_apply_renewal).
 *   Nic z toho nesmí shodit odpověď bráně — licence už je zapsaná. Vrací, zda odešel e-mail s klíčem.
 */
function shop_fulfil_notify(PDO $pdo, array $res, string $actor, string $auditAction = 'shop_auto_paid'): bool {
    $order = $res['order'] ?? null;
    if (!$order) return false;
    // v3.0.656 — neprovedená obnova (licence navždy / odvolaná) NENÍ prodej: dodavatel platbu vrátí → žádný GA4 nákup
    if (!empty($res['claimed']) && ($res['status'] ?? '') !== 'renewal_skipped') {
        try {
            // 📈 serverové GA4 (nezávislé na souhlasu/prohlížeči) — každý prodej se započítá právě jednou
            if (!function_exists('ga4_mp_purchase')) require_once __DIR__ . '/_ga4_mp.php';
            ga4_mp_purchase($order);
        } catch (Throwable $e) { error_log("shop_fulfil_notify ga4 ($actor): " . $e->getMessage()); }
    }
    // 🔔 v3.0.656 (N1) — objednávka, která už licenci má (zrušená po vystavení), přijala platbu: zabraná bez nové licence.
    //   Hlásí to KAŽDÁ cesta (webhook, ověření po návratu, GoPay) — dřív jen webhook, a to jen když přišel dřív než
    //   zákazník na děkovnou stránku. Jednou na platbu (shop_payment_problem), i při souběhu cest.
    //   v3.0.659 (NF1) — sem dojde jen JINÁ platba: tutéž (opakované doručení) shop_fulfil_order vůbec nezabere.
    if (($res['status'] ?? '') === 'license_exists' && !empty($res['claimed'])) {
        try {
            shop_extra_payment_report($pdo, $order, (string) ($order['payment_id'] ?? ''),
                number_format((float) ($order['total_kc'] ?? 0), 2, ',', ' ') . ' CZK', shop_gateway_name($actor), 'license_exists', $actor);
        } catch (Throwable $e) { error_log("shop_fulfil_notify report ($actor): " . $e->getMessage()); }
    }
    if (($res['status'] ?? '') !== 'issued') return false;

    $emailOk = false;
    try {
        $tpl = vendor_mail_template_license([
            'customer_name'  => $order['customer_name'],
            'customer_email' => $order['customer_email'],
            'license_key'    => $res['license_key'],
        ], $order);
        // klíč NE do předmětu (dřív ho tam dávalo stripe_session_verify) — předmět vidí náhledy a notifikace
        $emailOk = (bool) vendor_send_mail($order['customer_email'], '🔑 Vaše APPEK licence je připravená', $tpl['html'], $tpl['text']);
    } catch (Throwable $e) { error_log("shop_fulfil_notify mail ($actor): " . $e->getMessage()); }
    try {
        if (function_exists('vendor_send_admin_notification')) {
            vendor_send_admin_notification($order, ['license_key' => $res['license_key']], 'payment');
        }
    } catch (Throwable $e) { error_log("shop_fulfil_notify admin ($actor): " . $e->getMessage()); }
    if (function_exists('vendor_audit')) {
        vendor_audit($pdo, ['username' => $actor], $auditAction,
                     ['id' => $res['license_id'], 'license_key' => $res['license_key']], (string) $order['order_no']);
    }
    return $emailOk;
}

/**
 * 🔔 v3.0.654 — vystavení licence po přijaté platbě SPADLO (výjimka v transakci → nic se nezapsalo, objednávka
 *   zůstala, jak byla). Další pokus brány (Stripe opakuje webhook, GoPay notifikaci, zákazník obnoví děkovnou
 *   stránku) ji dokončí — dodavatel ale musí vědět, že se něco děje. Upozornění max. 1× za 6 h na objednávku
 *   (Stripe opakuje desítkykrát). Volající pak odpoví chybou (500), aby brána zkusila znovu.
 * 🔔 v3.0.656 (N2) — navíc STOPA u objednávky: poznámka SHOP_FULFIL_FAILED_MARK [id platby] (jednou na platbu, atomicky)
 *   a odznak v seznamu vendoru. Dřív objednávka vypadala jako opuštěný košík (nevyřízená, bez licence, „Zrušit" na jeden
 *   klik) a upozornění radilo tlačítko, které nevyřízená objednávka nemá. Poznámka zůstane, i když e-mail neodejde.
 * 🔒 v3.0.659 (F1) — stav N2 je ve sloupcích fulfil_failed_payment_id + fulfil_failed_at (podle nich vendor ukáže box
 *   a „Označit jako zaplaceno"); poznámka je jen čitelná kopie. Volají to JEN cesty ověřené bránou (Stripe webhook,
 *   ověření po návratu, GoPay callback) — zákazník značku podvrhnout nemůže.
 * $paymentId = platba, kterou brána potvrdila (dodavatel ji dohledá v bráně; ruční „zaplaceno" ji uloží do payment_id).
 */
function shop_fulfil_failure(PDO $pdo, array $order, string $actor, Throwable $e, string $paymentId = ''): void {
    $orderNo = (string) ($order['order_no'] ?? '?');
    error_log("shop_fulfil_order ($actor) order=$orderNo SELHALO: " . $e->getMessage());
    // ruční dokončení: nevyřízená objednávka nemá „Vygenerovat licenci" — nejdřív „Označit jako zaplaceno"
    $manual = (int) ($order['renew_license_id'] ?? 0) > 0
        ? 'Označit jako zaplaceno (tím se prodloužení provede)'
        : 'Označit jako zaplaceno → Vygenerovat licenci';
    $first = true;   // první selhání za 6 h (podle auditu) → upozornění; Stripe opakuje desítkykrát
    try {
        $q = $pdo->prepare("SELECT COUNT(*) FROM vendor_audit_log WHERE action = 'shop_fulfil_failed' AND details = :d
                             AND created_at > DATE_SUB(NOW(), INTERVAL 6 HOUR)");
        $q->execute(['d' => $orderNo]);
        $first = (int) $q->fetchColumn() === 0;
    } catch (Throwable $e2) { /* DB nedostupná → upozorni i tak */ }
    try {
        // transakce je vrácená (autocommit) → zápis projde. Čitelná kopie do poznámky jednou na platbu: notes se přiřazuje
        //   PRVNÍ, takže porovnává ještě PŮVODNÍ fulfil_failed_payment_id (MySQL přiřazuje zleva, MariaDB i současně).
        $pid  = $paymentId !== '' ? $paymentId : null;
        $line = SHOP_FULFIL_FAILED_MARK . ' [' . ($pid ?? '—') . '] ' . date('j. n. Y H:i') . " ($actor): platba přišla, vystavení selhalo. "
              . "Brána to zkouší znovu; když se objednávka nedokončí sama, ručně: $manual.";
        if (shop_order_flags_ensure_cols($pdo)) {
            $pdo->prepare("UPDATE vendor_shop_orders
                              SET notes = IF(fulfil_failed_at IS NOT NULL AND fulfil_failed_payment_id <=> :pid1, notes,
                                             CONCAT_WS(:sep, NULLIF(notes, ''), :line)),
                                  fulfil_failed_payment_id = :pid2,
                                  fulfil_failed_at = NOW()
                            WHERE id = :id")
                ->execute(['pid1' => $pid, 'pid2' => $pid, 'sep' => "\n", 'id' => $order['id'] ?? 0, 'line' => $line]);
        } elseif ($first) {
            // 🔒 v3.0.663 (F-2) — sloupce chybí → jen čitelná kopie (jako před 3.0.659), max. 1× za 6 h; stav N2 vendor neukáže
            $pdo->prepare("UPDATE vendor_shop_orders SET notes = CONCAT_WS(:sep, NULLIF(notes, ''), :line) WHERE id = :id")
                ->execute(['sep' => "\n", 'line' => $line, 'id' => $order['id'] ?? 0]);
        }
    } catch (Throwable $e4) { error_log("shop_fulfil_failure flag ($actor) $orderNo: " . $e4->getMessage()); }
    if (function_exists('vendor_audit')) vendor_audit($pdo, ['username' => $actor], 'shop_fulfil_failed', null, $orderNo);
    if (!$first) return;
    $sent = false;
    try {
        $sent = function_exists('vendor_send_admin_alert') && vendor_send_admin_alert(
            'APPEK — licence se po platbě nevystavila (' . $orderNo . ')',
            'Objednávka ' . $orderNo . ' (' . number_format((float) ($order['total_kc'] ?? 0), 0, ',', ' ') . " Kč): platba přišla ($actor), "
            . "ale vystavení licence selhalo:\n" . $e->getMessage() . "\n\n"
            . 'Nic se nezapsalo, takže další pokus platební brány objednávku dokončí sám (Stripe i GoPay to zkoušejí znovu). '
            . "Pokud objednávka ve vendoru do hodiny nemá licenci, dokonči ji ručně: Objednávky → detail objednávky → $manual. "
            . 'U objednávky je poznámka „' . SHOP_FULFIL_FAILED_MARK . '".');
    } catch (Throwable $e3) { error_log('shop_fulfil_failure alert: ' . $e3->getMessage()); }
    if (!$sent) error_log("shop_fulfil_failure: upozornění dodavateli se NEodeslalo · order=$orderNo");
}

/** Čitelná značka v poznámce: platba, kterou musí dodavatel vyřešit (vrátit / zkontrolovat). Stav: sloupec payment_problem_at. */
const SHOP_PAYMENT_PROBLEM_MARK = '⚠️ PLATBA K VYŘEŠENÍ';
/** v3.0.656 — čitelná značka: platba přišla, ale vystavení licence selhalo (shop_fulfil_failure). Stav: sloupec fulfil_failed_at. */
const SHOP_FULFIL_FAILED_MARK = '⚠️ PLATBA PŘIJATA – LICENCE NEVYSTAVENA';

/**
 * v3.0.656 (N2) — čeká objednávka na ruční dokončení? Platba přišla, licence / prodloužení chybí, nevrácená.
 * 🔒 v3.0.659 (F1) — jen ze sloupce fulfil_failed_at (zapisuje ho shop_fulfil_failure), NE z poznámky (píše ji i zákazník).
 */
function shop_fulfil_failed_open(array $order): bool {
    return !empty($order['fulfil_failed_at']) && empty($order['license_id'])
        && (string) ($order['payment_status'] ?? '') !== 'refunded';
}

/**
 * v3.0.656 (N2) — id platby, kterou brána potvrdila, když vystavení spadlo (null = žádná / brána id neposlala). Ruční
 *   „Označit jako zaplaceno" ho uloží do payment_id → pozdější pokus brány s TOUŽ platbou ji pozná a nenahlásí jako platbu navíc.
 * 🔒 v3.0.659 (F1) — jen ze sloupce fulfil_failed_payment_id (dřív z poznámky → zákazník si mohl id vymyslet).
 */
function shop_fulfil_failed_payment_id(array $order): ?string {
    $pid = (string) ($order['fulfil_failed_payment_id'] ?? '');
    return $pid !== '' ? $pid : null;
}

/**
 * 🔒 v3.0.656 — ruční „Označit jako zaplaceno" (vendor/shop.php): jen NEvyřízenou objednávku. Dřív bezpodmínečně — vrácenou
 *   přepsal zpět na „zaplaceno" a zaplacené posunul paid_at. Souběh s bránou / druhou záložkou: kdo přepne první, vyhrává.
 * payment_id (rozhodne SQL nad aktuálním řádkem):
 *   • N2 otevřené (brána platbu potvrdila, vystavení spadlo) → id té platby ze sloupce → pozdější pokus brány pozná TUTÉŽ
 *     platbu a nenahlásí ji jako platbu navíc (dodavatel by jinak vracel jedinou platbu);
 *   • 🔒 v3.0.659 (F2, kontrola 656) jinak NULL: v payment_id byl jen POKUS o platbu (gopay_init / stripe_init / portál ho
 *     ukládají předem). Kdyby zůstal, pozdější notifikace brány k tomu pokusu by vypadala jako „tatáž platba" a druhá platba
 *     zákazníka (převodem + kartou) by prošla bez upozornění.
 *   • 🔒 v3.0.663 (F-1, kontrola 659) pokus se ale NEzahodí: jde do detached_payment_id. U GoPay je to totiž id SKUTEČNÉ platby
 *     (zákazník platí přesně ten pokus) — když notifikace přijde pozdě (výpadek, 5xx) a dodavatel mezitím označí „zaplaceno",
 *     3.0.659 bralo jedinou platbu jako „platbu navíc (vrátit?)". Brány teď pokus poznají (shop_detached_attempt_match),
 *     pošlou jiné upozornění (shop_detached_payment_report) a platbu vrátí do payment_id → vrácení platby (payment_refund) jde.
 *   • F-2: sloupce chybí (ALTER nejde) → payment_id beze změny jako v 3.0.656: falešné „vrátit?" k jediné platbě je horší
 *     než nenahlášená druhá platba (tu zákazník uvidí na výpisu sám).
 * Rozhoduje se pod zámkem řádku (souběh s bránou / druhou záložkou: kdo přepne první, vyhrává).
 * Vrací uložené id platby (null = žádné). Výjimka = označit nejde (stav se mezitím změnil) → hláška ve vendoru.
 */
function shop_mark_paid_manual(PDO $pdo, array $order): ?string {
    $flags = shop_order_flags_ensure_cols($pdo);   // DDL PŘED transakcí
    $pdo->beginTransaction();
    try {
        $lk = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE id = :id FOR UPDATE");
        $lk->execute(['id' => $order['id']]);
        $cur = $lk->fetch(PDO::FETCH_ASSOC) ?: [];
        $st  = (string) ($cur['payment_status'] ?? '?');
        if (!in_array($st, ['pending', 'failed', 'cancelled'], true)) {
            $pdo->commit();
            throw new RuntimeException("Objednávku už nejde označit jako zaplacenou (teď: $st) — obnov stránku.");
        }
        $old = (string) ($cur['payment_id'] ?? '');
        if ($flags) {
            $new = shop_fulfil_failed_open($cur) ? shop_fulfil_failed_payment_id($cur) : null;   // N2 → platba ze sloupce
            $det = ($old !== '' && $old !== (string) $new) ? $old : null;                       // přesné porovnání jako _bin
            $pdo->prepare("UPDATE vendor_shop_orders SET payment_id = :pid, detached_payment_id = COALESCE(:det, detached_payment_id),
                                  payment_status = 'paid', paid_at = NOW() WHERE id = :id")
                ->execute(['pid' => $new, 'det' => $det, 'id' => $order['id']]);
        } else {
            $new = $old !== '' ? $old : null;
            $pdo->prepare("UPDATE vendor_shop_orders SET payment_status = 'paid', paid_at = NOW() WHERE id = :id")
                ->execute(['id' => $order['id']]);
        }
        $pdo->commit();
        return $new;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * 🔒 v3.0.659 (F3, kontrola 656; chyba už před 3.0.656) — ruční „Zrušit" (vendor/shop.php): jen objednávku, která čeká na
 *   platbu nebo jejíž platba selhala. Dřív UPDATE bez podmínky: přepsal na „zrušeno" i zaplacenou s licencí, nebo vrácenou
 *   (stačila stará záložka — zákazník mezitím zaplatil). Zaplacenou objednávku řeší vrácení platby, ne zrušení.
 * Výjimka = zrušit nejde → hláška ve vendoru.
 */
function shop_cancel_manual(PDO $pdo, array $order): void {
    $up = $pdo->prepare("UPDATE vendor_shop_orders SET payment_status = 'cancelled'
                          WHERE id = :id AND payment_status IN ('pending', 'failed')");
    $up->execute(['id' => $order['id']]);
    if ($up->rowCount() === 1) return;
    $cur = $pdo->prepare("SELECT payment_status FROM vendor_shop_orders WHERE id = :id");
    $cur->execute(['id' => $order['id']]);
    $st = (string) ($cur->fetchColumn() ?: '?');
    throw new RuntimeException("Objednávku ve stavu „{$st}“ nelze zrušit" . match ($st) {
        'paid'      => ' — zaplacenou objednávku řeš vrácením platby (licence zůstává, dokud ji neodvoláš).',
        'refunded'  => ' — platba už je vrácená.',
        'cancelled' => ' — už je zrušená.',
        default     => '.',
    } . ' Obnov stránku.');
}

/**
 * 🔔 v3.0.654 — platba, kterou systém NEpřiřadil (nesedí částka / měna, další platba k zaplacené, vrácené nebo
 *   už vystavené objednávce): poznámka + audit k objednávce a upozornění dodavateli — JEDNOU na objednávku a platbu
 *   (opakované doručení, obnovení děkovné stránky ani souběh webhook ∥ ověření už nic dalšího nepošlou).
 *   Poznámka zůstane, i když e-mail neodejde (chybí adresa dodavatele) — dřív se výsledek upozornění zahazoval.
 * Vrací 'sent' | 'not_sent' | 'already' (stejná platba už zapsaná dřív).
 * 🔒 v3.0.659 (F1) — „už zapsaná" i odznak ve vendoru podle sloupců payment_problem_ids / payment_problem_at, NE podle
 *   poznámky: zákazníkova „⚠️ PLATBA K VYŘEŠENÍ [—]" by jinak upozornění potlačila. Do poznámky jde jen čitelná kopie.
 */
function shop_payment_problem(PDO $pdo, array $order, string $paymentId, string $actor, string $note, string $subject, string $text): string {
    $orderNo = (string) ($order['order_no'] ?? '');
    $key     = preg_replace('/\s+/', '', $paymentId) ?: '—';   // položka seznamu (oddělovač \n)
    $pidTxt  = $paymentId !== '' ? $paymentId : '—';
    $line    = SHOP_PAYMENT_PROBLEM_MARK . " [$pidTxt] " . date('j. n. Y H:i') . ': ' . $note;
    try {
        if (shop_order_flags_ensure_cols($pdo)) {
            // první zápis vyhrává (atomicky i při souběhu: UPDATE čte poslední potvrzenou verzi řádku) → upozornění jen jednou
            $up = $pdo->prepare("UPDATE vendor_shop_orders
                                    SET notes = CONCAT_WS(:sep1, NULLIF(notes, ''), :line),
                                        payment_problem_ids = CONCAT_WS(:sep2, NULLIF(payment_problem_ids, ''), :key),
                                        payment_problem_at = NOW()
                                  WHERE id = :id
                                    AND LOCATE(:needle, CONCAT(:sep3, COALESCE(payment_problem_ids, ''), :sep4)) = 0");
            $up->execute(['sep1' => "\n", 'line' => $line, 'sep2' => "\n", 'key' => $key,
                          'id' => $order['id'] ?? 0, 'needle' => "\n$key\n", 'sep3' => "\n", 'sep4' => "\n"]);
            if ($up->rowCount() !== 1) return 'already';
        } else {
            // 🔒 v3.0.663 (F-2) — sloupce chybí → „už nahlášeno" podle auditu níže (píše ho jen systém, ne zákazník),
            //   do poznámky jen čitelná kopie. Dřív výjimka → žádné „already" → upozornění s každým opakováním brány.
            $q = $pdo->prepare("SELECT COUNT(*) FROM vendor_audit_log WHERE action = 'shop_payment_problem' AND details IN (:d1, :d2)");
            $q->execute(['d1' => "$orderNo · $pidTxt", 'd2' => "$orderNo · $pidTxt · upozornění NEodešlo"]);
            if ((int) $q->fetchColumn() > 0) return 'already';
            $pdo->prepare("UPDATE vendor_shop_orders SET notes = CONCAT_WS(:sep, NULLIF(notes, ''), :line) WHERE id = :id")
                ->execute(['sep' => "\n", 'line' => $line, 'id' => $order['id'] ?? 0]);
        }
    } catch (Throwable $e) { error_log("shop_payment_problem flag ($actor) $orderNo: " . $e->getMessage()); }
    $sent = false;
    try {
        $sent = function_exists('vendor_send_admin_alert') && vendor_send_admin_alert($subject, $text);
    } catch (Throwable $e) { error_log("shop_payment_problem alert ($actor): " . $e->getMessage()); }
    if (!$sent) error_log("shop_payment_problem: upozornění dodavateli se NEodeslalo ($actor) · order=$orderNo — poznámka u objednávky zůstává");
    // audit až po pokusu o e-mail → v historii je vidět i to, že upozornění neodešlo (chybí adresa dodavatele)
    if (function_exists('vendor_audit')) {
        vendor_audit($pdo, ['username' => $actor], 'shop_payment_problem', null,
                     $orderNo . ' · ' . ($paymentId !== '' ? $paymentId : '—') . ($sent ? '' : ' · upozornění NEodešlo'));
    }
    return $sent ? 'sent' : 'not_sent';
}

/** v3.0.656 — název brány pro texty dodavateli podle toho, kdo platbu potvrdil ($actor). */
function shop_gateway_name(string $actor): string {
    if (str_starts_with($actor, 'stripe')) return 'Stripe';
    if (str_starts_with($actor, 'gopay'))  return 'GoPay';
    return 'platební brány';
}

/**
 * 🔔 v3.0.654 (S5) / v3.0.656 — platba, kterou objednávka nepotřebovala: poznámka + audit k objednávce a upozornění
 *   dodavateli k vrácení — jednou na objednávku a platbu (shop_payment_problem). Společné pro Stripe i GoPay
 *   (dřív jen Stripe webhook; GoPay druhou platbu tiše potvrdil „OK · state=PAID").
 *   $why: 'paid' (další platba k zaplacené) | 'refunded' | 'license_exists' (zrušená s licencí, znovu zaplacená)
 *         | 'repaired' (zaplacená jinak bez licence, teď dokončená)
 *   $amountText = částka platby pro dodavatele, např. „15 980,00 CZK"; $gw = 'Stripe' | 'GoPay' (shop_gateway_name).
 */
function shop_extra_payment_report(PDO $pdo, array $order, string $paymentId, string $amountText, string $gw, string $why, string $actor): string {
    $orderNo = (string) ($order['order_no'] ?? '');
    $plat    = "platba $gw $amountText (" . ($paymentId !== '' ? $paymentId : '—') . ')';
    // v3.0.659 (F2) — ruční „zaplaceno" nechává payment_id prázdné (pokus o platbu se zahodí)
    $prev    = ((string) ($order['payment_id'] ?? '')) ?: 'žádná z brány — zaplaceno ručně / převodem';
    $where   = "v administraci $gw";
    $what = match ($why) {
        'refunded'       => "Přišla $plat k objednávce, která už je VRÁCENÁ — peníze jsou na účtu znovu. "
                          . "Licenci nevystavuji; platbu vrať $where.",
        'license_exists' => "Přišla $plat ke zrušené objednávce, která už licenci má (#" . (int) ($order['license_id'] ?? 0) . '). '
                          . "Druhou licenci nevystavuji — zkontroluj licenci; pokud platbu nechceš přijmout, vrať ji $where.",
        'repaired'       => "Přišla $plat k objednávce, která už byla zaplacená jinak (uložená platba: $prev), ale nebyla dokončená. "
                          . 'Teď se dokončila — pokud zákazník platil dvakrát, jednu platbu vrať.',
        default          => "Přišla další $plat k objednávce, která už je zaplacená (uložená platba: $prev). "
                          . "Licenci podruhé nevystavuji — pokud jde o druhou platbu, vrať ji $where.",
    };
    return shop_payment_problem($pdo, $order, $paymentId, $actor, $what,
        'APPEK — platba navíc k objednávce ' . $orderNo . ' (vrátit?)', "Objednávka $orderNo.\n\n$what");
}

/**
 * 🔒 v3.0.663 (F-1, kontrola 659) — je příchozí platba POKUS, který k objednávce patřil, než ji dodavatel označil jako
 *   zaplacenou ručně? (shop_mark_paid_manual ho přesunul z payment_id do detached_payment_id.) $ids = id, pod kterými
 *   platbu zná brána: GoPay id platby (= id pokusu z gopay_init / portálu), Stripe id Checkout Session (stripe_init) i
 *   PaymentIntentu. Jen ze sloupce, nikdy z poznámky.
 */
function shop_detached_attempt_match(array $order, string ...$ids): bool {
    $d = (string) ($order['detached_payment_id'] ?? '');
    if ($d === '') return false;
    foreach ($ids as $id) {
        if ($id !== '' && hash_equals($d, $id)) return true;
    }
    return false;
}

/**
 * 🔔 v3.0.663 (F-1) — brána potvrdila platbu k pokusu, který odpojilo ruční „Označit jako zaplaceno". Buď je to TÁ platba,
 *   kvůli které dodavatel objednávku označil (potvrzení z brány se zpozdilo — výpadek, 5xx; nejčastější), nebo zákazník
 *   zaplatil i jinak (převodem) a tohle je platba navíc. Systém to rozlišit neumí → vlastní upozornění „zkontrolovat"
 *   (3.0.659 posílalo „platba navíc (vrátit?)" i k jediné platbě) a platba se uloží do payment_id, pokud tam žádná není
 *   (ruční „zaplaceno" bez platby z brány): vrácení platby (api/payment_refund.php) pak má id a další doručení téže platby
 *   je „tatáž platba". Pokus je tím vyřešený → detached_payment_id se vynuluje. Jednou na platbu (shop_payment_problem).
 *   $completed = platba teď dokončila licenci / prodloužení (zaplaceno ručně, licence ještě nebyla).
 *   Volající ověří, že platba ≠ uložená payment_id (tatáž platba = žádné upozornění). Vrací 'sent' | 'not_sent' | 'already'.
 */
function shop_detached_payment_report(PDO $pdo, array $order, string $paymentId, string $amountText, string $gw, bool $completed, string $actor): string {
    $orderNo = (string) ($order['order_no'] ?? '');
    if ($paymentId !== '') {
        try {
            $pdo->prepare("UPDATE vendor_shop_orders SET payment_id = :pid, detached_payment_id = NULL
                            WHERE id = :id AND payment_status = 'paid' AND COALESCE(payment_id, '') = ''")
                ->execute(['pid' => $paymentId, 'id' => $order['id'] ?? 0]);
        } catch (Throwable $e) { error_log("shop_detached_payment_report ($actor) $orderNo: " . $e->getMessage()); }
    }
    $plat = "platba $gw $amountText (" . ($paymentId !== '' ? $paymentId : '—') . ')';
    $what = "Přišla $plat k objednávce, kterou jsi označil jako zaplacenou ručně"
          . ($completed ? ' a ještě neměla licenci — teď se tím dokončila' : '') . '. '
          . "Je to pokus o platbu, který zákazník založil v $gw ještě před ručním označením; brána ho potvrdila až teď. "
          . 'Pokud jsi objednávku označil jako zaplacenou právě kvůli téhle platbě (potvrzení z brány se zpozdilo), je vše v pořádku — nic nevracej. '
          . "Vrať ji jen tehdy, když zákazník zaplatil i jinak (převodem): pak je to platba navíc (v administraci $gw).";
    return shop_payment_problem($pdo, $order, $paymentId, $actor, $what,
        'APPEK — platba k ručně zaplacené objednávce ' . $orderNo . ' (zkontrolovat)', "Objednávka $orderNo.\n\n$what");
}

/** v3.0.656 — číslo objednávky z e-shopu (APPEK-ORD-…) nebo obnovy z portálu my.appek.cz (APPEK-REN-…). */
function shop_order_no_valid(string $orderNo): bool {
    return (bool) preg_match('/^APPEK-(ORD|REN)-[A-Za-z0-9-]{1,60}$/D', $orderNo);   // /D: $ nepustí koncový \n
}

/**
 * v3.0.656 — zaplacená OBNOVA, která se neprovedla (licence navždy / odvolaná / smazaná): vendor_apply_renewal ji
 *   zabere jako zaplacenou a license_id nastaví na STAROU licenci. Zákazníkovi to není úspěch.
 * 🔒 v3.0.659 (F1) — od provedené obnovy ji odliší sloupec renewal_skipped (důvod), ne poznámka (VENDOR_RENEWAL_SKIP_MARK
 *   je tam jen čitelná kopie).
 */
function shop_renewal_not_applied(array $order): bool {
    return (int) ($order['renew_license_id'] ?? 0) > 0 && !empty($order['renewal_skipped']);
}

/**
 * 🔒 v3.0.659 (F1) — poznámka zákazníka z objednávky (shop_buy) před uložením: systémové záznamy v poznámce vždy začínají
 *   „⚠️ " → znak ⚠ (+ variační selektor) zákazníkovi vypustíme, takže jeho text nikdy nevypadá jako záznam systému
 *   (ve vendoru ho shop_notes_split ukáže zvlášť jako „Poznámka zákazníka"). Pryč jsou i řídicí a formátovací znaky
 *   (obrácení směru textu, nulová šířka), CRLF → LF, max. 2000 znaků. Prázdná → null.
 */
function shop_customer_note($raw): ?string {
    $s = is_scalar($raw) ? (string) $raw : '';
    $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');               // neplatné UTF-8 → '?' (preg /u by jinak vrátil null)
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/[\x{26A0}\x{FE0F}]/u', '', $s) ?? '';     // ⚠ a emoji varianta
    $s = preg_replace('/[^\P{C}\n\t]/u', '', $s) ?? '';            // kategorie C (Cc, Cf, …) kromě \n a \t
    $s = trim($s);
    return $s === '' ? null : mb_substr($s, 0, 2000);
}

/**
 * 🔒 v3.0.659 (F1) — poznámku objednávky rozdělí pro vendor na text zákazníka a záznamy systému (řádky začínající
 *   značkou SHOP_PAYMENT_PROBLEM_MARK / SHOP_FULFIL_FAILED_MARK / VENDOR_RENEWAL_SKIP_MARK). Jen pro zobrazení —
 *   o ničem se podle toho nerozhoduje. Vrací ['customer' => string, 'system' => list<string>].
 * 🔒 v3.0.663 (F-4, kontrola 659) — řádek se značkou je „záznam systému" JEN tehdy, když ho potvrzuje sloupec objednávky
 *   ($order): fulfil_failed_at / payment_problem_at / renewal_skipped. Systém píše kopii do poznámky ve STEJNÉM UPDATE jako
 *   sloupec, takže skutečný záznam potvrzení má vždy. Značka bez sloupce (starší poznámka, vložená mimo checkout) zůstane
 *   textem zákazníka. Bez $order (nebo když sloupce chybí, F-2) → vše jako text zákazníka.
 */
function shop_notes_split(?string $notes, array $order = []): array {
    if (!defined('VENDOR_RENEWAL_SKIP_MARK') && is_file($r = dirname(__DIR__) . '/vendor/_renewal.php')) require_once $r;
    $marks = [SHOP_PAYMENT_PROBLEM_MARK => 'payment_problem_at', SHOP_FULFIL_FAILED_MARK => 'fulfil_failed_at'];
    if (defined('VENDOR_RENEWAL_SKIP_MARK')) $marks[VENDOR_RENEWAL_SKIP_MARK] = 'renewal_skipped';
    $customer = [];
    $system   = [];
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", (string) $notes)) as $line) {
        $isSys = false;
        foreach ($marks as $m => $col) {
            if (str_starts_with($line, $m)) { $isSys = !empty($order[$col]); break; }
        }
        if ($isSys) $system[] = $line; else $customer[] = $line;
    }
    return ['customer' => trim(implode("\n", $customer)), 'system' => $system];
}

/** v3.0.656 — zákazník dostal, co zaplatil: zaplaceno + licence (nová / prodloužená) a nejde o neprovedenou obnovu. */
function shop_order_delivered(array $order): bool {
    return (string) ($order['payment_status'] ?? '') === 'paid' && !empty($order['license_id'])
        && !shop_renewal_not_applied($order);
}

/**
 * v3.0.656 — odpověď api/shop_status.php pro děkovnou stránku (payment-done.html): jen stav, žádné platební údaje
 *   ani klíč. has_license = DORUČENO (shop_order_delivered) → konverze v Ads se spustí jen tehdy;
 *   renewal = obnova z portálu; renewal_not_applied = zaplacená obnova, která se neprovedla (dodavatel platbu vrátí).
 */
function shop_status_payload(array $row): array {
    $out = [
        'order_no'       => (string) ($row['order_no'] ?? ''),
        'payment_status' => (string) ($row['payment_status'] ?? ''),
        'has_license'    => shop_order_delivered($row),
        'total_kc'       => (float) ($row['total_kc'] ?? 0),
        'renewal'        => (int) ($row['renew_license_id'] ?? 0) > 0,
    ];
    if ($out['payment_status'] === 'paid' && shop_renewal_not_applied($row)) $out['renewal_not_applied'] = true;
    return $out;
}
