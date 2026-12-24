import assert from 'node:assert/strict';
import test from 'node:test';

const base = 'https://shop.example.test/SportZone/user/products.html';
const placeholder = 'https://shop.example.test/SportZone/assets/icons/product-placeholder.svg';
globalThis.window = {};
globalThis.document = {
  baseURI: base,
  querySelector: () => ({ addEventListener: () => {} }),
  querySelectorAll: () => [],
  addEventListener: () => {},
};
globalThis.location = new URL(base);
const { bgVar, state } = await import('../../assets/js/modules/api.js');
const { paintProductImages, productImageUrl } = await import('../../assets/js/modules/product-image-state.mjs');
const { image: productImageHtml, home } = await import('../../assets/js/modules/products.js');
const { imgSrc } = await import('../../assets/panel/shared/core.js');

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

test('products.js image() and home() sanitize unsafe schemes and omit inline handlers', () => {
  for (const bad of ['javascript:alert(1)', 'data:image/svg+xml,<svg/>', 'ftp://images.example.test/a.jpg']) {
    const imgMarkup = productImageHtml({ productId: 7, name: 'Bad', image: bad });
    assert.match(imgMarkup, new RegExp('src="' + placeholder.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '"'));
    assert.doesNotMatch(imgMarkup, /\bonload=|\bonerror=/i);
    state.data = { categories: [{ slug: 'custom-cat', name: 'Custom' }], reviews: [] };
    state.products = [{ id: 'p-bad', productId: 7, name: 'Bad', cat: 'custom-cat', image: bad, brand: 'SZ', price: 100000, originalPrice: 100000, stock: 5, variants: [] }];
    const homeHtml = home();
    assert.doesNotMatch(homeHtml, /javascript:|data:image\/svg\+xml|ftp:\/\//i);
    assert.doesNotMatch(homeHtml, /\bonload=|\bonerror=/i);
  }
});

test('panel core imgSrc() allows relative asset/image paths and http(s) URLs only', () => {
  assert.equal(imgSrc('../images/shoe.jpg'), '../images/shoe.jpg');
  assert.equal(imgSrc('images/shoe.jpg'), '../images/shoe.jpg');
  assert.equal(imgSrc('https://images.example.test/shoe.jpg'), 'https://images.example.test/shoe.jpg');
  for (const bad of ['', 'javascript:alert(1)', 'data:image/svg+xml,<svg/>', 'ftp://example.test/a.png', 'https://[']) {
    assert.equal(imgSrc(bad), '../assets/icons/product-placeholder.svg');
  }
});
