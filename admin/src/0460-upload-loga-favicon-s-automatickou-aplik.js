// =============================================================
// 🖼️ UPLOAD LOGA + FAVICON (s automatickou aplikací po načtení)
// =============================================================
window.uploadLogo = async function() {
  const file = document.getElementById('ns-logo-file')?.files?.[0];
  if (!file) return;
  const fd = new FormData();
  fd.append('logo', file);
  try {
    const res = await api('admin_nastaveni.php?action=upload_logo', { method: 'POST', body: fd });
    // Aktualizovat náhledy v aktuální stránce
    const lp = document.getElementById('ns-logo-preview');
    const fp = document.getElementById('ns-favicon-preview');
    if (lp) lp.innerHTML = `<img src="${esc(res.logo_url)}" style="max-width:100%;max-height:100%;object-fit:contain" alt="Logo">`;
    if (fp) fp.innerHTML = `<img src="${esc(res.favicon_url)}" style="width:32px;height:32px;object-fit:contain" alt="Favicon">`;
    // Aplikovat favicon globálně
    aplikovatFavicon(res.favicon_url);
    // Aplikovat logo do sidebaru a topbaru
    aplikovatLogo(res.logo_url);
    // Refresh nastaveni stránky pro tlačítko "Odstranit"
    renderNastaveni();
  } catch (e) { alert('Chyba při uploadu: ' + e.message); }
};

window.removeLogo = async function() {
  if (!(await confirmDialog({ msg: 'Opravdu odstranit logo a favicon? Vrátí se výchozí.', danger: true }))) return;
  try {
    await api('admin_nastaveni.php?action=remove_logo', { method: 'POST' });
    aplikovatFavicon(null);
    aplikovatLogo(null);
    renderNastaveni();
  } catch (e) { alert('Chyba: ' + e.message); }
};

// Dynamická aplikace favicon (přidá nebo aktualizuje <link rel="icon">)
window.aplikovatFavicon = function(url) {
  // Smaž stávající
  document.querySelectorAll('link[rel="icon"], link[rel="shortcut icon"]').forEach(l => l.remove());
  if (!url) return;
  const link = document.createElement('link');
  link.rel = 'icon';
  link.type = 'image/png';
  link.href = url;
  document.head.appendChild(link);
};

// Dynamická aplikace loga do sidebaru a login screen
window.aplikovatLogo = function(url) {
  // Sidebar logo (R kruh)
  document.querySelectorAll('.sidebar-logo .logo-icon, .login-logo-icon').forEach(el => {
    if (url) {
      el.innerHTML = `<img src="${url}" style="width:100%;height:100%;object-fit:contain;border-radius:inherit" alt="Logo">`;
      el.style.padding = '4px';
      el.style.background = '#fff';
    } else {
      el.innerHTML = 'R';
      el.style.padding = '';
      el.style.background = '';
    }
  });
};

