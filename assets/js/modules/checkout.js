// Gửi đơn hàng rồi chuyển sang trang thanh toán hoặc danh sách đơn.
import { state, request, refresh } from './api.js';

function restoreCheckoutDraft(form, data) {
  for (const name of ['name', 'phone', 'address', 'note']) {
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
  const accepted = await refresh(true).catch(() => false);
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
  if (f?.dataset.reloadCart) return reloadCheckout(data);
  const expectedTotal = data.expectedTotal === '' ? data.expectedTotal : Number(data.expectedTotal);
  const payload = { ...data, key: state.checkoutKey, expectedCartFingerprint: data.expectedCartFingerprint || '', expectedTotal };
  let result;
  try {
    result = await request('checkout', payload);
  } catch (err) {
    if (err.code !== 'CART_CHANGED') throw err;
    return reloadCheckout(data, err.message);
  }
  location.href = result.payment === 'VIETQR' ? 'payment.html?order=' + encodeURIComponent(result.id) : 'orders.html';
}
