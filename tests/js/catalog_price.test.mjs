import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import test from 'node:test';

globalThis.crypto ??= webcrypto;
globalThis.location = { search: '?id=giay-gia', pathname: '/user/product.html' };
const nodes = new Map();
globalThis.document = {
  baseURI: 'http://localhost/user/product.html',
  querySelector(selector) { return nodes.get(selector) ?? null; },
};

const { state, money } = await import('../../assets/js/modules/api.js');
const { card, detail, filter, updateVariant } = await import('../../assets/js/modules/products.js');

const variants = [
  { variantId: 1, size: '41', price: 700000, originalPrice: 900000, stock: 3 },
  { variantId: 2, size: '42', price: 500000, originalPrice: 600000, stock: 2 },
];
const available = {
  id: 'giay-gia', productId: 1, name: 'Giày thử giá', brand: 'Thương hiệu thử',
  cat: 'running-shoes', description: '', image: 'images/test.svg',
  sizes: variants.map(v => v.size), variants,
  price: 500000, originalPrice: 600000, stock: 5, offerVariantId: 2,
};
const soldOut = { ...available, id: 'giay-het', productId: 2, name: 'Giày hết hàng', price: 350000, originalPrice: 400000, stock: 0 };

test('thẻ giá dùng giá cũ đúng size và không quảng cáo giảm giá khi hết hàng', () => {
  const html = card(available);
  assert.ok(html.includes('<span class="tag sale">−17%</span>'));
  assert.ok(html.includes('<span class="price">Giá từ: ' + money(500000) + '</span>'));
  assert.ok(html.includes('<span class="old">' + money(600000) + '</span>'));
  assert.ok(!html.includes(money(900000)));

  const none = card(soldOut);
  assert.ok(none.includes('<span class="tag">Hết hàng</span>'));
  assert.ok(none.includes('Giá tham khảo: ' + money(350000)));
  assert.doesNotMatch(none, /class="(?:tag sale|old)"/);
});

test('lọc giá và sắp xếp theo số trên thẻ, không loại mất sản phẩm hết hàng', () => {
  state.products = [{ ...soldOut, price: 1500000 }, available];
  nodes.set('#filter-q', { value: '' });
  nodes.set('#filter-cat', { value: '' });
  nodes.set('#filter-brand', { value: '' });
  nodes.set('#filter-price', { value: 'under-1m' });
  nodes.set('#filter-sort', { value: 'low' });
  nodes.set('#result-count', {});
  nodes.set('#results', {});
  filter();
  assert.equal(nodes.get('#result-count').textContent, '1 sản phẩm');
  assert.match(nodes.get('#results').innerHTML, /Giày thử giá/);
  assert.doesNotMatch(nodes.get('#results').innerHTML, /Giày hết hàng/);

  nodes.get('#filter-price').value = '';
  filter();
  assert.equal(nodes.get('#result-count').textContent, '2 sản phẩm');
  const html = nodes.get('#results').innerHTML;
  assert.ok(html.indexOf('Giày thử giá') < html.indexOf('Giày hết hàng'));
});

test('lần đầu hiển thị đúng size đại diện; chọn thủ công vẫn hiển thị giá riêng', () => {
  state.products = [{...available, variants: [{...variants[0], stock: 0}, variants[1]]}];
  assert.ok(detail().includes('id="variant-price">' + money(500000) + ' <span class="old">' + money(600000)));
  assert.match(detail(), /data-variant-id="2" required checked/);
  assert.doesNotMatch(detail(), /data-variant-id="1" required checked/);
  state.products = [available];
  assert.match(detail({ product: available.id, variantId: '1', qty: 2 }), /data-variant-id="1" required checked/);
  assert.ok(detail({ product: available.id, variantId: '1' }).includes('id="variant-price">' + money(700000)));
  assert.doesNotMatch(detail({ product: available.id, variantId: '999', qty: 2 }), /required checked/);
  nodes.set('#add-form input[name="size"]:checked', { value: '42' });
  nodes.set('#variant-price', {});
  nodes.set('#variant-stock', {});
  nodes.set('#add-form input[name="qty"]', {});
  const button = {};
  nodes.set('#add-form', { querySelectorAll: () => [button] });
  updateVariant();
  assert.equal(nodes.get('#variant-price').innerHTML, money(500000) + ' <span class="old">' + money(600000) + '</span>');
  assert.equal(nodes.get('#variant-stock').textContent, 'Còn 2 sản phẩm');
  assert.equal(button.disabled, false);
});
