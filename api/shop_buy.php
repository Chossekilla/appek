<?php
/**
 * 🛒 SHOP BUY — veřejný endpoint pro objednávky z appek.cz/sales/.
 *
 * POST /api/shop_buy.php
 *   Body: JSON {
 *     customer_name, customer_company, customer_email, customer_phone,
 *     customer_country, customer_ico, customer_dic, customer_address,
 *     tier, packages: [...], install_url, notes, locale
 *   }
 *
 * Zapisuje do `vendor_shop_orders` (sdílí vendor DB).
 * Po vytvoření vrací JSON s order_no + payment instructions.
 *
 * Tento endpoint MUSÍ být dostupný i pokud vendor je na samostatné subdoméně.
 * Předpoklad: appek.cz/api/ má přístup k vendor DB credentialům přes
 * `api/vendor_db_config.local.php` (volitelný soubor) nebo přes
 * `vendor/config.local.php` pokud je dostupný (stejný server).
 */

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    exit;
}

// ── Načti config pro vendor DB ──────────────────────────────────
$vendorConfigPaths = [
    __DIR__ . '/vendor_db_config.local.php',          // dedikovaný config pro api → vendor
    realpath(__DIR__ . '/..') . '/vendor/config.local.php',  // sdílený, pokud vendor je na stejném serveru
];
$vendorConfigLoaded = false;
foreach ($vendorConfigPaths as $cfg) {
    if ($cfg && file_exists($cfg)) {
        require_once $cfg;
        $vendorConfigLoaded = true;
        break;
    }
}

if (!$vendorConfigLoaded || !defined('VENDOR_DB_HOST')) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'vendor_db_not_configured']);
    exit;
}

// ── Načti vstup ─────────────────────────────────────────────────
$raw = file_get_contents('php://input');
$d = json_decode($raw, true);
if (!is_array($d)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_json']);
    exit;
}

// Validace povinných polí
$name  = trim($d['customer_name'] ?? '');
$email = trim($d['customer_email'] ?? '');
$tier  = trim($d['tier'] ?? '');
// 💰 v3.0.647 — cena se počítá NA SERVERU z vendor_packages (total_kc z klienta se ignoruje,
//   dřív šel podvrhnout). Klient ho posílá jen kvůli kontrole — rozdíl se zaloguje.
$clientTotal = (float) ($d['total_kc'] ?? 0);
$total = 0.0;
// 🆕 PRONÁJEM (Fáze 2): rental_months > 0 → objednávka pronájmu (licence rental=1, expires=+N měsíců).
//   0 = klasický roční/perpetual prodej (beze změny). Povolené periody: 1/3/6/12.
$rentalMonths = (int) ($d['rental_months'] ?? 0);
if (!in_array($rentalMonths, [0, 1, 3, 6, 12], true)) $rentalMonths = 0;

if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $tier === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'missing_fields']);
    exit;
}

