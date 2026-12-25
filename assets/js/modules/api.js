// Trạng thái dùng chung, hàm gọi API (fetch) và các tiện ích DOM/format cho Frontend.
import {
  beginStateRequest,
  completeStateRequest,
  paintProductImages,
  productImageCssValue,
  productImageUrl,
  reconcileStateImages,
  registerStateRequest,
  settleStateRequest,
  stateRequestGeneration,
} from './product-image-state.mjs';

export { productImageUrl };

const stateRequestSeq = new WeakMap();
const stateActions = new Set(['state', 'login', 'logout', 'profile', 'cart', 'coupon', 'order', 'review', 'contact', 'wishlist']);
let latestAcceptedStateRequest = 0;
let latestAcceptedStateGeneration = stateRequestGeneration();

export function makeKey() {
  return Array.from(crypto.getRandomValues(new Uint8Array(24)), x => x.toString(16).padStart(2, '0')).join('');
}

export const normalizePage = raw => {
  const name = (raw || 'index.html').toLowerCase();
  return name.endsWith('.php') ? name.slice(0, -4) + '.html' : name;
};

export const state = {
  categories: [],
  products: [],
  data: {
    user: null, categories: [], cart: [], orders: [], reviews: [],
    bank: { enabled: false }, totals: { sub: 0, discount: 0, shipping: 0, total: 0 },
  },
  csrf: '',
  cart: [],
  coupon: '',
  busy: false,
  checkoutKey: makeKey(),
  params: new URLSearchParams(location.search),
  page: normalizePage(location.pathname.split('/').pop() || 'index.html'),
};

let renderHook = () => {};
let offersHook = () => {};
export function setRenderHook(fn, syncOffers = () => {}) {
  renderHook = fn;
  offersHook = syncOffers;
}

export const checkoutDraftKey = 'sportzone.checkout-draft';
export function clearCheckoutDraft() {
  try { sessionStorage.removeItem(checkoutDraftKey); } catch { /* Storage may be unavailable. */ }
}

