// ============================================================
// 🧭 v3.0.661 — MENU APLIKACE: správce schová sekce, které firma nepoužívá (převzato z Můj Foodtruck).
//   Jen z menu (boční + spodní lišta) — stránky dál fungují přes odkazy, nic se nemaže.
//   Uloženo pro celou firmu v nastaveni.menu_skryte (JSON pole data-page), lokálně kopie v localStorage
//   (aplikuje se hned po načtení bez probliknutí). Přehled a Nastavení jsou vždy vidět, ať jde menu vrátit.
// ============================================================
const MENU_ZAMCENE = ['dashboard', 'nastaveni'];
const MENU_JEDNODUCHE = ['dashboard', 'objednavky', 'faktury', 'vyrobky', 'odberatele', 'nastaveni'];
let _menuSkryte = (() => { try { const a = JSON.parse(localStorage.getItem('appek_menu_skryte') || '[]'); return Array.isArray(a) ? a : []; } catch (e) { return []; } })();

function menuSkryteNorm(a) {
  const out = [];
  (Array.isArray(a) ? a : []).forEach((k) => {
    k = String(k);
    if (/^[a-z][a-z0-9_]{1,39}$/.test(k) && !MENU_ZAMCENE.includes(k) && !out.includes(k)) out.push(k);
  });
  return out.slice(0, 40);
}
function menuSkryteApply() {
  let st = document.getElementById('appek-menu-skryte-css');
  if (!st) { st = document.createElement('style'); st.id = 'appek-menu-skryte-css'; document.head.appendChild(st); }
  const k = menuSkryteNorm(_menuSkryte);
  // vyšší specificita než pravidla sidebaru/railu (display:flex !important)
  st.textContent = k.length
    ? k.map((x) => `html body .nav-item[data-page="${x}"][data-page], html body .bottom-nav-item[data-page="${x}"][data-page]`).join(',\n') + '{display:none!important}'
    : '';
}
function menuSkryteSet(arr) {
  _menuSkryte = menuSkryteNorm(arr);
  try { localStorage.setItem('appek_menu_skryte', JSON.stringify(_menuSkryte)); } catch (e) {}
  menuSkryteApply();
}
window.menuSkryteFromServer = function (raw) {
  let a = [];
  try { a = JSON.parse(raw || '[]'); } catch (e) { a = []; }
  menuSkryteSet(a);
};
menuSkryteApply();

window.menuUpravit = function () {
  const polozky = [...document.querySelectorAll('.sidebar .nav-item[data-page]')]
    .map((b) => ({ k: b.dataset.page, ic: (b.querySelector('.nav-icon') || {}).textContent || '', l: (b.querySelector('span:not(.nav-icon)') || b).textContent.trim() }))
    .filter((p, i, arr) => p.k && arr.findIndex((q) => q.k === p.k) === i);
  openModal('✏️ Upravit menu', `
    <p style="margin:0 0 12px;font-size:14px;line-height:1.5;color:var(--text-2)">Vyberte sekce, které chcete mít v menu. Ostatní se jen <b>schovají</b> — nic se nesmaže, data zůstanou a sekci můžete kdykoli zase zobrazit.</p>
    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px">
      <button type="button" class="btn-secondary" onclick="menuPreset('jednoduche')">⚡ Jednoduché menu</button>
      <button type="button" class="btn-secondary" onclick="menuPreset('vse')">Zobrazit vše</button>
    </div>
    <div id="menu-volby" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,200px),1fr));gap:6px 16px">
      ${polozky.map((p) => {
        const zam = MENU_ZAMCENE.includes(p.k);
        return `<label style="display:flex;align-items:center;gap:10px;min-height:40px;cursor:${zam ? 'default' : 'pointer'};font-weight:600"${zam ? ' title="Tahle sekce zůstává vždy vidět"' : ''}>
          <input type="checkbox" value="${esc(p.k)}" ${zam || !_menuSkryte.includes(p.k) ? 'checked' : ''} ${zam ? 'disabled' : ''} style="width:18px;height:18px">
          ${esc(p.ic)} ${esc(p.l)}${zam ? ' <small style="color:var(--text-3);font-weight:400">(vždy)</small>' : ''}</label>`;
      }).join('')}
    </div>
    <p style="margin:12px 0 0;font-size:12.5px;color:var(--text-3)">Platí pro všechny uživatele a zařízení firmy. Práva rolí zůstávají — co role nevidí, neuvidí ani po zobrazení.</p>
    <div class="form-actions"><button class="btn-secondary" onclick="closeModal()">Zrušit</button><div style="flex:1"></div>
      <button class="btn-primary" onclick="menuUloz()">Uložit menu</button></div>`);
};
window.menuPreset = function (typ) {
  document.querySelectorAll('#menu-volby input:not(:disabled)').forEach((i) => { i.checked = typ === 'vse' || MENU_JEDNODUCHE.includes(i.value); });
};
window.menuUloz = async function () {
  const skryte = menuSkryteNorm([...document.querySelectorAll('#menu-volby input:not(:disabled)')].filter((i) => !i.checked).map((i) => i.value));
  try {
    await api('admin_nastaveni.php', { method: 'PUT', body: JSON.stringify({ menu_skryte: JSON.stringify(skryte) }) });
    menuSkryteSet(skryte);
    closeModal();
    toast(skryte.length ? `Menu upraveno — schováno sekcí: ${skryte.length}` : 'Menu zobrazuje všechny sekce', 'success');
  } catch (e) { toast(e.message || 'Uložení se nepovedlo', 'error'); }
};
