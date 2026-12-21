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

function jsonResponse(rows, status = 200) {
  return {
    ok: status >= 200 && status < 300,
    status,
    json: async () => ({ ok: true, data: rows }),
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

const { state } = await import('../../assets/js/modules/api.js');
const { initRealtime } = await import('../../assets/js/modules/realtime.js');

function createNodes(productIds) {
  const created = new Map();
  domNodes = [];
  for (const productId of productIds) {
    const imgNode = {
      tagName: 'IMG',
      dataset: { productId: String(productId) },
      src: 'http://localhost/SportZone/images/initial.jpg',
      removedAttributes: [],
      removeAttribute(attr) {
        this.removedAttributes.push(attr);
      },
    };
    const divNode = {
      tagName: 'DIV',
      dataset: { productId: String(productId) },
      styleProps: { '--img': 'url("http://localhost/SportZone/images/initial.jpg")' },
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

function seedState(productIds, initialImage = 'images/initial.jpg') {
  state.products = productIds.map(id => ({ productId: id, image: initialImage }));
  state.cart = productIds.map(id => ({ productId: id, image: initialImage }));
  state.data.products = productIds.map(id => ({ productId: id, image: initialImage }));
  state.data.cart = productIds.map(id => ({ productId: id, image: initialImage }));
}

function expectedUrl(image) {
  return `http://localhost/SportZone/${image}`;
}

function assertProductImage(productId, nodesById, expectedImage) {
  const url = expectedUrl(expectedImage);
  const { imgNode, divNode } = nodesById.get(productId);
  assert.equal(state.products.find(p => p.productId === productId).image, expectedImage);
  assert.equal(state.cart.find(p => p.productId === productId).image, expectedImage);
  assert.equal(state.data.products.find(p => p.productId === productId).image, expectedImage);
  assert.equal(state.data.cart.find(p => p.productId === productId).image, expectedImage);
  assert.equal(imgNode.src, url);
  assert.equal(divNode.styleProps['--img'], `url(${JSON.stringify(url)})`);
}

function flushMicrotasks() {
  return new Promise(resolve => setTimeout(resolve, 0));
}

beforeEach(() => {
  wsInstances = [];
  imageInstances = [];
  domNodes = [];
  fetchHandler = async () => jsonResponse([]);
});

afterEach(() => {
  (listeners.get('beforeunload') || []).forEach(fn => fn());
  domNodes = [];
  wsInstances = [];
  imageInstances = [];
});

test('delayed JSON response for A arriving after B does not overwrite B', async () => {
  const nodes = createNodes([1]);
  seedState([1]);

  const fetchA = createDeferred();
  const fetchB = createDeferred();
  const requests = [];

  fetchHandler = url => {
    const ids = new URL(url, 'http://localhost').searchParams.get('ids');
    requests.push(ids);
    if (requests.length === 1) return fetchA.promise;
    return fetchB.promise;
  };

  initRealtime();
  const ws = wsInstances[0];
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });

  fetchB.resolve(jsonResponse([{ productId: 1, image: 'images/b.jpg' }]));
  await flushMicrotasks();

  assert.equal(imageInstances.length, 1);
  assert.equal(imageInstances[0].src, expectedUrl('images/b.jpg'));
  imageInstances[0].triggerLoad();

  assertProductImage(1, nodes, 'images/b.jpg');

  // Late response for A arrives now; it must be ignored and must not start a preload.
  fetchA.resolve(jsonResponse([{ productId: 1, image: 'images/a.jpg' }]));
  await flushMicrotasks();

  assert.equal(imageInstances.length, 1);
  assertProductImage(1, nodes, 'images/b.jpg');
});

test('late onload for A arriving after B completed does not overwrite B', async () => {
  const nodes = createNodes([1]);
  seedState([1]);

  const fetchA = createDeferred();
  const fetchB = createDeferred();
  let callCount = 0;

  fetchHandler = () => {
    callCount += 1;
    return callCount === 1 ? fetchA.promise : fetchB.promise;
  };

  initRealtime();
  const ws = wsInstances[0];
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  fetchA.resolve(jsonResponse([{ productId: 1, image: 'images/a.jpg' }]));
  await flushMicrotasks();

  assert.equal(imageInstances.length, 1);
  const preloadA = imageInstances[0];

  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  fetchB.resolve(jsonResponse([{ productId: 1, image: 'images/b.jpg' }]));
  await flushMicrotasks();

  assert.equal(imageInstances.length, 2);
  const preloadB = imageInstances[1];
  preloadB.triggerLoad();
  assertProductImage(1, nodes, 'images/b.jpg');

  // Late onload for A must be dropped.
  preloadA.triggerLoad();
  assertProductImage(1, nodes, 'images/b.jpg');
});

test('late onerror for A after B applied or while B is in flight does not apply placeholder', async () => {
  const nodes = createNodes([1]);
  seedState([1]);

  const fetchA = createDeferred();
  const fetchB = createDeferred();
  let callCount = 0;

  fetchHandler = () => {
    callCount += 1;
    return callCount === 1 ? fetchA.promise : fetchB.promise;
  };

  initRealtime();
  const ws = wsInstances[0];
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  fetchA.resolve(jsonResponse([{ productId: 1, image: 'images/a.jpg' }]));
  await flushMicrotasks();

  const preloadA = imageInstances[0];

  // B starts (version 2 supersedes A's version 1).
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });

  // A fails while B is still in flight: must NOT write placeholder.
  preloadA.triggerError();
  assertProductImage(1, nodes, 'images/initial.jpg');

  // B finishes and loads.
  fetchB.resolve(jsonResponse([{ productId: 1, image: 'images/b.jpg' }]));
  await flushMicrotasks();
  imageInstances[1].triggerLoad();
  assertProductImage(1, nodes, 'images/b.jpg');

  // A fails again after B applied: must STILL keep B.
  preloadA.triggerError();
  assertProductImage(1, nodes, 'images/b.jpg');
});

test('two different products updating concurrently maintain independent versions', async () => {
  const nodes = createNodes([1, 2]);
  seedState([1, 2]);

  const fetch1A = createDeferred();
  const fetch2C = createDeferred();
  const fetch1B = createDeferred();
  let callCount = 0;

  fetchHandler = () => {
    callCount += 1;
    if (callCount === 1) return fetch1A.promise;
    if (callCount === 2) return fetch2C.promise;
    return fetch1B.promise;
  };

  initRealtime();
  const ws = wsInstances[0];
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  ws.emitMessage({ type: 'product.image.changed', productId: 2 });
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });

  // Product 1 finishes B first.
  fetch1B.resolve(jsonResponse([{ productId: 1, image: 'images/1b.jpg' }]));
  await flushMicrotasks();
  const preload1B = imageInstances.find(img => img.src === expectedUrl('images/1b.jpg'));
  preload1B.triggerLoad();
  assertProductImage(1, nodes, 'images/1b.jpg');

  // Product 2 finishes C afterwards; product 1's late A arrives after that.
  fetch2C.resolve(jsonResponse([{ productId: 2, image: 'images/2c.jpg' }]));
  fetch1A.resolve(jsonResponse([{ productId: 1, image: 'images/1a.jpg' }]));
  await flushMicrotasks();

  const preload2C = imageInstances.find(img => img.src === expectedUrl('images/2c.jpg'));
  assert.ok(preload2C);
  assert.equal(imageInstances.find(img => img.src === expectedUrl('images/1a.jpg')), undefined);

  preload2C.triggerLoad();
  assertProductImage(1, nodes, 'images/1b.jpg');
  assertProductImage(2, nodes, 'images/2c.jpg');
});