export function safePaymentUrl(value) {
  if (typeof value !== 'string' || !/^https?:\/\//i.test(value)) return '';
  try {
    const url = new URL(value);
    return ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password ? url.href : '';
  } catch { return ''; }
}

export const $ = s => document.querySelector(s);
export const esc = (s = '') => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
export const money = n => new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND' }).format(n);
export const read = (key, fallback) => state.data[key] ?? fallback;
export const user = () => state.data.user;
export const product = id => state.products.find(p => p.id === id);
export const M = u => /^(images|assets)\//.test(u || '') ? '../' + u : u;
export const bgVar = p => '--img:' + esc(productImageCssValue(p?.image));
export const currentPath = () => state.page + location.search;

export const icons = {
  search: '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/>',
  user: '<circle cx="12" cy="8" r="4"/><path d="M4 22v-3a8 8 0 0 1 16 0v3"/>',
  bag: '<path d="M5 7h14l2 15H3L5 7Z"/><path d="M8 8V5a4 4 0 0 1 8 0v3"/>',
  truck: '<path d="M1 5h13v12H1zM14 9h5l4 5v3h-9"/><circle cx="5" cy="19" r="2"/><circle cx="18" cy="19" r="2"/>',
  box: '<path d="m3 6 9-4 9 4v12l-9 4-9-4V6Zm0 0 9 5 9-5M12 11v11M7 4l10 5"/>',
  shield: '<path d="M12 2 3 6v6c0 6 9 10 9 10s9-4 9-10V6l-9-4Z"/><path d="m7 12 3 3 7-7"/>',
  menu: '<path d="M3 6h18M3 12h18M3 18h18"/>',
};
export const icon = name => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">${icons[name] || ''}</svg>`;
export const brand = () => `<a href="index.html" class="brand" aria-label="SportZone — Trang chủ"><b class="brand-mark"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14.5 2-10 13h6.5l-2 7 10-13h-6.5Z"/></svg></b><span class="brand-text">SPORT<span>ZONE</span></span></a>`;
export const title = (h, p = '') => `<div class="crumb"><a href="index.html">Trang chủ</a> / ${esc(h)}</div><div class="page-title"><h1>${esc(h)}</h1>${p ? `<p>${esc(p)}</p>` : ''}</div>`;
export const empty = (h, p, href, text) => `<div class="empty"><h2>${h}</h2><p>${p}</p><a class="btn" href="${href}">${text}</a></div>`;
export const field = (label, name, type = 'text', value = '', extra = '') => `<label class="field">${label}<input name="${name}" type="${type}" value="${esc(value)}" ${extra} required></label>`;
export const fixMedia = h => h.replaceAll('src="assets/', 'src="../assets/').replaceAll('src="images/', 'src="../images/').replaceAll("this.src='assets/", "this.src='../assets/");

export function fit(img) {
  const box = img.closest('.photo,.detail-photo');
  if (!box || !img.naturalWidth) return;
  const r = img.naturalWidth / img.naturalHeight;
  if (Math.abs(r - 1) > 0.12) {
    box.classList.add('letterbox');
    box.classList.toggle('tall', r < 1);
  }
}

export function notify(s) {
  const t = $('#toast');
  if (!t) return;
  t.textContent = s;
  t.classList.remove('hidden');
  clearTimeout(window.toastTimer);
  window.toastTimer = setTimeout(() => t.classList.add('hidden'), 3500);
}

export async function request(action, data, { signal } = {}) {
  const requestSeq = beginStateRequest();
  const tracksState = stateActions.has(action);
  if (tracksState) registerStateRequest(requestSeq);
  let succeeded = false;
  try {
    const response = await fetch(
      '../api/index.php?action=' + encodeURIComponent(action),
      data === undefined
        ? { credentials: 'same-origin', cache: 'no-store', signal }
        : { method: 'POST', credentials: 'same-origin', signal, headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf }, body: JSON.stringify(data) },
    );
    let result;
    try { result = await response.json(); }
    catch { if (signal?.aborted) throw signal.reason; throw Error('PHP chưa hoạt động. Hãy mở web qua http://localhost/SportZone/ bằng Apache của XAMPP.'); }
    if (signal?.aborted) throw signal.reason;
    if (!response.ok || !result.ok) {
      const err = Error(result.error || 'Không kết nối được máy chủ.');
      err.code = result.code || '';
      err.status = response.status;
      if (err.code === 'SESSION_REPLACED') {
        clearCheckoutDraft();
        notify(err.message);
        setTimeout(() => { location.href = 'login.html?kicked=1'; }, 1400);
      }
      throw err;
    }
    if (result.data && typeof result.data === 'object') stateRequestSeq.set(result.data, requestSeq);
    succeeded = true;
    return result.data;
  } finally {
    if (tracksState) {
      if (succeeded) settleStateRequest(requestSeq);
      else completeStateRequest(requestSeq);
    }
  }
}

export function acceptState(data, requestSeq = stateRequestSeq.get(data)) {
  const effectiveSeq = typeof requestSeq === 'number' && Number.isFinite(requestSeq)
    ? requestSeq
    : beginStateRequest();
  const generation = stateRequestGeneration();
  if (generation !== latestAcceptedStateGeneration) {
    latestAcceptedStateGeneration = generation;
    latestAcceptedStateRequest = 0;
  }
  if (effectiveSeq < latestAcceptedStateRequest) {
    completeStateRequest(effectiveSeq);
    return false;
  }
  try {
    const changedImages = reconcileStateImages(data, effectiveSeq, state.data);
    state.data = data;
    state.csrf = data.csrf;
    state.categories = Array.isArray(data.categories) ? data.categories : [];
    state.products = data.products;
    state.cart = data.cart;
    state.coupon = data.coupon;
    window.stateData = data;
    paintProductImages(changedImages);
    offersHook();
    if (stateRequestSeq.has(data)) latestAcceptedStateRequest = effectiveSeq;
    return true;
  } finally {
    completeStateRequest(effectiveSeq);
  }
}

export async function refresh(rerender = false) {
  const accepted = acceptState(await request('state'));
  if (rerender && accepted) renderHook();
  return accepted;
}

export async function mutate(action, data, rerender = true) {
  const result = await request(action, data);
  const accepted = acceptState(result);
  if (rerender && accepted) renderHook();
  return result;
}
