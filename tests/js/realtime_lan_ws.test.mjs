import assert from 'node:assert/strict';
import http from 'node:http';
import { createRequire } from 'node:module';
import { afterEach, test } from 'node:test';

const require = createRequire(import.meta.url);
const WebSocket = require('../../realtime/node_modules/ws');
const {
  createRealtimeServer,
  normalizeOrigin,
  isLoopbackHost,
  isLoopbackRemote,
  isProxiedRequest,
} = require('../../realtime/server.js');

globalThis.location = {
  search: '',
  pathname: '/user/product.html',
  protocol: 'http:',
  hostname: 'localhost',
  host: 'localhost',
  port: '',
};
globalThis.window = {};
globalThis.addEventListener = () => {};
globalThis.document = {
  baseURI: 'http://localhost/SportZone/user/product.html',
  querySelectorAll: () => [],
};

const { resolveWebsocketUrl } = await import('../../assets/js/modules/realtime.js');

const VALID_TOKEN = 'a'.repeat(32);
const activeServers = [];

afterEach(async () => {
  while (activeServers.length) {
    const runtime = activeServers.pop();
    await new Promise(resolve => runtime.shutdown(() => resolve()));
  }
});

function httpPost(port, path, headers, body) {
  return new Promise((resolve, reject) => {
    const req = http.request(
      { host: '127.0.0.1', port, path, method: 'POST', headers },
      res => {
        let data = '';
        res.setEncoding('utf8');
        res.on('data', chunk => { data += chunk; });
        res.on('end', () => resolve({ status: res.statusCode, body: JSON.parse(data) }));
      },
    );
    req.on('error', reject);
    req.write(body);
    req.end();
  });
}

function connectWs(url, origin) {
  return new Promise((resolve, reject) => {
    const headers = origin === undefined ? {} : { Origin: origin };
    const ws = new WebSocket(url, { headers });
    ws.once('open', () => resolve(ws));
    ws.once('error', reject);
    ws.once('unexpected-response', (_req, res) => {
      reject(Object.assign(new Error(`Unexpected HTTP ${res.statusCode}`), { statusCode: res.statusCode }));
    });
  });
}

test('resolveWebsocketUrl resolves localhost, LAN, HTTPS, custom ports, and SZ_WS_URL', () => {
  assert.equal(
    resolveWebsocketUrl({ protocol: 'http:', hostname: 'localhost', host: 'localhost', port: '' }, undefined),
    'ws://localhost:8081/ws',
  );
  assert.equal(
    resolveWebsocketUrl({ protocol: 'http:', hostname: '127.0.0.1', host: '127.0.0.1', port: '' }, undefined),
    'ws://127.0.0.1:8081/ws',
  );
  assert.equal(
    resolveWebsocketUrl({ protocol: 'http:', hostname: '192.168.1.10', host: '192.168.1.10', port: '' }, undefined),
    'ws://192.168.1.10/ws',
  );
  assert.equal(
    resolveWebsocketUrl({ protocol: 'http:', hostname: '192.168.1.10', host: '192.168.1.10:8080', port: '8080' }, undefined),
    'ws://192.168.1.10:8080/ws',
  );
  assert.equal(
    resolveWebsocketUrl({ protocol: 'https:', hostname: 'shop.example.com', host: 'shop.example.com', port: '' }, undefined),
    'wss://shop.example.com/ws',
  );
  assert.equal(
    resolveWebsocketUrl({ protocol: 'https:', hostname: 'localhost', host: 'localhost:8443', port: '8443' }, undefined),
    'wss://localhost:8443/ws',
  );
  assert.equal(
    resolveWebsocketUrl({ protocol: 'http:', hostname: 'localhost', host: 'localhost', port: '' }, '/ws'),
    'ws://localhost/ws',
  );
  assert.equal(
    resolveWebsocketUrl({ protocol: 'https:', hostname: 'shop.example.com', host: 'shop.example.com:8443', port: '8443' }, '/ws'),
    'wss://shop.example.com:8443/ws',
  );
  assert.equal(
    resolveWebsocketUrl({ protocol: 'http:', hostname: '192.168.1.10', host: '192.168.1.10', port: '' }, 'ws://192.168.1.10:8081/ws'),
    'ws://192.168.1.10:8081/ws',
  );
});