test('reconnect sync and single event share versioning and only retry current IDs', async () => {
  const nodes = createNodes([1, 2]);
  seedState([1, 2]);

  const requestedIds = [];
  const fetchB = createDeferred();
  const fetchRetry = createDeferred();

  fetchHandler = url => {
    const ids = new URL(url, 'http://localhost').searchParams.get('ids');
    requestedIds.push(ids);
    if (ids === '1,2') return Promise.resolve(jsonResponse([], 500));
    if (ids === '1') return fetchB.promise;
    return fetchRetry.promise;
  };

  initRealtime();
  const ws = wsInstances[0];
  ws.emitOpen(); // Triggers reconnect sync for [1, 2].
  await flushMicrotasks();

  // Single event for product 1 supersedes its reconnect version while reconnect chunk is retrying.
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  fetchB.resolve(jsonResponse([{ productId: 1, image: 'images/1b.jpg' }]));
  await flushMicrotasks();

  const preload1B = imageInstances.find(img => img.src === expectedUrl('images/1b.jpg'));
  preload1B.triggerLoad();
  assertProductImage(1, nodes, 'images/1b.jpg');

  // Wait for the 100ms retry delay in syncProductImages.
  await new Promise(resolve => setTimeout(resolve, 150));

  // Retry should only request product 2, not superseded product 1.
  assert.deepEqual(requestedIds, ['1,2', '1', '2']);

  fetchRetry.resolve(jsonResponse([
    { productId: 1, image: 'images/stale-1.jpg' },
    { productId: 2, image: 'images/2-reconnect.jpg' },
  ]));
  await flushMicrotasks();

  const preload2 = imageInstances.find(img => img.src === expectedUrl('images/2-reconnect.jpg'));
  assert.ok(preload2);
  preload2.triggerLoad();

  assertProductImage(1, nodes, 'images/1b.jpg');
  assertProductImage(2, nodes, 'images/2-reconnect.jpg');
});

