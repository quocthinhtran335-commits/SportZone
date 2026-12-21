import assert from 'node:assert/strict';
import { afterEach, beforeEach, test } from 'node:test';

const listeners = new Map();
let domNodes = [];
let fetchHandler = async () => {
  throw new Error('Unexpected fetch call');
};
let wsInstances = [];
let imageInstances = [];

function createDeferred() {
  let resolve;
  let reject;
  const promise = new Promise((res, rej) => {
    resolve = res;
    reject = rej;
  });
  return { promise, resolve, reject };
}

function apiResponse(data, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => ({ ok: true, data }),
  };
}

class MockWebSocket {
  constructor(url) {
    this.url = url;
    this.handlers = new Map();
    this.closed = false;
    wsInstances.push(this);
  }

  addEventListener(type, fn) {
    if (!this.handlers.has(type)) this.handlers.set(type, []);
    this.handlers.get(type).push(fn);
  }

  emit(type, event = {}) {
    (this.handlers.get(type) || []).forEach(fn => fn(event));
  }

  emitOpen() {
    this.emit('open', {});
  }

  emitMessage(payload) {
    this.emit('message', { data: JSON.stringify(payload) });
  }

  close() {
    this.closed = true;
  }
}

class MockImage {
  constructor() {
    this.onload = null;
    this.onerror = null;
    this._src = '';
    imageInstances.push(this);
  }

  set src(value) {
    this._src = value;
  }

  get src() {
    return this._src;
  }

  triggerLoad() {
    if (typeof this.onload === 'function') this.onload();
  }

  triggerError() {
    if (typeof this.onerror === 'function') this.onerror();
  }
}

globalThis.location = {
  search: '',
  pathname: '/user/index.html',
  protocol: 'http:',
  hostname: 'localhost',
  host: 'localhost',
};
globalThis.window = {};
globalThis.addEventListener = (type, fn) => {
  if (!listeners.has(type)) listeners.set(type, []);
  listeners.get(type).push(fn);
};
globalThis.document = {
  baseURI: 'http://localhost/SportZone/user/index.html',
  querySelectorAll: selector => (selector === '[data-product-id]' ? domNodes : []),
};
globalThis.WebSocket = MockWebSocket;
globalThis.Image = MockImage;
globalThis.fetch = (...args) => fetchHandler(...args);

const {
  PLACEHOLDER_IMAGE,
  beginStateRequest,
  recordRealtimeImage,
  reconcileStateImages,
  getRealtimeImageRecord,
  realtimeImageCount,
  resetProductImageState,
} = await import('../../assets/js/modules/product-image-state.mjs');

const { state, setRenderHook, request, acceptState, refresh, mutate } = await import('../../assets/js/modules/api.js');
const { initRealtime } = await import('../../assets/js/modules/realtime.js');

function createNodes(productIds) {
  const created = new Map();
  domNodes = [];
  for (const productId of productIds) {
    const imgNode = {
      tagName: 'IMG',
      dataset: { productId: String(productId) },
      src: 'http://localhost/SportZone/images/old.jpg',
      removedAttributes: [],
      removeAttribute(attr) {
        this.removedAttributes.push(attr);
      },
    };
    const divNode = {
      tagName: 'DIV',
      dataset: { productId: String(productId) },
      styleProps: { '--img': 'url("http://localhost/SportZone/images/old.jpg")' },
      style: {
        setProperty(name, value) {
          divNode.styleProps[name] = value;
        },
      },
    };
    domNodes.push(imgNode, divNode);
    created.set(productId, { imgNode, divNode });
  }
  return created;
}

function makeStatePayload({
  product1Image = 'images/old.jpg',
  product2Image = 'images/p2.jpg',
  cartQty = 1,
  coupon = '',
  wishlist = [],
  total = 500000,
  cartExtraItems = [],
} = {}) {
  return {
    csrf: 'csrf-token',
    user: { id: 7, email: 'user@example.com', name: 'Test User' },
    categories: [{ id: 1, name: 'Running', slug: 'running-shoes', parentId: null }],
    products: [
      { id: 'shoe-1', productId: 1, name: 'Shoe 1', image: product1Image, price: 500000 },
      { id: 'shoe-2', productId: 2, name: 'Shoe 2', image: product2Image, price: 700000 },
    ],
    cart: [
      { variantId: 101, productId: 1, id: 'shoe-1', name: 'Shoe 1', image: product1Image, size: '41', qty: cartQty, price: 500000 },
      ...cartExtraItems,
    ],
    wishlist,
    coupon,
    totals: { sub: cartQty * 500000, discount: 0, shipping: 0, total },
    orders: [],
    adminOrders: [],
    contacts: [],
    reviews: [],
    bank: { enabled: false },
  };
}