try {
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        VENDOR_DB_HOST, defined('VENDOR_DB_PORT') ? VENDOR_DB_PORT : 3306, VENDOR_DB_NAME);
    $pdo = new PDO($dsn, VENDOR_DB_USER, VENDOR_DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    // 🆕 PRONÁJEM (Fáze 2): idempotentní migrace sloupce rental_months
    try {
        $hasRm = $pdo->query("SHOW COLUMNS FROM vendor_shop_orders LIKE 'rental_months'")->fetchAll();
        if (!$hasRm) $pdo->exec("ALTER TABLE vendor_shop_orders ADD COLUMN rental_months INT NOT NULL DEFAULT 0");
    } catch (Throwable $e) { /* neblokuj objednávku */ }

    // 🆕 A/B landing: idempotentní migrace sloupce landing_variant (ze které varianty přišla objednávka)
    try {
        $hasLv = $pdo->query("SHOW COLUMNS FROM vendor_shop_orders LIKE 'landing_variant'")->fetchAll();
        if (!$hasLv) $pdo->exec("ALTER TABLE vendor_shop_orders ADD COLUMN landing_variant VARCHAR(32) DEFAULT NULL");
    } catch (Throwable $e) { /* neblokuj objednávku */ }

    // 🎟️ Slevový kupon — idempotentní migrace sloupců + AUTORITATIVNÍ přepočet slevy server-side
    //   (klient pošle jen kód; slevu %/Kč bere server z vendor_coupons → nelze podvrhnout).
    try {
        $hasCc = $pdo->query("SHOW COLUMNS FROM vendor_shop_orders LIKE 'coupon_code'")->fetchAll();
        if (!$hasCc) {
            $pdo->exec("ALTER TABLE vendor_shop_orders ADD COLUMN coupon_code VARCHAR(64) DEFAULT NULL");
            $pdo->exec("ALTER TABLE vendor_shop_orders ADD COLUMN discount_kc DECIMAL(10,2) NOT NULL DEFAULT 0");
        }
    } catch (Throwable $e) { /* neblokuj objednávku */ }

    // 💰 Autoritativní cena košíku + 🎁 balíček zdarma ke core (nejdražší vybraný)
    require_once __DIR__ . '/_shop_pricing_lib.php';
    $priced = shop_price_cart($pdo, is_array($d['packages'] ?? null) ? $d['packages'] : [], $rentalMonths);
    $total  = $priced['total'];
    // 🔒 v3.0.650 — košík MUSÍ obsahovat core: vydaný klíč ho obsahuje vždy (vendor/_license.php), takže
    //   košík bez core = core navždy za cenu add-onu. Checkout core vynucuje; tohle chytá podvržený požadavek.
    if (!$priced['packages'] || $total <= 0 || empty($priced['has_core'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'missing_fields']);
        exit;
    }
    $tier = 'custom';  // v3.0.650 — typ objednávky určuje server (vlastní sestava s core), ne klient
    if (abs($clientTotal - $total) > 0.5) {
        error_log(sprintf('shop_buy: klient poslal total %.2f, server spočítal %.2f (%s)',
            $clientTotal, $total, implode(',', $priced['packages'])));
    }
    shop_pricing_ensure_cols($pdo);

    $couponCode    = strtoupper(trim($d['coupon_code'] ?? ''));
    $discountKc    = 0.0;
    $couponApplied = null;
    if ($couponCode !== '') {
        try {
            require_once __DIR__ . '/_shop_coupon_lib.php';
            shop_coupon_ensure_table($pdo);
            [$cValid, , , $cDisc] = shop_coupon_eval($pdo, $couponCode, $total);
            if ($cValid && $cDisc > 0) {
                $discountKc    = $cDisc;
                $total         = max(0, round($total - $cDisc, 2));  // účtovaná částka = subtotal − sleva
                $couponApplied = $couponCode;
            }
        } catch (Throwable $e) { error_log('shop_buy coupon: ' . $e->getMessage()); }
    }

    // Rate limit — max 5 objednávek z jedné IP za 10 minut
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $ip = trim(explode(',', $ip)[0]);
    $check = $pdo->prepare("SELECT COUNT(*) FROM vendor_shop_orders WHERE ip = :ip AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
    $check->execute(['ip' => $ip]);
    if ((int) $check->fetchColumn() >= 5) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => 'rate_limited']);
        exit;
    }

    // Generuj order_no — formát APPEK-ORD-YYYYMMDD-XXXX
    $orderNo = 'APPEK-ORD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));

    // platné prodejné klíče (lib už vyřadil catering/sezona + neznámé/neaktivní)
    $packages = $priced['packages'];
    $packagesJson = json_encode(array_values($packages));

    $stmt = $pdo->prepare("
        INSERT INTO vendor_shop_orders
          (order_no, customer_name, customer_company, customer_email, customer_phone,
           customer_country, customer_ico, customer_dic, customer_address,
           tier, packages_json, install_url, notes, total_kc, currency,
           payment_method, payment_status, locale, ip, user_agent, rental_months, landing_variant,
           coupon_code, discount_kc, free_package, free_kc)
        VALUES
          (:no, :n, :c, :e, :p, :co, :ico, :dic, :addr,
           :tier, :pkg, :url, :notes, :total, :curr,
           :pm, 'pending', :loc, :ip, :ua, :rm, :lv, :coupon, :disc, :fp, :fkc)
    ");
    $stmt->execute([
        'no'   => $orderNo,
        'n'    => $name,
        'c'    => trim($d['customer_company'] ?? '') ?: null,
        'e'    => $email,
        'p'    => trim($d['customer_phone'] ?? '') ?: null,
        'co'   => strtoupper(substr(trim($d['customer_country'] ?? 'CZ'), 0, 2)),
        'ico'  => trim($d['customer_ico'] ?? '') ?: null,
        'dic'  => trim($d['customer_dic'] ?? '') ?: null,
        'addr' => trim($d['customer_address'] ?? '') ?: null,
        'tier' => $tier,
        'pkg'  => $packagesJson,
        'url'  => trim($d['install_url'] ?? '') ?: null,
        // 🔒 v3.0.659 (F1) — bez znaku ⚠ a řídicích znaků: text zákazníka nikdy nevypadá jako záznam systému
        'notes' => shop_customer_note($d['notes'] ?? null),
        'total' => $total,
        // 🔒 v3.0.650 — měnu určuje server (prodáváme v CZK): z klienta šlo poslat např. HUF → GoPay by
        //   účtoval 12 990 HUF místo 12 990 Kč a callback kontroloval jen číslo částky.
        'curr' => 'CZK',
        'pm'   => in_array(($d['payment_method'] ?? 'bank'), ['bank', 'card', 'crypto', 'manual'], true) ? $d['payment_method'] : 'bank',
        'loc'  => strtolower(substr(trim($d['locale'] ?? 'cs'), 0, 2)),
        'ip'   => $ip,
        'ua'   => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
        'rm'   => $rentalMonths,
        'lv'   => preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($d['landing_variant'] ?? ''))) ?: null,
        'coupon' => $couponApplied,
        'disc'   => $discountKc,
        'fp'     => $priced['free_key'],
        'fkc'    => $priced['free_kc'],
    ]);

    // 🎟️ Kupon použit → započítej použití (best-effort, neblokuj objednávku)
    if ($couponApplied !== null) {
        try {
            $pdo->prepare("UPDATE vendor_coupons SET pouzito = pouzito + 1 WHERE kod = :k")
                ->execute(['k' => $couponApplied]);
        } catch (Throwable $e) { /* neblokuj */ }
    }

    // 🆕 Admin notifikace o NOVÉ OBJEDNÁVCE (čeká na platbu). Master-only (potřebuje vendor/_mail.php).
    try {
        $vendorRoot = realpath(__DIR__ . '/..') . '/vendor';
        if (is_dir($vendorRoot) && is_file($vendorRoot . '/_mail.php')) {
            require_once $vendorRoot . '/_lib.php';
            require_once $vendorRoot . '/_mail.php';
            vendor_send_admin_notification([
                'order_no'         => $orderNo,
                'total_kc'         => $total,
                'customer_name'    => $name,
                'customer_company' => $d['customer_company'] ?? '',
                'customer_email'   => $email,
                'customer_phone'   => $d['customer_phone'] ?? '',
                'install_url'      => $d['install_url'] ?? '',
                'packages_json'    => $packagesJson,
            ], [], 'order');
        }
    } catch (Throwable $e) { error_log('shop_buy admin-notif: ' . $e->getMessage()); }

    echo json_encode([
        'ok'       => true,
        'order_no' => $orderNo,
        'total_kc' => $total,
        'free_package' => $priced['free_key'],
        'free_kc'      => $priced['free_kc'],
        // Defaultní platební instrukce — zákazník zaplatí převodem na účet,
        // následně vendor manuálně označí jako paid v vendor/shop.php.
        // V další iteraci tudy vrátíme Stripe Checkout URL apod.
        'payment_instructions' => [
            'bank_account'     => 'Bude doplněno z vendor settings',
            'variable_symbol'  => preg_replace('/\D/', '', $orderNo),
            'amount_kc'        => $total,
            'message'          => "APPEK objednávka $orderNo · $name",
        ],
    ]);
} catch (Throwable $e) {
    error_log('shop_buy: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'server_error']);
}
