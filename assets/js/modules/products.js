// Danh mục, lọc, tìm kiếm, chi tiết sản phẩm, yêu thích (wishlist), trang chủ và các trang thông tin.
import { state, $, esc, money, read, user, product, M, bgVar, icon, title, empty, field } from './api.js';
import { accountMenu, requireLogin } from './auth.js';

export const cats = [
  ['running-shoes', 'Giày chạy bộ', 'Mỗi bước tiến xa', 'images/running-white-01.jpg'],
  ['basketball-shoes', 'Giày bóng rổ', 'Làm chủ sân đấu', 'images/basketball-nike-ja9746-400.png'],
  ['football-shoes', 'Giày bóng đá', 'Bứt tốc trên sân', 'images/football-nike-vapor-16.png'],
  ['volleyball-shoes', 'Giày bóng chuyền', 'Bật cao hơn nữa', 'images/volleyball-white-01.jpg'],
  ['badminton', 'Cầu lông', 'Từng đường cầu đẹp', 'images/badminton-racket-01.png'],
  ['running-clothing', 'Trang phục chạy bộ', 'Thoải mái chuyển động', 'images/running-apparel-white-01.jpg'],
  ['volleyball-clothing', 'Quần áo bóng chuyền', 'Tự tin trong từng pha bóng', 'images/volleyball-clothing-01.jpg'],
  ['football-clothing', 'Quần áo bóng đá', 'Đồng đội cùng bứt phá', 'images/football-clothing-01.jpg'],
];

const STATIC_CAT_META = Object.fromEntries(cats.map(([slug, name, desc, photo]) => [slug, { name, desc, photo }]));

const PRICE_BANDS = [
  { id: 'under-1m', label: 'Dưới 1.000.000đ', contains: price => price < 1_000_000 },
  { id: '1m-to-2m', label: 'Từ 1.000.000đ đến 2.000.000đ', contains: price => price >= 1_000_000 && price <= 2_000_000 },
  { id: 'over-2m', label: 'Trên 2.000.000đ', contains: price => price > 2_000_000 },
];

export function activeCategories() {
  if (Array.isArray(state.data?.categories)) return state.data.categories;
  return cats.map(([slug, name]) => ({ slug, name }));
}

export const catUrl = slug => Object.prototype.hasOwnProperty.call(STATIC_CAT_META, slug)
  ? `${slug}.html`
  : 'products.html?category=' + encodeURIComponent(slug);

export const url = p => 'product.html?id=' + encodeURIComponent(p.id);
export const catName = c => activeCategories().find(x => x.slug === c)?.name
  || state.products.find(p => p.cat === c)?.catName
  || STATIC_CAT_META[c]?.name
  || 'Sản phẩm';
export const image = p => `<img${p?.productId ? ` data-product-id="${esc(p.productId)}"` : ''} src="${esc(M(p?.image || 'assets/icons/product-placeholder.svg'))}" alt="${esc(p?.name || 'Sản phẩm')}" loading="lazy" onload="fit(this)" onerror="this.onerror=null;this.src='../assets/icons/product-placeholder.svg'">`;
export const wished = id => read('wishlist', []).includes(id);
const pendingWishes = new Set();
export const wishlistPending = id => pendingWishes.has(id);
const wishLabel = on => on ? 'Bỏ khỏi yêu thích' : 'Thêm vào yêu thích';
const wishText = (on, detail) => detail ? (on ? '♥ Đã yêu thích' : '♥ Yêu thích') : '♥';

function wishButton(id, detail = false) {
  const on = wished(id);
  return `<button type="button" class="wish${detail ? ' detail-wish' : ''}${on ? ' on' : ''}" data-action="wishlist" data-product="${esc(id)}" aria-pressed="${on}" aria-label="${wishLabel(on)}"${wishlistPending(id) ? ' aria-disabled="true"' : ''}>${wishText(on, detail)}</button>`;
}

export function updateWishButtons() {
  document.querySelectorAll('button[data-action="wishlist"]').forEach(button => {
    const on = wished(button.dataset.product);
    if (button.getAttribute('aria-pressed') === String(on)) return;
    button.classList.toggle('on', on);
    button.setAttribute('aria-pressed', String(on));
    button.setAttribute('aria-label', wishLabel(on));
    const text = wishText(on, button.classList.contains('detail-wish'));
    if (button.textContent !== text) button.textContent = text;
  });
}

