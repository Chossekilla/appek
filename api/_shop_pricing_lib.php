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
 *   vendor_apply_renewal a portál my_renewal_unneeded). Volají gopay_init / stripe_init / stripe_payment_intent.
 */
function shop_order_unpayable(PDO $pdo, array $order): ?string {
    $st = (string) ($order['payment_status'] ?? '');
    if ($st === 'paid')     return 'already_paid';
    if ($st === 'refunded') return 'refunded';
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
            shop_pricing_ensure_cols($pdo);
            $pdo->prepare("UPDATE vendor_licenses SET free_package = :f WHERE id = :id")
                ->execute(['f' => $free, 'id' => $licenseId]);
        } catch (Throwable $e) { error_log('shop_issue_licence free_package: ' . $e->getMessage()); }
    }

    $pdo->prepare("UPDATE vendor_shop_orders SET license_id = :lid, license_key = :lk WHERE id = :id")
        ->execute(['lid' => $licenseId, 'lk' => $key, 'id' => $order['id']]);
    return ['id' => $licenseId, 'key' => $key];
}
