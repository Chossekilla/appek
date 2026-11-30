# Heartbeat z lokálních / LAN instalací — jen platnost licence (v3.0.652)

## Proč
Od v3.0.437 instalace na lokálním hostu (localhost, 127.x, ::1, 10.x, 192.168.x, 172.16–31.x,
*.local / *.lan / *.test) dodavateli vůbec neposílaly heartbeat — `api/license_heartbeat.php` skončil
dřív, než zavolal dodavatele i `license_state_save`. Důsledky:
1. Měsíční pronájem na „local" / „hybrid" masteru se po vypršení nikdy nezamkl (`license_validity()`
   neměla `valid_until` ani `rental`), přestože `install.php` tyto režimy nabízí.
2. Datum uložené dřív (veřejná adresa nebo verze 3.0.411–3.0.436) se nikdy nesmazalo → po něm se vypnuly
   balíčky, i když je licence u dodavatele navždy (např. #5 na localhostu, #11 na 127.0.0.1:8899).

Heartbeat se v3.0.437 vypnul, protože otisk instalace obsahuje adresu: demo klíč na localhostu = neshoda
otisku → po 3× dodavatel klíč zamkne.

## Cíle / ne-cíle
- Cíl: LAN zná platnost licence (datum, pronájem, balíček zdarma, výzvu k novému klíči) → pronájem se
  zamkne jako v cloudu, licence navždy smaže staré datum.
- Ne-cíl: hlídání pirátství na LAN (nejde — viz níže) a změna politiky odvolání (LAN se za odvolání ani
  pirátství nezamyká, stejně jako dřív).
- Anti-cíl: zamykat legitimní LAN provoz nebo hybrid kvůli otisku.

## Varianty
- **A (zvoleno uživatelem 2026-11-30)** — heartbeat i z LAN s `dev:1`, bez otisku a bez e-mailů/statistik;
  dodavatel vrátí jen platnost, nic neváže na instalaci a nehlídá pirátství.
- B — vynechávat jen loopback, LAN plný heartbeat s otiskem: stejná LAN instalace má víc adres (localhost na
  PC, 192.168.x z kasy, název.local) → různé otisky → po 3 neshodách zámek; hybrid se stejným klíčem
  v cloudu taky; #5 a #11 (loopback) by zůstaly neopravené.
- C — na LAN nevynucovat nic (ignorovat datum i pronájem): opraví bod 2, bod 1 by se stal pravidlem
  (pronájem na LAN zadarmo).

## Návrh (A)
- Klient (`api/license_heartbeat.php`): na dev hostu payload jen `license_key, install_url, install_host,
  app_version, php_version, dev:1` (žádný otisk, e-maily, počty). Odpověď uloží jako dřív (datum, rental,
  free_package, key_superseded), ale `pirate` z odpovědi na dev hostu nikdy nevede k pirátskému příznaku,
  stavu locked/revoked ani `hard` zámku. Session se uvolní hned po ověření admina (volání dodavatele
  trvá až 10 s a blokovalo by ostatní požadavky téhož admina — nově i na LAN bez internetu).
- Dodavatel (`vendor/heartbeat.php`): `dev:1` + lokální `install_host` (`vendor_hb_is_dev_host`, zrcadlo
  klientského `license_is_dev_host`) → `vendor_hb_dev_reply`: najde licenci (i starý klíč po reissue
  v lhůtě), vrátí `expires_at` (`vendor_hb_expires`, '' = navždy), `rental`, `free_package`,
  `license_status`, případně `superseded`. `vendor_licenses` se nemění (otisk, install_url,
  last_seen_host patří veřejné instalaci; legacy kontrola key_reuse last_seen_host čte), žádný záznam
  mezi piráty ani e-maily instalace; jen řádek do `vendor_license_heartbeats`. Neznámý klíč → bez
  `expires_at` (klient si nechá, co měl). Příznak dev z veřejné adresy se ignoruje (plná kontrola).
- `admin_pirate_status.php` na dev hostu vrací i výzvu k novému klíči a čas posledního heartbeatu.
- Kompatibilita: starší dodavatel + nový klient → bez otisku nepočítá neshody, nic nezamkne (jen
  případný záznam mezi piráty do nasazení). Klienti 3.0.437–3.0.651 na LAN se opraví až aktualizací.

## Ověření
`php scripts/tests/test_lan_heartbeat_652.php` — shoda adres klient/dodavatel, dev odpověď nad scratch DB,
skutečný `vendor/heartbeat.php` (HEAD i v3.0.651) a skutečný klient z git tagů (3.0.413 → 3.0.437 / 650 /
651 → HEAD) na `php -S`, pronájem na LAN zamkne/odemkne, odvolání ani pirát LAN nezamknou, pomalý
dodavatel neblokuje admina. Mutace (vypnutá dev větev, pirát na LAN, otisk z LAN, přepis last_seen_host,
null místo '', starý předčasný exit, bez uvolnění session) test chytí. Dále test 650 a `scripts/smoke.sh`.