function expectedUrl(image) {
  return `http://localhost/SportZone/${image}`;
}

function flushMicrotasks() {
  return new Promise(resolve => setTimeout(resolve, 0));
}

beforeEach(() => {
  wsInstances = [];
  imageInstances = [];
  domNodes = [];
  fetchHandler = async () => apiResponse(makeStatePayload());
  resetProductImageState();
  setRenderHook(() => {});
});

afterEach(() => {
  (listeners.get('beforeunload') || []).forEach(fn => fn());
  domNodes = [];
  wsInstances = [];
  imageInstances = [];
  resetProductImageState();
  setRenderHook(() => {});
});

test('unit: reconcileStateImages preserves newer realtime images and placeholder, and evicts superseded records', () => {
  const staleReqSeq = beginStateRequest();
  recordRealtimeImage(1, 'images/new-1.jpg');
  recordRealtimeImage(2, '');

  const stalePayload = makeStatePayload({ product1Image: 'images/old-1.jpg', product2Image: 'images/old-2.jpg', cartQty: 3 });
  reconcileStateImages(stalePayload, staleReqSeq);

  assert.equal(stalePayload.products.find(p => p.productId === 1).image, 'images/new-1.jpg');
  assert.equal(stalePayload.cart.find(p => p.productId === 1).image, 'images/new-1.jpg');
  assert.equal(stalePayload.products.find(p => p.productId === 2).image, PLACEHOLDER_IMAGE);
  assert.equal(stalePayload.cart[0].qty, 3);
  assert.equal(realtimeImageCount(), 2);

  // A state request started AFTER the realtime updates supersedes and evicts them.
  const newerReqSeq = beginStateRequest();
  const freshPayload = makeStatePayload({ product1Image: 'images/newer-1.jpg', product2Image: 'images/newer-2.jpg' });
  reconcileStateImages(freshPayload, newerReqSeq);

  assert.equal(freshPayload.products.find(p => p.productId === 1).image, 'images/newer-1.jpg');
  assert.equal(freshPayload.products.find(p => p.productId === 2).image, 'images/newer-2.jpg');
  assert.equal(getRealtimeImageRecord(1), null);
  assert.equal(getRealtimeImageRecord(2), null);
  assert.equal(realtimeImageCount(), 0);
});

test('delayed add-to-cart response keeps newer realtime image while updating qty, totals, and coupon', async () => {
  const nodes = createNodes([1]);
  acceptState(makeStatePayload({ product1Image: 'images/old.jpg', cartQty: 1, coupon: '' }));

  const cartDeferred = createDeferred();
  const imgSyncDeferred = createDeferred();
  let renderCount = 0;
  setRenderHook(() => {
    renderCount += 1;
  });

  fetchHandler = url => {
    if (url.includes('action=cart')) return cartDeferred.promise;
    if (url.includes('action=product_images')) return imgSyncDeferred.promise;
    throw new Error(`Unexpected fetch URL: ${url}`);
  };

  initRealtime();
  const ws = wsInstances[0];

  // Start slow add-to-cart mutation (rerender = false, matching cartFormHandlers['add-form']).
  const cartPromise = mutate('cart', { variantId: 101, qty: 2, mode: 'add' }, false);

  // Admin changes product 1 image before cart response returns.
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  imgSyncDeferred.resolve(apiResponse([{ productId: 1, image: 'images/admin-new.jpg' }]));
  await flushMicrotasks();

  assert.equal(imageInstances.length, 1);
  imageInstances[0].triggerLoad();

  // Realtime update must NOT call full-page render().
  assert.equal(renderCount, 0);
  assert.equal(nodes.get(1).imgNode.src, expectedUrl('images/admin-new.jpg'));
  assert.equal(nodes.get(1).divNode.styleProps['--img'], `url(${JSON.stringify(expectedUrl('images/admin-new.jpg'))})`);

  // Now delayed cart response arrives carrying old image + updated qty/coupon/totals.
  cartDeferred.resolve(apiResponse(makeStatePayload({
    product1Image: 'images/old.jpg',
    cartQty: 3,
    coupon: 'SPORT10',
    total: 1350000,
  })));
  await cartPromise;

  assert.equal(state.products.find(p => p.productId === 1).image, 'images/admin-new.jpg');
  assert.equal(state.cart.find(p => p.productId === 1).image, 'images/admin-new.jpg');
  assert.equal(state.data.products.find(p => p.productId === 1).image, 'images/admin-new.jpg');
  assert.equal(state.data.cart.find(p => p.productId === 1).image, 'images/admin-new.jpg');

  // Non-image cart/coupon/totals fields from the server response must still apply.
  assert.equal(state.cart[0].qty, 3);
  assert.equal(state.coupon, 'SPORT10');
  assert.equal(state.data.totals.total, 1350000);
  assert.equal(nodes.get(1).imgNode.src, expectedUrl('images/admin-new.jpg'));
  assert.equal(nodes.get(1).divNode.styleProps['--img'], `url(${JSON.stringify(expectedUrl('images/admin-new.jpg'))})`);
});

