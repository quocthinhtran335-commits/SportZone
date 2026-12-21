// Danh sách yêu thích (wishlist): trang hiển thị, cập nhật tại chỗ và nút bật/tắt.
import { $, state, read, user, product, title, empty, currentPath, mutate, refresh, notify } from './api.js';
import { accountMenu, requireLogin } from './auth.js';
import { card, wished, wishlistPending, setWishlistPending, updateWishButtons, updateVariant } from './products.js';

const wishedProducts = () => read('wishlist', []).map(product).filter(Boolean);
const noWishes = () => empty('Chưa có sản phẩm yêu thích', 'Bấm ♥ trên sản phẩm để lưu lại.', 'products.html', 'Khám phá sản phẩm');

export function wishlistPage() {
  if (!user()) return title('Sản phẩm yêu thích') + requireLogin();
  const items = wishedProducts();
  return title('Sản phẩm yêu thích', 'Những món bạn đã lưu để quay lại sau.') + `<div class="account-layout">${accountMenu()}<div id="wishlist-items">${items.length ? `<div class="product-grid">${items.map(card).join('')}</div>` : noWishes()}</div></div>`;
}

export function updateWishlistPage() {
  const container = $('#wishlist-items');
  if (!container) return;
  const items = wishedProducts();
  const grid = container.querySelector('.product-grid');
  if (!grid) {
    if (items.length) container.innerHTML = `<div class="product-grid">${items.map(card).join('')}</div>`;
    return;
  }
  const active = document.activeElement;
  const hadFocus = grid.contains(active);
  if (!items.length) container.innerHTML = noWishes();
  else {
    const remaining = new Set(items.map(p => p.id));
    const present = new Set();
    grid.querySelectorAll('button[data-action="wishlist"]').forEach(button => {
      const id = button.dataset.product;
      if (!remaining.has(id)) button.closest('.product').remove();
      else present.add(id);
    });
    const added = items.filter(p => !present.has(p.id));
    if (added.length) grid.insertAdjacentHTML('afterbegin', added.map(card).join(''));
  }
  if (hadFocus && !active.isConnected) container.querySelector('button[data-action="wishlist"]:not([aria-disabled]), .empty a')?.focus({ preventScroll: true });
}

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
