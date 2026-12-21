import assert from 'node:assert/strict';
import { afterEach, beforeEach, test } from 'node:test';

function createNode({ tagName = 'DIV', id = '', className = '', dataset = {}, attributes = {}, value = '', checked = false, textContent = '' } = {}) {
  const node = {
    tagName,
    id,
    className,
    dataset: { ...dataset },
    attributes: { ...attributes },
    value,
    checked,
    _textContent: String(textContent),
    children: [],
    elements: {},
    parent: null,
    _innerHTML: '',
    _outerHTML: '',
    classList: {
      add() {},
      remove() {},
      toggle() {},
      contains() { return false; },
    },
    querySelector(sel) {
      return queryOne(this, sel);
    },
    querySelectorAll(sel) {
      return queryAll(this, sel);
    },
    closest(sel) {
      let cur = this;
      while (cur) {
        if (matches(cur, sel)) return cur;
        cur = cur.parent;
      }
      return null;
    },
  };
  Object.defineProperty(node, 'textContent', {
    get() { return this._textContent; },
    set(v) { this._textContent = v == null ? '' : String(v); },
  });
  Object.defineProperty(node, 'innerHTML', {
    get() { return this._innerHTML; },
    set(html) {
      this._innerHTML = String(html);
      if (this === mainEl) {
        renderedMainHtml = this._innerHTML;
        parseCartDomFromHtml(this._innerHTML);
      }
    },
  });
  Object.defineProperty(node, 'outerHTML', {
    get() { return this._outerHTML; },
    set(html) {
      this._outerHTML = String(html);
      lastSummaryHtml = this._outerHTML;
    },
  });
  return node;
}

function matches(node, sel) {
  if (!node) return false;
  if (sel === '.cart-row') return node.className === 'cart-row';
  if (sel === '.quantity span') return node.className === 'quantity-span';
  if (sel === '#main') return node.id === 'main';
  if (sel === '.summary') return node.className === 'summary';
  if (sel === '#checkout-form') return node.id === 'checkout-form';
  if (sel === '[data-checkout-confirm]') return Boolean(node.attributes['data-checkout-confirm']);
  if (sel === '#form-error') return node.id === 'form-error';
  if (sel === '#toast') return node.id === 'toast';
  if (sel === '[data-count]') return Boolean(node.attributes['data-count']);
  return false;
}

function queryAll(root, sel) {
  const out = [];
  const walk = n => {
    for (const c of n.children || []) {
      if (matches(c, sel)) out.push(c);
      walk(c);
    }
  };
  walk(root);
  return out;
}

function queryOne(root, sel) {
  return queryAll(root, sel)[0] || null;
}

let mainEl;
let summaryEl;
let toastEl;
let countEls;
let checkoutFormEl;
let formErrorEl;
let renderedMainHtml = '';
let lastSummaryHtml = '';
let cartRows = [];
let fetchCalls = [];
let fetchHandler = async () => { throw new Error('Unexpected fetch'); };
let locationHref = 'http://localhost/SportZone/user/cart.html';

function parseCartDomFromHtml(html) {
  cartRows = [];
  const rowRegex = /<article class="cart-row" data-variant-id="(\d+)">[\s\S]*?<div class="quantity">([\s\S]*?)<\/div>([\s\S]*?)<\/article>/g;
  let match;
  while ((match = rowRegex.exec(html)) !== null) {
    const rowVariantId = match[1];
    const qtyHtml = match[2];
    const restHtml = match[3];
    const spanMatch = /<span>(\d+)<\/span>/.exec(qtyHtml);
    const row = createNode({
      tagName: 'ARTICLE',
      className: 'cart-row',
      dataset: { variantId: rowVariantId },
    });
    const span = createNode({
      tagName: 'SPAN',
      className: 'quantity-span',
      textContent: spanMatch ? spanMatch[1] : '',
    });
    span.parent = row;
    row.children.push(span);

    const btnRegex = /<button[^>]*data-action="([^"]+)"[^>]*data-variant-id="([^"]+)"(?:\s+data-delta="([^"]+)")?[^>]*>/g;
    let bMatch;
    while ((bMatch = btnRegex.exec(qtyHtml + restHtml)) !== null) {
      const btn = createNode({
        tagName: 'BUTTON',
        dataset: {
          action: bMatch[1],
          variantId: bMatch[2],
          ...(bMatch[3] !== undefined ? { delta: bMatch[3] } : {}),
        },
      });
      btn.parent = row;
      row.children.push(btn);
    }
    cartRows.push(row);
  }
}

