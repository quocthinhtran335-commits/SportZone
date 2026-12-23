// Giỏ hàng, kiểm tra dòng hàng, tính tiền và mã giảm giá.
import { state, $, esc, money, product, title, empty, fixMedia, mutate, notify, refresh } from './api.js';
import { url, image } from './products.js';

let checkoutHooks = {
  render: () => '',
  rememberDraft: () => {},
};

export function setCheckoutHooks(hooks) {
  checkoutHooks = { ...checkoutHooks, ...hooks };
}

export function cartLineIssue(item) {
  if (item.canBuy === true) return '';
  const limit = Math.min(10, Number(item.stock));
  if (item.purchaseIssue === 'UNAVAILABLE' || item.active === false) return 'Sản phẩm không còn bán. Hãy xóa khỏi giỏ hàng.';
  if (item.purchaseIssue === 'OUT_OF_STOCK' || limit <= 0) return 'Size này đã hết hàng. Hãy xóa khỏi giỏ hàng.';
  if (item.purchaseIssue === 'QUANTITY' || item.qty > limit || item.qty < 1) {
    if (limit >= 1 && item.qty > limit) return `Chỉ còn ${limit} sản phẩm. Bấm − để giảm xuống ${limit}.`;
    return 'Số lượng không hợp lệ. Hãy sửa hoặc xóa dòng này.';
  }
  return item.canBuy === false ? 'Dòng này không mua được. Hãy kiểm tra lại giỏ hàng.' : '';
}

const cartUnits = () => state.cart.reduce((sum, item) => sum + Number(item.qty), 0);
export function cartLimitIssue() {
  const cap = state.data.cartLimit;
  return cap && (state.cart.length > cap.lines || cartUnits() > cap.units)
    ? `Giỏ hàng tối đa ${cap.lines} loại biến thể và ${cap.units} sản phẩm. Hãy giảm số lượng hoặc tách đơn.` : '';
}

export const cartHasBlockers = () => Boolean(cartLimitIssue()) || state.cart.some(item => cartLineIssue(item));

export const totals = () => state.data.totals;

export function updateCartCount() {
  const count = state.cart.reduce((s, x) => s + Number(x.qty || 0), 0);
  document.querySelectorAll('[data-count]').forEach(n => { n.textContent = count; });
}

export function summary(isCheckout = false) {
  const t = totals();
  const checkoutLink = cartHasBlockers()
    ? `<p class="notice" role="status">${esc(cartLimitIssue() || 'Hãy sửa hoặc xóa các dòng không mua được trước khi đặt hàng.')}</p><button type="button" class="btn lime" disabled>Tiến hành đặt hàng</button>`
    : '<a class="btn lime" href="checkout.html">Tiến hành đặt hàng<i class="arr" aria-hidden="true"></i></a>';
  const items = isCheckout ? `<div class="summary-items"><h3>Sản phẩm sẽ mua</h3>${state.cart.map(x => `<div class="summary-item"><strong>${esc(x.name)}</strong><span>Size ${esc(x.size)} · SL ${x.qty} · Đơn giá ${money(x.price)}</span></div>`).join('')}</div>` : '';
  return `<aside class="summary"><h2>Tóm tắt đơn hàng</h2>${items}<div class="sumline"><span>Tạm tính</span><span>${money(t.sub)}</span></div><div class="sumline"><span>Giảm giá ${state.coupon ? `(${esc(state.coupon)})` : ''}</span><span>−${money(t.discount)}</span></div><div class="sumline"><span>Vận chuyển</span><span>${t.shipping ? money(t.shipping) : 'Miễn phí'}</span></div><form id="coupon-form" class="coupon"><input name="code" placeholder="Mã giảm giá" aria-label="Mã giảm giá" value="${esc(state.coupon)}"><button class="btn small">Áp dụng</button></form><small>Mỗi đơn sử dụng một mã theo điều kiện áp dụng.</small>${state.coupon ? '<button type="button" class="link" data-action="remove-coupon">Bỏ mã giảm giá</button>' : ''}<div class="sumline total"><span>Tổng cộng</span><span>${money(t.total)}</span></div>${isCheckout ? '' : checkoutLink + '<a class="btn light" href="products.html">Tiếp tục mua sắm</a>'}<p style="margin-top:15px;font-size:12px">Giá và số lượng được kiểm tra tại lúc xác nhận đơn.</p></aside>`;
}