export function setWishlistPending(id, pending) {
  if (pending) pendingWishes.add(id);
  else pendingWishes.delete(id);
  document.querySelectorAll('button[data-action="wishlist"]').forEach(button => {
    if (button.dataset.product !== id) return;
    if (pending) button.setAttribute('aria-disabled', 'true');
    else button.removeAttribute('aria-disabled');
  });
}

export function card(p, i = 0) {
  const reviews = read('reviews', []).filter(r => r.product === p.id);
  const soldOut = p.stock === 0;
  const discounted = !soldOut && p.originalPrice > p.price;
  return `
    <article class="product">
      <div class="photo" data-product-id="${esc(p.productId)}" style="${bgVar(p)}">
        <a href="${url(p)}">${image(p)}</a>
        ${soldOut ? '<span class="tag">Hết hàng</span>' : discounted ? `<span class="tag sale">−${Math.round((1 - p.price / p.originalPrice) * 100)}%</span>` : i < 2 ? '<span class="tag">Gợi ý cho bạn</span>' : ''}
        ${wishButton(p.id)}
        <a href="${url(p)}" class="quick" aria-label="Chọn ${esc(p.name)}" style="text-align:center">+</a>
      </div>
      <div class="meta">
        <small>${esc(p.brand)} / ${esc(catName(p.cat))}</small>
        <h3><a href="${url(p)}">${esc(p.name)}</a></h3>
        <span class="price">${soldOut ? 'Giá tham khảo: ' : ''}${money(p.price)}</span>${discounted ? `<span class="old">${money(p.originalPrice)}</span>` : ''}
        <div class="rating">${reviews.length ? '★ ' + (reviews.reduce((s, r) => s + r.rating, 0) / reviews.length).toFixed(1) + ' · ' + reviews.length + ' đánh giá' : 'Chưa có đánh giá'}</div>
      </div>
    </article>
  `;
}

export function home() {
  const picks = ['volleyball-shoes', 'running-clothing', 'basketball-shoes', 'badminton']
    .map(c => state.products.find(p => p.cat === c && p.image !== 'assets/icons/product-placeholder.svg') || state.products.find(p => p.cat === c))
    .filter(Boolean);
  const catCards = activeCategories().map(c => {
    const meta = STATIC_CAT_META[c.slug];
    const prodImg = state.products.find(p => p.cat === c.slug && p.image && p.image !== 'assets/icons/product-placeholder.svg')?.image;
    const photo = meta?.photo || prodImg || 'assets/icons/product-placeholder.svg';
    const desc = meta?.desc || 'Khám phá sản phẩm nổi bật';
    return `<a class="category" href="${catUrl(c.slug)}"><img src="${esc(photo)}" alt="" loading="lazy"><strong>${esc(c.name)}</strong><span>${esc(desc)}</span><b class="chip-arr" aria-hidden="true"><i class="arr" aria-hidden="true"></i></b></a>`;
  }).join('');
  return `
    <div class="hero">
      <img src="assets/img/hero.jpg" alt="Vận động viên cùng nhau chạy bộ">
      <div class="hero-copy">
        <div class="eyebrow">Born to move. Made for you.</div>
        <h1>
          <span>Chuyển động.</span>
          <span>Bứt phá.</span>
          <em>Là chính bạn.</em>
        </h1>
        <p>Từ bước chạy đầu tiên đến khoảnh khắc vượt giới hạn. Tìm trang bị dành cho hành trình của bạn.</p>
        <a class="btn lime" href="products.html">Khám phá ngay <i class="arr" aria-hidden="true"></i></a>
      </div>
      <div class="hero-bottom">Move your own way.</div>
    </div>
    <div class="benefits">
      <div>
        ${icon('truck')}
        <div>
          <strong>Miễn phí vận chuyển</strong>
          <p>Cho đơn từ 1.000.000đ</p>
        </div>
      </div>
      <div>
        ${icon('box')}
        <div>
          <strong>Đổi trả trong 7 ngày</strong>
          <p>Theo điều kiện sản phẩm</p>
        </div>
      </div>
      <div>
        ${icon('shield')}
        <div>
          <strong>Chọn đúng trang bị</strong>
          <p>Thông tin, size và đánh giá rõ ràng</p>
        </div>
      </div>
    </div>
    <section class="section">
      <div class="section-head">
        <div>
          <div class="eyebrow">Find your sport</div>
          <h2>Đam mê của bạn là gì?</h2>
        </div>
        <a href="products.html" class="link">Tất cả danh mục<i class="arr" aria-hidden="true"></i></a>
      </div>
      <div class="categories">${catCards}</div>
    </section>
    <section class="section" style="padding-top:10px">
      <div class="section-head">
        <div>
          <div class="eyebrow">The SportZone edit</div>
          <h2>Sẵn sàng cho buổi tập mới</h2>
          <p>Những lựa chọn đáng khám phá cho tủ đồ thể thao.</p>
        </div>
        <a class="link" href="products.html">Xem tất cả<i class="arr" aria-hidden="true"></i></a>
      </div>
      <div class="product-grid">${picks.map(card).join('')}</div>
    </section>
    <section class="editorial">
      <div class="media">
        <img src="assets/img/basketball.jpg" alt="Sân bóng rổ và tinh thần đồng đội" loading="lazy">
      </div>
      <div class="copy">
        <div class="eyebrow">Beyond the game</div>
        <h2>Không chỉ là<br>một trận đấu.</h2>
        <p>Là những buổi tập hết mình, những người đồng đội và niềm vui khi tiến bộ mỗi ngày.</p>
        <a class="btn" href="basketball-shoes.html">Lên sân cùng SportZone<i class="arr" aria-hidden="true"></i></a>
      </div>
    </section>
    <section class="newsletter hidden" data-offer-card>
      <div>
        <div class="eyebrow">A little boost for your next move</div>
        <h2 data-offer-benefit></h2>
        <p data-offer-terms></p>
      </div>
      <button class="code" data-action="copy-code"><span data-offer-code></span><i class="arr" aria-hidden="true"></i></button>
    </section>
  `;
}

