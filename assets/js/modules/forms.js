// Các form gửi dữ liệu đơn giản: liên hệ cửa hàng và đánh giá sản phẩm.
import { state, mutate, notify } from './api.js';

export async function contactForm(data, { f }) {
  await mutate('contact', data, false);
  f.reset();
  notify('Đã gửi yêu cầu đến cửa hàng');
}

export async function reviewForm(data) {
  await mutate('review', { ...data, product: state.params.get('id'), rating: +data.rating });
  notify('Đã lưu đánh giá');
}