export function updateSummary() {
  if ($('.summary')) $('.summary').outerHTML = summary(state.page === 'checkout.html');
  if (state.page === 'checkout.html') {
    const form = $('#checkout-form');
    if (form) {
      const nextFingerprint = state.data.cartFingerprint || '';
      const nextTotal = state.data.totals?.total ?? '';
      const previousTotal = form.dataset.checkoutTotal;
      const fingerprint = form.elements.expectedCartFingerprint;
      const total = form.elements.expectedTotal;
      if (fingerprint) fingerprint.value = nextFingerprint;
      if (total) total.value = nextTotal;
      form.dataset.checkoutFingerprint = nextFingerprint;
      form.dataset.checkoutTotal = String(nextTotal);
      const confirmation = form.querySelector('[data-checkout-confirm]');
      if (confirmation) confirmation.checked = false;
      const methodNotice = typeof window.syncCheckoutPaymentMethods === 'function'
        ? window.syncCheckoutPaymentMethods(form, nextTotal, previousTotal) : '';
      const formError = $('#form-error');
      if (formError) formError.textContent = methodNotice || '';
    }
  }
}

function cartLineLimit(item) {
  return item.active === false ? 0 : Math.max(0, Math.min(10, Number(item.stock) || 0));
}

export function cartPage() {
  const cap = state.data.cartLimit;
  const atCapacity = cap && (cartUnits() >= cap.units || state.cart.length > cap.lines);
  return title('Giỏ hàng của bạn', state.cart.length ? 'Một bước gần hơn đến buổi tập tiếp theo.' : '') +
    (state.cart.length
      ? `<div class="shopping"><div class="cart-items">${state.cart.map(x => {
          const p = product(x.id) || { id: x.id, productId: x.productId, name: x.name, image: x.image || 'assets/icons/product-placeholder.svg' };
          const variantId = esc(x.variantId);
          const itemLabel = `${esc(p.name)} size ${esc(x.size)}`;
          const limit = cartLineLimit(x);
          const needsReduction = limit > 0 && x.qty > limit;
          const note = cartLineIssue(x);
          return `<article class="cart-row" data-variant-id="${variantId}"><div class="cart-photo" data-product-id="${esc(p.productId || x.productId || '')}">${image(p)}</div><div><h3><a href="${url(p)}">${esc(p.name)}</a></h3><small>Size / quy cách: ${esc(x.size)}</small>${note ? `<p class="muted">${note}</p>` : ''}<div><div class="quantity"><button type="button" data-action="qty" data-variant-id="${variantId}" data-delta="-1" aria-label="Giảm số lượng ${itemLabel}${needsReduction ? ` xuống ${limit}` : ''}" ${x.qty <= 1 || limit === 0 ? 'disabled' : ''}>−</button><span>${x.qty}</span><button type="button" data-action="qty" data-variant-id="${variantId}" data-delta="1" aria-label="Tăng số lượng ${itemLabel}" ${x.qty >= limit || atCapacity ? 'disabled' : ''}>+</button></div><button type="button" class="remove" data-action="remove" data-variant-id="${variantId}" aria-label="Xóa ${itemLabel}">Xóa</button></div></div><strong class="price">${money(x.price * x.qty)}</strong></article>`;
        }).join('')}</div>${summary()}</div>`
      : empty('Giỏ hàng đang trống', 'Khám phá những trang bị mới cho môn thể thao bạn yêu thích.', 'products.html', 'Khám phá sản phẩm'));
}

function resolveCartTarget(b) {
  const raw = b?.dataset?.variantId;
  const variantId = typeof raw === 'string' && raw.trim() !== '' ? Number(raw) : NaN;
  if (!Number.isInteger(variantId) || variantId <= 0) return { variantId: null, item: null };
  const item = state.cart.find(x => Number(x.variantId) === variantId) || null;
  return { variantId, item };
}

function readDisplayedQty(b, item) {
  const row = b?.closest?.('.cart-row');
  const raw = row?.querySelector?.('.quantity span')?.textContent?.trim();
  if (raw !== undefined && raw !== '') {
    const qty = Number(raw);
    if (Number.isInteger(qty) && qty >= 1) return qty;
  }
  return Number(item.qty);
}

function cartSnapshot(items = state.cart) {
  return JSON.stringify((items || []).map(x => [Number(x.variantId), Number(x.qty), Number(x.price)]));
}

