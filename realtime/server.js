'use strict';

const fs = require('fs');
const http = require('http');
const crypto = require('crypto');
const WebSocket = require('ws');
const { WebSocketServer } = WebSocket;

function isLoopbackHost(host) {
  if (typeof host !== 'string') return false;
  const cleaned = host.trim().replace(/^\[|\]$/g, '').toLowerCase();
  return cleaned === '127.0.0.1' || cleaned === 'localhost' || cleaned === '::1';
}

function isLoopbackRemote(address) {
  if (typeof address !== 'string') return false;
  const cleaned = address.trim().toLowerCase();
  return cleaned === '127.0.0.1' || cleaned === '::1' || cleaned === '::ffff:127.0.0.1';
}

function isProxiedRequest(headers) {
  if (!headers || typeof headers !== 'object') return false;
  return Boolean(headers['x-forwarded-for'] || headers.forwarded || headers['x-forwarded-host']);
}

function normalizeOrigin(value) {
  if (typeof value !== 'string') return null;
  const trimmed = value.trim();
  if (!trimmed) return null;
  try {
    const parsed = new URL(trimmed);
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null;
    if (parsed.username || parsed.password) return null;
    if (parsed.pathname !== '/' || parsed.search || parsed.hash) return null;
    return parsed.origin;
  } catch {
    return null;
  }
}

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
  const config = {
    host: process.env.SPORTZONE_REALTIME_HOST || fileConfig.host || '127.0.0.1',
    port: Number(process.env.SPORTZONE_REALTIME_PORT || fileConfig.port || 8081),
    token: process.env.SPORTZONE_REALTIME_TOKEN || fileConfig.token || '',
    allowedOrigins: Array.isArray(origins) ? origins : ['http://localhost', 'http://127.0.0.1'],
  };
  if (!Number.isInteger(config.port) || config.port < 1 || config.port > 65535) {
    throw new Error('Invalid realtime port');
  }
  return config;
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

function createRealtimeServer(config) {
  const port = Number(config?.port);
  if (!Number.isInteger(port) || port < 0 || port > 65535) {
    throw new Error('Invalid realtime port');
  }
  const token = typeof config?.token === 'string' ? config.token : '';
  if (!token || token.length < 32) {
    throw new Error('SPORTZONE_REALTIME_TOKEN must be at least 32 characters');
  }
  const host = typeof config?.host === 'string' && config.host.trim() ? config.host.trim() : '127.0.0.1';
  if (!isLoopbackHost(host)) {
    throw new Error('SPORTZONE_REALTIME_HOST must be a loopback address (127.0.0.1, localhost, or ::1)');
  }

  const rawOrigins = Array.isArray(config?.allowedOrigins) ? config.allowedOrigins : [];
  const allowedOrigins = new Set();
  for (const entry of rawOrigins) {
    const normalized = normalizeOrigin(entry);
    if (!normalized) throw new Error(`Invalid allowed origin: ${entry}`);
    allowedOrigins.add(normalized);
  }

  const clients = new Set();
  const webSocketServer = new WebSocketServer({ noServer: true, maxPayload: 4096 });

  function sameSecret(value) {
    const provided = Buffer.from(String(value || ''));
    const expected = Buffer.from(token);
    return provided.length === expected.length && crypto.timingSafeEqual(provided, expected);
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
    if (!isLoopbackRemote(request.socket.remoteAddress) || isProxiedRequest(request.headers)) {
      response.writeHead(403, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
      response.end(JSON.stringify({ ok: false, error: 'Forbidden' }));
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
      publish({ type: 'product.image.changed', productId });
      response.writeHead(202, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
      response.end(JSON.stringify({ ok: true }));
    } catch (error) {
      const status = error.statusCode || 400;
      response.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
      response.end(JSON.stringify({ ok: false, error: status === 413 ? 'Request too large' : 'Invalid JSON' }));
    }
  });

  server.on('upgrade', (request, socket, head) => {
    let pathname;
    try { pathname = new URL(request.url, `http://${request.headers.host || 'localhost'}`).pathname; }
    catch { socket.destroy(); return; }

    if (pathname !== '/ws') {
      socket.end('HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n');
      return;
    }

    const normalizedOrigin = normalizeOrigin(request.headers.origin);
    if (!normalizedOrigin || !allowedOrigins.has(normalizedOrigin)) {
      socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n');
      return;
    }

    webSocketServer.handleUpgrade(request, socket, head, client => {
      webSocketServer.emit('connection', client, request);
    });
  });

  webSocketServer.on('connection', client => {
    clients.add(client);
    client.on('close', () => clients.delete(client));
    client.on('error', () => clients.delete(client));
  });

  function shutdown(callback) {
    for (const client of clients) client.close(1001, 'server shutdown');
    webSocketServer.close();
    server.close(callback);
  }

  return { server, webSocketServer, clients, allowedOrigins, host, port, shutdown };
}

if (require.main === module) {
  const config = readConfig();
  const runtime = createRealtimeServer(config);
  runtime.server.listen(runtime.port, runtime.host, () => {
    console.log(`SportZone realtime listening on http://${runtime.host}:${runtime.port}/ws`);
  });
  const onSignal = () => runtime.shutdown(() => process.exit(0));
  process.on('SIGINT', onSignal);
  process.on('SIGTERM', onSignal);
}

module.exports = {
  readConfig,
  createRealtimeServer,
  normalizeOrigin,
  isLoopbackHost,
  isLoopbackRemote,
  isProxiedRequest,
};
