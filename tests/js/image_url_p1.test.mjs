import assert from 'node:assert/strict';
import test from 'node:test';

const base = 'https://shop.example.test/SportZone/user/products.html';
const placeholder = 'https://shop.example.test/SportZone/assets/icons/product-placeholder.svg';
globalThis.document = { baseURI: base };
globalThis.location = new URL(base);
const { bgVar } = await import('../../assets/js/modules/api.js');
const { paintProductImages, productImageUrl } = await import('../../assets/js/modules/product-image-state.mjs');

const htmlDecode = s => s.replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&amp;/g, '&');
test('bgVar preserves a local product image and encodes HTML delimiters separately', () => {
  assert.equal(bgVar({ image: 'images/shoe.jpg' }), '--img:url(&quot;https://shop.example.test/SportZone/images/shoe.jpg&quot;)');
  assert.equal(htmlDecode(bgVar({ image: 'https://images.example.test/shoe.jpg?w=500&h=400' })), '--img:url("https://images.example.test/shoe.jpg?w=500&h=400")');
});

test('bgVar quotes an ordinary filename containing an apostrophe and parentheses in CSS', () => {
  const style = htmlDecode(bgVar({ image: "https://images.example.test/men's-runner(blue).jpg" }));
  assert.equal(style, String.raw`--img:url("https://images.example.test/men\27 s-runner(blue\29 .jpg")`);
});

test('missing, malformed, or non-HTTP product image resolves to the local placeholder', () => {
  for (const image of [null, '  ', 'https://[', 'ftp://images.example.test/runner.jpg']) {
    assert.equal(productImageUrl(image), placeholder);
    assert.equal(htmlDecode(bgVar({ image })), '--img:url("' + placeholder + '")');
  }
});

test('realtime paint shares the fallback and CSS serialization with bgVar', () => {
  const styles = new Map();
  const image = { tagName: 'IMG', src: '', dataset: { productId: 1 } };
  const card = { tagName: 'DIV', dataset: { productId: 1 }, style: {
    setProperty: (key, value) => styles.set(key, value),
  } };
  document.querySelectorAll = () => [image, card];
  paintProductImages(new Map([[1, 'https://[']]));
  assert.equal(image.src, placeholder);
  assert.equal(styles.get('--img'), 'url("' + placeholder + '")');
});
