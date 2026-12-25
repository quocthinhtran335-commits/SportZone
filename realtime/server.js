'use strict';

const fs = require('fs');
const http = require('http');
const crypto = require('crypto');
const WebSocket = require('ws');
const { WebSocketServer } = WebSocket;
const DEFAULT_MAX_CLIENTS = 256;
const DEFAULT_HEARTBEAT_MS = 30000;
const DEFAULT_MAX_CLIENTS_PER_PEER = 64;
const MAX_BUFFERED_BYTES = 64 * 1024;
const SHUTDOWN_GRACE_MS = 1000;

function boundedInteger(value, fallback, min, max, name) {
  const number = value == null ? fallback : Number(value);
  if (!Number.isSafeInteger(number) || number < min || number > max) {
    throw new Error(`Invalid realtime ${name}`);
  }
  return number;
}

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
    maxClients: boundedInteger(process.env.SPORTZONE_REALTIME_MAX_CLIENTS ?? fileConfig.maxClients,
      DEFAULT_MAX_CLIENTS, 1, 10000, 'maxClients'),
    maxClientsPerPeer: boundedInteger(process.env.SPORTZONE_REALTIME_MAX_CLIENTS_PER_PEER ?? fileConfig.maxClientsPerPeer,
      DEFAULT_MAX_CLIENTS_PER_PEER, 1, 10000, 'maxClientsPerPeer'),
    heartbeatMs: boundedInteger(process.env.SPORTZONE_REALTIME_HEARTBEAT_MS ?? fileConfig.heartbeatMs,
      DEFAULT_HEARTBEAT_MS, 100, 300000, 'heartbeatMs'),
    allowedOrigins: Array.isArray(origins) ? origins : ['http://localhost', 'http://127.0.0.1'],
  };
  if (!Number.isInteger(config.port) || config.port < 1 || config.port > 65535) {
    throw new Error('Invalid realtime port');
  }
  return config;
}

