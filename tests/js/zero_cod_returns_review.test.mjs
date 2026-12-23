import assert from 'node:assert/strict';
import { test } from 'node:test';
globalThis.location = { href: '', search: '', pathname: '/user/orders.html' };
globalThis.window = {};
globalThis.document = { querySelectorAll: () => [], querySelector: () => ({ addEventListener: () => {} }), addEventListener: () => {} };
const { state } = await import('../../assets/js/modules/api.js');
const { orders } = await import('../../assets/js/modules/orders.js');
const { payBadge } = await import('../../assets/panel/shared/core.js');

function render(changes = {}) {
  state.data = { user: { name: 'Khách' }, bank: { enabled: false }, orders: [{
    id: 'LOCAL-FREE', date: '2026-12-23', deliveredAt: '2026-12-23', status: 3, statusCode: 'DELIVERED',
    payment: 'cod', paymentStatus: 'PENDING', codStatus: 'NOT_REQUIRED', cancelled: false, paid: false,
    items: [], name: 'Khách thử', phone: '', address: '', sub: 1000000, discount: 1000000,
    shipping: 0, total: 0, refundSummary: { paidAmount: 0, refunded: 0, pending: 0, remaining: 0 },
    return: null, withinReturnWindow: true, returnEligible: true, ...changes,
  }] };
  return orders();
}
test('Free COD shows no collection rather than pretending money is overdue or collected', () => {
  const output = render();
  assert.match(output, /COD · Không cần thu tiền/);
  assert.match(output, /class="return-form"/);
  assert.doesNotMatch(output, /Chưa thu tiền|Đã thu tiền|Hoàn tiền:/);
  const completed = render({ statusCode: 'RETURNED', returnEligible: false, withinReturnWindow: false,
    return: { status: 'COMPLETED', codStatus: 'NOT_REQUIRED' } });
  assert.match(completed, /Đơn 0đ không phát sinh hoàn tiền/);
  assert.doesNotMatch(completed, /class="return-form"|Hoàn tiền:/);
});
test('Rejected/active returns preserve previous status and never show duplicate request form', () => {
  for (const status of ['REQUESTED','APPROVED','RECEIVED','REJECTED']) {
    const output = render({ returnEligible: false, return: { status, note: 'Lý do thử' } });
    assert.doesNotMatch(output, /class="return-form"|quá thời hạn/);
    assert.match(output, /Hoàn hàng:/);
  }
});
test('In-window but ineligible and expired return messages are distinct', () => {
  assert.match(render({returnEligible: false}), /chưa đủ điều kiện/);
  assert.match(render({returnEligible: false, withinReturnWindow: false}), /quá thời hạn/);
  assert.match(render({returnEligible: false, withinReturnWindow: false, deliveredAt: null}), /chưa có ngày giao/);
  const priorCancelled = render({return: {status: 'CANCELLED'}});
  assert.match(priorCancelled, /Yêu cầu đã hủy/);
  assert.match(priorCancelled, /class="return-form"/);
});
test('Admin and staff shared badge labels zero collection independently of raw payment status', () => {
  assert.match(String(payBadge('PENDING','NOT_REQUIRED')), /Không cần thu tiền/);
  assert.match(String(payBadge('PENDING','PENDING_RECONCILIATION')), /Chưa thu/);
  assert.match(String(payBadge('SUCCESS','COLLECTED')), /Đã thu/);
});
