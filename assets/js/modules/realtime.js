// Đồng bộ ảnh sản phẩm theo sự kiện WebSocket. Module này giữ một socket cho mỗi tab.
import { state } from './api.js';
import {
  PLACEHOLDER_IMAGE, beginImageSync, finishImageSync, isCurrentImageSync,
  normalizeProductImage, paintProductImages, productImageUrl, recordRealtimeImage,
} from './product-image-state.mjs';
import { syncProductImages, validIds } from './product-image-sync.mjs';

let socket = null;
let reconnectTimer = null;
let reconnectAttempt = 0;
let stopped = false;

export function resolveWebsocketUrl(
  loc = location,
  configured = typeof window !== 'undefined' ? window.SZ_WS_URL : undefined,
) {
  const protocol = loc.protocol === 'https:' ? 'wss:' : 'ws:';
  const host = loc.host || (loc.port ? `${loc.hostname || 'localhost'}:${loc.port}` : (loc.hostname || 'localhost'));
  if (typeof configured === 'string' && configured.trim() !== '') {
    const raw = configured.trim();
    if (/^wss?:\/\//i.test(raw)) return raw;
    if (raw.startsWith('/')) return `${protocol}//${host}${raw}`;
  }
  const hostname = (loc.hostname || 'localhost').toLowerCase();
  const isLoopback = hostname === 'localhost' || hostname === '127.0.0.1' || hostname === '::1' || hostname === '[::1]';
  if (loc.protocol === 'http:' && isLoopback) {
    return `ws://${hostname === '::1' ? '[::1]' : hostname}:8081/ws`;
  }
  return `${protocol}//${host}/ws`;
}

function websocketUrl() {
  return resolveWebsocketUrl();
}

function domProductIds() {
  const ids = new Set();
  document.querySelectorAll('[data-product-id]').forEach(node => {
    const id = Number(node.dataset.productId);
    if (Number.isSafeInteger(id) && id > 0) ids.add(id);
  });
  return [...ids];
}

function setStateImage(productId, image) {
  const update = item => {
    if (item && Number(item.productId) === productId) item.image = image;
  };
  (Array.isArray(state.products) ? state.products : []).forEach(update);
  (Array.isArray(state.cart) ? state.cart : []).forEach(update);
  if (Array.isArray(state.data?.products)) state.data.products.forEach(update);
  if (Array.isArray(state.data?.cart)) state.data.cart.forEach(update);
}

async function syncImages(ids) {
  const uniqueIds = validIds(ids);
  if (!uniqueIds.length) return;
  const requestVersions = new Map();
  uniqueIds.forEach(productId => {
    requestVersions.set(productId, beginImageSync(productId));
  });
  const preloading = new Set();
  await syncProductImages(
    uniqueIds,
    (rows, groupVersions) => {
      rows.forEach(row => {
        const productId = Number(row.productId);
        const version = groupVersions ? groupVersions.get(productId) : requestVersions.get(productId);
        if (!isCurrentImageSync(productId, version)) return;
        const preload = new Image();
        const apply = image => {
          if (!isCurrentImageSync(productId, version)) return;
          finishImageSync(productId, version);
          const findImage = list => list?.find(p => Number(p.productId) === productId)?.image;
          const oldImage = normalizeProductImage(findImage(state.products) ?? findImage(state.cart));
          const entry = recordRealtimeImage(productId, image, version, oldImage);
          setStateImage(productId, entry.image);
          paintProductImages(new Map([[productId, entry.image]]));
        };
        preload.onload = () => apply(row.image);
        preload.onerror = () => apply(PLACEHOLDER_IMAGE);
        preload.src = productImageUrl(row.image);
        preloading.add(productId);
      });
    },
    fetch,
    { versions: requestVersions, isCurrent: isCurrentImageSync },
  );
  for (const [id, version] of requestVersions) {
    if (!preloading.has(id)) finishImageSync(id, version);
  }
}

function scheduleReconnect() {
  if (stopped || document.hidden || reconnectTimer !== null) return;
  const delay = Math.min(30000, 1000 * (2 ** reconnectAttempt));
  reconnectAttempt = Math.min(reconnectAttempt + 1, 5);
  reconnectTimer = setTimeout(() => {
    reconnectTimer = null;
    connect();
  }, delay);
}

function connect() {
  if (stopped || document.hidden || socket || reconnectTimer !== null || !domProductIds().length || typeof WebSocket === 'undefined') return;
  let ws;
  try { ws = new WebSocket(websocketUrl()); } catch { scheduleReconnect(); return; }
  socket = ws;
  ws.addEventListener('open', () => {
    if (stopped || socket !== ws) return;
    reconnectAttempt = 0;
    syncImages(domProductIds());
  });
  ws.addEventListener('message', event => {
    if (stopped || socket !== ws) return;
    try {
      const message = JSON.parse(event.data);
      if (message?.type !== 'product.image.changed') return;
      const productId = Number(message.productId);
      if (Number.isSafeInteger(productId) && productId > 0) syncImages([productId]);
    } catch { /* Ignore malformed frames from the service. */ }
  });
  ws.addEventListener('error', () => { try { ws.close(); } catch { /* already closed */ } });
  ws.addEventListener('close', () => {
    if (socket !== ws) return;
    socket = null;
    scheduleReconnect();
  });
}

export function initRealtime() {
  stopped = false;
  connect();
}

function clearReconnectTimer() {
  if (reconnectTimer !== null) clearTimeout(reconnectTimer);
  reconnectTimer = null;
}

document.addEventListener?.('visibilitychange', () => {
  if (document.hidden) clearReconnectTimer();
  else connect();
});

addEventListener('beforeunload', () => {
  stopped = true;
  clearReconnectTimer();
  const ws = socket;
  socket = null;
  if (ws) ws.close();
});