globalThis.location = {
  search: '',
  pathname: '/SportZone/user/cart.html',
  protocol: 'http:',
  hostname: 'localhost',
  host: 'localhost',
  get href() { return locationHref; },
  set href(v) { locationHref = v; },
};
globalThis.window = {};
globalThis.addEventListener = () => {};
globalThis.document = {
  baseURI: 'http://localhost/SportZone/user/cart.html',
  querySelector(sel) {
    if (sel === '#main') return mainEl;
    if (sel === '.summary') return summaryEl;
    if (sel === '#toast') return toastEl;
    if (sel === '#checkout-form') return checkoutFormEl;
    if (sel === '#form-error') return formErrorEl;
    return null;
  },
  querySelectorAll(sel) {
    if (sel === '[data-count]') return countEls;
    if (sel === '[data-product-id]') return [];
    return [];
  },
};
globalThis.fetch = async (url, opts) => {
  const parsedBody = opts?.body ? JSON.parse(opts.body) : undefined;
  fetchCalls.push({ url, body: parsedBody });
  return fetchHandler(url, parsedBody);
};

const { state, setRenderHook, acceptState, refresh } = await import('../../assets/js/modules/api.js');
const { cartPage, updateSummary, cartClickHandlers, cartFormHandlers } = await import('../../assets/js/modules/cart.js');
const { checkout } = await import('../../assets/js/modules/checkout.js');

function apiOk(data) {
  return {
    ok: true,
    status: 200,
    json: async () => ({ ok: true, data }),
  };
}

function apiFail(status, error, code = '') {
  return {
    ok: false,
    status,
    json: async () => ({ ok: false, error, code }),
  };
}

function makePayload({ cart, coupon = '', totals, fingerprint = 'fp-' + (cart.map(x => x.variantId + ':' + x.qty).join(',') || 'empty') + '-' + coupon, warning = '' } = {}) {
  const sub = cart.reduce((s, x) => s + x.price * x.qty, 0);
  const resolvedTotals = totals || {
    sub,
    discount: coupon === 'SPORT10' ? Math.round(sub * 0.1) : 0,
    shipping: coupon === 'FREESHIP' || sub === 0 || sub >= 1000000 ? 0 : 30000,
    total: 0,
  };
  if (!totals) {
    resolvedTotals.total = resolvedTotals.sub - resolvedTotals.discount + resolvedTotals.shipping;
  }
  return {
    csrf: 'csrf-1',
    user: { id: 1, email: 'buyer@example.com', name: 'Người Mua', phone: '0901234567', address: '123 Đường A, Quận 1', role: 'CUSTOMER' },
    categories: [{ id: 1, name: 'Giày chạy bộ', slug: 'running-shoes' }],
    products: [
      {
        id: 'shoe-a',
        productId: 10,
        name: 'Giày Alpha',
        image: 'images/a.jpg',
        price: 500000,
        variants: [
          { variantId: 101, size: '42', price: 500000, originalPrice: 500000, stock: 10 },
          { variantId: 102, size: '43', price: 500000, originalPrice: 500000, stock: 10 },
        ],
      },
      {
        id: 'shoe-b',
        productId: 20,
        name: 'Giày Beta',
        image: 'images/b.jpg',
        price: 400000,
        variants: [
          { variantId: 201, size: '40', price: 400000, originalPrice: 400000, stock: 10 },
        ],
      },
    ],
    cart,
    cartFingerprint: fingerprint,
    wishlist: [],
    coupon,
    totals: resolvedTotals,
    warning,
    orders: [],
    adminOrders: [],
    contacts: [],
    reviews: [],
    bank: { enabled: false },
    vietqr: { enabled: false },
  };
}

