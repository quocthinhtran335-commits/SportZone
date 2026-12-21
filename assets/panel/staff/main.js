// Khung trang nhân viên: kiểm tra quyền (STAFF hoặc ADMIN), thanh điều hướng, định tuyến theo #hash.
// Dữ liệu lấy qua api/staff.php (core.js đọc window.SZ_API_PATH do staff.php đặt).
import { api, html, raw, mount, $, $$, toast } from '../shared/core.js';
import { renderUserCard } from '../shared/usercard.js';

const ICONS = {
  receipt: '<path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2V3Z"/><path d="M9 8h6M9 12h6"/>',
  truck: '<path d="M2 6h12v10H2zM14 9h4l4 4v3h-8"/><circle cx="6.5" cy="18" r="2"/><circle cx="17.5" cy="18" r="2"/>',
  stack: '<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5M3 16l9 5 9-5"/>',
};
const icon = n => raw(`<svg viewBox="0 0 24 24" aria-hidden="true">${ICONS[n]}</svg>`);

// Nhân viên chỉ có 3 chức năng: xử lý đơn, cập nhật vận chuyển, tra cứu kho.
const NAV = [
  { label: 'Đơn hàng', items: [['orders', 'Đơn hàng', 'receipt']] },
  { label: 'Vận chuyển', items: [['shipping', 'Cập nhật vận chuyển', 'truck']] },
  { label: 'Kho', items: [['inventory', 'Tra cứu tồn kho', 'stack']] },
];
const META = {
  orders: ['Đơn hàng', 'Trang nhân viên'],
  shipping: ['Cập nhật trạng thái vận chuyển', 'Trang nhân viên'],
  inventory: ['Tra cứu tồn kho', 'Trang nhân viên'],
};
const VIEWS = {
  orders: () => import('./views/orders.js'),
  shipping: () => import('./views/shipping.js'),
  inventory: () => import('./views/inventory.js'),
};
const main = $('#main');
let token = 0, current = '', me = null;

function gate(kind) {
  const g = $('#gate'); $('#shell').hidden = true; g.hidden = false;
  const forbidden = kind === 'forbidden';
  mount(g, html`<div class="panel"><a class="rail-brand" href="../user/index.html"><b><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14.5 2-10 13h6.5l-2 7 10-13h-6.5Z"/></svg></b><span>SPORT<span>ZONE</span></span></a>
    <h1>${forbidden ? 'Tài khoản này chưa có quyền nhân viên' : 'Đăng nhập để làm việc'}</h1>
    <p>${forbidden ? html`Bạn đang đăng nhập bằng <strong>${me.user.email}</strong> với vai trò khách hàng. Khu vực này chỉ dành cho nhân viên và quản trị viên của cửa hàng — hãy nhờ quản trị viên đổi vai trò tài khoản của bạn thành Nhân viên.` : 'Dùng tài khoản nhân viên (hoặc quản trị viên) đã được cửa hàng cấp.'}</p>
    ${forbidden ? html`<button class="btn" id="g-logout">Đăng nhập tài khoản khác</button>` : html`<a class="btn primary" href="admin-login.html?next=staff.html">Đăng nhập</a>`}
    <p class="mt"><a href="../user/index.html">Về cửa hàng</a></p></div>`);
  $('#g-logout')?.addEventListener('click', logout);
}

