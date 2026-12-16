// Bật/tắt sản phẩm yêu thích.
import { $, state, user, currentPath, mutate, refresh, notify } from './api.js';
import { wished, wishlistPending, setWishlistPending, updateWishButtons, updateWishlistPage, updateVariant } from './products.js';

function syncWishlist() {
  updateWishButtons();
  updateWishlistPage();
  if (state.page !== 'product.html' || !$('#add-form')) return false;
  const wasAvailable = Boolean($('#add-form button[name="intent"]:not(:disabled)'));
  const available = updateVariant();
  return wasAvailable && available === false;
}

const unavailableMessage = 'Size đã chọn không còn hàng. Anh/chị vui lòng chọn size khác.';

export const wishlistClickHandlers = {
  async wishlist(b) {
    if (!user()) { location.href = 'login.html?next=' + encodeURIComponent(currentPath()); return; }
    const id = b.dataset.product;
    if (!id || wishlistPending(id)) return;
    setWishlistPending(id, true);
    try {
      const result = await mutate('wishlist', { product: id }, false);
      if (state.data !== result) {
        // Không vẽ phản hồi cũ; tải trạng thái hiện tại khi các thao tác trả về sai thứ tự.
        if (await refresh().catch(() => false) && syncWishlist()) notify(unavailableMessage);
        return;
      }
      const unavailable = syncWishlist();
      const message = wished(id) ? 'Đã thêm vào sản phẩm yêu thích' : 'Đã bỏ khỏi sản phẩm yêu thích';
      notify(unavailable ? message + '. ' + unavailableMessage : message);
    }
    catch (err) { notify(err.message); }
    finally { setWishlistPending(id, false); }
  },
};