test('filtering products and toggling wishlist after realtime update render the new image', async () => {
  createNodes([1]);
  acceptState(makeStatePayload({ product1Image: 'images/old.jpg', wishlist: [] }));

  const wishlistDeferred = createDeferred();
  const imgSyncDeferred = createDeferred();
  let renderSnapshots = [];
  setRenderHook(() => {
    renderSnapshots.push({
      productImage: state.products.find(p => p.productId === 1).image,
      wishlist: [...state.data.wishlist],
    });
  });

  fetchHandler = url => {
    if (url.includes('action=wishlist')) return wishlistDeferred.promise;
    if (url.includes('action=product_images')) return imgSyncDeferred.promise;
    throw new Error(`Unexpected fetch URL: ${url}`);
  };

  initRealtime();
  const ws = wsInstances[0];

  // Wishlist mutation begins while image is still old.
  const wishlistPromise = mutate('wishlist', { product: 'shoe-1' });

  // Realtime image arrives and is applied before wishlist resolves.
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  imgSyncDeferred.resolve(apiResponse([{ productId: 1, image: 'images/fresh.jpg' }]));
  await flushMicrotasks();
  imageInstances[0].triggerLoad();

  // Simulated re-filter reading state.products immediately sees the new image.
  const filtered = state.products.filter(p => p.productId === 1);
  assert.equal(filtered[0].image, 'images/fresh.jpg');

  // Stale wishlist response arrives and triggers renderHook(): must still show fresh.jpg + updated wishlist.
  wishlistDeferred.resolve(apiResponse(makeStatePayload({ product1Image: 'images/old.jpg', wishlist: ['shoe-1'] })));
  await wishlistPromise;

  assert.equal(renderSnapshots.length, 1);
  assert.deepEqual(renderSnapshots[0], {
    productImage: 'images/fresh.jpg',
    wishlist: ['shoe-1'],
  });
  assert.equal(state.products.find(p => p.productId === 1).image, 'images/fresh.jpg');
});

test('out-of-order wishlist state responses keep the newest wishlist and realtime image', async () => {
  const nodes = createNodes([1]);
  acceptState(makeStatePayload({ product1Image: 'images/old.jpg', wishlist: [] }));

  const wishlistA = createDeferred();
  const wishlistB = createDeferred();
  const imageSync = createDeferred();
  let wishlistRequestCount = 0;

  fetchHandler = url => {
    if (url.includes('action=wishlist')) {
      wishlistRequestCount += 1;
      return wishlistRequestCount === 1 ? wishlistA.promise : wishlistB.promise;
    }
    if (url.includes('action=product_images')) return imageSync.promise;
    throw new Error(`Unexpected fetch URL: ${url}`);
  };

  initRealtime();
  const ws = wsInstances[0];

  const requestA = mutate('wishlist', { product: 'shoe-1' });

  // The image update happens while A is still waiting for its state response.
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  imageSync.resolve(apiResponse([{ productId: 1, image: 'images/realtime.jpg' }]));
  await flushMicrotasks();
  imageInstances[0].triggerLoad();

  const requestB = mutate('wishlist', { product: 'shoe-1' });
  wishlistB.resolve(apiResponse(makeStatePayload({
    product1Image: 'images/old.jpg',
    wishlist: [],
  })));
  await requestB;

  // B is newer, but the older request A is still in flight. Keep the
  // realtime image record until A settles so B cannot lose the image.
  assert.equal(state.data.wishlist.length, 0);
  assert.equal(state.products.find(p => p.productId === 1).image, 'images/realtime.jpg');
  assert.equal(state.cart.find(p => p.productId === 1).image, 'images/realtime.jpg');
  assert.equal(realtimeImageCount(), 1);

  wishlistA.resolve(apiResponse(makeStatePayload({
    product1Image: 'images/old.jpg',
    wishlist: ['shoe-1'],
  })));
  await requestA;

  // A is stale and must not roll back B. Once A settles, the image record
  // can be released without retaining request-related memory.
  assert.deepEqual(state.data.wishlist, []);
  assert.equal(state.products.find(p => p.productId === 1).image, 'images/realtime.jpg');
  assert.equal(state.cart.find(p => p.productId === 1).image, 'images/realtime.jpg');
  assert.equal(state.data.products.find(p => p.productId === 1).image, 'images/realtime.jpg');
  assert.equal(state.data.cart.find(p => p.productId === 1).image, 'images/realtime.jpg');
  assert.equal(nodes.get(1).imgNode.src, expectedUrl('images/realtime.jpg'));
  assert.equal(realtimeImageCount(), 0);
});