function readRequestBody(request, limit = 8192) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    let bytes = 0;
    let settled = false;
    const rejectOnce = error => {
      if (settled) return;
      settled = true;
      chunks.length = 0;
      reject(error);
    };
    const disconnected = () => rejectOnce(new Error('request ended before body completed'));
    request.on('data', chunk => {
      if (settled) return;
      bytes += Buffer.byteLength(chunk);
      if (bytes > limit) {
        // Leave the socket alive long enough for the caller to return HTTP 413.
        rejectOnce(Object.assign(new Error('request too large'), { statusCode: 413 }));
        return;
      }
      chunks.push(chunk);
    });
    request.once('end', () => {
      if (settled) return;
      settled = true;
      const body = Buffer.concat(chunks, bytes).toString('utf8');
      chunks.length = 0;
      resolve(body);
    });
    request.once('aborted', disconnected);
    request.once('close', disconnected);
    request.on('error', rejectOnce);
    if (request.destroyed) disconnected();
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

  const maxClients = boundedInteger(config?.maxClients, DEFAULT_MAX_CLIENTS, 1, 10000, 'maxClients');
  const maxClientsPerPeer = boundedInteger(config?.maxClientsPerPeer, DEFAULT_MAX_CLIENTS_PER_PEER,
    1, 10000, 'maxClientsPerPeer');
  const heartbeatMs = boundedInteger(config?.heartbeatMs, DEFAULT_HEARTBEAT_MS, 100, 300000, 'heartbeatMs');
  const clients = new Set();
  const clientsByPeer = new Map();
  const sockets = new Set();
  let closing = false;
  let shutdownResult = null;

  // The relay is loopback-only. In a proxied deployment the peer is generally
  // the reverse proxy, not a browser. Never trust a forwarded address here.
  const peerKey = address => String(address || '').replace(/^::ffff:/i, '');
  const awaitingPong = new WeakSet();
  const webSocketServer = new WebSocketServer({ noServer: true, maxPayload: 4096 });

  function sameSecret(value) {
    const provided = crypto.createHash('sha256').update(String(value || '')).digest();
    const expected = crypto.createHash('sha256').update(token).digest();
    return crypto.timingSafeEqual(provided, expected);
  }

  function publish(message) {
    const payload = JSON.stringify(message);
    for (const client of clients) {
      if (client.readyState === WebSocket.OPEN) {
        if (client.bufferedAmount + Buffer.byteLength(payload) > MAX_BUFFERED_BYTES) {
          client.terminate();
          continue;
        }
        try { client.send(payload, error => { if (error) client.terminate(); }); }
        catch { client.terminate(); }
      }
    }
  }

  const server = http.createServer({
    headersTimeout: 10000, requestTimeout: 15000, connectionsCheckingInterval: 1000,
  }, async (request, response) => {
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
      if (request.aborted || response.destroyed || response.writableEnded) return;
      const status = error.statusCode || 400;
      const headers = { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' };
      if (status === 413) headers.Connection = 'close';
      response.writeHead(status, headers);
      response.end(JSON.stringify({ ok: false, error: status === 413 ? 'Request too large' : 'Invalid JSON' }));
    }
  });

  server.on('connection', socket => {
    sockets.add(socket);
    socket.once('close', () => sockets.delete(socket));
  });

  server.on('upgrade', (request, socket, head) => {
    socket.on('error', () => socket.destroy());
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

    const peer = peerKey(socket.remoteAddress);
    if (closing || clients.size >= maxClients || (clientsByPeer.get(peer) || 0) >= maxClientsPerPeer) {
      socket.end('HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n');
      return;
    }

    webSocketServer.handleUpgrade(request, socket, head, client => {
      webSocketServer.emit('connection', client, request);
    });
  });

  webSocketServer.on('connection', (client, request) => {
    const peer = peerKey(request.socket.remoteAddress);
    clients.add(client);
    clientsByPeer.set(peer, (clientsByPeer.get(peer) || 0) + 1);
    client.on('pong', () => awaitingPong.delete(client));
    client.once('close', () => {
      clients.delete(client);
      const remaining = (clientsByPeer.get(peer) || 1) - 1;
      if (remaining > 0) clientsByPeer.set(peer, remaining);
      else clientsByPeer.delete(peer);
    });
    client.on('error', () => client.terminate());
    // Browsers may receive notifications but never publish to this channel.
    client.on('message', () => client.terminate());
  });

  const heartbeat = setInterval(() => {
    for (const client of clients) {
      if (awaitingPong.has(client)) {
        client.terminate();
      } else if (client.readyState === WebSocket.OPEN) {
        awaitingPong.add(client);
        try { client.ping(undefined, false, error => { if (error) client.terminate(); }); }
        catch { client.terminate(); }
      }
    }
  }, heartbeatMs);
  heartbeat.unref();
  webSocketServer.on('close', () => clearInterval(heartbeat));

  function shutdown(callback) {
    if (!shutdownResult) {
      shutdownResult = new Promise(resolve => {
        closing = true;
        clearInterval(heartbeat);
        const force = setTimeout(() => {
          for (const client of clients) client.terminate();
          server.closeAllConnections?.();
          for (const socket of sockets) socket.destroy();
        }, SHUTDOWN_GRACE_MS);
        force.unref();
        const closeWebSockets = new Promise(done => webSocketServer.close(done));
        const closeHttp = new Promise(done => server.close(done));
        server.closeIdleConnections?.();
        for (const client of clients) {
          try { client.close(1001, 'server shutdown'); }
          catch { client.terminate(); }
        }
        Promise.all([closeWebSockets, closeHttp]).then(() => { clearTimeout(force); resolve(); });
      });
    }
    if (callback) shutdownResult.then(callback);
    return shutdownResult;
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
  readRequestBody,
  createRealtimeServer,
  normalizeOrigin,
  isLoopbackHost,
  isLoopbackRemote,
  isProxiedRequest,
};
