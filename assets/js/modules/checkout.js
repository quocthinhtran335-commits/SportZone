// Gửi đơn hàng rồi chuyển sang trang thanh toán hoặc danh sách đơn.
import { state, request, refresh } from './api.js';

function restoreCheckoutDraft(data) {
  const form = document.querySelector('#checkout-form');
  if (!form) return;
  for (const name of ['name', 'phone', 'address', 'note']) {
    const control = form.elements[name];
    if (control) control.value = data[name] || '';
  }
  const payment = [...form.querySelectorAll('[name="payment"]')].find(input => input.value === data.payment);
  if (payment) payment.checked = true;
}

export async function checkoutForm(data) {
  const expectedTotal = data.expectedTotal === '' ? data.expectedTotal : Number(data.expectedTotal);
  const payload = { ...data, key: state.checkoutKey, expectedCartFingerprint: data.expectedCartFingerprint || '', expectedTotal };
  let result;
  try {
    result = await request('checkout', payload);
  } catch (err) {
    if (err.code !== 'CART_CHANGED') throw err;
    try {
      await refresh(true);
      restoreCheckoutDraft(data);
    } catch {
      // The original conflict remains the useful response if refreshing fails.
    }
    const changed = Error('Giỏ hàng đã thay đổi. Thông tin giao hàng được giữ lại, hãy kiểm tra và tích xác nhận lại.');
    changed.code = 'CART_CHANGED';
    throw changed;
  }
  location.href = result.payment === 'VIETQR' ? 'payment.html?order=' + encodeURIComponent(result.id) : 'orders.html';
}