test('admin deleting image (placeholder fallback) is preserved against stale cart/wishlist state responses', async () => {
  const nodes = createNodes([1]);
  acceptState(makeStatePayload({ product1Image: 'images/before-delete.jpg' }));

  const cartDeferred = createDeferred();
  const imgSyncDeferred = createDeferred();

  fetchHandler = url => {
    if (url.includes('action=cart')) return cartDeferred.promise;
    if (url.includes('action=product_images')) return imgSyncDeferred.promise;
    throw new Error(`Unexpected fetch URL: ${url}`);
  };

  initRealtime();
  const ws = wsInstances[0];

  const cartPromise = mutate('cart', { variantId: 101, qty: 2, mode: 'set' }, false);

  // Admin deleted all product images; product_images endpoint returns placeholder.
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  imgSyncDeferred.resolve(apiResponse([{ productId: 1, image: PLACEHOLDER_IMAGE }]));
  await flushMicrotasks();
  imageInstances[0].triggerLoad();

  assert.equal(nodes.get(1).imgNode.src, expectedUrl(PLACEHOLDER_IMAGE));

  // Stale cart response returns old image URL: placeholder must NOT revert to old image.
  cartDeferred.resolve(apiResponse(makeStatePayload({ product1Image: 'images/before-delete.jpg', cartQty: 2 })));
  await cartPromise;

  assert.equal(state.products.find(p => p.productId === 1).image, PLACEHOLDER_IMAGE);
  assert.equal(state.cart.find(p => p.productId === 1).image, PLACEHOLDER_IMAGE);
  assert.equal(state.cart[0].qty, 2);
  assert.equal(nodes.get(1).imgNode.src, expectedUrl(PLACEHOLDER_IMAGE));
});

test('newer state request started after realtime update accepts newer server image and evicts memory record', async () => {
  createNodes([1]);
  acceptState(makeStatePayload({ product1Image: 'images/old.jpg' }));

  fetchHandler = url => {
    if (url.includes('action=product_images')) {
      return Promise.resolve(apiResponse([{ productId: 1, image: 'images/rt-v2.jpg' }]));
    }
    if (url.includes('action=state')) {
      return Promise.resolve(apiResponse(makeStatePayload({ product1Image: 'images/server-v3.jpg' })));
    }
    throw new Error(`Unexpected fetch URL: ${url}`);
  };

  initRealtime();
  const ws = wsInstances[0];
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  await flushMicrotasks();
  imageInstances[0].triggerLoad();

  assert.equal(state.products.find(p => p.productId === 1).image, 'images/rt-v2.jpg');
  assert.equal(realtimeImageCount(), 1);

  // State refresh started AFTER realtime applied should accept server-v3 and clean up realtimeImages map.
  await refresh();
  assert.equal(state.products.find(p => p.productId === 1).image, 'images/server-v3.jpg');
  assert.equal(state.cart.find(p => p.productId === 1).image, 'images/server-v3.jpg');
  assert.equal(realtimeImageCount(), 0);
});

