// Khung trang quản trị: kiểm tra quyền, thanh điều hướng, định tuyến theo #hash.
import { api, html, raw, mount, $, $$, esc, toast, num } from './core.js';
import { renderUserCard } from './usercard.js';

const ICONS = {
  chart: '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
  box: '<path d="m3 7 9-4 9 4v10l-9 4-9-4V7Zm0 0 9 4 9-4M12 11v10"/>',
  tag: '<path d="M3 12V4h8l10 10-8 8L3 12Z"/><circle cx="7.5" cy="8.5" r="1.2"/>',
  ticket: '<path d="M3 8a2 2 0 0 0 0 4v0a2 2 0 0 1 0 4v2h18v-2a2 2 0 0 1 0-4v0a2 2 0 0 0 0-4V6H3v2Z"/><path d="M14 6v12" stroke-dasharray="2 2.5"/>',
  receipt: '<path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2V3Z"/><path d="M9 8h6M9 12h6"/>',
  users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.8a3.5 3.5 0 0 1 0 6.4M18 14.2a6.5 6.5 0 0 1 3.5 5.8"/>',
  scale: '<path d="M12 3v18M6 21h12M4 8h16M4 8l-2 7a3 3 0 0 0 6 0L6 8m12 0-2 7a3 3 0 0 0 6 0l-2-7"/>',
  truck: '<path d="M2 6h12v10H2zM14 9h4l4 4v3h-8"/><circle cx="6.5" cy="18" r="2"/><circle cx="17.5" cy="18" r="2"/>',
  mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
  chat: '<path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5c-1.5 0-3-.4-4.2-1.1L3 20l1.1-5.3A8.5 8.5 0 1 1 21 11.5Z"/>',
  stack: '<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5M3 16l9 5 9-5"/>',
};
const icon = n => raw(`<svg viewBox="0 0 24 24" aria-hidden="true">${ICONS[n]}</svg>`);

// Nhóm menu theo chức năng.
const NAV = [
  { label: 'Quản lý sản phẩm', items: [['products', 'Sản phẩm, dụng cụ, phụ kiện', 'box'], ['categories', 'Danh mục và thương hiệu', 'tag']] },
  { label: 'Quản lý khuyến mãi', items: [['coupons', 'Mã giảm giá', 'ticket']] },
  { label: 'Quản lý thanh toán', items: [['orders', 'Đơn hàng và thanh toán', 'receipt']] },
  { label: 'Quản lý người dùng', items: [['users', 'Tài khoản người dùng', 'users']] },
  { label: 'Hệ thống', items: [['reconcile', 'Xác thực và đối soát', 'scale'], ['shipping', 'Cập nhật vận chuyển', 'truck'], ['contacts', 'Yêu cầu liên hệ', 'mail'], ['chats', 'Hội thoại trợ lý', 'chat']] },
  { label: 'Kho và doanh thu', items: [['revenue', 'Thống kê doanh thu', 'chart'], ['inventory', 'Hàng còn lại trong kho', 'stack']] },
];
const META = {
  revenue: ['Thống kê doanh thu', 'Chức năng 18'], inventory: ['Số lượng hàng còn lại', 'Chức năng 19'],
  products: ['Sản phẩm, dụng cụ và phụ kiện', 'Chức năng 12'], categories: ['Danh mục và thương hiệu', 'Chức năng 12'],
  coupons: ['Mã giảm giá', 'Chức năng 13'], orders: ['Đơn hàng và thanh toán', 'Chức năng 14'], users: ['Tài khoản người dùng', 'Chức năng 15'],
  reconcile: ['Xác thực và đối soát thanh toán', 'Chức năng 16'], shipping: ['Cập nhật trạng thái vận chuyển', 'Chức năng 17'], contacts: ['Yêu cầu liên hệ', 'Khách gửi từ trang Liên hệ'],
  chats: ['Hội thoại trợ lý', 'Trợ lý AI chat với khách'],
};
const VIEWS = {
  revenue: () => import('./views/revenue.js'), inventory: () => import('./views/inventory.js'), products: () => import('./views/products.js'),
  categories: () => import('./views/categories.js'), coupons: () => import('./views/coupons.js'), orders: () => import('./views/orders.js'),
  users: () => import('./views/users.js'), reconcile: () => import('./views/reconcile.js'), shipping: () => import('./views/shipping.js'), contacts: () => import('./views/contacts.js'),
  chats: () => import('./views/chats.js'),
};
const main = $('#main');
let token = 0, current = '', me = null;