const item42 = { variantId: 101, productId: 10, id: 'shoe-a', name: 'Giày Alpha', image: 'images/a.jpg', size: '42', qty: 2, price: 500000, stock: 10, active: true };
const item43 = { variantId: 102, productId: 10, id: 'shoe-a', name: 'Giày Alpha', image: 'images/a.jpg', size: '43', qty: 1, price: 500000, stock: 10, active: true };
const itemBeta = { variantId: 201, productId: 20, id: 'shoe-b', name: 'Giày Beta', image: 'images/b.jpg', size: '40', qty: 2, price: 400000, stock: 10, active: true };

beforeEach(() => {
  mainEl = createNode({ tagName: 'MAIN', id: 'main' });
  summaryEl = createNode({ tagName: 'ASIDE', className: 'summary' });
  toastEl = createNode({ tagName: 'DIV', id: 'toast' });
  countEls = [createNode({ tagName: 'SPAN', attributes: { 'data-count': true }, textContent: '0' })];
  checkoutFormEl = null;
  formErrorEl = null;
  renderedMainHtml = '';
  lastSummaryHtml = '';
  cartRows = [];
  fetchCalls = [];
  locationHref = 'http://localhost/SportZone/user/cart.html';
  state.page = 'cart.html';
  state.params = new URLSearchParams('');
  setRenderHook(() => {
    const count = state.cart.reduce((s, x) => s + Number(x.qty || 0), 0);
    countEls.forEach(n => { n.textContent = String(count); });
    mainEl.innerHTML = state.page === 'checkout.html' ? checkout() : cartPage();
    toastEl = createNode({ tagName: 'DIV', id: 'toast' });
  });
});

afterEach(() => {
  setRenderHook(() => {});
});

test('cartPage renders data-variant-id without data-index on rows and qty/remove buttons', () => {
  acceptState(makePayload({ cart: [item42, item43] }));
  const html = cartPage();
  assert.equal(html.includes('data-index'), false);
  assert.match(html, /<article class="cart-row" data-variant-id="101">/);
  assert.match(html, /<article class="cart-row" data-variant-id="102">/);
  assert.match(html, /data-action="qty" data-variant-id="101" data-delta="-1"/);
  assert.match(html, /data-action="qty" data-variant-id="101" data-delta="1"/);
  assert.match(html, /class="remove" data-action="remove" data-variant-id="101"/);
});

test('applying and removing coupon updates cart list, cart badge, and totals from one accepted response', async () => {
  acceptState(makePayload({ cart: [item42, item43], coupon: '' }));
  mainEl.innerHTML = cartPage();
  countEls[0].textContent = '3';
  assert.equal(cartRows.length, 2);

  // Tab B deleted size 42 (101); Tab A applies SPORT10 and receives updated state in the coupon response.
  fetchHandler = async (url, body) => {
    assert.ok(url.includes('action=coupon'));
    return apiOk(makePayload({ cart: [item43], coupon: body.code }));
  };

  await cartFormHandlers['coupon-form']({ code: 'sport10' });

  // Must update from that single coupon response without an extra action=state request.
  assert.equal(fetchCalls.length, 1);
  assert.equal(fetchCalls[0].body.code, 'SPORT10');
  assert.equal(cartRows.length, 1);
  assert.equal(cartRows[0].dataset.variantId, '102');
  assert.equal(countEls[0].textContent, '1');
  assert.match(renderedMainHtml, /SPORT10/);
  assert.match(renderedMainHtml, /480\.000/);

  // Removing coupon also updates list, badge, and totals from the same response.
  fetchCalls = [];
  fetchHandler = async (url, body) => {
    assert.ok(url.includes('action=coupon'));
    assert.equal(body.code, '');
    return apiOk(makePayload({ cart: [item43], coupon: '' }));
  };

  await cartClickHandlers['remove-coupon']();
  assert.equal(fetchCalls.length, 1);
  assert.equal(cartRows.length, 1);
  assert.equal(countEls[0].textContent, '1');
  assert.doesNotMatch(renderedMainHtml, /Bỏ mã giảm giá/);
  assert.match(renderedMainHtml, /530\.000/);
});