test('server validates loopback host and normalizes allowedOrigins', () => {
  assert.equal(isLoopbackHost('127.0.0.1'), true);
  assert.equal(isLoopbackHost('localhost'), true);
  assert.equal(isLoopbackHost('::1'), true);
  assert.equal(isLoopbackHost('[::1]'), true);
  assert.equal(isLoopbackHost('0.0.0.0'), false);
  assert.equal(isLoopbackHost('192.168.1.10'), false);

  assert.equal(isLoopbackRemote('127.0.0.1'), true);
  assert.equal(isLoopbackRemote('::1'), true);
  assert.equal(isLoopbackRemote('::ffff:127.0.0.1'), true);
  assert.equal(isLoopbackRemote('192.168.1.50'), false);

  assert.equal(isProxiedRequest({}), false);
  assert.equal(isProxiedRequest({ 'x-forwarded-for': '192.168.1.50' }), true);
  assert.equal(isProxiedRequest({ forwarded: 'for=192.168.1.50' }), true);
  assert.equal(isProxiedRequest({ 'x-forwarded-host': '192.168.1.10' }), true);

  assert.equal(normalizeOrigin('http://192.168.1.10/'), 'http://192.168.1.10');
  assert.equal(normalizeOrigin('http://192.168.1.10:80'), 'http://192.168.1.10');
  assert.equal(normalizeOrigin('http://192.168.1.10:8080/'), 'http://192.168.1.10:8080');
  assert.equal(normalizeOrigin('https://SHOP.example.com:443'), 'https://shop.example.com');
  assert.equal(normalizeOrigin('http://192.168.1.10/SportZone'), null);
  assert.equal(normalizeOrigin('ws://192.168.1.10'), null);
  assert.equal(normalizeOrigin('not-an-origin'), null);

  assert.throws(
    () => createRealtimeServer({ host: '0.0.0.0', port: 0, token: VALID_TOKEN, allowedOrigins: ['http://localhost'] }),
    /loopback/,
  );
  assert.throws(
    () => createRealtimeServer({ host: '127.0.0.1', port: 0, token: VALID_TOKEN, allowedOrigins: ['http://192.168.1.10/SportZone'] }),
    /Invalid allowed origin/,
  );
});

test('server accepts localhost and LAN origins, rejects unlisted origins and proxied publish, and broadcasts to both PC and phone', async () => {
  const runtime = createRealtimeServer({
    host: '127.0.0.1',
    port: 0,
    token: VALID_TOKEN,
    allowedOrigins: [
      'http://localhost/',
      'http://192.168.1.10',
      'http://192.168.1.10:8080',
      'https://shop.example.com',
    ],
  });
  activeServers.push(runtime);

  await new Promise(resolve => runtime.server.listen(0, '127.0.0.1', resolve));
  const { port } = runtime.server.address();
  const wsUrl = `ws://127.0.0.1:${port}/ws`;

  // Unlisted origin or wrong path must be rejected.
  await assert.rejects(() => connectWs(wsUrl, 'http://192.168.1.99'), err => err.statusCode === 403);
  await assert.rejects(() => connectWs(wsUrl, undefined), err => err.statusCode === 403);
  await assert.rejects(() => connectWs(`ws://127.0.0.1:${port}/other`, 'http://localhost'), err => err.statusCode === 404);

  // Allowed localhost (PC) and LAN + port (phone) origins connect cleanly.
  const pcClient = await connectWs(wsUrl, 'http://localhost');
  const phoneClient = await connectWs(wsUrl, 'http://192.168.1.10:8080');
  const httpsClient = await connectWs(wsUrl, 'https://shop.example.com');

  const received = [];
  const collect = label => new Promise(resolve => {
    const client = label === 'pc' ? pcClient : label === 'phone' ? phoneClient : httpsClient;
    client.once('message', data => {
      received.push([label, JSON.parse(String(data))]);
      resolve();
    });
  });

  // Proxied /internal/publish requests (e.g. forwarded by Apache) must be rejected with 403.
  const payload = JSON.stringify({ type: 'product.image.changed', productId: 42 });
  const proxiedRes = await httpPost(
    port,
    '/internal/publish',
    {
      'Content-Type': 'application/json',
      'X-SportZone-Token': VALID_TOKEN,
      'X-Forwarded-For': '192.168.1.50',
    },
    payload,
  );
  assert.equal(proxiedRes.status, 403);

  // Direct loopback /internal/publish broadcasts to all connected clients.
  const waiters = Promise.all([collect('pc'), collect('phone'), collect('https')]);
  const publishRes = await httpPost(
    port,
    '/internal/publish',
    {
      'Content-Type': 'application/json',
      'X-SportZone-Token': VALID_TOKEN,
    },
    payload,
  );
  assert.equal(publishRes.status, 202);
  assert.equal(publishRes.body.ok, true);

  await waiters;
  assert.deepEqual(
    received.sort((a, b) => a[0].localeCompare(b[0])),
    [
      ['https', { type: 'product.image.changed', productId: 42 }],
      ['pc', { type: 'product.image.changed', productId: 42 }],
      ['phone', { type: 'product.image.changed', productId: 42 }],
    ],
  );

  // Shutdown closes connected clients with code 1001.
  const closeCodes = await Promise.all([
    new Promise(resolve => pcClient.once('close', code => resolve(code))),
    new Promise(resolve => phoneClient.once('close', code => resolve(code))),
    new Promise(resolve => httpsClient.once('close', code => resolve(code))),
    new Promise(resolve => runtime.shutdown(() => resolve(null))),
  ]);
  activeServers.pop();
  assert.deepEqual(closeCodes.slice(0, 3), [1001, 1001, 1001]);
});
