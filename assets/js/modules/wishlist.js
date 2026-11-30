// Bật/tắt sản phẩm yêu thích.
import { user, currentPath, mutate, notify } from './api.js';
import { wished } from './products.js';

export const wishlistClickHandlers = {
  async wishlist(b) {
    if (!user()) { location.href = 'login.html?next=' + encodeURIComponent(currentPath()); return; }
    const on = wished(b.dataset.product);
    b.disabled = true;
    try { await mutate('wishlist', { product: b.dataset.product }); notify(on ? 'Đã bỏ khỏi sản phẩm yêu thích' : 'Đã thêm vào sản phẩm yêu thích'); }
    catch (err) { notify(err.message); }
    finally { b.disabled = false; }
  },
};