function gate(kind) {
  const g = $('#gate'); $('#shell').hidden = true; g.hidden = false;
  const forbidden = kind === 'forbidden';
  mount(g, html`<div class="panel"><a class="rail-brand" href="../user/index.html"><b><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14.5 2-10 13h6.5l-2 7 10-13h-6.5Z"/></svg></b><span>SPORT<span>ZONE</span></span></a>
    <h1>${forbidden ? 'Tài khoản này chưa có quyền quản trị' : 'Đăng nhập để quản lý cửa hàng'}</h1>
    <p>${forbidden ? html`Bạn đang đăng nhập bằng <strong>${me.user.email}</strong> với vai trò ${me.user.role === 'STAFF' ? 'nhân viên' : 'khách hàng'}. Cấp quyền ADMIN trên máy chủ bằng lệnh <code>php tools/account.php admin email</code> (xem README.md), rồi tải lại trang.` : 'Dùng tài khoản đã được cấp quyền quản trị. Tài khoản đăng ký trên website mặc định không có quyền này.'}</p>
    ${forbidden ? html`<button class="btn" id="g-logout">Đăng nhập tài khoản khác</button>` : html`<a class="btn primary" href="admin-login.html?next=admin.html">Đăng nhập</a>`}
    ${forbidden && me.user.role === 'STAFF' ? html`<p class="mt"><a class="btn primary" href="staff.html">Mở trang nhân viên →</a></p>` : ''}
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
    location.href = 'admin-login.html?next=admin.html';
  } catch (err) {
    toast(err instanceof TypeError ? 'Không thể kết nối để đăng xuất. Vui lòng thử lại.' : (err instanceof SyntaxError ? 'Máy chủ chưa xác nhận đăng xuất. Vui lòng thử lại.' : err.message), 'bad');
  } finally { loggingOut = false; }
}

function buildShell() {
  $('#gate').hidden = true; $('#shell').hidden = false;
  mount($('#nav'), html`${NAV.map(g => html`<div class="nav-label">${g.label}</div>${g.items.map(([id, label, ic]) => html`<a href="#/${id}" data-route="${id}">${icon(ic)}<span>${label}</span><span class="count" data-badge="${id}" hidden></span></a>`)}`)}`);
  // Thẻ người dùng (dùng chung với trang nhân viên): vai trò + đăng xuất nổi bật.
  renderUserCard({ user: me.user, logout, area: 'trang quản trị', links: [['staff.html', 'Trang nhân viên', 'staff']] });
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
      set('orders', a.pendingOrders + (a.returnPending || 0)); set('shipping', a.toShip + a.shipFailed); set('reconcile', a.codUncollected + a.bankWaiting + a.refundPending + a.mismatch); set('inventory', a.outStock);
    } catch { /* huy hiệu chỉ là phụ trợ */ }
  }, 250);
}

async function route() {
  const [path, qs = ''] = location.hash.replace(/^#\/?/, '').split('?');
  const id = VIEWS[path] ? path : 'revenue';
  if (!VIEWS[path] && path) history.replaceState(null, '', '#/revenue');
  const my = ++token; current = id;
  $$('#nav a').forEach(a => { if (a.dataset.route === id) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current'); });
  const [title, tag] = META[id];
  $('#page-title').textContent = title; $('#page-tag').textContent = tag; document.title = title + ' | Quản trị SportZone';
  // Chạy lại hiệu ứng trượt nhẹ của tiêu đề mỗi lần đổi trang.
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
  api.onAuthLost = () => { toast('Phiên đăng nhập đã hết hạn hoặc không còn quyền quản trị. Đang tải lại…', 'bad'); setTimeout(() => location.reload(), 1600); };
  try { me = await api.me(); }
  catch (err) { mount($('#gate'), html`<div class="panel"><h1>Chưa kết nối được máy chủ</h1><p>${err.message}</p><button class="btn primary" onclick="location.reload()">Thử lại</button></div>`); $('#gate').hidden = false; return; }
  if (!me.user) return gate('login');
  if (!me.isAdmin) return gate('forbidden');
  buildShell();
  addEventListener('hashchange', route);
  route();
}
boot();
