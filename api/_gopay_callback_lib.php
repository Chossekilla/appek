<?php
/**
 * 💳 GOPAY CALLBACK — logika pro api/gopay_callback.php (tenký obal). v3.0.656 vyčleněno kvůli testům
 *   (jako _stripe_webhook_lib.php): endpoint ověří stav platby přes GoPay API (gopay_verify_status = anti-spoofing)
 *   a výsledek předá sem.
 *
 * GoPay posílá notifikaci po každé změně stavu platby a odpověď jinou než 200 opakuje. Proto:
 *   • 200 = vyřízeno, i když se nic nezměnilo (opakovaná notifikace, nesoulad k ručnímu dořešení);
 *   • 500 = vystavení selhalo, nic se nezapsalo → další notifikace objednávku dokončí (shop_fulfil_order).
 *
 * 🔔 v3.0.656 (kontrola 654):
 *   • nesoulad ČÁSTKY i MĚNY → shop_payment_problem(): poznámka + audit + upozornění JEDNOU na platbu (dřív částka jen
 *     error_log a objednávka tiše čekala; měna posílala upozornění při KAŽDÉ notifikaci). payment_id se při nesouladu
 *     NEPŘEPISUJE (dřív se zapsal ještě před kontrolou — Stripe ověření pak nepoznalo svou session).
 *   • DRUHÁ platba k hotové objednávce (zaplacená s licencí / vrácená) → shop_extra_payment_report() jako u Stripe (S5);
 *     dřív tiché „OK · state=PAID" / „OK · already paid".
 *   • zrušená objednávka s licencí, znovu zaplacená → hlásí shop_fulfil_notify (N1, společné pro všechny brány).
 *   • selhání vystavení → poznámka „PLATBA PŘIJATA – LICENCE NEVYSTAVENA [id platby]" (shop_fulfil_failure, N2).
 * 🔒 v3.0.663 (F-1, kontrola 659): id z gopay_init / portálu je SKUTEČNÁ platba. Když dorazí až po ručním „zaplaceno"
 *   (pokus je v detached_payment_id), nejde o „platbu navíc (vrátit?)" → shop_detached_payment_report („zkontrolovat").
 *
 * Volající musí mít načtené vendor/_lib.php a vendor/_mail.php (vendor_audit, vendor_send_admin_alert, vendor_send_mail).
 */

require_once __DIR__ . '/_shop_pricing_lib.php';   // shop_fulfil_order/notify/failure, shop_payment_problem, shop_extra_payment_report

/** Částka platby GoPay pro dodavatele, např. „15 980,00 CZK" ($status = výsledek gopay_verify_status). */
function gopay_callback_amount_text(array $status): string {
    if (($status['amount_kc'] ?? null) === null) return 'částka neuvedena';
    $cur = strtoupper((string) ($status['raw']['currency'] ?? '')) ?: 'CZK';
    return number_format((float) $status['amount_kc'], 2, ',', ' ') . ' ' . $cur;
}

/**
 * Nesedí platba s objednávkou? null = sedí, jinak popis pro dodavatele.
 *   🔒 v3.0.353 ČÁSTKA (zaplatit míň, dostat licenci na drahý balíček) · 🔒 v3.0.650 MĚNA (stejné číslo v HUF ≠ v Kč;
 *   objednávky jsou v CZK, viz shop_buy). Měna první — v cizí měně je porovnání částky bezpředmětné.
 */
function gopay_callback_mismatch(array $status, array $order): ?string {
    $cur = strtoupper((string) ($status['raw']['currency'] ?? ''));
    if ($cur !== '' && $cur !== 'CZK') return "platba přišla v měně $cur (objednávka je v Kč)";
    $paid = (float) ($status['amount_kc'] ?? 0);
    $due  = (float) ($order['total_kc'] ?? 0);
    if ($paid > 0 && abs($paid - $due) > 0.01) {
        return 'zaplaceno ' . number_format($paid, 2, ',', ' ') . ' Kč, objednávka je na ' . number_format($due, 2, ',', ' ') . ' Kč';
    }
    return null;
}