test('stale coupon response rejected by acceptState does not overwrite DOM or notify', async () => {
  acceptState(makePayload({ cart: [item42, item43], coupon: '' }));
  mainEl.innerHTML = cartPage();
  countEls[0].textContent = '3';
  toastEl.textContent = '';

  fetchHandler = async url => {
    if (url.includes('action=state')) {
      return apiOk(makePayload({ cart: [item43], coupon: 'FREESHIP' }));
    }
    // Simulate a newer state refresh finishing before the slow coupon response resolves.
    await refresh();
    return apiOk(makePayload({ cart: [item42, item43], coupon: 'SPORT10' }));
  };

  await cartFormHandlers['coupon-form']({ code: 'SPORT10' });
  assert.equal(state.coupon, 'FREESHIP');
  assert.equal(state.cart.length, 1);
  assert.equal(toastEl.textContent, '');
});

test('clicking stale size 42 +, -, or remove buttons after row missing reloads cart, notifies, and leaves size 43 intact', async () => {
  acceptState(makePayload({ cart: [item42, item43] }));
  mainEl.innerHTML = cartPage();
  const oldRow42 = cartRows[0];
  const oldMinus42 = oldRow42.children.find(c => c.dataset?.action === 'qty' && c.dataset?.delta === '-1');
  const oldPlus42 = oldRow42.children.find(c => c.dataset?.action === 'qty' && c.dataset?.delta === '1');
  const oldRemove42 = oldRow42.children.find(c => c.dataset?.action === 'remove');

  // Now state.cart only contains size 43 (102), while caller still holds old buttons of size 42 (101).
  acceptState(makePayload({ cart: [item43] }));

  fetchHandler = async url => {
    assert.ok(url.includes('action=state'));
    return apiOk(makePayload({ cart: [item43] }));
  };

  for (const [handler, btn] of [
    [cartClickHandlers.qty, oldPlus42],
    [cartClickHandlers.qty, oldMinus42],
    [cartClickHandlers.remove, oldRemove42],
  ]) {
    fetchCalls = [];
    toastEl.textContent = '';
    await handler(btn);
    assert.equal(fetchCalls.length, 1);
    assert.ok(fetchCalls[0].url.includes('action=state'));
    assert.equal(state.cart.length, 1);
    assert.equal(state.cart[0].variantId, 102);
    assert.equal(countEls[0].textContent, '1');
    assert.match(toastEl.textContent, /không còn trong giỏ hàng/i);
  }
});

