// Giao diện đặt hàng, bản nháp thông tin giao hàng và gửi đơn hàng.
import { state, esc, request, refresh, user, title, empty, field, checkoutDraftKey as draftKey, clearCheckoutDraft } from './api.js';
import { requireLogin } from './auth.js';
import { cartHasBlockers, cartLimitIssue, cartLineIssue, summary, totals, setCheckoutHooks } from './cart.js';

export { cartLineIssue, cartHasBlockers };

const draftLifetime = 30 * 60 * 1000;
const shippingFields = ['name', 'phone', 'address', 'note'];

function draftScope() {
  return user()?.id && state.data.checkoutDraftScope ? `${user().id}:${state.data.checkoutDraftScope}` : null;
}

export function rememberCheckoutDraft(data, scope = draftScope()) {
  if (!scope || scope !== draftScope()) return;
  try {
    const fields = Object.fromEntries(shippingFields.map(name => [name, String(data[name] ?? '')]));
    sessionStorage.setItem(draftKey, JSON.stringify({ scope, fields, expires: Date.now() + draftLifetime }));
  } catch { /* Có thể tiếp tục nếu trình duyệt không cho dùng sessionStorage. */ }
}

export function readCheckoutDraft() {
  try {
    const saved = JSON.parse(sessionStorage.getItem(draftKey));
    if (saved?.scope === draftScope() && saved.expires > Date.now()) return saved.fields;
    sessionStorage.removeItem(draftKey);
  } catch { /* Không có bản nháp hợp lệ. */ }
  return null;
}

function restoreCheckoutDraft(form, data) {
  for (const name of shippingFields) {
    const control = form.elements[name];
    if (control) control.value = data[name] || '';
  }
  const methods = [...form.querySelectorAll('input[name="payment"]:enabled')];
  const saved = methods.find(input => input.value === data.payment);
  const payment = saved || methods.find(input => input.checked) || methods[0];
  if (payment) {
    payment.checked = true;
    payment.dispatchEvent(new Event('change', { bubbles: true }));
  }
  return Boolean(saved);
}

export function checkout() {
  if (!state.cart.length) return title('Thanh toán') + empty('Chưa có sản phẩm', 'Thêm sản phẩm vào giỏ trước khi đặt hàng.', 'products.html', 'Mua sắm');
  if (cartHasBlockers()) {
    const needsEdit = state.cart.map(x => [x, cartLineIssue(x)]).filter(([, issue]) => issue);
    return title('Thanh toán') + `<section class="panel" aria-labelledby="checkout-blocked">
      <h2 id="checkout-blocked">Cần sửa giỏ hàng trước khi đặt</h2>
      <p>Những dòng sau vẫn còn trong giỏ. Hãy sửa hoặc xóa trước khi xác nhận đơn.</p>
      ${cartLimitIssue() ? `<p>${esc(cartLimitIssue())}</p>` : ''}
      ${needsEdit.length ? `<ul>${needsEdit.map(([x, issue]) => `<li><strong>${esc(x.name)} · Size ${esc(x.size)}</strong>: ${esc(issue)}</li>`).join('')}</ul>` : ''}
      <a class="btn lime" href="cart.html">Sửa giỏ hàng</a>
    </section>`;
  }
  if (!user()) return title('Thanh toán') + requireLogin();
  const u = user();
  const draft = readCheckoutDraft();
  const t = totals();
  const paymentMethods = typeof window.checkoutPaymentMethods === 'function' ? window.checkoutPaymentMethods(t.total) : '';
  const fingerprint = state.data.cartFingerprint || '';
  return title('Hoàn tất đơn hàng', 'Giỏ hàng → Thông tin giao hàng → Xác nhận') +
    `<div class="shopping"><form class="panel" id="checkout-form" data-checkout-fingerprint="${esc(fingerprint)}" data-checkout-total="${esc(t.total)}"><h2>Thông tin nhận hàng</h2><div class="two">${field('Họ và tên người nhận', 'name', 'text', draft?.name ?? u.name, 'maxlength="80"')}${field('Số điện thoại', 'phone', 'tel', draft?.phone ?? (u.phone || ''), 'pattern="[0-9]{9,11}"')}</div>${field('Địa chỉ đầy đủ (số nhà, phường/xã, tỉnh/thành)', 'address', 'text', draft?.address ?? (u.address || ''), 'minlength="10" maxlength="250"')}<label class="field">Ghi chú (không bắt buộc)<textarea name="note" maxlength="300" placeholder="Lưu ý cho người giao hàng">${esc(draft?.note || '')}</textarea></label>${paymentMethods}<input type="hidden" name="expectedCartFingerprint" value="${esc(fingerprint)}"><input type="hidden" name="expectedTotal" value="${esc(t.total)}"><label style="font-size:12px"><input type="checkbox" data-checkout-confirm required> Tôi xác nhận thông tin đặt hàng chính xác.</label><div id="form-error" class="error" role="alert"></div><button class="btn lime" style="width:100%;margin-top:20px"><span id="checkout-submit-label">Xác nhận đặt hàng</span><i class="arr" aria-hidden="true"></i></button></form>${summary(true)}</div>`;
}