test('multiple cart variants for the same productId all retain newer realtime image', async () => {
  createNodes([1]);
  const extraCartItem = { variantId: 102, productId: 1, id: 'shoe-1', name: 'Shoe 1', image: 'images/old.jpg', size: '42', qty: 2, price: 500000 };
  acceptState(makeStatePayload({ product1Image: 'images/old.jpg', cartExtraItems: [extraCartItem] }));

  const reqDeferred = createDeferred();
  const imgSyncDeferred = createDeferred();

  fetchHandler = url => {
    if (url.includes('action=cart')) return reqDeferred.promise;
    if (url.includes('action=product_images')) return imgSyncDeferred.promise;
    throw new Error(`Unexpected fetch URL: ${url}`);
  };

  initRealtime();
  const ws = wsInstances[0];
  const cartReq = request('cart', { variantId: 102, qty: 3 });

  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  imgSyncDeferred.resolve(apiResponse([{ productId: 1, image: 'images/rt-shared.jpg' }]));
  await flushMicrotasks();
  imageInstances[0].triggerLoad();

  reqDeferred.resolve(apiResponse(makeStatePayload({
    product1Image: 'images/old.jpg',
    cartExtraItems: [{ ...extraCartItem, qty: 3 }],
  })));
  acceptState(await cartReq);

  assert.equal(state.cart.length, 2);
  assert.equal(state.cart[0].image, 'images/rt-shared.jpg');
  assert.equal(state.cart[1].image, 'images/rt-shared.jpg');
  assert.equal(state.cart[1].qty, 3);
});

function checkProductAndVariants(nodes, image) {
  const url = expectedUrl(image);
  const { imgNode, divNode } = nodes.get(1);
  assert.equal(state.products[0].image, image);
  assert.deepEqual(state.cart.map(row => row.image), [image, image]);
  assert.equal(imgNode.src, url);
  assert.equal(divNode.styleProps['--img'], 'url(' + JSON.stringify(url) + ')');
  assert.deepEqual(state.data.wishlist, ['shoe-2']);
  assert.equal(state.cart[1].qty, 2);
  assert.equal(state.coupon, 'TEST');
  assert.equal(state.data.totals.total, 1300000);
}

function latestPayload(image = 'images/c.jpg') {
  return makeStatePayload({
    product1Image: image, wishlist: ['shoe-2'], coupon: 'TEST', total: 1300000,
    cartExtraItems: [{ productId: 1, variantId: 102, size: '43', qty: 2, image }],
  });
}

test('WS03: pending A cannot force a newer wishlist state C to use realtime B', async () => {
  const nodes = createNodes([1]);
  acceptState(makeStatePayload());
  const slow = createDeferred();
  fetchHandler = async url => {
    if (url.includes('action=product_images')) return apiResponse([{ productId: 1, image: 'images/b.jpg' }]);
    if (url.includes('action=wishlist')) return slow.promise;
    return apiResponse(latestPayload());
  };
  initRealtime();
  const a = mutate('wishlist', { product: 'shoe-1' }, false);
  wsInstances[0].emitMessage({ type: 'product.image.changed', productId: 1 });
  await flushMicrotasks();
  imageInstances[0].triggerLoad();
  assert.equal(state.products[0].image, 'images/b.jpg');
  await refresh(false);
  checkProductAndVariants(nodes, 'images/c.jpg');
  slow.resolve(apiResponse(makeStatePayload({ wishlist: ['shoe-1'] })));
  await a;
  checkProductAndVariants(nodes, 'images/c.jpg');
  assert.equal(realtimeImageCount(), 0);
});

for (const phase of ['load', 'error', 'json', 'delete']) {
  test('WS03: a newer state wins against older product_images ' + phase, async () => {
    const nodes = createNodes([1]);
    acceptState(makeStatePayload());
    const image = phase === 'delete' ? PLACEHOLDER_IMAGE : 'images/c.jpg';
    const b = createDeferred();
    fetchHandler = async url => url.includes('action=product_images') ? b.promise : apiResponse(latestPayload(image));
    initRealtime();
    wsInstances[0].emitMessage({ type: 'product.image.changed', productId: 1 });
    const resolveB = () => b.resolve(apiResponse([{ productId: 1, image: 'images/b.jpg' }]));
    if (phase !== 'json') {
      resolveB();
      await flushMicrotasks();
      assert.equal(imageInstances.length, 1);
    }
    await refresh(false);
    if (phase === 'json') {
      resolveB();
      await flushMicrotasks();
      assert.equal(imageInstances.length, 0);
    } else if (phase === 'error') imageInstances[0].triggerError();
    else imageInstances[0].triggerLoad();
    checkProductAndVariants(nodes, image);
  });
}
