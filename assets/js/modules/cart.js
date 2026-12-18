// Giỏ hàng, tính tiền, mã giảm giá, thanh toán, lịch sử đơn hàng và theo dõi vận chuyển.
import { state, $, esc, money, user, product, title, empty, field, fixMedia, mutate, notify, refresh } from './api.js';
import { url, image } from './products.js';
import { accountMenu, requireLogin } from './auth.js';
import { cartHasBlockers, cartLineIssue, readCheckoutDraft, rememberCheckoutDraft } from './checkout.js';

export const totals = () => state.data.totals;

export function updateCartCount() {
  const count = state.cart.reduce((s, x) => s + Number(x.qty || 0), 0);
  document.querySelectorAll('[data-count]').forEach(n => { n.textContent = count; });
}

export function summary(isCheckout = false) {
  const t = totals();
  const checkoutLink = cartHasBlockers()
    ? '<p class="notice" role="status">Hãy sửa hoặc xóa các dòng không mua được trước khi đặt hàng.</p><button type="button" class="btn lime" disabled>Tiến hành đặt hàng</button>'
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
      const fingerprint = form.elements.expectedCartFingerprint;
      const total = form.elements.expectedTotal;
      if (fingerprint) fingerprint.value = nextFingerprint;
      if (total) total.value = nextTotal;
      form.dataset.checkoutFingerprint = nextFingerprint;
      form.dataset.checkoutTotal = String(nextTotal);
      const confirmation = form.querySelector('[data-checkout-confirm]');
      if (confirmation) confirmation.checked = false;
      const formError = $('#form-error');
      if (formError) formError.textContent = '';
    }
  }
}

function cartLineLimit(item) {
  return item.active === false ? 0 : Math.max(0, Math.min(10, Number(item.stock) || 0));
}

export function cartPage() {
  return title('Giỏ hàng của bạn', state.cart.length ? 'Một bước gần hơn đến buổi tập tiếp theo.' : '') +
    (state.cart.length
      ? `<div class="shopping"><div class="cart-items">${state.cart.map(x => {
          const p = product(x.id) || { id: x.id, productId: x.productId, name: x.name, image: 'assets/icons/product-placeholder.svg' };
          const variantId = esc(x.variantId);
          const itemLabel = `${esc(p.name)} size ${esc(x.size)}`;
          const limit = cartLineLimit(x);
          const needsReduction = limit > 0 && x.qty > limit;
          const note = cartLineIssue(x);
          return `<article class="cart-row" data-variant-id="${variantId}"><div class="cart-photo" data-product-id="${esc(p.productId || x.productId || '')}">${image(p)}</div><div><h3><a href="${url(p)}">${esc(p.name)}</a></h3><small>Size / quy cách: ${esc(x.size)}</small>${note ? `<p class="muted">${note}</p>` : ''}<div><div class="quantity"><button type="button" data-action="qty" data-variant-id="${variantId}" data-delta="-1" aria-label="Giảm số lượng ${itemLabel}${needsReduction ? ` xuống ${limit}` : ''}" ${x.qty <= 1 || limit === 0 ? 'disabled' : ''}>−</button><span>${x.qty}</span><button type="button" data-action="qty" data-variant-id="${variantId}" data-delta="1" aria-label="Tăng số lượng ${itemLabel}" ${x.qty >= limit ? 'disabled' : ''}>+</button></div><button type="button" class="remove" data-action="remove" data-variant-id="${variantId}" aria-label="Xóa ${itemLabel}">Xóa</button></div></div><strong class="price">${money(x.price * x.qty)}</strong></article>`;
        }).join('')}</div>${summary()}</div>`
      : empty('Giỏ hàng đang trống', 'Khám phá những trang bị mới cho môn thể thao bạn yêu thích.', 'products.html', 'Khám phá sản phẩm'));
}

