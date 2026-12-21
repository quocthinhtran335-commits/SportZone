import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.location = { href: '', search: '?id=p4-product', pathname: '/user/product.html' };
globalThis.window = {};
globalThis.document = { querySelectorAll: () => [] };
const { state } = await import('../../assets/js/modules/api.js');
const { cartFormHandlers } = await import('../../assets/js/modules/cart.js');
const { orders } = await import('../../assets/js/modules/orders.js');

test('Add/Buy Now submits the exact checked variant and refuses a stale ID', async t => {
  const p = { id: 'p4-product', variants: [{ variantId: 9, size: '42' }, { variantId: 11, size: '42' }] };
  state.products = [p];
  const calls = [];
  t.mock.method(globalThis, 'fetch', async (_url, opts) => {
    calls.push(JSON.parse(opts.body));
    return { ok: true, json: async () => ({ ok: true, data: { products: [p], cart: [] } }) };
  });
  const f = { querySelector: () => ({ dataset: { variantId: '11' } }) };
  await cartFormHandlers['add-form']({ size: '42', qty: '1' }, { f, button: { value: 'buy' } });
  assert.deepEqual(calls, [{ variantId: 11, qty: 1, mode: 'add' }]);
  assert.equal(location.href, 'cart.html');

  const stale = { querySelector: () => ({ dataset: { variantId: '555' } }) };
  await assert.rejects(cartFormHandlers['add-form']({ size: '42', qty: '1' }, { f: stale }), /Chọn size hợp lệ/);
  assert.equal(calls.length, 1);
});

test('Order history escapes unknown provider and return labels, while retaining known labels', () => {
  const order = { id: 'P4-LOCAL', status: 3, statusCode: 'DELIVERED', date: '2026-12-19',
    payment: 'Mã <chưa biết>', return: { status: 'Trạng thái <chưa biết>' },
    items: [], name: 'Khách', phone: '', address: '', sub: 0, discount: 0, shipping: 0, total: 0 };
  state.data = { user: { name: 'Khách' }, orders: [order], bank: { enabled: false } };
  const output = orders();
  assert.match(output, /Mã &lt;chưa biết&gt;/);
  assert.match(output, /Trạng thái &lt;chưa biết&gt;/);
  assert.doesNotMatch(output, /<chưa biết>/);
  order.payment = 'cod';
  order.return.status = 'APPROVED';
  assert.match(orders(), /COD/);
  assert.match(orders(), /Đã duyệt/);
});
