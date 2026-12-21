// Trang quản trị SportZone: cấu hình menu, quyền hạn và view dùng chung khung shared/shell.js.
import { html } from '../shared/core.js';
import { createPanelApp, refreshBadges } from '../shared/shell.js';

export { refreshBadges };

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

// Nhóm menu theo nghiệp vụ.
const NAV = [
  { label: 'Tổng quan', items: [['revenue', 'Thống kê doanh thu', 'chart']] },
  { label: 'Bán hàng', items: [['orders', 'Đơn hàng và thanh toán', 'receipt'], ['reconcile', 'Xác thực và đối soát', 'scale'], ['shipping', 'Cập nhật vận chuyển', 'truck']] },
  { label: 'Sản phẩm & kho', items: [['products', 'Sản phẩm, dụng cụ, phụ kiện', 'box'], ['categories', 'Danh mục và thương hiệu', 'tag'], ['inventory', 'Hàng còn lại trong kho', 'stack']] },
  { label: 'Khuyến mãi', items: [['coupons', 'Mã giảm giá', 'ticket']] },
  { label: 'Khách hàng & hỗ trợ', items: [['users', 'Tài khoản người dùng', 'users'], ['contacts', 'Yêu cầu liên hệ', 'mail'], ['chats', 'Hội thoại trợ lý', 'chat']] },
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

createPanelApp({
  titleSuffix: 'Quản trị SportZone',
  area: 'trang quản trị',
  loginNext: 'admin.html',
  defaultRoute: 'revenue',
  icons: ICONS,
  nav: NAV,
  meta: META,
  views: VIEWS,
  allowRole: me => me.isAdmin,
  loginTitle: 'Đăng nhập để quản lý cửa hàng',
  loginText: 'Dùng tài khoản đã được cấp quyền quản trị. Tài khoản đăng ký trên website mặc định không có quyền này.',
  forbiddenTitle: 'Tài khoản này chưa có quyền quản trị',
  forbiddenText: me => html`Bạn đang đăng nhập bằng <strong>${me.user.email}</strong> với vai trò ${me.user.role === 'STAFF' ? 'nhân viên' : 'khách hàng'}. Cấp quyền ADMIN trên máy chủ bằng lệnh <code>php tools/account.php admin email</code> (xem README.md), rồi tải lại trang.`,
  extraGateAction: me => me.user.role === 'STAFF' ? html`<p class="mt"><a class="btn primary" href="staff.html">Mở trang nhân viên →</a></p>` : '',
  extraLinks: () => [['staff.html', 'Trang nhân viên', 'staff']],
  badgeCounts: a => ({
    orders: a.pendingOrders + (a.returnPending || 0),
    shipping: a.toShip + a.shipFailed,
    reconcile: a.codUncollected + a.bankWaiting + a.refundPending + a.mismatch,
    inventory: a.outStock,
  }),
  authLostText: 'Phiên đăng nhập đã hết hạn hoặc không còn quyền quản trị. Đang tải lại…',
});
