// Đồng bộ ảnh sản phẩm theo sự kiện WebSocket. Module này giữ một socket cho mỗi tab.
import { state } from './api.js';

const PLACEHOLDER = 'assets/icons/product-placeholder.svg';
let socket = null;
let reconnectTimer = null;
let reconnectAttempt = 0;
let stopped = false;
const imageRequestVersion = new Map();

function websocketUrl() {
  if (typeof window.SZ_WS_URL === 'string' && window.SZ_WS_URL.trim() !== '') return window.SZ_WS_URL.trim();
  const protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
  return `${protocol}//${location.hostname || 'localhost'}:8081/ws`;
}

function publicUrl(image) {
  const path = image || PLACEHOLDER;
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
  const update = item => {
    if (item && Number(item.productId) === productId) item.image = image;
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
  if (imageRequestVersion.get(productId) !== version) return;
  const normalized = typeof image === 'string' && image.trim() !== '' ? image : PLACEHOLDER;
  setStateImage(productId, normalized);
  applyDomImage(productId, normalized);
}

function loadImage(productId, image) {
  const version = (imageRequestVersion.get(productId) || 0) + 1;
  imageRequestVersion.set(productId, version);
  const url = publicUrl(image);
  const preload = new Image();
  preload.onload = () => applyImage(productId, image, version);
  preload.onerror = () => applyImage(productId, PLACEHOLDER, version);
  preload.src = url;
}

async function syncImages(ids) {
  const unique = [...new Set(ids)].filter(id => Number.isSafeInteger(id) && id > 0);
  if (!unique.length) return;
  try {
    const response = await fetch(`../api/index.php?action=product_images&ids=${encodeURIComponent(unique.join(','))}`, {
      credentials: 'same-origin',
      cache: 'no-store',
    });
    const result = await response.json();
    if (!response.ok || !result.ok) throw new Error('product image sync failed');
    const rows = Array.isArray(result.data) ? result.data : Object.values(result.data || {});
    rows.forEach(row => {
      const id = Number(row?.productId);
      if (Number.isSafeInteger(id) && id > 0) loadImage(id, row.image);
    });
  } catch (error) {
    // A missing sync request is recovered by the next reconnect. There is no polling loop.
    if (typeof console !== 'undefined' && console.debug) console.debug('SportZone realtime image sync', error);
  }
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