// 📊 v3.0.310 — Google Analytics na admin core (hlavní aplikaci). Per-install ID
// (ga_measurement_id_core), client-side injekce gtag — vzor jako b2b/app.js + POS.
// 🍪 v3.0.399 — GDPR/ePrivacy: gtag se načte AŽ po souhlasu (stejný localStorage klíč
//   jako B2B portál appek_cookie_consent_v1 → jedna volba na prohlížeč platí všude).
function _ccAdminGet() { try { const r = JSON.parse(localStorage.getItem('appek_cookie_consent_v1') || 'null'); return (r && typeof r.analytics === 'boolean') ? r : null; } catch (e) { return null; } }
function _ccAdminSave(a) { try { localStorage.setItem('appek_cookie_consent_v1', JSON.stringify({ v: 1, analytics: !!a, ts: new Date().toISOString() })); } catch (e) {} }
function _gaCoreLoad() {
  const id = window._ccGaCoreId;
  if (!id || window._gaCoreLoaded) return;
  window._gaCoreLoaded = true;
  const gs = document.createElement('script');
  gs.async = true;
  gs.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(id);
  document.head.appendChild(gs);
  window.dataLayer = window.dataLayer || [];
  window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
  window.gtag('js', new Date());
  window.gtag('config', id, { anonymize_ip: true });
}
window.ccAdminApply = function(analytics) {
  _ccAdminSave(analytics);
  if (analytics) _gaCoreLoad();
  const e = document.getElementById('cc-banner'); if (e) e.remove();
};
function _ccAdminBanner() {
  if (document.getElementById('cc-banner')) return;
  const d = document.createElement('div');
  d.id = 'cc-banner'; d.setAttribute('role', 'dialog'); d.setAttribute('aria-label', 'Souhlas s cookies');
  d.style.cssText = 'position:fixed;right:14px;bottom:14px;z-index:99999;background:#fff;border:1px solid #e2e2e2;border-radius:12px;box-shadow:0 6px 22px rgba(0,0,0,0.16);padding:12px 13px;width:290px;max-width:calc(100vw - 28px);font-size:12.5px;line-height:1.45;color:#222';
  d.innerHTML =
    '<div style="font-weight:700;margin-bottom:4px">🍪 Cookies</div>' +
    '<div style="color:#555;margin-bottom:10px">Nezbytné pro provoz, se souhlasem i <strong>analytické</strong> (Google Analytics, anonymizovaná IP). Volbu lze kdykoli změnit smazáním cookies.</div>' +
    '<div style="display:flex;gap:6px">' +
      '<button onclick="ccAdminApply(true)" style="flex:1;padding:8px 4px;border:none;border-radius:8px;background:#166534;color:#fff;font-weight:700;cursor:pointer;font-size:12.5px">Přijmout</button>' +
      '<button onclick="ccAdminApply(false)" style="flex:1;padding:8px 4px;border:none;border-radius:8px;background:#374151;color:#fff;font-weight:700;cursor:pointer;font-size:12.5px">Odmítnout</button>' +
    '</div>';
  document.body.appendChild(d);
}
window.aplikovatGaCore = function(id) {
  id = (id || '').trim();
  if (!id || !/^(G|AW|UA)-[A-Z0-9-]{4,}$/i.test(id)) return;
  window._ccGaCoreId = id;
  const c = _ccAdminGet();
  if (c) { if (c.analytics) _gaCoreLoad(); }   // volba uložena → respektuj
  else _ccAdminBanner();                        // bez volby → banner, GA se NEnačte
};

// 🍪 v3.0.401 — karta Soukromí/GDPR v Nastavení → Integrace (stav souhlasu, změna volby, zásady)
window.gdprRefreshStav = function(n) {
  const el = document.getElementById('ns-gdpr-stav');
  if (!el) return;
  const c = _ccAdminGet();
  const stav = !c ? '⚪ Bez volby (lišta se zobrazí)' : (c.analytics ? '🟢 Souhlas udělen' : '🔴 Odmítnuto');
  const mereni = [];
  if (n) {
    if (n.ga_measurement_id)      mereni.push('B2B');
    if (n.ga_measurement_id_pos)  mereni.push('POS');
    if (n.ga_measurement_id_core) mereni.push('Admin');
    if (n.tracking_custom_code)   mereni.push('vlastní kód');
  }
  el.textContent = 'Tento prohlížeč: ' + stav + (mereni.length ? ' · Měření zapnuto: ' + mereni.join(', ') : ' · Měření vypnuto');
};
window.gdprZmenitVolbu = function() {
  try { localStorage.removeItem('appek_cookie_consent_v1'); } catch (e) {}
  _ccAdminBanner();
  gdprRefreshStav(null);
  toast('Volba smazána — lišta se znovu zobrazí (i na POS/B2B v tomto prohlížeči)', 'info');
};
window.gdprZasady = function() {
  const ex = document.getElementById('gdpr-modal'); if (ex) ex.remove();
  const firma = (state.nastaveni && state.nastaveni.firma_nazev) || 'provozovatel';
  const ov = document.createElement('div'); ov.id = 'gdpr-modal';
  ov.style.cssText = 'position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,0.45);display:flex;align-items:center;justify-content:center;padding:16px';
  ov.innerHTML =
    '<div role="dialog" aria-label="Zásady cookies" style="background:#fff;border-radius:16px;max-width:620px;width:100%;max-height:88vh;overflow:auto;padding:24px;font-size:13.5px;line-height:1.6;color:#222">' +
      '<div style="font-size:18px;font-weight:800;margin-bottom:12px">🍪 Zásady používání cookies</div>' +
      '<p>Aplikaci provozuje <strong>' + esc(firma) + '</strong>. Cookies jsou malé soubory ukládané ve vašem prohlížeči.</p>' +
      '<p><strong>Nezbytné cookies</strong> (vždy aktivní): udržení přihlášení (session), bezpečnost (CSRF), stav košíku. Bez nich aplikace nefunguje, proto nevyžadují souhlas.</p>' +
      '<p><strong>Analytické cookies</strong> (jen s vaším souhlasem): Google Analytics 4 (anonymizovaná IP) a případný vlastní měřicí kód provozovatele — načítají se až po udělení souhlasu.</p>' +
      '<p><strong>Odvolání souhlasu:</strong> kdykoli tlačítkem „↺ Změnit volbu" v Nastavení → Integrace → Soukromí/GDPR, nebo smazáním cookies v prohlížeči.</p>' +
      '<p><strong>Vaše práva (GDPR):</strong> přístup, oprava, výmaz, omezení zpracování, námitka a stížnost u ÚOOÚ (uoou.cz).</p>' +
      '<div style="margin-top:16px"><button onclick="document.getElementById(\'gdpr-modal\').remove()" style="padding:9px 16px;border:1px solid #ccc;border-radius:9px;background:#fff;cursor:pointer">Zavřít</button></div>' +
    '</div>';
  ov.onclick = function (e) { if (e.target === ov) ov.remove(); };
  document.body.appendChild(ov);
};