export function checkout() {
  if (!state.cart.length) return title('Thanh toán') + empty('Chưa có sản phẩm', 'Thêm sản phẩm vào giỏ trước khi đặt hàng.', 'products.html', 'Mua sắm');
  if (cartHasBlockers()) {
    const needsEdit = state.cart.map(x => [x, cartLineIssue(x)]).filter(([, issue]) => issue);
    return title('Thanh toán') + `<section class="panel" aria-labelledby="checkout-blocked">
      <h2 id="checkout-blocked">Cần sửa giỏ hàng trước khi đặt</h2>
      <p>Những dòng sau vẫn còn trong giỏ. Hãy sửa hoặc xóa trước khi xác nhận đơn.</p>
      <ul>${needsEdit.map(([x, issue]) => `<li><strong>${esc(x.name)} · Size ${esc(x.size)}</strong>: ${esc(issue)}</li>`).join('')}</ul>
      <a class="btn lime" href="cart.html">Sửa giỏ hàng</a>
    </section>`;
  }
  if (!user()) return title('Thanh toán') + requireLogin();
  const u = user();
  const draft = readCheckoutDraft();
  const paymentMethods = typeof window.checkoutPaymentMethods === 'function' ? window.checkoutPaymentMethods() : '';
  const t = totals();
  const fingerprint = state.data.cartFingerprint || '';
  return title('Hoàn tất đơn hàng', 'Giỏ hàng → Thông tin giao hàng → Xác nhận') +
    `<div class="shopping"><form class="panel" id="checkout-form" data-checkout-fingerprint="${esc(fingerprint)}" data-checkout-total="${esc(t.total)}"><h2>Thông tin nhận hàng</h2><div class="two">${field('Họ và tên người nhận', 'name', 'text', draft?.name ?? u.name, 'maxlength="80"')}${field('Số điện thoại', 'phone', 'tel', draft?.phone ?? (u.phone || ''), 'pattern="[0-9]{9,11}"')}</div>${field('Địa chỉ đầy đủ (số nhà, phường/xã, tỉnh/thành)', 'address', 'text', draft?.address ?? (u.address || ''), 'minlength="10" maxlength="250"')}<label class="field">Ghi chú (không bắt buộc)<textarea name="note" maxlength="300" placeholder="Lưu ý cho người giao hàng">${esc(draft?.note || '')}</textarea></label>${paymentMethods}<input type="hidden" name="expectedCartFingerprint" value="${esc(fingerprint)}"><input type="hidden" name="expectedTotal" value="${esc(t.total)}"><label style="font-size:12px"><input type="checkbox" data-checkout-confirm required> Tôi xác nhận thông tin đặt hàng chính xác.</label><div id="form-error" class="error" role="alert"></div><button class="btn lime" style="width:100%;margin-top:20px"><span id="checkout-submit-label">Xác nhận đặt hàng</span><i class="arr" aria-hidden="true"></i></button></form>${summary(true)}</div>`;
}

const statuses = ['Chờ xác nhận', 'Đang chuẩn bị', 'Đang giao hàng', 'Đã giao hàng'];
const returnReasons = [
  ['DEFECT', 'Hàng lỗi / hư hỏng'],
  ['NOT_AS_DESCRIBED', 'Không giống mô tả'],
  ['WRONG_SIZE', 'Sai kích thước / không vừa'],
  ['CHANGED_MIND', 'Đổi ý, không còn nhu cầu'],
  ['OTHER', 'Lý do khác'],
];
const paymentLabels = { cod: 'COD', bank: 'Chuyển khoản', vietqr: 'VietQR', vnpay: 'VNPAY-QR' };
const returnText = {
  REQUESTED: 'Đang chờ cửa hàng duyệt',
  APPROVED: 'Đã duyệt — chờ nhận lại hàng',
  REJECTED: 'Đã bị từ chối',
  RECEIVED: 'Cửa hàng đã nhận hàng',
  COMPLETED: 'Đã hoàn xong',
  CANCELLED: 'Yêu cầu đã hủy',
};

