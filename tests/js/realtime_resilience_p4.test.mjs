import assert from 'node:assert/strict';
import http from 'node:http';
import { once } from 'node:events';
import { createRequire } from 'node:module';
import { test } from 'node:test';

const require = createRequire(import.meta.url);
const WebSocket = require('../../realtime/node_modules/ws');
const { createRealtimeServer } = require('../../realtime/server.js');
const origin = 'http://localhost';
const token = 'fixture-publish-token-not-for-use-in-production';
const event = { type: 'product.image.changed', productId: 42 };

async function listen(t, options = {}) {
  const runtime = createRealtimeServer({ host: '127.0.0.1', port: 0, token, allowedOrigins: [origin], ...options });
  t.after(() => new Promise(resolve => runtime.shutdown(resolve)));
  runtime.server.listen(0, '127.0.0.1');
  await once(runtime.server, 'listening');
  return runtime.server.address().port;
}

async function open(t, port, opts = {}) {
  const ws = new WebSocket(`ws://127.0.0.1:${port}/ws`, { origin, ...opts });
  t.after(() => ws.terminate());
  await once(ws, 'open');
  return ws;
}

function publish(port, body) {
  return new Promise((resolve, reject) => {
    const req = http.request({
      host: '127.0.0.1', port, path: '/internal/publish', method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-SportZone-Token': token },
    }, res => {
      res.resume();
      res.on('end', () => resolve(res.statusCode));
    });
    req.on('error', reject);
    req.end(body);
  });
}

test('realtime publish limit counts UTF-8 bytes and returns 413', { timeout: 3000 }, async t => {
  const port = await listen(t);
  const body = JSON.stringify({ ...event, note: 'ệ'.repeat(2400) });
  const exact = body + ' '.repeat(8192 - Buffer.byteLength(body));
  assert.equal(Buffer.byteLength(exact), 8192);
  assert.equal(await publish(port, exact), 202);
  assert.equal(await publish(port, exact + ' '), 413);
  assert.equal(await publish(port, JSON.stringify(event)), 202);
});

test('heartbeat keeps a responsive socket and reclaims a stale socket', { timeout: 3000 }, async t => {
  const port = await listen(t, { maxClients: 2, heartbeatMs: 100 });
  const responsive = await open(t, port);
  const stale = await open(t, port, { autoPong: false });
  const seenPing = once(responsive, 'ping');
  const staleClosed = once(stale, 'close');
  await seenPing;
  await staleClosed;
  assert.equal(responsive.readyState, WebSocket.OPEN);
  const replacement = await open(t, port);
  const wait = once(replacement, 'message');
  assert.equal(await publish(port, JSON.stringify(event)), 202);
  assert.deepEqual(JSON.parse(String((await wait)[0])), event);
});

test('capacity rejects one excess connection and admits it after a slot frees', { timeout: 3000 }, async t => {
  const port = await listen(t, { maxClients: 1 });
  const first = await open(t, port);
  const next = new WebSocket(`ws://127.0.0.1:${port}/ws`, { origin });
  next.on('error', () => {});
  t.after(() => next.terminate());
  const status = await new Promise(resolve => next.once('unexpected-response', (_req, res) => {
    res.resume();
    resolve(res.statusCode);
  }));
  assert.equal(status, 503);
  const closed = once(first, 'close');
  first.close();
  await closed;
  assert.equal((await open(t, port)).readyState, WebSocket.OPEN);
});

test('hidden tab skips reconnect and reconciles latest visible products after resume', async t => {
  const documentEvents = {};
  const windowEvents = {};
  const timers = new Map();
  const instances = [];
  const reads = [];
  let nextTimer = 0;
  let productId = 42;
  globalThis.location = { search: '', pathname: '/user/products.html', protocol: 'http:', hostname: 'localhost' };
  globalThis.window = {};
  globalThis.document = {
    hidden: true,
    querySelectorAll: () => [{ dataset: { productId } }],
    addEventListener: (name, handler) => { documentEvents[name] = handler; },
  };
  globalThis.addEventListener = (name, handler) => { windowEvents[name] = handler; };
  globalThis.WebSocket = class {
    constructor() { this.events = {}; instances.push(this); }
    addEventListener(name, handler) { this.events[name] = handler; }
    close() { this.events.close?.(); }
  };
  t.mock.method(globalThis, 'setTimeout', fn => { timers.set(++nextTimer, fn); return nextTimer; });
  t.mock.method(globalThis, 'clearTimeout', id => timers.delete(id));
  t.mock.method(globalThis, 'fetch', async url => {
    reads.push(new URL(url, 'http://localhost/').searchParams.get('ids'));
    return { ok: true, status: 200, json: async () => ({ ok: true, data: [] }) };
  });

  const { initRealtime } = await import('../../assets/js/modules/realtime.js');
  const visibility = hidden => { document.hidden = hidden; documentEvents.visibilitychange(); };
  initRealtime();
  assert.equal(instances.length, 0);

  visibility(false);
  assert.equal(instances.length, 1);
  instances[0].events.open();
  assert.deepEqual(reads, ['42']);
  instances[0].close();
  assert.equal(timers.size, 1);

  visibility(true);
  assert.equal(timers.size, 0);
  initRealtime();
  assert.equal(instances.length, 1);

  productId = 77;
  visibility(false);
  visibility(false);
  assert.equal(instances.length, 2);
  instances[1].events.open();
  assert.deepEqual(reads, ['42', '77']);

  visibility(true);
  instances[1].close();
  assert.equal(timers.size, 0);
  visibility(false);
  assert.equal(instances.length, 3);
  windowEvents.beforeunload();
  visibility(true);
  visibility(false);
  assert.equal(instances.length, 3);
  assert.equal(timers.size, 0);
});