// Auto-load logo + favicon (+ GA core) při startu aplikace
(async function _initBranding() {
  try {
    // Cached endpoint — rychlé
    const n = await api('admin_nastaveni.php');
    if (n.firma_favicon_url) aplikovatFavicon(n.firma_favicon_url);
    if (n.firma_logo_url)    aplikovatLogo(n.firma_logo_url);
    if (n.ga_measurement_id_core) aplikovatGaCore(n.ga_measurement_id_core);
    // 🧭 v3.0.661 — schované sekce menu (celá firma); chybějící klíč = nic neschovávat
    if (window.menuSkryteFromServer) window.menuSkryteFromServer(n.menu_skryte || '[]');
    // 🖥️ v3.0.522 — skrýt ikony (starší monitory): server nastavení → aplikuj i na novém zařízení bez localStorage
    if (n.skryt_ikony === '1') { try { localStorage.setItem('appek_hide_emoji', '1'); } catch (e) {} if (window.appekHideEmoji) window.appekHideEmoji.enable(); }
  } catch (e) { /* neauth nebo network — ignore */ }
})();

window.uploadObrazek = async function() {
  const file = document.getElementById('img-file').files[0];
  if (!file) return;
  
  const fd = new FormData();
  fd.append('obrazek', file);
  
  try {
    const res = await api('admin_vyrobky.php?action=upload', { method: 'POST', body: fd });
    document.getElementById('img-url').value = res.url;
    document.getElementById('img-preview').innerHTML = `<img src="${esc(res.url)}">`;
  } catch (e) { alert('Chyba: ' + e.message); }
};

window.zrusitObrazek = function() {
  document.getElementById('img-url').value = '';
  document.getElementById('img-preview').innerHTML = '<div class="image-preview-empty">📷</div>';
};

// 🆕 v3.0.295 — obor výrobku → hint + zvýraznění relevantních polí (provázání s balíčky)
window.vyOborChange = function() {
  const obor = (document.getElementById('vy-obor') || {}).value || '';
  const hint = document.getElementById('vy-obor-hint');
  const hmRow = document.getElementById('vy-obsah');
  const map = {
    dort: '🎂 Konfigurovatelný dort — zákazník volí velikost/příchuť/dekoraci. Počítá se do denní <strong>kapacity pečení</strong>. Vyplň hmotnost (porce).',
    chlebicek: '🥪 Počítá se do denní kapacity (chlebíčky).',
    zakusek: '🍰 Počítá se do denní kapacity (zákusky).',
  };
  if (hint) hint.innerHTML = map[obor] || 'Běžný výrobek — nezapočítává se do speciální kapacity balíčků.';
  if (hmRow) hmRow.style.boxShadow = obor === 'dort' ? '0 0 0 2px var(--primary)' : '';
};

