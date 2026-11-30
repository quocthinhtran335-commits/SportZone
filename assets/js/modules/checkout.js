// Gửi đơn hàng rồi chuyển sang trang thanh toán hoặc danh sách đơn.
import { state, request } from './api.js';

export async function checkoutForm(data) {
  const result = await request('checkout', { ...data, key: state.checkoutKey, expectedTotal: state.data.totals.total });
  location.href = result.payment === 'VIETQR' ? 'payment.html?order=' + encodeURIComponent(result.id) : 'orders.html';
}