test('two distinct products: 409 conflict on +, -, and remove reloads cart, updates badge & totals, and shows notice', async () => {
  for (const [label, actionName, buttonPredicate, expectedSentQty] of [
    ['increase', 'qty', c => c.dataset?.action === 'qty' && c.dataset?.delta === '1', 3],
    ['decrease', 'qty', c => c.dataset?.action === 'qty' && c.dataset?.delta === '-1', 1],
    ['remove', 'remove', c => c.dataset?.action === 'remove', 0],
  ]) {
    acceptState(makePayload({ cart: [item42, itemBeta] }));
    mainEl.innerHTML = cartPage();
    countEls[0].textContent = '4';
    const rowA = cartRows[0];
    const btnA = rowA.children.find(buttonPredicate);

    fetchCalls = [];
    fetchHandler = async (url, body) => {
      if (url.includes('action=cart')) {
        assert.deepEqual(body, { variantId: 101, qty: expectedSentQty, mode: 'set', expectedQty: 2 });
        return apiFail(409, 'Sản phẩm này không còn trong giỏ hàng.', 'CART_CHANGED');
      }
      if (url.includes('action=state')) {
        return apiOk(makePayload({ cart: [itemBeta] }));
      }
      throw new Error(`Unexpected URL for ${label}: ${url}`);
    };

    await cartClickHandlers[actionName](btnA);

    assert.equal(fetchCalls.length, 2, `${label}: expected cart POST then state refresh`);
    assert.equal(state.cart.length, 1, `${label}: only product B remains`);
    assert.equal(state.cart[0].variantId, 201);
    assert.equal(countEls[0].textContent, '2', `${label}: cart badge matches server qty`);
    assert.equal(cartRows.length, 1);
    assert.equal(cartRows[0].dataset.variantId, '201');
    assert.match(toastEl.textContent, /không còn trong giỏ hàng/i);
  }
});

test('concurrent quantity edit conflict uses displayed qty as expectedQty and syncs cart, count, and totals', async () => {
  acceptState(makePayload({ cart: [{ ...item42, qty: 2 }, item43] }));
  mainEl.innerHTML = cartPage();
  const plus42 = cartRows[0].children.find(c => c.dataset?.action === 'qty' && c.dataset?.delta === '1');

  // Tab B increased size 42 to qty 4 on server before Tab A clicked +.
  fetchHandler = async (url, body) => {
    if (url.includes('action=cart')) {
      assert.deepEqual(body, { variantId: 101, qty: 3, mode: 'set', expectedQty: 2 });
      return apiFail(409, 'Số lượng sản phẩm trong giỏ đã thay đổi, không thể cập nhật theo số lượng cũ.', 'CART_CHANGED');
    }
    if (url.includes('action=state')) {
      return apiOk(makePayload({ cart: [{ ...item42, qty: 4 }, item43] }));
    }
    throw new Error('Unexpected URL');
  };

  await cartClickHandlers.qty(plus42);

  assert.equal(state.cart[0].qty, 4);
  assert.equal(countEls[0].textContent, '5');
  assert.equal(state.data.totals.total, 2500000);
  assert.equal(cartRows[0].querySelector('.quantity span').textContent, '4');
  assert.match(toastEl.textContent, /thay đổi/i);
});

