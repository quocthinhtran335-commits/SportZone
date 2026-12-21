import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import test from 'node:test';

globalThis.crypto ??= webcrypto;
globalThis.window = {};
globalThis.location = { search: '', pathname: '/user/cart.html' };
const toast = { classList: { add() {}, remove() {} } };
globalThis.document = {
  baseURI: 'http://localhost/user/cart.html',
  querySelector: selector => selector === '#toast' ? toast : null,
};

const { acceptState, setRenderHook, state } = await import('../../assets/js/modules/api.js');
const { cartPage, cartClickHandlers } = await import('../../assets/js/modules/cart.js');

const row = { variantId: 42, productId: 20, id: 'giay-thu', name: 'Giày thử', size: '42', qty: 1, stock: 5, active: true, price: 500000 };
function sample(item) {
  const cart = item ? [item] : [];
  return { products: [], cart, coupon: '', csrf: 'fixture', totals: { sub: item ? item.price * item.qty : 0, discount: 0, shipping: 0, total: 0 } };
}
const ok = data => ({ ok: true, json: async () => ({ ok: true, data }) });
const eventButton = (delta, quantity) => ({
  dataset: { variantId: '42', delta: String(delta) },
  closest: () => ({ querySelector: () => ({ textContent: String(quantity) }) }),
});

test('khóa cộng theo tồn 0/1/5/10/20 hoặc ngừng bán, nhưng không khóa xóa', () => {
  for (const [stock, qty, active, blocked] of [
    [0, 1, true, true], [1, 1, true, true], [5, 4, true, false], [5, 5, true, true],
    [10, 9, true, false], [10, 10, true, true], [20, 9, true, false], [20, 10, true, true],
    [20, 1, false, true],
  ]) {
    acceptState(sample({ ...row, stock, qty, active }));
    const html = cartPage();
    const plus = /<button[^>]*data-delta="1"[^>]*>/.exec(html)?.[0];
    const remove = /<button[^>]*data-action="remove"[^>]*>/.exec(html)?.[0];
    assert.ok(plus && remove, 'cộng và xóa luôn có trong DOM');
    assert.equal(/\bdisabled\b/.test(plus), blocked, `stock=${stock}, qty=${qty}, active=${active}`);
    assert.doesNotMatch(remove, /\bdisabled\b/);
  }
});

test('bấm − một lần đưa 8 về 3, gửi đúng expectedQty; vẫn xóa được size hết hàng', async t => {
  t.mock.method(globalThis, 'setTimeout', () => 0);
  acceptState(sample({ ...row, qty: 8, stock: 3 }));
  assert.match(cartPage(), /Chỉ còn 3 sản phẩm\. Bấm − để giảm xuống 3\./);
  const calls = [];
  t.mock.method(globalThis, 'fetch', async (url, opts) => {
    assert.match(url, /action=cart$/);
    const body = JSON.parse(opts.body);
    calls.push(body);
    return ok(sample(body.qty ? { ...row, qty: 3, stock: 0 } : null));
  });
  await cartClickHandlers.qty(eventButton(1, 8));
  assert.equal(calls.length, 0, 'không gửi thêm hàng khi đã vượt tồn');
  await cartClickHandlers.qty(eventButton(-1, 8));
  assert.deepEqual(calls[0], { variantId: 42, qty: 3, mode: 'set', expectedQty: 8 });
  assert.match(cartPage(), /Size này đã hết hàng/);
  await cartClickHandlers.remove(eventButton(0, 3));
  assert.deepEqual(calls[1], { variantId: 42, qty: 0, mode: 'set', expectedQty: 3 });
  assert.match(cartPage(), /Giỏ hàng đang trống/);
});

test('xung đột tồn hiện lý do, cập nhật giỏ và không tự gửi lại lần nữa', async t => {
  t.mock.method(globalThis, 'setTimeout', () => 0);
  acceptState(sample({ ...row, qty: 8, stock: 10 }));
  const calls = [];
  let rendered = '';
  setRenderHook(() => { rendered = cartPage(); });
  t.after(() => setRenderHook(() => {}));
  t.mock.method(globalThis, 'fetch', async (url, opts) => {
    if (url.endsWith('action=cart')) {
      calls.push(JSON.parse(opts.body));
      return { ok: false, status: 409, json: async () => ({ ok: false, code: 'CART_STOCK_CHANGED', error: 'Tồn kho đã thay đổi: size này chỉ còn 3 sản phẩm.' }) };
    }
    assert.match(url, /action=state$/);
    calls.push('refresh');
    return ok(sample({ ...row, qty: 8, stock: 3 }));
  });
  await cartClickHandlers.qty(eventButton(1, 8));
  assert.deepEqual(calls, [{ variantId: 42, qty: 9, mode: 'set', expectedQty: 8 }, 'refresh']);
  assert.equal(state.cart[0].qty, 8);
  assert.equal(state.cart[0].stock, 3);
  assert.match(rendered, /Chỉ còn 3 sản phẩm/);
  assert.match(toast.textContent, /Tồn kho đã thay đổi/);
});
