// Gửi đơn hàng rồi chuyển sang trang thanh toán hoặc danh sách đơn.
import { state, request, refresh, user } from './api.js';

const draftKey = 'sportzone.checkout-draft';
const draftLifetime = 30 * 60 * 1000;
const shippingFields = ['name', 'phone', 'address', 'note'];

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

export const cartHasBlockers = () => state.cart.some(item => cartLineIssue(item));

function draftScope() {
  return user()?.id && state.csrf ? `${user().id}:${state.csrf}` : null;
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

function clearCheckoutDraft() {
  try { sessionStorage.removeItem(draftKey); } catch { /* Không có bản nháp. */ }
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

async function reloadCheckout(data, reason = '') {
  const scope = draftScope();
  const accepted = await refresh(true).catch(() => false);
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