export function catalog() {
  const list = activeCategories();
  const staticSlug = cats.some(c => state.page === c[0] + '.html') ? state.page.replace(/\.(?:html|php)$/i, '') : '';
  const rawCategory = staticSlug || state.params.get('category') || '';
  const category = rawCategory && list.some(c => c.slug === rawCategory) ? rawCategory : '';
  return `
    ${title(category ? catName(category) : 'Khám phá sản phẩm', 'Trang bị phù hợp. Chuyển động tự tin.')}
    <nav class="tabs" aria-label="Danh mục sản phẩm">
      <a class="chip ${!category ? 'selected' : ''}" href="products.html" ${!category ? 'aria-current="page"' : ''}>Tất cả</a>
      ${list.map(c => `<a class="chip ${c.slug === category ? 'selected' : ''}" href="${catUrl(c.slug)}" ${c.slug === category ? 'aria-current="page"' : ''}>${esc(c.name)}</a>`).join('')}
    </nav>
    <div class="catalog-layout">
      <aside class="filters">
        <h3>Bộ lọc sản phẩm</h3>
        <label>
          Tìm kiếm
          <input id="filter-q" value="${esc(state.params.get('q') || '')}" placeholder="Tên hoặc thương hiệu">
        </label>
        <label>
          Danh mục
          <select id="filter-cat">
            <option value="">Tất cả danh mục</option>
            ${list.map(c => `<option value="${esc(c.slug)}" ${c.slug === category ? 'selected' : ''}>${esc(c.name)}</option>`).join('')}
          </select>
        </label>
        <label>
          Thương hiệu
          <select id="filter-brand">
            <option value="">Tất cả thương hiệu</option>
            ${[...new Set(state.products.map(p => p.brand))].sort().map(b => `<option>${esc(b)}</option>`).join('')}
          </select>
        </label>
        <label>
          Khoảng giá
          <select id="filter-price">
            <option value="">Tất cả mức giá</option>
            ${PRICE_BANDS.map(({ id, label }) => `<option value="${id}">${label}</option>`).join('')}
          </select>
        </label>
        <button class="link" data-action="reset-filters">Xóa bộ lọc</button>
      </aside>
      <div>
        <div class="results-head">
          <span id="result-count" aria-live="polite"></span>
          <select id="filter-sort" aria-label="Sắp xếp">
            <option value="default">Gợi ý cho bạn</option>
            <option value="low">Giá thấp đến cao</option>
            <option value="high">Giá cao đến thấp</option>
            <option value="name">Tên A → Z</option>
          </select>
        </div>
        <div id="results" class="product-grid"></div>
      </div>
    </div>
  `;
}

