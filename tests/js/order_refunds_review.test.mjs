import assert from 'node:assert/strict';
import { test } from 'node:test';
globalThis.location = { href: '', search: '', pathname: '/user/orders.html' };
globalThis.window = {};
globalThis.document = { querySelectorAll: () => [] };
const { state, money } = await import('../../assets/js/modules/api.js');
const { orders } = await import('../../assets/js/modules/orders.js');

function render(summary, changes = {}) {
  const order = { id: 'CANCELLED-LOCAL', status: 0, statusCode: 'CANCELLED', cancelled: true,
    date: '2026-12-23', payment: 'bank', paymentStatus: 'SUCCESS', paid: true, return: null,
    items: [], name: 'Khách thử', phone: '', address: '', sub: 100000, discount: 0,
    shipping: 30000, total: 130000, refundSummary: summary, ...changes };
  state.data = { user: { name: 'Khách' }, orders: [order], bank: { enabled: false } };
  return orders();
}
test('Đơn hủy đã thu hiện trực tiếp tiền đã hoàn, chờ hoàn, còn phải hoàn', () => {
  const output = render({ paidAmount: 130000, refunded: 20000, pending: 30000, remaining: 80000 });
  for (const msg of ['Đã thu tiền', 'Hoàn tiền:', 'Đã hoàn ' + money(20000), 'Đang chờ hoàn ' + money(30000), 'Còn phải hoàn ' + money(80000)])
    assert.ok(output.includes(msg), msg);
});
test('Đơn hủy hoàn đủ không còn trạng thái chờ', () => {
  const output = render({ paidAmount: 130000, refunded: 130000, pending: 0, remaining: 0 });
  assert.ok(output.includes('Đã hoàn xong ' + money(130000)));
  assert.doesNotMatch(output, /Đang chờ hoàn|Còn phải hoàn/);
});
test('COD chưa thu và đơn 0đ không hiển thị yêu cầu hoàn tiền', () => {
  const zero = { paidAmount: 0, refunded: 0, pending: 0, remaining: 0 };
  assert.doesNotMatch(render(zero, { payment: 'cod', paid: false }), /Hoàn tiền:/);
  assert.doesNotMatch(render(zero, { total: 0 }), /Hoàn tiền:/);
});
test('Hoàn hàng đã thu không lặp số tiền, đơn đang hoạt động không mặc định nợ toàn bộ', () => {
  const summary = { paidAmount: 130000, refunded: 20000, pending: 0, remaining: 110000 };
  const returned = render(summary, { cancelled: false, statusCode: 'RETURNED', return: { status: 'COMPLETED' } });
  assert.match(returned, /Hoàn hàng:<\/strong> Đã nhận lại hàng/);
  assert.equal(returned.split('Đã hoàn ' + money(20000)).length, 2);
  const active = render({ ...summary, remaining: 0 }, { cancelled: false, statusCode: 'PROCESSING', status: 1 });
  assert.match(active, /Hoàn tiền:/);
  assert.doesNotMatch(active, /Còn phải hoàn/);
});