async function reloadCheckout(data, reason = '') {
  const scope = draftScope();
  const accepted = await refresh(true).catch(() => false);
  if (!scope || scope !== draftScope()) return;
  if (accepted && cartHasBlockers()) {
    rememberCheckoutDraft(data, scope);
    return; // Trang đã hiện các dòng cần sửa thay cho form xác nhận.
  }
  const form = document.querySelector('#checkout-form');
  if (!form) return; // Giỏ trống hoặc cần đăng nhập: giữ màn hình vừa tải.
  const confirmation = form.querySelector('[data-checkout-confirm]');
  confirmation.checked = false;
  const change = reason || 'Giỏ hàng đã thay đổi.';
  let message;
  if (!accepted) {
    // Không cho phép gửi lại đơn với dấu giỏ cũ, kể cả khi nhấn Enter.
    form.dataset.reloadCart = 'true';
    confirmation.disabled = true;
    form.querySelector('#checkout-submit-label').textContent = 'Tải lại giỏ hàng';
    message = 'Giỏ hàng đã thay đổi nhưng chưa tải được giỏ mới. Vui lòng tải lại giỏ hàng trước khi đặt.';
  } else if (!restoreCheckoutDraft(form, data)) {
    const unavailable = data.payment === 'vietqr' ? 'VietQR' : 'Phương thức thanh toán đã chọn';
    message = change + ' ' + unavailable + ' không còn khả dụng. Hãy kiểm tra phương thức thanh toán và tích xác nhận lại.';
  } else {
    message = change + ' Thông tin giao hàng được giữ lại, hãy kiểm tra và tích xác nhận lại.';
  }
  throw Object.assign(Error(message), { code: 'CART_CHANGED' });
}

export async function checkoutForm(data, { f } = {}) {
  if (!state.cart.length || cartHasBlockers()) return;
  if (f?.dataset.reloadCart) return reloadCheckout(data);
  if (f && !f.querySelector('[data-checkout-confirm]')?.checked) return;
  const expectedTotal = data.expectedTotal === '' ? data.expectedTotal : Number(data.expectedTotal);
  if (expectedTotal === 0 && data.payment !== 'cod') throw Error('Đơn hàng 0đ không cần chuyển khoản. Hãy chọn lại và xác nhận đơn.');
  const payload = { ...data, key: state.checkoutKey, expectedCartFingerprint: data.expectedCartFingerprint || '', expectedTotal };
  let result;
  try {
    result = await request('checkout', payload);
  } catch (err) {
    if (err.code !== 'CART_CHANGED') throw err;
    return reloadCheckout(data, err.message);
  }
  clearCheckoutDraft();
  location.href = result.payment === 'VIETQR' ? 'payment.html?order=' + encodeURIComponent(result.id) : 'orders.html';
}

setCheckoutHooks({ render: checkout, rememberDraft: rememberCheckoutDraft });
