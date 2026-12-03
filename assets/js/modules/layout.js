// Khung giao diện chung: đầu trang và chân trang.
import { state, user, icon, brand } from './api.js';

export function header() {
  return `
    <div class="topline">
      Mỗi ngày một bước tiến. <span>Ưu đãi 10% với mã SPORT10</span>
    </div>
    <header>
      <div class="wrap nav">
        ${brand()}
        <nav id="nav">
          <a href="index.html">Trang chủ</a>
          <a href="products.html">Sản phẩm</a>
          <a href="about.html">Về SportZone</a>
          <a href="orders.html">Đơn hàng</a>
          ${user()?.role === 'ADMIN' ? '<a href="../admin/admin.html">Quản trị</a>' : ''}
        </nav>
        <div class="actions">
          <button class="icon" data-action="search" aria-label="Tìm kiếm">${icon('search')}</button>
          <a class="icon" href="${user() ? 'profile' : 'login'}.html" aria-label="Tài khoản">${icon('user')}</a>
          <a class="icon" href="cart.html" aria-label="Giỏ hàng">
            ${icon('bag')}<span class="count" data-count>${state.cart.reduce((s, x) => s + x.qty, 0)}</span>
          </a>
          <button class="icon mobile-menu" data-action="menu" aria-label="Mở menu">${icon('menu')}</button>
        </div>
      </div>
      <div class="searchbar" id="searchbar">
        <form class="wrap" action="products.html">
          <input name="q" aria-label="Tìm sản phẩm" placeholder="Tìm tên sản phẩm, thương hiệu, môn thể thao…">
          <button class="btn">Tìm kiếm</button>
        </form>
      </div>
    </header>
  `;
}

export function footer() {
  return `
    <footer class="footer">
      <div class="wrap">
        <div class="footer-grid">
          <div>
            ${brand()}
            <p>Trang bị cho đam mê.<br>Đồng hành cùng mọi chuyển động của bạn.</p>
          </div>
          <div>
            <h3>Khám phá</h3>
            <a href="products.html">Tất cả sản phẩm</a>
            <a href="running-shoes.html">Giày chạy bộ</a>
            <a href="badminton.html">Cầu lông</a>
          </div>
          <div>
            <h3>Hỗ trợ</h3>
            <a href="services.html">Giao hàng & đổi trả</a>
            <a href="contact.html">Liên hệ</a>
            <a href="orders.html">Theo dõi đơn hàng</a>
          </div>
          <div>
            <h3>SportZone</h3>
            <a href="about.html">Câu chuyện của chúng tôi</a>
            <a href="gallery.html">Cảm hứng thể thao</a>
            <a href="profile.html">Tài khoản của bạn</a>
          </div>
        </div>
        <div class="footnote">
          <span>© 2026 SportZone. Move your own way.</span>
          <span>SportZone · Quản lý đơn hàng và tài khoản trực tuyến.</span>
        </div>
      </div>
    </footer>
  `;
}
