// Gửi đánh giá sản phẩm.
import { state, mutate, notify } from './api.js';

export async function reviewForm(data) {
  await mutate('review', { ...data, product: state.params.get('id'), rating: +data.rating });
  notify('Đã lưu đánh giá');
}