test('reconnect open supersedes earlier slow single event for the same product', async () => {
  const nodes = createNodes([1]);
  seedState([1]);

  const fetchSlowEvent = createDeferred();
  const fetchReconnect = createDeferred();
  let callCount = 0;

  fetchHandler = () => {
    callCount += 1;
    return callCount === 1 ? fetchSlowEvent.promise : fetchReconnect.promise;
  };

  initRealtime();
  const ws = wsInstances[0];
  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  ws.emitOpen();

  fetchReconnect.resolve(jsonResponse([{ productId: 1, image: 'images/reconnect.jpg' }]));
  await flushMicrotasks();
  imageInstances[0].triggerLoad();
  assertProductImage(1, nodes, 'images/reconnect.jpg');

  // Slow single event resolves late and must be ignored.
  fetchSlowEvent.resolve(jsonResponse([{ productId: 1, image: 'images/old-event.jpg' }]));
  await flushMicrotasks();
  assert.equal(imageInstances.length, 1);
  assertProductImage(1, nodes, 'images/reconnect.jpg');
});

test('reconnect chunk skips retry completely when single event supersedes its only ID', async () => {
  const nodes = createNodes([1]);
  seedState([1]);

  const requestedIds = [];
  const fetchB = createDeferred();

  fetchHandler = url => {
    const ids = new URL(url, 'http://localhost').searchParams.get('ids');
    requestedIds.push(ids);
    if (requestedIds.length === 1) return Promise.reject(new Error('temporary disconnect'));
    return fetchB.promise;
  };

  initRealtime();
  const ws = wsInstances[0];
  ws.emitOpen();
  await flushMicrotasks();

  ws.emitMessage({ type: 'product.image.changed', productId: 1 });
  fetchB.resolve(jsonResponse([{ productId: 1, image: 'images/1b.jpg' }]));
  await flushMicrotasks();

  assert.equal(imageInstances.length, 1);
  imageInstances[0].triggerLoad();
  assertProductImage(1, nodes, 'images/1b.jpg');

  // Wait past the retry backoff to verify no retry request is fired for the superseded reconnect chunk.
  await new Promise(resolve => setTimeout(resolve, 150));
  assert.deepEqual(requestedIds, ['1', '1']);
});