export const normalize = s => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/đ/g, 'd');

export function filter() {
  const q = normalize($('#filter-q').value.trim());
  const cat = $('#filter-cat').value;
  const brand = $('#filter-brand').value;
  const priceFilter = $('#filter-price').value;
  const band = PRICE_BANDS.find(({ id }) => id === priceFilter);
  const sort = $('#filter-sort').value;
  const ps = state.products.filter(p =>
    (!cat || p.cat === cat) &&
    (!brand || p.brand === brand) &&
    (!q || normalize(p.name + ' ' + p.brand + ' ' + catName(p.cat)).includes(q)) &&
    (!band || band.contains(p.price)),
  );
  if (sort === 'low') ps.sort((a, b) => a.price - b.price);
  if (sort === 'high') ps.sort((a, b) => b.price - a.price);
  if (sort === 'name') ps.sort((a, b) => a.name.localeCompare(b.name, 'vi'));
  $('#result-count').textContent = ps.length + ' sản phẩm';
  $('#results').innerHTML = ps.length ? ps.map(card).join('') : '<div class="empty" style="grid-column:1/-1"><h2>Chưa tìm thấy sản phẩm</h2><p>Thử từ khóa khác hoặc xóa bớt bộ lọc.</p><button class="btn light" data-action="reset-filters">Xóa bộ lọc</button></div>';
}

export function canReview(id) {
  return user() && read('orders', []).some(o => !o.cancelled && o.statusCode === 'DELIVERED' && o.items.some(x => x.id === id));
}

const productVariants = p => Array.isArray(p?.variants) ? p.variants : [];
const variantPrice = v => v
  ? money(v.price) + (v.originalPrice > v.price ? ` <span class="old">${money(v.originalPrice)}</span>` : '')
  : '—';
const variantStockText = (v, stock, variants) => v ? 'Còn ' + stock + ' sản phẩm'
  : variants.length ? 'Chọn size / quy cách còn khả dụng.' : 'Sản phẩm chưa có size / quy cách khả dụng.';

