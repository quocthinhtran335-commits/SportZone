import assert from 'node:assert/strict';
import { EventEmitter, once } from 'node:events';
import { createRequire } from 'node:module';
import { test } from 'node:test';

const require = createRequire(import.meta.url);
const WebSocket = require('../../realtime/node_modules/ws');
const { createRealtimeServer, readRequestBody } = require('../../realtime/server.js');
const origin = 'http://localhost';

test('request reader completes and releases buffered data after an ordinary disconnect', async () => {
  const complete = new EventEmitter();
  const body = readRequestBody(complete);
  complete.emit('data', Buffer.from('{"ok":true}'));
  complete.emit('end');
  complete.emit('close');
  assert.equal(await body, '{"ok":true}');

  const interrupted = new EventEmitter();
  const pending = readRequestBody(interrupted);
  interrupted.emit('data', Buffer.from('partial'));
  interrupted.emit('aborted');
  interrupted.emit('close');
  await assert.rejects(pending, /before body completed/);
});

test('relay applies a peer cap independently of the total and reclaims a slot', { timeout: 3000 }, async t => {
  const runtime = createRealtimeServer({
    host: '127.0.0.1', port: 0, token: 'fixture-token-not-for-production-ops-review',
    allowedOrigins: [origin], maxClients: 3, maxClientsPerPeer: 1,
  });
  t.after(() => runtime.shutdown());
  runtime.server.listen(0, '127.0.0.1');
  await once(runtime.server, 'listening');
  const url = 'ws://127.0.0.1:' + runtime.server.address().port + '/ws';
  const first = new WebSocket(url, { origin });
  t.after(() => first.terminate());
  await once(first, 'open');

  const second = new WebSocket(url, { origin });
  second.on('error', () => {});
  t.after(() => second.terminate());
  const status = await new Promise(resolve => second.once('unexpected-response', (_request, response) => {
    response.resume();
    resolve(response.statusCode);
  }));
  assert.equal(status, 503);
  const closed = once(first, 'close');
  first.close();
  await closed;

  const replacement = new WebSocket(url, { origin });
  t.after(() => replacement.terminate());
  await once(replacement, 'open');
  const shutdown = runtime.shutdown();
  assert.equal(runtime.shutdown(), shutdown);
  await shutdown;
  assert.equal(runtime.clients.size, 0);
  assert.equal(runtime.server.listening, false);
});

test('publish endpoint validates tokens in constant time without accepting empty or wrong values', { timeout: 3000 }, async t => {
  const token = 'fixture-token-0123456789abcdef0123456789abcdef';
  const runtime = createRealtimeServer({
    host: '127.0.0.1', port: 0, token, allowedOrigins: [origin],
  });
  t.after(() => runtime.shutdown());
  runtime.server.listen(0, '127.0.0.1');
  await once(runtime.server, 'listening');
  const url = 'http://127.0.0.1:' + runtime.server.address().port + '/internal/publish';
  const payload = JSON.stringify({ type: 'product.image.changed', productId: 1 });

  for (const bad of ['', 'short', 'x'.repeat(token.length)]) {
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'x-sportzone-token': bad },
      body: payload,
    });
    assert.equal(res.status, 401);
  }
  const ok = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'x-sportzone-token': token },
    body: payload,
  });
  assert.equal(ok.status, 202);
});