async function reloadCartWithNotice(message) {
  try {
    await refresh(true);
  } catch {
    message += ' Không tải được giỏ hàng mới. Vui lòng tải lại trang.';
  }
  notify(message);
}

async function updateCartLine(b, nextQtyFor) {
  const { variantId, item } = resolveCartTarget(b);
  if (!variantId || !item) {
    await reloadCartWithNotice('Sản phẩm này không còn trong giỏ hàng. Giỏ hàng đã được tải lại.');
    return;
  }
  const expectedQty = readDisplayedQty(b, item);
  const qty = nextQtyFor(expectedQty, item);
  if (!Number.isInteger(qty) || qty < 0) return;
  try {
    const result = await mutate('cart', { variantId, qty, mode: 'set', expectedQty });
    if (state.data === result && state.data.warning) notify(state.data.warning);
  } catch (err) {
    if (err.status === 409 || err.code === 'CART_CHANGED') {
      await reloadCartWithNotice(err.message);
      return;
    }
    throw err;
  }
}

function syncCouponView() {
  updateCartCount();
  if (state.page === 'cart.html' && $('#main')) {
    $('#main').innerHTML = fixMedia(cartPage());
    return;
  }
  if (state.page === 'checkout.html') {
    const main = $('#main'), form = $('#checkout-form');
    if (main && (!state.cart.length || cartHasBlockers() || !form)) {
      if (form && cartHasBlockers()) checkoutHooks.rememberDraft(Object.fromEntries(new FormData(form)));
      main.innerHTML = fixMedia(checkoutHooks.render());
      return;
    }
    updateSummary();
    return;
  }
  updateSummary();
}

async function applyCouponCode(code, successMessage) {
  const prevCart = cartSnapshot();
  const result = await mutate('coupon', { code }, false);
  if (state.data !== result) return;
  const itemsChanged = cartSnapshot() !== prevCart;
  syncCouponView();
  if (state.page === 'checkout.html' && cartHasBlockers()) return;
  if (itemsChanged) {
    notify(state.page === 'checkout.html'
      ? 'Giỏ hàng và mã giảm giá đã thay đổi. Vui lòng kiểm tra lại sản phẩm và tích xác nhận.'
      : 'Giỏ hàng đã thay đổi — danh sách và tổng tiền đã được cập nhật.');
    return;
  }
  if (successMessage) notify(successMessage);
}

// Xử lý nhấp: đổi số lượng, xóa dòng và bỏ mã giảm giá (chạy trong khối khóa state.busy).
export const cartClickHandlers = {
  async qty(b) {
    const delta = Number(b?.dataset?.delta);
    if (delta !== 1 && delta !== -1) return;
    await updateCartLine(b, (expectedQty, item) => {
      const limit = cartLineLimit(item);
      if (limit === 0) return -1;
      if (delta === 1) return expectedQty < limit ? expectedQty + 1 : -1;
      return expectedQty > 1 ? Math.min(limit, expectedQty - 1) : -1;
    });
  },
  async remove(b) {
    await updateCartLine(b, () => 0);
  },
  async 'remove-coupon'() {
    await applyCouponCode('', 'Đã bỏ mã giảm giá');
  },
};

// Xử lý gửi form: thêm vào giỏ ở trang chi tiết và áp mã giảm giá.
export const cartFormHandlers = {
  async 'add-form'(data, { f, button }) {
    const variants = product(state.params.get('id'))?.variants ?? [];
    const selectedId = f?.querySelector('input[name="size"]:checked')?.dataset?.variantId;
    const v = selectedId === undefined
      ? variants.find(x => x.size === data.size)
      : variants.find(x => String(x.variantId) === selectedId && x.size === data.size);
    if (!v) throw Error('Chọn size hợp lệ.');
    const result = await mutate('cart', { variantId: v.variantId, qty: +data.qty, mode: 'add' }, false);
    if (button?.value === 'buy') location.href = 'cart.html';
    else if (state.data === result) { updateCartCount(); notify('Đã thêm vào giỏ hàng'); }
  },
  async 'coupon-form'(data) {
    const code = data.code.trim().toUpperCase();
    await applyCouponCode(code, code ? 'Đã cập nhật mã giảm giá' : 'Đã bỏ mã giảm giá');
  },
};
