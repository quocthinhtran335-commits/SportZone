// Điểm khởi chạy Frontend SportZone: khung giao diện, định tuyến trang và gắn sự kiện.
import { state, setRenderHook, normalizePage, $, esc, money, user, icon, title, empty, fixMedia, fit, notify, request, refresh, mutate, safePaymentUrl } from './modules/api.js';
import { auth, profile, resetPassword, runResetPassword, verifyEmail, runVerifyEmail, authClickHandlers, authFormHandlers } from './modules/auth.js';
import { cats, home, catalog, filter, detail, updateVariant, info, productClickHandlers } from './modules/products.js';
import { cartPage, cartClickHandlers, cartFormHandlers } from './modules/cart.js';
import { chatWidget, initChat } from './modules/chat.js';
import { header, footer } from './modules/layout.js';
import { uiClickHandlers, syncOffers } from './modules/ui.js';
import { wishlistPage, wishlistClickHandlers } from './modules/wishlist.js';
import { orders, orderClickHandlers, orderLockedClickHandlers, returnForm } from './modules/orders.js';
import { reviewForm, contactForm } from './modules/forms.js';
import { checkout, checkoutForm } from './modules/checkout.js';
import { initRealtime } from './modules/realtime.js';

// Cầu nối global cho các script thanh toán classic (pages/payment.js, legacy/vnpay-legacy.js).
Object.assign(window, {
  $, esc, money, icon, title, empty, fit, user, request, mutate, notify, safePaymentUrl,
  params: state.params,
  stateData: state.data,
});

// Nhấp chạy ngay, không khóa state.busy.
const immediateClickHandlers = { ...uiClickHandlers, ...productClickHandlers, ...wishlistClickHandlers, ...orderClickHandlers };
// Nhấp chạy trong khối khóa state.busy.
const lockedClickHandlers = { ...cartClickHandlers, ...authClickHandlers, ...orderLockedClickHandlers };
// Gửi form theo id.
const formHandlers = { ...cartFormHandlers, ...authFormHandlers, 'checkout-form': checkoutForm, 'review-form': reviewForm, 'contact-form': contactForm };

function render() {
  const p = state.page;
  // Một lần vẽ lại (ví dụ sau khi gửi đánh giá) không được đổi lựa chọn mua hàng.
  const oldForm = p === 'product.html' ? $('#add-form') : null;
  const selection = oldForm ? {
    product: oldForm.dataset.product,
    variantId: oldForm.querySelector('[name="size"]:checked')?.dataset.variantId,
    qty: oldForm.querySelector('[name="qty"]')?.value,
  } : null;
  const content =
    p === 'index.html' ? home()
    : (p === 'products.html' || cats.some(c => p === c[0] + '.html')) ? catalog()
    : p === 'product.html' ? detail(selection)
    : p === 'cart.html' ? cartPage()
    : p === 'checkout.html' ? checkout()
    : p === 'payment.html' ? (typeof window.paymentPage === 'function' ? window.paymentPage() : '')
    : p === 'profile.html' ? profile()
    : p === 'orders.html' ? orders()
    : p === 'verify-email.html' ? verifyEmail()
    : p === 'reset-password.html' ? resetPassword()
    : p === 'wishlist.html' ? wishlistPage()
    : p === 'login.html' ? auth('login')
    : p === 'signup.html' ? auth('signup')
    : p === 'forgot-password.html' ? auth('forgot')
    : info();

  document.body.innerHTML = fixMedia(
    '<a class="skip" href="#main">Bỏ qua điều hướng</a>' +
    header() +
    `<main class="wrap" id="main">${content}</main>` +
    footer() +
    '<div class="toast hidden" id="toast" role="status"></div>' +
    chatWidget(),
  );
  document.querySelectorAll('.photo img, .detail-photo img').forEach(img => {
    if (img.complete && img.naturalWidth) fit(img);
  });
  document.title = ($('#main h1')?.textContent || 'Trang chủ') + ' | SportZone';
  if ($('#results')) filter();
  if ($('#add-form')) updateVariant();
  document.querySelectorAll('.nav nav a').forEach(a => {
    if (normalizePage(a.getAttribute('href')) === p) a.classList.add('active');
  });
  if (p === 'payment.html' && typeof window.initPaymentPage === 'function') window.initPaymentPage();
  syncOffers();
  initChat();
  initRealtime();
}

setRenderHook(render, syncOffers);

document.addEventListener('load', e => {
  const img = e.target;
  if (img?.tagName === 'IMG' && img.closest('.photo,.detail-photo')) fit(img);
}, true);
document.addEventListener('error', e => {
  const img = e.target;
  if (img?.tagName === 'IMG' && !img.dataset.fb) {
    img.dataset.fb = '1';
    img.src = '../assets/icons/product-placeholder.svg';
  }
}, true);

document.addEventListener('input', e => { if (e.target.id === 'filter-q') filter(); });
document.addEventListener('change', e => {
  if (e.target.id.startsWith('filter-') && e.target.id !== 'filter-q') filter();
  if (e.target.name === 'size') updateVariant();
});

document.addEventListener('click', async e => {
  const b = e.target.closest('[data-action]');
  if (!b || state.busy) return;
  const a = b.dataset.action;
  if (immediateClickHandlers[a]) { await immediateClickHandlers[a](b, a); return; }
  state.busy = true; b.disabled = true;
  try { await lockedClickHandlers[a]?.(b, a); }
  catch (err) { notify(err.message); }
  finally { state.busy = false; b.disabled = false; }
});

document.addEventListener('submit', async e => {
  const f = e.target;
  if (f.classList && f.classList.contains('return-form')) { e.preventDefault(); await returnForm(f, e); return; }
  if (!f.id) return;
  e.preventDefault();
  if (state.busy) return;
  if (f.id === 'add-form' && !updateVariant()) { notify('Chọn size còn hàng trước khi mua.'); return; }
  const data = Object.fromEntries(new FormData(f));
  const button = e.submitter;
  state.busy = true; if (button) button.disabled = true;
  try {
    await formHandlers[f.id]?.(data, { f, button });
  } catch (err) {
    if ($('#form-error')) $('#form-error').textContent = err.message;
    else notify(err.message);
  } finally {
    state.busy = false;
    if (f.id === 'add-form' && f.isConnected) updateVariant();
    else if (button) button.disabled = false;
  }
});

addEventListener('scroll', () => document.querySelector('header')?.classList.toggle('scrolled', scrollY > 8), { passive: true });

async function start() {
  try {
    await refresh();
    render();
    if (state.page === 'verify-email.html') runVerifyEmail();
    if (state.page === 'reset-password.html') runResetPassword();
    if (state.data.warning) notify(state.data.warning);
  } catch (err) {
    document.body.innerHTML = '<main class="wrap" style="padding:50px 20px"><h1>Chưa kết nối được cửa hàng</h1><p>' + esc(err.message) + '</p><p>Bật Apache và MySQL, import database/01_install_new.sql theo hướng dẫn trong README.md rồi kiểm tra api/core/config.php.</p><button class="btn" id="boot-retry" type="button">Thử lại</button></main>';
    document.getElementById('boot-retry')?.addEventListener('click', () => location.reload());
  }
}
start();