let loggingOut = false;
async function logout() {
  if (loggingOut) return;
  loggingOut = true;
  try {
    const r = await fetch('../api/index.php?action=logout', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': api.csrf }, body: '{}' });
    const j = await r.json();
    if (!r.ok || !j?.ok) throw new Error(j?.error || 'Máy chủ chưa xác nhận đăng xuất. Vui lòng thử lại.');
    location.href = 'admin-login.html?next=staff.html';
  } catch (err) {
    toast(err instanceof TypeError ? 'Không thể kết nối để đăng xuất. Vui lòng thử lại.' : (err instanceof SyntaxError ? 'Máy chủ chưa xác nhận đăng xuất. Vui lòng thử lại.' : err.message), 'bad');
  } finally { loggingOut = false; }
}

function buildShell() {
  $('#gate').hidden = true; $('#shell').hidden = false;
  mount($('#nav'), html`${NAV.map(g => html`<div class="nav-label">${g.label}</div>${g.items.map(([id, label, ic]) => html`<a href="#/${id}" data-route="${id}">${icon(ic)}<span>${label}</span><span class="count" data-badge="${id}" hidden></span></a>`)}`)}`);
  // Thẻ người dùng dùng chung với trang quản trị: vai trò + đăng xuất nổi bật.
  renderUserCard({ user: me.user, logout, area: 'trang nhân viên', links: me.user.role === 'ADMIN' ? [['admin.html', 'Trang quản trị', 'admin']] : [] });
  const rail = $('#rail'), scrim = $('#scrim'), btn = $('#menu');
  const setRail = open => { rail.classList.toggle('open', open); scrim.classList.toggle('open', open); btn.setAttribute('aria-expanded', String(open)); };
  btn.addEventListener('click', () => setRail(!rail.classList.contains('open')));
  scrim.addEventListener('click', () => setRail(false));
  rail.addEventListener('click', e => { if (e.target.closest('a[data-route]')) setRail(false); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape') setRail(false); });
}

// Huy hiệu số việc cần xử lý trên menu.
let badgeTimer = 0;
export function refreshBadges() {
  clearTimeout(badgeTimer);
  badgeTimer = setTimeout(async () => {
    try {
      const a = await api.get('badges');
      const set = (id, n) => { const b = $(`[data-badge="${id}"]`); if (b) { b.hidden = !n; b.textContent = n > 99 ? '99+' : n; } };
      set('orders', a.pendingOrders); set('shipping', a.toShip + a.shipFailed); set('inventory', a.outStock);
    } catch { /* huy hiệu chỉ là phụ trợ */ }
  }, 250);
}

async function route() {
  const [path, qs = ''] = location.hash.replace(/^#\/?/, '').split('?');
  const id = VIEWS[path] ? path : 'orders';
  if (!VIEWS[path] && path) history.replaceState(null, '', '#/orders');
  const my = ++token; current = id;
  $$('#nav a').forEach(a => { if (a.dataset.route === id) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
  const [title, tag] = META[id];
  $('#page-title').textContent = title; $('#page-tag').textContent = tag; document.title = title + ' | Nhân viên SportZone';
  
  // Chạy lại hiệu ứng trượt nhẹ của tiêu đề mỗi lần đổi trang (giống trang quản trị).
  for (const t of [$('#page-title'), $('#page-tag')]) { t.style.animation = 'none'; void t.offsetWidth; t.style.animation = ''; }
  const section = document.createElement('div'); section.className = 'page';
  main.replaceChildren(section);
  mount(section, html`<div class="empty">Đang tải…</div>`);
  try {
    const mod = await VIEWS[id]();
    if (my !== token) return;
    section.replaceChildren();
    await mod.default.render({ root: section, params: new URLSearchParams(qs), refreshBadges });
  } catch (err) {
    if (my !== token) return;
    mount(section, html`<div class="panel"><div class="notice bad" role="alert"><strong>Không tải được trang.</strong> ${err.message}</div><p class="mt"><button class="btn" id="retry">Thử lại</button></p></div>`);
    $('#retry', section)?.addEventListener('click', route);
  }
  if (my === token) { refreshBadges(); if (document.activeElement === document.body) main.focus({ preventScroll: true }); }
}

async function boot() {
  api.onAuthLost = () => { toast('Phiên đăng nhập đã hết hạn hoặc không còn quyền nhân viên. Đang tải lại…', 'bad'); setTimeout(() => location.reload(), 1600); };
  try { me = await api.me(); }
  catch (err) { mount($('#gate'), html`<div class="panel"><h1>Chưa kết nối được máy chủ</h1><p>${err.message}</p><button class="btn primary" onclick="location.reload()">Thử lại</button></div>`); $('#gate').hidden = false; return; }
  if (!me.user) return gate('login');
  if (!['STAFF', 'ADMIN'].includes(me.user.role)) return gate('forbidden');
  buildShell();
  addEventListener('hashchange', route);
  route();
}
boot();