function returnBlock(o) {
  const r = o.return;
  if (r) {
    if (r.status === 'COMPLETED') {
      if (!o.paid) {
        return '<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> Đã nhận lại hàng. Đơn chưa thu tiền nên không phát sinh hoàn tiền.</div>';
      }
      const refunded = r.refund || 0;
      const pending = r.refundPending || 0;
      const conPhaiHoan = Math.max(0, o.total - refunded);
      if (conPhaiHoan === 0) {
        return `<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> Đã hoàn xong ${money(refunded)}.</div>`;
      }
      const chuaTao = Math.max(0, conPhaiHoan - pending);
      const parts = [];
      if (refunded > 0) parts.push(`Đã hoàn ${money(refunded)}.`);
      else if (pending === 0) parts.push('Chưa hoàn tiền.');
      if (pending > 0) parts.push(`Đang chờ hoàn ${money(pending)}.`);
      if (chuaTao > 0) parts.push(`Còn phải hoàn ${money(chuaTao)}.`);
      return `<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> ${parts.join(' ')}</div>`;
    }
    if (r.status === 'RECEIVED') {
      const waitMsg = o.payment === 'cod' && (r.codStatus || o.codStatus) === 'PENDING_RECONCILIATION'
        ? 'Cửa hàng đã nhận hàng — đang chờ đối soát thu tiền COD'
        : returnText[r.status];
      return `<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> ${waitMsg}${r.reason ? `<br><small>${esc(r.reason)}</small>` : ''}</div>`;
    }
    if (r.status === 'REJECTED') return `<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> ${returnText[r.status]}${r.note ? ` — ${esc(r.note)}` : ''}</div>`;
    return `<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> ${esc(Object.hasOwn(returnText, r.status) ? returnText[r.status] : r.status)}${r.reason ? `<br><small>${esc(r.reason)}</small>` : ''}</div>`;
  }
  if (o.statusCode !== 'DELIVERED') return '';
  if (o.returnEligible === false) return `<div class="notice" style="margin-top:16px">${o.deliveredAt ? 'Đơn hàng đã quá thời hạn 7 ngày đổi trả kể từ ngày giao hàng.' : 'Đơn hàng chưa có ngày giao để kiểm tra thời hạn đổi trả. Vui lòng liên hệ cửa hàng để được kiểm tra.'}</div>`;
  return `<form class="return-form"><h4 style="margin:0 0 8px">Yêu cầu hoàn hàng</h4><input type="hidden" name="id" value="${esc(o.id)}"><div class="return-row"><select name="reasonCode" required aria-label="Lý do hoàn hàng">${returnReasons.map(([v, l]) => `<option value="${v}">${l}</option>`).join('')}</select><input name="reasonNote" maxlength="300" placeholder="Ghi chú thêm (không bắt buộc)" aria-label="Ghi chú hoàn hàng"></div><button class="btn small" style="margin-top:10px">Gửi yêu cầu hoàn hàng</button><p style="margin:8px 0 0"><small>Hoàn toàn bộ đơn. Cửa hàng duyệt xong sẽ nhập kho lại hàng và tạo yêu cầu hoàn tiền cho bạn (nếu đơn đã thu tiền).</small></p></form>`;
}

