// Trang nhân viên SportZone: dữ liệu lấy qua api/staff.php (core.js đọc window.SZ_API_PATH do staff.html đặt).
import { html } from '../shared/core.js';
import { createPanelApp, refreshBadges } from '../shared/shell.js';

export { refreshBadges };

const ICONS = {
  receipt: '<path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2V3Z"/><path d="M9 8h6M9 12h6"/>',
  truck: '<path d="M2 6h12v10H2zM14 9h4l4 4v3h-8"/><circle cx="6.5" cy="18" r="2"/><circle cx="17.5" cy="18" r="2"/>',
  stack: '<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5M3 16l9 5 9-5"/>',
};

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

createPanelApp({
  titleSuffix: 'Nhân viên SportZone',
  area: 'trang nhân viên',
  loginNext: 'staff.html',
  defaultRoute: 'orders',
  icons: ICONS,
  nav: NAV,
  meta: META,
  views: VIEWS,
  allowRole: me => ['STAFF', 'ADMIN'].includes(me.user.role),
  loginTitle: 'Đăng nhập để làm việc',
  loginText: 'Dùng tài khoản nhân viên (hoặc quản trị viên) đã được cửa hàng cấp.',
  forbiddenTitle: 'Tài khoản này chưa có quyền nhân viên',
  forbiddenText: me => html`Bạn đang đăng nhập bằng <strong>${me.user.email}</strong> với vai trò khách hàng. Khu vực này chỉ dành cho nhân viên và quản trị viên của cửa hàng — hãy nhờ quản trị viên đổi vai trò tài khoản của bạn thành Nhân viên.`,
  extraLinks: me => me.user.role === 'ADMIN' ? [['admin.html', 'Trang quản trị', 'admin']] : [],
  badgeCounts: a => ({
    orders: a.pendingOrders,
    shipping: a.toShip + a.shipFailed,
    inventory: a.outStock,
  }),
  authLostText: 'Phiên đăng nhập đã hết hạn hoặc không còn quyền nhân viên. Đang tải lại…',
});
