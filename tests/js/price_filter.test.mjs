import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import test from 'node:test';

globalThis.crypto ??= webcrypto;
globalThis.location = { search: '', pathname: '/user/products.html' };
const fields = new Map();
globalThis.document = {
  baseURI: 'https://sportzone.test/user/products.html',
  querySelector: selector => fields.get(selector) ?? null,
};

const { state } = await import('../../assets/js/modules/api.js');
const { catalog, filter, productClickHandlers } = await import('../../assets/js/modules/products.js');

const prices = [999999, 1000000, 2000000, 2000001, 99999999, 100000000];
function populate() {
  state.products = [...prices].reverse().map((price, i) => ({
    id: `price-${price}`, productId: i + 1, name: `Giày ${price}`, brand: 'Thương hiệu thử',
    cat: 'running-shoes', image: 'images/test.svg', stock: 2, price,
    // Dữ liệu size đầu hoặc giá gốc không được tham gia lọc/sắp xếp giá thẻ.
    originalPrice: 200000000 - i, variants: [{ price: 200000000 + i }, { price }],
  }));
  for (const id of ['q','cat','brand','price','sort']) fields.set('#filter-' + id, { value: '' });
  fields.set('#results', {});
  fields.set('#result-count', {});
}
function actualPrices() {
  return Array.from(fields.get('#results').innerHTML.matchAll(/<h3><a[^>]+>Giày (\d+)<\/a><\/h3>/g), match => Number(match[1]));
}
function options() {
  const select = catalog().match(/<select id="filter-price">([\s\S]*?)<\/select>/)[1];
  return Array.from(select.matchAll(/<option value="([^"]*)">([^<]+)<\/option>/g), ([, value, label]) => ({ value, label }));
}

test('sáu giá biên thuộc đúng một khoảng giá và hiện đúng nhãn', () => {
  populate();
  fields.get('#filter-sort').value = 'low';
  const bands = options();
  assert.equal(bands.length, 4);
  assert.equal(bands[0].value, '');
  assert.match(bands[1].label, /Dưới 1\.000\.000/);
  assert.match(bands[2].label, /1\.000\.000.+2\.000\.000/);
  assert.match(bands[3].label, /Trên 2\.000\.000/);
  const groups = [];
  for (const { value } of bands.slice(1)) {
    fields.get('#filter-price').value = value;
    filter();
    groups.push(actualPrices());
  }
  assert.deepEqual(groups, [[999999], [1000000, 2000000], [2000001, 99999999, 100000000]]);
  assert.deepEqual(groups.flat().sort((a, b) => a - b), prices);
});

test('lọc kết hợp tìm kiếm, sắp xếp theo p.price, rồi xóa bộ lọc', () => {
  populate();
  fields.get('#filter-price').value = options()[3].value;
  fields.get('#filter-sort').value = 'high';
  fields.get('#filter-q').value = 'giay';
  filter();
  assert.deepEqual(actualPrices(), [100000000, 99999999, 2000001]);
  productClickHandlers['reset-filters']();
  assert.deepEqual(actualPrices(), [...prices].reverse());
  assert.equal(fields.get('#result-count').textContent, '6 sản phẩm');
});