test('checkout coupon apply and remove keeps buyer input, updates summary + count, and resets C07 confirmation', async () => {
  state.page = 'checkout.html';
  acceptState(makePayload({ cart: [item42, item43], coupon: '' }));

  const nameInput = createNode({ tagName: 'INPUT', value: 'Nguyễn Văn Khách' });
  const phoneInput = createNode({ tagName: 'INPUT', value: '0988777666' });
  const addressInput = createNode({ tagName: 'INPUT', value: '99 Hai Bà Trưng, Quận 1, TP.HCM' });
  const noteInput = createNode({ tagName: 'TEXTAREA', value: 'Gọi trước khi giao' });
  const fpInput = createNode({ tagName: 'INPUT', value: state.data.cartFingerprint });
  const totalInput = createNode({ tagName: 'INPUT', value: String(state.data.totals.total) });
  const confirmCheckbox = createNode({ tagName: 'INPUT', checked: true, attributes: { 'data-checkout-confirm': true } });
  formErrorEl = createNode({ tagName: 'DIV', id: 'form-error', textContent: 'Old error' });

  checkoutFormEl = createNode({ tagName: 'FORM', id: 'checkout-form' });
  checkoutFormEl.elements = {
    name: nameInput,
    phone: phoneInput,
    address: addressInput,
    note: noteInput,
    expectedCartFingerprint: fpInput,
    expectedTotal: totalInput,
  };
  confirmCheckbox.parent = checkoutFormEl;
  checkoutFormEl.children.push(confirmCheckbox);

  // Tab B deleted size 42; Tab A applies SPORT10 on checkout.html.
  fetchHandler = async () => apiOk(makePayload({
    cart: [item43],
    coupon: 'SPORT10',
    fingerprint: 'fp-102-sport10',
    totals: { sub: 500000, discount: 50000, shipping: 30000, total: 480000 },
  }));

  await cartFormHandlers['coupon-form']({ code: 'sport10' });

  assert.equal(fetchCalls.length, 1);
  assert.equal(countEls[0].textContent, '1');
  assert.equal(fpInput.value, 'fp-102-sport10');
  assert.equal(totalInput.value, 480000);
  assert.equal(checkoutFormEl.dataset.checkoutFingerprint, 'fp-102-sport10');
  assert.equal(checkoutFormEl.dataset.checkoutTotal, '480000');
  assert.equal(confirmCheckbox.checked, false);
  assert.equal(formErrorEl.textContent, '');
  // Buyer input remained untouched in the DOM form.
  assert.equal(nameInput.value, 'Nguyễn Văn Khách');
  assert.equal(phoneInput.value, '0988777666');
  assert.equal(addressInput.value, '99 Hai Bà Trưng, Quận 1, TP.HCM');
  assert.equal(noteInput.value, 'Gọi trước khi giao');
  assert.match(lastSummaryHtml, /Size 43/);
  assert.doesNotMatch(lastSummaryHtml, /Size 42/);

  // Re-check confirmation, then remove coupon: confirmation resets again and buyer inputs remain.
  confirmCheckbox.checked = true;
  fetchCalls = [];
  fetchHandler = async () => apiOk(makePayload({
    cart: [item43],
    coupon: '',
    fingerprint: 'fp-102-none',
    totals: { sub: 500000, discount: 0, shipping: 30000, total: 530000 },
  }));

  await cartClickHandlers['remove-coupon']();
  assert.equal(fetchCalls.length, 1);
  assert.equal(fpInput.value, 'fp-102-none');
  assert.equal(totalInput.value, 530000);
  assert.equal(confirmCheckbox.checked, false);
  assert.equal(nameInput.value, 'Nguyễn Văn Khách');
  assert.equal(noteInput.value, 'Gọi trước khi giao');
});

test('checkout switches to empty state if cart becomes empty on coupon update', async () => {
  state.page = 'checkout.html';
  acceptState(makePayload({ cart: [item43], coupon: 'FREESHIP' }));
  countEls[0].textContent = '1';

  fetchHandler = async () => apiOk(makePayload({
    cart: [],
    coupon: '',
    fingerprint: 'fp-empty',
    totals: { sub: 0, discount: 0, shipping: 0, total: 0 },
  }));

  await cartClickHandlers['remove-coupon']();
  assert.equal(countEls[0].textContent, '0');
  assert.match(renderedMainHtml, /Chưa có sản phẩm/);
});

test('add-form keeps mode=add flow and Buy Now redirect to cart.html', async () => {
  state.page = 'product.html';
  state.params = new URLSearchParams('id=shoe-a');
  acceptState(makePayload({ cart: [] }));

  fetchHandler = async (url, body) => {
    assert.ok(url.includes('action=cart'));
    assert.deepEqual(body, { variantId: 101, qty: 2, mode: 'add' });
    return apiOk(makePayload({ cart: [item42] }));
  };

  await cartFormHandlers['add-form']({ size: '42', qty: '2' }, { button: { value: 'add' } });
  assert.equal(countEls[0].textContent, '2');
  assert.match(toastEl.textContent, /Đã thêm vào giỏ hàng/);

  fetchHandler = async (url, body) => {
    assert.deepEqual(body, { variantId: 102, qty: 1, mode: 'add' });
    return apiOk(makePayload({ cart: [item42, item43] }));
  };

  await cartFormHandlers['add-form']({ size: '43', qty: '1' }, { button: { value: 'buy' } });
  assert.equal(locationHref, 'cart.html');
});
