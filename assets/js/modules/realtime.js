// Đồng bộ ảnh sản phẩm theo sự kiện WebSocket. Module này giữ một socket cho mỗi tab.
import { state } from './api.js';
import { PLACEHOLDER_IMAGE, normalizeProductImage, recordRealtimeImage } from './product-image-state.mjs';
import { syncProductImages, validIds } from './product-image-sync.mjs';

let socket = null;
let reconnectTimer = null;
let reconnectAttempt = 0;
let stopped = false;
const imageRequestVersion = new Map();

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

function nextImageVersion(productId) {
  const version = (imageRequestVersion.get(productId) || 0) + 1;
  imageRequestVersion.set(productId, version);
  return version;
}

function isCurrentImageVersion(productId, version) {
  return version !== undefined && imageRequestVersion.get(productId) === version;
}

function publicUrl(image) {
  const path = normalizeProductImage(image);
  const relative = /^(?:images|assets)\//.test(path) ? `../${path}` : path;
  return new URL(relative, document.baseURI).href;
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
  const normalized = normalizeProductImage(image);
  recordRealtimeImage(productId, normalized);
  const update = item => {
    if (item && Number(item.productId) === productId) item.image = normalized;
  };
  (Array.isArray(state.products) ? state.products : []).forEach(update);
  (Array.isArray(state.cart) ? state.cart : []).forEach(update);
  if (Array.isArray(state.data?.products)) state.data.products.forEach(update);
  if (Array.isArray(state.data?.cart)) state.data.cart.forEach(update);
}

function applyDomImage(productId, image) {
  const url = publicUrl(image);
  const escaped = JSON.stringify(url);
  document.querySelectorAll('[data-product-id]').forEach(node => {
    if (Number(node.dataset.productId) !== productId) return;
    if (node.tagName === 'IMG') {
      node.src = url;
      node.removeAttribute('srcset');
    } else {
      node.style.setProperty('--img', `url(${escaped})`);
    }
  });
}

function applyImage(productId, image, version) {
  if (!isCurrentImageVersion(productId, version)) return;
  const normalized = normalizeProductImage(image);
  setStateImage(productId, normalized);
  applyDomImage(productId, normalized);
}

function loadImage(productId, image, version) {
  if (!isCurrentImageVersion(productId, version)) return;
  const url = publicUrl(image);
  const preload = new Image();
  preload.onload = () => applyImage(productId, image, version);
  preload.onerror = () => applyImage(productId, PLACEHOLDER_IMAGE, version);
  preload.src = url;
}

async function syncImages(ids) {
  const uniqueIds = validIds(ids);
  if (!uniqueIds.length) return;
  const requestVersions = new Map();
  uniqueIds.forEach(productId => {
    requestVersions.set(productId, nextImageVersion(productId));
  });
  await syncProductImages(
    uniqueIds,
    (rows, groupVersions) => {
      rows.forEach(row => {
        const productId = Number(row.productId);
        const version = groupVersions ? groupVersions.get(productId) : requestVersions.get(productId);
        if (!isCurrentImageVersion(productId, version)) return;
        loadImage(productId, row.image, version);
      });
    },
    fetch,
    { versions: requestVersions, isCurrent: isCurrentImageVersion },
  );
}

function scheduleReconnect() {
  if (stopped || reconnectTimer !== null) return;
  const delay = Math.min(30000, 1000 * (2 ** reconnectAttempt));
  reconnectAttempt = Math.min(reconnectAttempt + 1, 5);
  reconnectTimer = setTimeout(() => {
    reconnectTimer = null;
    connect();
  }, delay);
}

function connect() {
  if (stopped || socket || reconnectTimer !== null || !domProductIds().length || typeof WebSocket === 'undefined') return;
  let ws;
  try { ws = new WebSocket(websocketUrl()); } catch { scheduleReconnect(); return; }
  socket = ws;
  ws.addEventListener('open', () => {
    reconnectAttempt = 0;
    syncImages(domProductIds());
  });
  ws.addEventListener('message', event => {
    try {
      const message = JSON.parse(event.data);
      if (message?.type !== 'product.image.changed') return;
      const productId = Number(message.productId);
      if (Number.isSafeInteger(productId) && productId > 0) syncImages([productId]);
    } catch { /* Ignore malformed frames from the service. */ }
  });
  ws.addEventListener('error', () => { try { ws.close(); } catch { /* already closed */ } });
  ws.addEventListener('close', () => {
    if (socket === ws) socket = null;
    scheduleReconnect();
  });
}

export function initRealtime() {
  stopped = false;
  connect();
}

addEventListener('beforeunload', () => {
  stopped = true;
  if (reconnectTimer !== null) clearTimeout(reconnectTimer);
  reconnectTimer = null;
  if (socket) socket.close();
  socket = null;
});