export function detail(selection) {
  const p = product(state.params.get('id'));
  if (!p) return title('Không tìm thấy sản phẩm') + '<a class="btn" href="products.html">Quay lại danh mục</a>';
  const rs = read('reviews', []).filter(r => r.product === p.id);
  const variants = productVariants(p);
  const sameProduct = selection?.product === p.id;
  const selected = sameProduct
    ? variants.find(v => String(v.variantId) === selection.variantId)
    : variants[0];
  const qty = sameProduct ? selection.qty ?? '1' : '1';
  return `
    <div class="crumb"><a href="products.html">Sản phẩm</a> / <a href="${catUrl(p.cat)}">${esc(catName(p.cat))}</a> / ${esc(p.brand)}</div>
    <div class="detail">
      <div>
        <div class="detail-photo" data-product-id="${esc(p.productId)}" style="${bgVar(p)}">${image(p).replace('<img', '<img class="detail-img"')}</div>
        <p class="muted" style="font-size:12px;margin-top:12px">Ảnh theo dữ liệu gốc; nếu thiếu ảnh, hiển thị hình giữ chỗ.</p>
      </div>
      <div>
        <div class="eyebrow">${esc(p.brand)} · ${esc(catName(p.cat))}</div>
        <h1>${esc(p.name)}</h1>
        <div class="price" id="variant-price">${variantPrice(selected)}</div>
        <p>${esc(p.description)}</p>
        <div class="stock" id="variant-stock" aria-live="polite">${variantStockText(selected, selected?.stock ?? 0, variants)}</div>
        <form id="add-form" data-product="${esc(p.id)}">
          <p style="color:var(--ink);margin-bottom:5px">Chọn size / quy cách</p>
          <div class="sizes">${variants.map(v => `<label><input type="radio" name="size" value="${esc(v.size)}" data-variant-id="${esc(v.variantId)}" required ${v === selected ? 'checked' : ''}>${esc(v.size)}</label>`).join('')}</div>
          <label class="field">
            Số lượng
            <input name="qty" type="number" min="1" max="10" step="1" value="${esc(qty)}" required style="width:90px">
          </label>
          <div class="detail-actions">
            ${wishButton(p.id, true)}
            <button class="btn lime" name="intent" value="add">Thêm vào giỏ +</button>
            <button class="btn" name="intent" value="buy">Mua ngay<i class="arr" aria-hidden="true"></i></button>
          </div>
        </form>
        <div class="notice">Miễn phí giao hàng từ 1.000.000đ. Giá và tồn kho được kiểm tra lại khi đặt hàng.</div>
        <details>
          <summary>Hướng dẫn chọn size</summary>
          <p>Đo chiều dài bàn chân và đối chiếu bảng size của hãng. Với quần áo, chọn size thường mặc; nếu giữa hai size, cân nhắc size lớn hơn.</p>
        </details>
      </div>
    </div>
    <section class="section">
      <div class="section-head">
        <div>
          <div class="eyebrow">Your experience matters</div>
          <h2>Đánh giá sản phẩm (${rs.length})</h2>
        </div>
      </div>
      ${rs.length
        ? rs.map(r => `
          <article class="review">
            <strong>${esc(r.name)}</strong> <span class="stars">${'★'.repeat(r.rating)}${'☆'.repeat(5 - r.rating)}</span><small>${r.isMine === true ? ' · Đánh giá của bạn' : ''} · Đã mua hàng · ${new Date(r.date).toLocaleDateString('vi-VN')}</small>
            <p>${esc(r.text)}</p>
          </article>
        `).join('')
        : '<p class="muted">Chưa có đánh giá. Hãy chia sẻ trải nghiệm sau khi nhận hàng.</p>'}
      ${canReview(p.id)
        ? `
          <form id="review-form" class="review-form panel" style="margin-top:25px">
            <h3>Đánh giá của bạn</h3>
            <label class="field">
              Số sao
              <select name="rating">${[5, 4, 3, 2, 1].map(n => `<option value="${n}">${n} sao</option>`).join('')}</select>
            </label>
            <label class="field">
              Nhận xét
              <textarea name="text" required minlength="10" maxlength="1000" placeholder="Điều bạn thích về sản phẩm…"></textarea>
            </label>
            <button class="btn">Gửi đánh giá</button>
          </form>
        `
        : `<div class="notice">${user() ? 'Bạn có thể đánh giá sau khi đơn hàng được giao.' : 'Đăng nhập và hoàn tất mua hàng để viết đánh giá.'}</div>`}
    </section>
    <section>
      <div class="section-head"><h2>Có thể bạn cũng thích</h2></div>
      <div class="product-grid">${state.products.filter(x => x.cat === p.cat && x.id !== p.id).slice(0, 4).map(card).join('')}</div>
    </section>
  `;
}

export function updateVariant() {
  const form = $('#add-form');
  if (!form) return false;
  const p = product(state.params.get('id'));
  const variants = productVariants(p);
  const selected = $('#add-form input[name="size"]:checked');
  const id = selected?.dataset?.variantId;
  const v = selected?.value ? variants.find(x => x.size === selected.value && (!id || String(x.variantId) === id)) : null;
  const stock = v?.stock ?? 0;
  const available = stock > 0;
  const price = $('#variant-price');
  const priceHtml = variantPrice(v);
  if (price && price.innerHTML !== priceHtml) price.innerHTML = priceHtml;
  const stockLabel = $('#variant-stock');
  const stockText = selected && !v ? 'Size đã chọn không còn khả dụng' : variantStockText(v, stock, variants);
  if (stockLabel && stockLabel.textContent !== stockText) stockLabel.textContent = stockText;
  const qty = $('#add-form input[name="qty"]');
  if (qty) {
    qty.max = Math.max(1, Math.min(10, stock));
    qty.disabled = !available;
  }
  form.querySelectorAll('button[name="intent"]').forEach(b => { b.disabled = !available; });
  return available;
}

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

