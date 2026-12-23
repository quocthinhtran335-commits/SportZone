// Danh sách yêu thích (wishlist): trang hiển thị, cập nhật tại chỗ và nút bật/tắt.
import { $, state, read, user, product, title, empty, currentPath, mutate, refresh, notify, esc } from './api.js';
import { accountMenu, requireLogin } from './auth.js';
import { card, wished, wishlistPending, setWishlistPending, updateWishButtons, updateVariant } from './products.js';

function wishedProducts() {
  const saved = new Map(read('wishlistItems', []).map(p => [p.id, p]));
  return read('wishlist', []).map(id => product(id) ?? {
    id, name: saved.get(id)?.name || id, unavailable: true,
  });
}

function wishedCard(p, i) {
  if (!p.unavailable) return card(p, i);
  // Không đưa đường mở chi tiết hoặc nút mua cho một mục không còn trong catalog.
  return `<article class="product wish-unavailable" data-wish-unavailable>
    <div class="photo"><img src="../assets/icons/product-placeholder.svg" alt="" loading="lazy"></div>
    <div class="meta"><h3>${esc(p.name)}</h3><p class="muted">Sản phẩm hiện không còn mở bán.</p>
      <button type="button" class="btn light" data-action="wishlist" data-product="${esc(p.id)}"
        data-remove-only="true" aria-label="Bỏ khỏi yêu thích"${wishlistPending(p.id) ? ' aria-disabled="true"' : ''}>Bỏ khỏi yêu thích</button>
    </div>
  </article>`;
}
const noWishes = () => empty('Chưa có sản phẩm yêu thích', 'Bấm ♥ trên sản phẩm để lưu lại.', 'products.html', 'Khám phá sản phẩm');

export function wishlistPage() {
  if (!user()) return title('Sản phẩm yêu thích') + requireLogin();
  const items = wishedProducts();
  return title('Sản phẩm yêu thích', 'Những món bạn đã lưu để quay lại sau.') + `<div class="account-layout">${accountMenu()}<div id="wishlist-items">${items.length ? `<div class="product-grid">${items.map(wishedCard).join('')}</div>` : noWishes()}</div></div>`;
}

export function updateWishlistPage() {
  const container = $('#wishlist-items');
  if (!container) return;
  const items = wishedProducts();
  const grid = container.querySelector('.product-grid');
  if (!grid) {
    if (items.length) container.innerHTML = `<div class="product-grid">${items.map(wishedCard).join('')}</div>`;
    return;
  }
  const active = document.activeElement;
  const hadFocus = grid.contains(active);
  if (!items.length) container.innerHTML = noWishes();
  else {
    const remaining = new Map(items.map(p => [p.id, p]));
    const present = new Set();
    grid.querySelectorAll('button[data-action="wishlist"]').forEach(button => {
      const id = button.dataset.product;
      const item = remaining.get(id);
      const oldCard = button.closest('.product');
      if (!item) oldCard.remove();
      else {
        // Trạng thái mở bán có thể đổi giữa hai lần tải danh sách.
        if (oldCard.hasAttribute('data-wish-unavailable') !== Boolean(item.unavailable)) {
          oldCard.outerHTML = wishedCard(item, items.indexOf(item));
        }
        present.add(id);
      }
    });
    const added = items.filter(p => !present.has(p.id));
    if (added.length) grid.insertAdjacentHTML('afterbegin', added.map(wishedCard).join(''));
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
      const result = await mutate('wishlist', { product: id, ...(b.dataset.removeOnly === 'true' ? { removeOnly: true } : {}) }, false);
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
