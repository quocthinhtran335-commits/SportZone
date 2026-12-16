'use strict';

const fs = require('fs');
const http = require('http');
const crypto = require('crypto');
const WebSocket = require('ws');
const { WebSocketServer } = WebSocket;

function readConfig() {
  const file = process.env.SPORTZONE_REALTIME_CONFIG || `${__dirname}/config.json`;
  let fileConfig = {};
  if (fs.existsSync(file)) {
    try { fileConfig = JSON.parse(fs.readFileSync(file, 'utf8').replace(/^\uFEFF/, '')); }
    catch (error) { throw new Error(`Cannot read realtime config: ${error.message}`); }
  }
  const origins = process.env.SPORTZONE_REALTIME_ORIGINS
    ? process.env.SPORTZONE_REALTIME_ORIGINS.split(',').map(x => x.trim()).filter(Boolean)
    : fileConfig.allowedOrigins;
  return {
    host: process.env.SPORTZONE_REALTIME_HOST || fileConfig.host || '127.0.0.1',
    port: Number(process.env.SPORTZONE_REALTIME_PORT || fileConfig.port || 8081),
    token: process.env.SPORTZONE_REALTIME_TOKEN || fileConfig.token || '',
    allowedOrigins: Array.isArray(origins) ? origins : ['http://localhost', 'http://127.0.0.1'],
  };
}

const config = readConfig();
if (!Number.isInteger(config.port) || config.port < 1 || config.port > 65535) throw new Error('Invalid realtime port');
if (!config.token || config.token.length < 32) throw new Error('SPORTZONE_REALTIME_TOKEN must be at least 32 characters');

const clients = new Set();
const webSocketServer = new WebSocketServer({ noServer: true, maxPayload: 4096 });

function sameSecret(value) {
  const provided = Buffer.from(String(value || ''));
  const expected = Buffer.from(config.token);
  return provided.length === expected.length && crypto.timingSafeEqual(provided, expected);
}

function originAllowed(origin) {
  return typeof origin === 'string' && config.allowedOrigins.includes(origin);
}

function readRequestBody(request, limit = 8192) {
  return new Promise((resolve, reject) => {
    let body = '';
    request.setEncoding('utf8');
    request.on('data', chunk => {
      body += chunk;
      if (body.length > limit) {
        reject(Object.assign(new Error('request too large'), { statusCode: 413 }));
        request.destroy();
      }
    });
    request.on('end', () => resolve(body));
    request.on('error', reject);
  });
}

function publish(message) {
  const payload = JSON.stringify(message);
  for (const client of clients) {
    if (client.readyState === WebSocket.OPEN) {
      try { client.send(payload); } catch { clients.delete(client); }
    }
  }
}

const server = http.createServer(async (request, response) => {
  if (request.method !== 'POST' || request.url !== '/internal/publish') {
    response.writeHead(404, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify({ ok: false, error: 'Not found' }));
    return;
  }
  if (!sameSecret(request.headers['x-sportzone-token'])) {
    response.writeHead(401, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
    response.end(JSON.stringify({ ok: false, error: 'Unauthorized' }));
    return;
  }
  try {
    const input = JSON.parse(await readRequestBody(request));
    const productId = Number(input?.productId);
    if (input?.type !== 'product.image.changed' || !Number.isSafeInteger(productId) || productId < 1 || productId > 2147483647) {
      response.writeHead(422, { 'Content-Type': 'application/json' });
      response.end(JSON.stringify({ ok: false, error: 'Invalid event' }));
      return;
    }
    const event = { type: 'product.image.changed', productId };
    publish(event);
    response.writeHead(202, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
    response.end(JSON.stringify({ ok: true }));
  } catch (error) {
    const status = error.statusCode || 400;
    response.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
    response.end(JSON.stringify({ ok: false, error: status === 413 ? 'Request too large' : 'Invalid JSON' }));
  }
});

server.on('upgrade', (request, socket, head) => {
  let path;
  try { path = new URL(request.url, `http://${request.headers.host || 'localhost'}`).pathname; }
  catch { socket.destroy(); return; }
  if (path !== '/ws' || !originAllowed(request.headers.origin)) { socket.destroy(); return; }
  webSocketServer.handleUpgrade(request, socket, head, client => {
    webSocketServer.emit('connection', client, request);
  });
});

webSocketServer.on('connection', client => {
  clients.add(client);
  client.on('close', () => clients.delete(client));
  client.on('error', () => clients.delete(client));
});

server.listen(config.port, config.host, () => {
  console.log(`SportZone realtime listening on http://${config.host}:${config.port}/ws`);
});

function shutdown() {
  for (const client of clients) client.close(1001, 'server shutdown');
  server.close(() => process.exit(0));
}
process.on('SIGINT', shutdown);
process.on('SIGTERM', shutdown);