window.vyPrepocet = function() {
  const cena = parseFloat(document.getElementById('vy-cena')?.value) || 0;
  const obsah = parseFloat(document.getElementById('vy-obsah')?.value) || 0;
  const obsahJed = document.getElementById('vy-obsah-jed')?.value || '';
  const box = document.getElementById('vy-prepocet');
  if (!box) return;

  // Synchronizace: pokud unit g/kg → naplň hidden hmotnost_g (pro backward compat)
  const hmHidden = document.getElementById('vy-hm');
  if (hmHidden) {
    let hmG = '';
    if (obsah > 0 && obsahJed === 'g')  hmG = Math.round(obsah);
    else if (obsah > 0 && obsahJed === 'kg') hmG = Math.round(obsah * 1000);
    hmHidden.value = hmG;
  }

  // Náhled cena/kg|l — počítáme s DPH (běžně se uvádí cena s DPH/kg)
  const dphSelect = document.getElementById('vy-dph');
  let dphPct = 12;
  if (dphSelect) {
    const opt = dphSelect.options[dphSelect.selectedIndex];
    const sazbaTxt = opt?.textContent || '';
    const m = sazbaTxt.match(/(\d+)\s*%/);
    if (m) dphPct = parseInt(m[1]) || 12;
  }
  const cenaSDph = cena * (1 + dphPct / 100);

  let kg = 0, l = 0;
  if (obsahJed === 'g') kg = obsah / 1000;
  else if (obsahJed === 'kg') kg = obsah;
  else if (obsahJed === 'ml') l = obsah / 1000;
  else if (obsahJed === 'l') l = obsah;

  if (cena <= 0 || (kg <= 0 && l <= 0)) { box.style.display = 'none'; return; }

  if (kg > 0) box.innerHTML = `→ ${(cenaSDph / kg).toFixed(2).replace('.', ',')} Kč / kg`;
  else if (l > 0) box.innerHTML = `→ ${(cenaSDph / l).toFixed(2).replace('.', ',')} Kč / l`;
  box.style.display = 'block';
};

