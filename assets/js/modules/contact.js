// Gửi form liên hệ.
import { mutate, notify } from './api.js';

export async function contactForm(data, { f }) {
  await mutate('contact', data, false);
  f.reset();
  notify('Đã gửi yêu cầu đến cửa hàng');
}