export function orders() {
  if (!user()) return title('Đơn hàng của tôi') + requireLogin();
  const os = [...state.data.orders].reverse();
  return title('Đơn hàng của tôi') +
    `<div class="account-layout">${accountMenu()}<div>${os.length ? os.map(o => `<article class="order"><div class="order-head"><div><h3>#${esc(o.id)}</h3><small>${new Date(o.date).toLocaleString('vi-VN')}</small></div><span class="status">${o.cancelled ? 'Đã hủy' : o.statusCode === 'RETURNED' ? 'Đã trả hàng' : statuses[o.status]}</span></div>${o.items.map(x => `<div class="cart-row">${image({ name: x.name, image: x.image })}<div><h3>${esc(x.name)}</h3><small>Size ${esc(x.size)} · SL ${x.qty}</small>${o.statusCode === 'DELIVERED' ? `<div><a class="link" href="product.html?id=${encodeURIComponent(x.id)}">Viết đánh giá</a></div>` : ''}</div><strong class="price">${money(x.price * x.qty)}</strong></div>`).join('')}<div class="sumline"><span>Tiền hàng</span><span>${money(o.sub)}</span></div><div class="sumline"><span>Giảm giá ${esc(o.coupon)}</span><span>−${money(o.discount)}</span></div><div class="sumline"><span>Giao hàng</span><span>${money(o.shipping)}</span></div><div class="sumline total"><span>Tổng thanh toán</span><span>${money(o.total)}</span></div><p>${esc(o.name)} · ${esc(o.phone)}<br>${esc(o.address)}<br>${esc(Object.hasOwn(paymentLabels, o.payment) ? paymentLabels[o.payment] : o.payment)} · ${o.paid ? 'Đã thu tiền' : o.cancelled ? 'Đã hủy thanh toán' : 'Chưa thu tiền'}</p>${o.note ? `<p>Ghi chú: ${esc(o.note)}</p>` : ''}${o.payment === 'bank' && !o.paid && !o.cancelled && state.data.bank.enabled ? `<div class="notice">${esc(state.data.bank.name)} · ${esc(state.data.bank.account)} · ${esc(state.data.bank.owner)}<br>Nội dung chuyển khoản: ${esc(o.id)}. Chờ cửa hàng kiểm tra nhận tiền.</div>` : ''}${o.payment === 'vietqr' ? `<a class="btn small light" href="payment.html?order=${encodeURIComponent(o.id)}">${o.paid ? 'Xem thanh toán VietQR' : 'Xem mã QR / trạng thái'}</a>` : ''}${o.payment === 'vnpay' ? `<a class="btn small light" href="payment.html?provider=vnpay&order=${encodeURIComponent(o.id)}">${o.paid ? 'Xem giao dịch VNPAY' : o.cancelled ? 'Xem trạng thái VNPAY' : 'Thanh toán / kiểm tra VNPAY'}</a>` : ''}${returnBlock(o)}<div class="track-wrap"><button class="btn small light" data-action="track" data-id="${esc(o.id)}">Theo dõi đơn hàng</button><div class="track-panel" hidden></div></div><div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:20px">${!o.cancelled && o.status < 2 && !o.paid ? `<button class="link" data-action="cancel" data-id="${esc(o.id)}">Hủy đơn</button>` : ''}</div></article>`).join('') : empty('Chưa có đơn hàng', 'Đơn mới sẽ xuất hiện tại đây.', 'products.html', 'Xem sản phẩm')}</div></div>`;
}

const orderLabels = { PENDING: 'Chờ xác nhận', PROCESSING: 'Đang chuẩn bị', SHIPPING: 'Đang giao hàng', DELIVERED: 'Đã giao hàng', CANCELLED: 'Đã hủy', RETURNED: 'Đã trả hàng' };
const shipLabels = { PENDING: 'Chờ lấy hàng', PICKED_UP: 'Đã bàn giao vận chuyển', IN_TRANSIT: 'Đang vận chuyển', DELIVERED: 'Giao thành công', FAILED: 'Giao thất bại', RETURNED: 'Hoàn về kho', CANCELLED: 'Đã hủy' };

export function trackMarkup(t) {
  const ship = t.shipment;
  const steps = t.timeline.length
    ? t.timeline.map(x => `<li><span class="dot"></span><div><strong>${esc(orderLabels[x.status] || x.status)}</strong><small>${new Date(x.at).toLocaleString('vi-VN')}</small>${x.note ? `<p>${esc(x.note)}</p>` : ''}</div></li>`).join('')
    : '<li><span class="dot"></span><div><strong>Chưa có cập nhật</strong></div></li>';
  return `<div class="track-head"><span class="status">${esc(orderLabels[t.status] || t.status)}</span><small>Đặt lúc ${new Date(t.createdAt).toLocaleString('vi-VN')}</small></div>${ship ? `<div class="ship-card"><strong>${esc(ship.carrier)}</strong>${ship.trackingNumber ? `<span>Mã vận đơn: <b>${esc(ship.trackingNumber)}</b></span>` : ''}<span>${esc(shipLabels[ship.status] || ship.status)}</span>${ship.estimatedDeliveryAt ? `<span>Dự kiến giao: ${new Date(ship.estimatedDeliveryAt).toLocaleDateString('vi-VN')}</span>` : ''}${ship.deliveredAt ? `<span>Đã giao: ${new Date(ship.deliveredAt).toLocaleDateString('vi-VN')}</span>` : ''}</div>` : '<p class="muted">Cửa hàng chưa bàn giao đơn cho đơn vị vận chuyển.</p>'}<ol class="timeline">${steps}</ol>`;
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
      if (form && cartHasBlockers()) rememberCheckoutDraft(Object.fromEntries(new FormData(form)));
      main.innerHTML = fixMedia(checkout());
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
