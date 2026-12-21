// Thẻ người dùng dùng chung cho trang quản trị và trang nhân viên:
// ảnh đại diện chữ cái, huy hiệu vai trò, nút về cửa hàng / chuyển trang và nút đăng xuất nổi bật.
import { html, raw, mount, $, $$, confirmBox, ROLE_LABEL } from './core.js';

const svg = p => raw(`<svg viewBox="0 0 24 24" aria-hidden="true">${p}</svg>`);
const ROLE_ICON = {
  ADMIN: '<path d="M12 3 4 6v6c0 4.5 3.4 8.3 8 9 4.6-.7 8-4.5 8-9V6l-8-3Z"/><path d="m9 12 2 2 4-4"/>',
  STAFF: '<rect x="4" y="7" width="16" height="13" rx="2"/><path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2M4 12h16"/>',
  CUSTOMER: '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
};
const ICON = {
  home: '<path d="M3 10 12 3l9 7v10a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1V10Z"/>',
  logout: '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3M10 17l-5-5 5-5M5 12h11"/>',
  admin: ROLE_ICON.ADMIN,
  staff: ROLE_ICON.STAFF,
};

/**
 * @param {object} o
 * @param {{name:string,email:string,role:string}} o.user
 * @param {() => void} o.logout   hàm đăng xuất thật
 * @param {string} o.area         tên khu vực hiển thị trong hộp xác nhận ("trang quản trị", "trang nhân viên")
 * @param {Array<[string,string,string]>} [o.links]  liên kết thêm: [href, nhãn, icon]
 */
export function renderUserCard({ user, logout, area, links = [] }) {
  const role = user.role || 'CUSTOMER';
  const roleName = ROLE_LABEL[role] || role;
  const initials = String(user.name || user.email || '?').trim().split(/\s+/).slice(-2).map(w => w[0]).join('').toUpperCase();
  const roleChip = html`<span class="role-chip role-${role.toLowerCase()}" title="Vai trò của bạn trong ${area}">${svg(ROLE_ICON[role] || ROLE_ICON.CUSTOMER)}${roleName}</span>`;
  const allLinks = [['../user/index.html', 'Về cửa hàng', 'home'], ...links];

  mount($('#who'), html`<div class="who-card">
      <div class="who-head"><span class="who-avatar" aria-hidden="true">${initials}</span><div class="who-info"><strong>${user.name}</strong><em>${user.email}</em></div></div>
      <div class="who-role"><small>Đang đăng nhập với vai trò</small>${roleChip}</div>
      <div class="who-actions">
        ${allLinks.map(([href, label, ic]) => html`<a class="who-btn" href="${href}">${svg(ICON[ic] || ICON.home)}${label}</a>`)}
        <button type="button" class="who-btn logout" data-logout>${svg(ICON.logout)}Đăng xuất</button>
      </div></div>`);
  mount($('#top-user'), html`${roleChip}<span class="top-avatar" title="${user.name} · ${user.email}" aria-hidden="true">${initials}</span><button type="button" class="btn sm top-logout" data-logout>${svg(ICON.logout)}<span>Đăng xuất</span></button>`);

  $$('[data-logout]').forEach(b => b.addEventListener('click', async () => {
    if (await confirmBox({ title: `Đăng xuất khỏi ${area}?`, message: `Bạn đang đăng nhập bằng ${user.email} (${roleName}).`, ok: 'Đăng xuất', danger: true })) logout();
  }));
}