/**
 * Zpracuje jednu ověřenou notifikaci. Vrací [HTTP kód, text odpovědi].
 * $status = gopay_verify_status($paymentId): ['ok', 'state', 'amount_kc', 'order_number', 'raw' (vč. currency)].
 */
function gopay_callback_handle(PDO $pdo, string $paymentId, array $status): array {
    $orderNo = (string) ($status['order_number'] ?? '');
    $rd = $pdo->prepare("SELECT * FROM vendor_shop_orders WHERE order_no = :no LIMIT 1");
    $rd->execute(['no' => $orderNo]);
    $order = $rd->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        error_log("gopay_callback: order $orderNo not found");
        return [404, 'order not found'];
    }
    $state  = (string) ($status['state'] ?? '');
    $before = (string) $order['payment_status'];
    $same   = hash_equals((string) ($order['payment_id'] ?? ''), $paymentId);

    if ($state === 'PAID') {
        // Hotová objednávka (zaplacená s licencí / vrácená): nic nevystavovat. Opakovaná notifikace téže platby = OK;
        //   🔔 v3.0.656 JINÁ platba = zákazník zaplatil znovu (druhá záložka, i přes Stripe / převodem) → vrátit.
        if ($before === 'refunded' || ($before === 'paid' && !empty($order['license_id']))) {
            if ($same) return [200, 'OK · already paid'];
            // 🔒 v3.0.663 (F-1) — pokus, který odpojilo ruční „zaplaceno": nejspíš TÁŽ platba (potvrzení se zpozdilo) →
            //   upozornění „zkontrolovat" místo „vrátit?" a platba zpět do payment_id (3.0.659 radilo vrátit jedinou platbu)
            if ($before === 'paid' && shop_detached_attempt_match($order, $paymentId)) {
                shop_detached_payment_report($pdo, $order, $paymentId, gopay_callback_amount_text($status), 'GoPay', false, 'gopay_callback');
                return [200, 'OK · already paid · manual attempt reported'];
            }
            shop_extra_payment_report($pdo, $order, $paymentId, gopay_callback_amount_text($status), 'GoPay',
                                      $before === 'refunded' ? 'refunded' : 'paid', 'gopay_callback');
            return [200, 'OK · already paid · other payment reported'];
        }

        $mismatch = gopay_callback_mismatch($status, $order);
        if ($mismatch !== null) {
            error_log("gopay_callback: $mismatch · order=$orderNo — NEoznačeno paid");
            shop_payment_problem($pdo, $order, $paymentId, 'gopay_callback',
                "GoPay: $mismatch. Objednávka NEoznačena jako zaplacená — zkontroluj platbu v GoPay, případně ji vrať.",
                'APPEK — GoPay platba nesedí s objednávkou ' . $orderNo,
                "Platba GoPay $paymentId k objednávce $orderNo: $mismatch.\n"
                . 'Objednávka NEbyla označena jako zaplacená a licence se nevystavila. Zkontroluj platbu v GoPay a vrať ji.');
            // 200 = GoPay notifikaci neopakuje (upozornění stejně jen jednou na platbu); dořeší dodavatel ručně
            return [200, str_starts_with($mismatch, 'platba přišla v měně') ? 'currency mismatch — not processed'
                                                                             : 'amount mismatch — not processed'];
        }

        // 🔒 v3.0.654 — zabrání i vystavení ATOMICKY (shop_fulfil_order); dokončí i starší „zaplaceno bez licence".
        //   Prodloužení (my.appek.cz) jde přes vendor_apply_renewal() ve stejné transakci — licence navždy / odvolaná /
        //   smazaná se neprodlouží → dodavatel vrátí platbu.
        try {
            $res = shop_fulfil_order($pdo, (int) $order['id'], $paymentId, "Auto-generated z GoPay · order $orderNo", 'gopay_callback');
        } catch (Throwable $e) {
            shop_fulfil_failure($pdo, $order, 'gopay_callback', $e, $paymentId);   // poznámka + upozornění (max 1× za 6 h)
            return [500, 'server error'];                                          // nic se nezapsalo → další notifikace dokončí
        }
        shop_fulfil_notify($pdo, $res, 'gopay_callback');   // GA4 (jen při zabrání), e-mail, notifikace, audit, N1

        if (in_array($res['status'], ['done', 'missing'], true)) {
            // souběh: objednávku mezitím vyřídila jiná cesta — téže platby = OK, JINÉ = vrátit
            $now = $res['order'] ?? null;
            if ($now && !hash_equals((string) ($now['payment_id'] ?? ''), $paymentId)) {
                if (($now['payment_status'] ?? '') === 'paid' && shop_detached_attempt_match($now, $paymentId)) {   // F-1
                    shop_detached_payment_report($pdo, $now, $paymentId, gopay_callback_amount_text($status), 'GoPay', false, 'gopay_callback');
                } else {
                    shop_extra_payment_report($pdo, $now, $paymentId, gopay_callback_amount_text($status), 'GoPay',
                                              ($now['payment_status'] ?? '') === 'refunded' ? 'refunded' : 'paid', 'gopay_callback');
                }
            }
        } elseif (!$same && $before === 'paid' && !empty($res['repaired'])) {
            if (shop_detached_attempt_match($order, $paymentId)) {
                // F-1: zaplaceno ručně, licence chyběla, teď dorazila platba k odpojenému pokusu → „zkontrolovat" + platba do payment_id
                shop_detached_payment_report($pdo, $res['order'] ?? $order, $paymentId, gopay_callback_amount_text($status), 'GoPay', true, 'gopay_callback');
            } else {
                // zaplacená jinak (převod / Stripe), licence chyběla → teď dokončená; zaplatil-li zákazník dvakrát, jednu vrátit
                shop_extra_payment_report($pdo, $res['order'] ?? $order, $paymentId, gopay_callback_amount_text($status), 'GoPay',
                                          'repaired', 'gopay_callback');
            }
        }
        return [200, match ($res['status']) {
            'issued'          => 'OK · paid · license generated',
            'license_exists'  => 'OK · paid · license already issued',
            'renewed'         => 'OK · paid · renewal extended ' . (int) ($res['renewal']['months'] ?? 0) . 'm',
            'renewal_skipped' => 'OK · paid · renewal NOT applied (' . ($res['renewal']['skipped'] ?? '?') . ' — refund)',
            default           => 'OK · already paid',
        }];
    }

    // Ostatní stavy: id platby k NEvyřízené objednávce. 🔒 v3.0.654 — zaplacenou / vrácenou nepřepisovat: payment_id
    //   je platba, která ji zaplatila (podle něj Stripe ověření i webhook poznají „tutéž platbu" a jinou nahlásí).
    //   🔒 v3.0.659 (NF1) — ani zrušenou, která už licenci má: payment_id je tam platba, která ji zaplatila. Kdyby ho přepsal
    //   starší pokus (druhá záložka), jeho pozdější zaplacení by shop_fulfil_order vzal za opakované doručení a druhá platba zapadla.
    $pdo->prepare("UPDATE vendor_shop_orders SET payment_id = :pid WHERE id = :id AND payment_status IN ('pending', 'failed', 'cancelled')"
                . ' AND COALESCE(license_id, 0) = 0')
        ->execute(['pid' => $paymentId, 'id' => $order['id']]);
    if (in_array($state, ['CANCELED', 'TIMEOUTED'], true) && $before === 'pending') {
        $pdo->prepare("UPDATE vendor_shop_orders SET payment_status = 'cancelled' WHERE id = :id AND payment_status = 'pending'")
            ->execute(['id' => $order['id']]);
        return [200, 'OK · cancelled'];
    }
    return [200, 'OK · state=' . $state];   // CREATED / PAYMENT_METHOD_CHOSEN / AUTHORIZED → ještě čekáme
}