export function info() {
  if (state.page === 'gallery.html') {
    return title('Cảm hứng chuyển động', 'Mỗi môn thể thao, một cách để vượt qua chính mình.') + `<div class="product-grid">${[['hero', 'Chạy cùng nhau', 'running-shoes'], ['basketball', 'Năng lượng trên sân', 'basketball-shoes'], ['court', 'Từng đường cầu', 'badminton'], ['fitness', 'Mạnh hơn mỗi ngày', 'running-clothing']].map(([im, n, c]) => `<a class="shot" href="${c}.html"><span class="shot-img"><img src="assets/img/${im}.jpg" alt="${n}" loading="lazy"></span><h3>${n}<i class="arr" aria-hidden="true"></i></h3></a>`).join('')}</div>`;
  }
  if (state.page === 'contact.html') {
    return title('Kết nối với SportZone') + `<div class="shopping"><div><h2>Chúng mình luôn lắng nghe.</h2><p class="muted" style="margin-top:20px">Bạn cần chọn size, tìm trang bị hoặc góp ý về trải nghiệm mua sắm? Để lại nội dung bên cạnh.</p><div class="notice">Yêu cầu sẽ được lưu và hiển thị cho quản trị viên cửa hàng.</div></div><form class="panel" id="contact-form">${field('Họ và tên', 'name')}${field('Email', 'email', 'email')}<label class="field">Nội dung<textarea name="message" required minlength="10" maxlength="1000"></textarea></label><button class="btn">Gửi yêu cầu<i class="arr" aria-hidden="true"></i></button></form></div>`;
  }
  if (state.page === 'services.html') {
    return title('Giao hàng & đổi trả') + '<div class="text-page"><h2>01. Giao hàng</h2><p>Phí giao hàng là 30.000đ; miễn phí với đơn từ 1.000.000đ. Đơn được lưu tại cửa hàng và xử lý bởi quản trị viên; chưa tích hợp tự động với đơn vị vận chuyển.</p><h2>02. Đổi trả</h2><p>Chính sách mẫu: tiếp nhận yêu cầu đổi trả trong 7 ngày, sản phẩm chưa sử dụng, còn nhãn và phụ kiện. Vui lòng dùng trang liên hệ để gửi yêu cầu.</p><h2>03. Mã giảm giá</h2><p><span data-offer-policy></span> Mỗi đơn sử dụng một mã theo điều kiện áp dụng.</p><h2>04. Tài khoản và dữ liệu</h2><p>Tài khoản, giỏ hàng khi đăng nhập, đơn hàng và đánh giá được lưu tại cửa hàng. Đăng nhập cùng tài khoản để xem dữ liệu trên thiết bị khác.</p><a class="btn" href="contact.html">Liên hệ hỗ trợ<i class="arr" aria-hidden="true"></i></a></div>';
  }
  return title('Vận động theo cách của bạn.') + '<div class="editorial"><div class="media"><img src="assets/img/hero.jpg" alt="Chạy bộ cùng cộng đồng"></div><div class="copy"><div class="eyebrow">Our story</div><h2>Đam mê không<br>có vạch đích.</h2><p>SportZone là dự án cửa hàng thể thao dành cho những ai tìm thấy niềm vui trong chuyển động. Từ chạy bộ, bóng rổ đến cầu lông, mỗi danh mục là một lời mời bắt đầu.</p><a class="btn" href="products.html">Tìm trang bị của bạn<i class="arr" aria-hidden="true"></i></a></div></div><div class="text-page"><h2>Rõ ràng trong từng lựa chọn.</h2><p>Danh mục giữ lại dữ liệu sản phẩm từ dự án gốc. Giá và size mang tính tham khảo học tập. Đây không phải website đại diện chính thức của các thương hiệu.</p></div>';
}

// Xử lý nhấp: xóa bộ lọc sản phẩm.
export const productClickHandlers = {
  'reset-filters'() { ['q', 'cat', 'brand', 'price'].forEach(x => { $('#filter-' + x).value = ''; }); $('#filter-sort').value = 'default'; filter(); },
};