window.ulozitVyrobek = async function(id) {
  const data = {
    id: id || undefined,
    cislo: document.getElementById('vy-cislo').value || null,
    ean: document.getElementById('vy-ean')?.value.replace(/\D/g, '') || null,
    nazev: document.getElementById('vy-nazev').value.trim(),
    slozeni: document.getElementById('vy-sloz')?.value || null,
    popis: document.getElementById('vy-popis').value || null,
    alergeny: document.getElementById('vy-aler').value || null,
    kategorie_id: parseInt(document.getElementById('vy-kat').value) || null,
    jednotka_id: parseInt(document.getElementById('vy-jed').value),
    cena_bez_dph: parseFloat(document.getElementById('vy-cena').value),
    sazba_dph_id: parseInt(document.getElementById('vy-dph').value),
    hmotnost_g: (() => { const el = document.getElementById('vy-hmotnost') || document.getElementById('vy-hm'); const raw = ((el && el.value) || '').trim(); if (raw === '') return null; const v = parseInt(raw); return v > 0 ? v : null; })(),
    rozmer_d: (() => { const v = parseFloat((document.getElementById('vy-rozmer-d') || {}).value); return v > 0 ? v : null; })(),
    rozmer_s: (() => { const v = parseFloat((document.getElementById('vy-rozmer-s') || {}).value); return v > 0 ? v : null; })(),
    rozmer_v: (() => { const v = parseFloat((document.getElementById('vy-rozmer-v') || {}).value); return v > 0 ? v : null; })(),
    obsah: parseFloat(document.getElementById('vy-obsah')?.value) || null,
    obsah_jednotka: document.getElementById('vy-obsah-jed')?.value || null,
    nutricni_hodnoty: (() => {
      const keys = ['energie_kj','energie_kcal','tuky','tuky_nasycene','sacharidy','cukry','bilkoviny','sul'];
      const out = {};
      let any = false;
      keys.forEach(k => {
        const el = document.getElementById('vy-nutr-' + k);
        const v = el ? parseFloat(el.value) : NaN;
        if (!isNaN(v) && el?.value !== '') { out[k] = v; any = true; }
      });
      return any ? out : null;
    })(),
    obrazek_url: document.getElementById('img-url').value || null,
    min_objednavka: parseInt(document.getElementById('vy-min').value) || 1,
    aktivni: document.getElementById('vy-akt').checked ? 1 : 0,
    oblibeny: document.getElementById('vy-obl').checked ? 1 : 0,
    // 🆕 v3.0.328 — prodej na váhu (cena = za vaha_jednotka; plu = kód pro váhové čárové kódy)
    na_vahu: document.getElementById('vy-navahu')?.checked ? 1 : 0,
    plu: parseInt(document.getElementById('vy-plu')?.value) || null,
    vaha_jednotka: document.getElementById('vy-vjed')?.value || 'kg',
    // Statusové štítky — nezávislé na slevě
    je_akce: document.getElementById('vy-akce')?.checked ? 1 : 0,
    je_novinka: document.getElementById('vy-novinka')?.checked ? 1 : 0,
    je_doprodej: document.getElementById('vy-doprodej')?.checked ? 1 : 0,
    je_vyprodano: document.getElementById('vy-vyprodano')?.checked ? 1 : 0,
    slozeni_polozky: vyCollectSlozeni(),
    // 🆕 v3.0.156 — doba přípravy + kuchyňská stanice (jen když je sekce vyrenderovaná = balíček Restaurace)
    ...(document.getElementById('vy-prep') ? { priprava_min: parseInt(document.getElementById('vy-prep').value) || 0 } : {}),
    ...(document.getElementById('vy-station') ? { kitchen_station_id: parseInt(document.getElementById('vy-station').value) || null } : {}),
    ...(document.getElementById('vy-obor') ? { obor: document.getElementById('vy-obor').value || null } : {}),
    // 🆕 v3.0.303 — polotovar (sestavy/BOM) + hybrid sklad + výrobní postup
    ...(document.getElementById('vy-polotovar') ? {
      je_polotovar: document.getElementById('vy-polotovar').checked ? 1 : 0,
      sleduje_sklad: (document.getElementById('vy-sleduje-sklad') && document.getElementById('vy-sleduje-sklad').checked) ? 1 : 0,
      postup_json: JSON.stringify((document.getElementById('vy-postup')?.value || '').split('\n').map(s => s.trim()).filter(Boolean)),
    } : {}),
    // 🆕 v3.0.213 — viditelnost na POS (jen když je přepínač vyrenderovaný = balíček Restaurace)
    ...(document.getElementById('vy-pos') ? { zobrazit_na_pos: document.getElementById('vy-pos').checked ? 1 : 0 } : {}),
  };

  // Validace s konkrétními hláškami (snáz se zjistí, co chybí)
  if (!data.nazev) {
    const el = document.getElementById('vy-nazev');
    if (el) { el.focus(); el.style.outline = '2px solid var(--err)'; setTimeout(() => el.style.outline = '', 2500); }
    return alert('Vyplňte název výrobku.');
  }
  if (isNaN(data.cena_bez_dph) || data.cena_bez_dph === null) {
    const el = document.getElementById('vy-cena');
    if (el) { el.focus(); el.style.outline = '2px solid var(--err)'; setTimeout(() => el.style.outline = '', 2500); }
    return alert('Vyplňte cenu výrobku (může být 0).');
  }
  if (!data.jednotka_id) {
    const el = document.getElementById('vy-jed');
    if (el) { el.focus(); el.style.outline = '2px solid var(--err)'; setTimeout(() => el.style.outline = '', 2500); }
    return alert('Vyberte jednotku.');
  }
  if (!data.sazba_dph_id) {
    const el = document.getElementById('vy-dph');
    if (el) { el.focus(); el.style.outline = '2px solid var(--err)'; setTimeout(() => el.style.outline = '', 2500); }
    return alert('Vyberte sazbu DPH.');
  }

  if (window._savingVyrobek) return;            // 🆕 v3.0.347 — zábrana dvojího odeslání (dupl. produkt)
  window._savingVyrobek = true;
  try {
    const res = await api('admin_vyrobky.php', {
      method: id ? 'PUT' : 'POST',
      body: JSON.stringify(data),
    });
    // 🐛 v3.0.598 — server zahodil cyklickou složku receptu → řekni to (dřív zmizela potichu)
    if (res && Array.isArray(res.warnings) && res.warnings.length) alert('Výrobek uložen, ale:\n\n• ' + res.warnings.join('\n• '));
    closeModal();
    // ✏️ v3.0.640 — editor otevřený z cenovek: zůstaň na Štítcích a překresli (dřív skok do Výrobků)
    if (state.current === 'stitky' && typeof window.stPoUlozeniVyrobku === 'function') await window.stPoUlozeniVyrobku(id || (res && res.id));
    else navigate('vyrobky');
  } catch (e) { alert('Chyba: ' + e.message); }
  finally { window._savingVyrobek = false; }
};

window.smazatVyrobek = async function(id) {
  if (!await confirmDelete2x({ co: 'tento výrobek', detail: 'Pokud má historické objednávky, výrobek se pouze skryje (nezůstanou rozbité doklady).' })) return;
  await api(`admin_vyrobky.php?id=${id}`, { method: 'DELETE' });
  closeModal();
  if (state.current === 'stitky' && typeof window.stPoUlozeniVyrobku === 'function') await window.stPoUlozeniVyrobku(id, true);
  else navigate('vyrobky');
};

