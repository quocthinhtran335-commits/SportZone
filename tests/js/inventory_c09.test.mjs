import assert from 'node:assert/strict';
import { test } from 'node:test';
import { webcrypto } from 'node:crypto';

// Lái hộp thoại và client API thật; chỉ mô phỏng DOM và phản hồi mạng.
test('C09: cùng phiếu giữ khóa sau mất mạng, phiếu mới đổi khóa và kết quả lặp hiện tồn mới', async t => {
  const nodes = new Map();
  function node(name) {
    if (!nodes.has(name)) nodes.set(name, {
      listeners: {}, addEventListener(event, fn) { this.listeners[event] = fn; },
      querySelector: node, classList: { add() {}, remove() {} },
      showModal() { this.open = true; }, close() { this.open = false; }, scrollIntoView() {},
    });
    return nodes.get(name);
  }
  const root = node('root'), form = node('form'), dialog = node('#dlg');
  form.parentElement = dialog; // The shared modal ignores replies from a replaced form.
  form.elements = { quantity: node('quantity') };
  form.inputs = { quantity: '10', note: '  Kiểm kê  ' };
  const posts = [];
  let loads = 0;
  globalThis.crypto ??= webcrypto;
  globalThis.window = {};
  globalThis.document = node('document');
  t.mock.method(globalThis, 'FormData', function (f) { return Object.entries(f.inputs); });
  t.mock.method(globalThis, 'setTimeout', () => 0);
  t.mock.method(globalThis, 'fetch', async (url, opts) => {
    const action = new URL(url, 'http://localhost/').searchParams.get('action');
    let data;
    if (action === 'meta') data = { categories: [], brands: [] };
    else if (action === 'inventory') {
      loads++;
      const stock = loads === 1 ? 9 : 13;
      data = { summary: {}, rows: [{ variant_id: 1, product_name: 'Giày', size: '42', color: 'DEFAULT', stock_quantity: stock, ledger: 10 }] };
    } else if (action === 'stock_adjust') {
      posts.push(JSON.parse(opts.body));
      if (posts.length < 3) throw new Error('offline');
      data = { duplicate: posts.length === 3, stock: 13 };
    } else throw new Error('Unexpected request');
    return { ok: true, json: async () => ({ ok: true, data }) };
  });

  const { default: inventory } = await import('../../assets/panel/admin/views/inventory.js');
  await inventory.render({ root, refreshBadges() {} });
  const open = () => root.listeners.click({ target: { closest: s => s === '[data-act]' ? { dataset: { act: 'count', id: '1' } } : null } });
  const submit = () => form.listeners.submit({ preventDefault() {} });
  await open();
  await submit();
  assert.equal(dialog.open, true);
  assert.match(node('.form-error').textContent, /gửi lại/);
  form.inputs.quantity = '11';
  await submit();
  assert.notEqual(posts[0].key, posts[1].key);
  form.inputs = { quantity: '10', note: 'Kiểm kê' };
  await submit();
  assert.deepEqual(posts[2], posts[0]);
  assert.match(posts[0].key, /^[a-f0-9]{32}$/);
  assert.equal(dialog.open, false);
  assert.equal(loads, 2);
  assert.match(node('#toast').textContent, /Tồn hiện tại: 13/);
  await open();
  await submit();
  assert.notEqual(posts[3].key, posts[0].key);
});
