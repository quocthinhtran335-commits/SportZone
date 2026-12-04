// Đăng nhập, đăng ký, xác thực email, đặt lại mật khẩu và hồ sơ cá nhân.
import { state, $, esc, user, title, empty, field, notify, request, mutate } from './api.js';

export function authNotice() {
  const v = state.params.get('verified'), k = state.params.get('kicked');
  if (v) return '<div class="notice">Email đã được xác thực. Hãy đăng nhập để tiếp tục.</div>';
  if (k) return '<div class="notice bad" role="alert">Tài khoản vừa được đăng nhập ở thiết bị khác. Phiên này đã bị đóng.</div>';
  return '';
}

export function auth(kind) {
  const signup = kind === 'signup', forgot = kind === 'forgot';
  return `
    <section class="auth">
      <div class="auth-picture">
        <img src="assets/img/hero.jpg" alt="Chạy bộ cùng nhau">
        <div>
          <div class="eyebrow">Your next chapter</div>
          <h2>Mỗi hành trình<br>bắt đầu từ bạn.</h2>
          <p style="margin-top:20px">SportZone — Move your own way.</p>
        </div>
      </div>
      <div class="auth-form">
        <div class="eyebrow">SportZone members</div>
        <h1>${signup ? 'Tạo tài khoản' : forgot ? 'Quên mật khẩu?' : 'Chào mừng trở lại.'}</h1>
        <p>${signup ? 'Lưu đơn hàng và chia sẻ trải nghiệm thể thao.' : forgot ? 'Nhập email đã đăng ký, chúng tôi sẽ gửi liên kết đặt lại mật khẩu.' : 'Đăng nhập để tiếp tục hành trình của bạn.'}</p>
        ${!signup ? authNotice() : ''}
        <form id="${kind}-form">
          ${signup ? field('Họ và tên', 'name', 'text', '', 'maxlength="80" autocomplete="name"') : ''}
          ${field('Email', 'email', 'email', '', 'autocomplete="email"')}
          ${!forgot ? field('Mật khẩu', 'password', 'password', '', 'minlength="8" maxlength="72" autocomplete="' + (signup ? 'new-password' : 'current-password') + '"') : ''}
          ${signup ? field('Nhập lại mật khẩu', 'confirm', 'password', '', 'minlength="8" maxlength="72" autocomplete="new-password"') : ''}
          <div id="form-error" class="error" role="alert"></div>
          <button class="btn">${signup ? 'Đăng ký tài khoản' : forgot ? 'Gửi liên kết đặt lại' : 'Đăng nhập'}<i class="arr" aria-hidden="true"></i></button>
        </form>
        <div id="reset-area"></div>
        ${forgot
          ? '<a class="link" href="login.html">Quay lại đăng nhập</a>'
          : `
            <div style="display:flex;justify-content:space-between;gap:12px">
              <a class="link" href="${signup ? 'login' : 'signup'}.html?next=${encodeURIComponent(state.params.get('next') || 'profile.html')}">${signup ? 'Đã có tài khoản? Đăng nhập' : 'Chưa có tài khoản? Đăng ký'}</a>
              ${!signup ? '<a class="link" href="forgot-password.html">Quên mật khẩu</a>' : ''}
            </div>
          `}
        ${!signup ? '<p style="margin-top:14px"><a class="link" href="../admin/admin-login.html">Đăng nhập dành cho quản trị viên / nhân viên →</a></p>' : ''}
        <div class="notice">Thông tin tài khoản được lưu tại cửa hàng. Dùng mật khẩu từ 8 ký tự.</div>
      </div>
    </section>
  `;
}

export function accountMenu() {
  return `<aside class="account-menu"><strong>Xin chào, ${esc(user().name)}</strong><a href="profile.html">Hồ sơ cá nhân<i class="arr" aria-hidden="true"></i></a><a href="orders.html">Đơn hàng của tôi<i class="arr" aria-hidden="true"></i></a><a href="wishlist.html">Sản phẩm yêu thích<i class="arr" aria-hidden="true"></i></a><a href="cart.html">Giỏ hàng<i class="arr" aria-hidden="true"></i></a><button data-action="logout">Đăng xuất</button></aside>`;
}

export function requireLogin() {
  return empty('Đăng nhập để tiếp tục', 'Tài khoản giúp bạn quản lý thông tin và lịch sử mua hàng.', 'login.html?next=' + encodeURIComponent(state.page), 'Đăng nhập');
}

export function profile() {
  if (!user()) return title('Tài khoản của bạn') + requireLogin();
  const u = user();
  return title('Hồ sơ cá nhân') + `<div class="account-layout">${accountMenu()}<form class="panel" id="profile-form"><h2>Thông tin của bạn</h2><div class="two">${field('Họ và tên', 'name', 'text', u.name, 'maxlength="80"')}${field('Số điện thoại', 'phone', 'tel', u.phone || '', 'pattern="[0-9]{9,11}"')}</div><label class="field">Email<input value="${esc(u.email)}" disabled></label>${field('Địa chỉ giao hàng', 'address', 'text', u.address || '', 'minlength="10" maxlength="250"')}<button class="btn">Lưu thay đổi</button></form></div>`;
}

export function nextAfterLogin() {
  const n = state.params.get('next') || '';
  const normalized = n.replace(/^([a-z0-9-]+)\.php(?=$|\?)/i, '$1.html');
  if (/^payment\.html\?(?:provider=vnpay&)?order=[A-Za-z0-9_-]{1,40}$/.test(normalized)) { location.href = normalized; return; }
  if (/^product\.html\?id=[a-z0-9-]{1,150}$/.test(normalized)) { location.href = normalized; return; }
  if (normalized === 'admin.html') { location.href = '../admin/admin.html'; return; }
  location.href = ['checkout.html', 'orders.html', 'profile.html', 'wishlist.html'].includes(normalized) ? normalized : 'profile.html';
}

export async function resendVerify() {
  const b = $('#resend-verify');
  if (!b) return;
  const email = b.dataset.email || '';
  const label = b.textContent;
  b.disabled = true;
  b.textContent = 'Đang gửi…';
  try {
    await request('resend_verification', { email });
    notify('Nếu tài khoản chưa xác thực, email đã được gửi. Kiểm tra hộp thư.');
  } catch (err) {
    notify(err.message);
  }
  let n = 60;
  b.textContent = 'Gửi lại sau ' + n + 's';
  const t = setInterval(() => {
    n--;
    if (n <= 0) { clearInterval(t); b.disabled = false; b.textContent = label; }
    else b.textContent = 'Gửi lại sau ' + n + 's';
  }, 1000);
}

export function showVerifyGate(email, sent, message) {
  const form = $('.auth-form');
  if (!form) return;
  form.innerHTML = `<div class="eyebrow">SportZone members</div><h1>Kiểm tra hộp thư</h1><p>Chúng tôi đã gửi email hướng dẫn tới <b>${esc(email)}</b>. Hãy kiểm tra hộp thư để xác thực tài khoản (hoặc đăng nhập / đặt lại mật khẩu nếu bạn đã đăng ký trước đó).</p>${sent === false ? '<div class="notice bad" role="alert">Chưa gửi được email xác thực. Hãy kiểm tra cấu hình máy chủ hoặc thử gửi lại.</div>' : ''}${message ? `<div class="notice bad" role="alert">${esc(message)}</div>` : ''}<div style="display:flex;gap:10px;flex-wrap:wrap;margin:14px 0"><button class="btn" type="button" id="resend-verify" data-email="${esc(email)}">Gửi lại email xác thực</button><a class="btn" href="login.html">Về đăng nhập</a></div><p class="muted">Liên kết có hiệu lực 24 giờ và chỉ dùng được một lần.</p>`;
  $('#resend-verify').onclick = resendVerify;
}

export function showLoginUnverified(email, message) {
  const box = $('#reset-area');
  if (!box) return;
  box.innerHTML = `<div class="notice bad" role="alert">${esc(message)}</div><p class="muted">Gửi lại liên kết xác thực tới <b>${esc(email)}</b>:</p><button class="btn" type="button" id="resend-verify" data-email="${esc(email)}">Gửi lại email</button>`;
  $('#resend-verify').onclick = resendVerify;
}

export function showResetRequested(email) {
  const form = $('.auth-form');
  if (!form) return;
  form.innerHTML = `<div class="eyebrow">SportZone members</div><h1>Kiểm tra hộp thư</h1><p>Nếu <b>${esc(email)}</b> đã đăng ký, chúng tôi đã gửi liên kết đặt lại mật khẩu tới địa chỉ này.</p><p class="muted">Liên kết có hiệu lực 60 phút và chỉ dùng được một lần. Nếu chưa thấy thư, hãy kiểm tra thư rác hoặc thử lại sau ít phút.</p><p><a class="btn" href="login.html">Về đăng nhập</a></p>`;
}

export function resetPassword() {
  return title('Đặt lại mật khẩu', 'Tạo mật khẩu mới cho tài khoản SportZone.') + '<div class="panel" style="max-width:620px"><div id="reset-box"><p>Đang tải biểu mẫu…</p></div></div>';
}

export function runResetPassword() {
  const box = $('#reset-box');
  if (!box) return;
  const token = state.params.get('token') || '';
  if (!/^[a-f0-9]{64}$/i.test(token)) {
    box.innerHTML = '<h2 style="margin-top:0">Liên kết không hợp lệ</h2><div class="notice bad" role="alert">Liên kết đặt lại mật khẩu không đúng hoặc đã bị cắt khi sao chép.</div><p><a class="btn" href="forgot-password.html">Yêu cầu liên kết mới</a></p>';
    return;
  }
  box.innerHTML = `<h2 style="margin-top:0">Tạo mật khẩu mới</h2><form id="reset-password-form"><input type="hidden" name="token" value="${esc(token)}">${field('Mật khẩu mới', 'password', 'password', '', 'minlength="8" maxlength="72" autocomplete="new-password"')}${field('Nhập lại mật khẩu', 'confirm', 'password', '', 'minlength="8" maxlength="72" autocomplete="new-password"')}<div id="form-error" class="error" role="alert"></div><button class="btn">Lưu mật khẩu mới<i class="arr" aria-hidden="true"></i></button></form><p class="muted" style="margin-top:14px"><a class="link" href="forgot-password.html">Yêu cầu liên kết mới</a></p>`;
}

export function showResetComplete() {
  const box = $('#reset-box');
  if (!box) return;
  box.innerHTML = '<h2 style="margin-top:0">Đã đổi mật khẩu</h2><p>Mật khẩu mới đã được lưu. Các phiên đăng nhập cũ đã bị đăng xuất.</p><p><a class="btn" href="login.html">Đăng nhập</a></p>';
  if (location.search) history.replaceState(null, '', location.pathname);
}

export function verifyEmail() {
  return title('Xác thực email', 'Hoàn tất bước cuối để kích hoạt tài khoản SportZone.') + '<div class="panel" style="max-width:620px"><div id="verify-box"><p>Đang xác thực liên kết…</p></div></div>';
}

export async function runVerifyEmail() {
  const box = $('#verify-box');
  if (!box) return;
  const token = state.params.get('token') || '';
  if (!/^[a-f0-9]{64}$/i.test(token)) {
    box.innerHTML = '<h2 style="margin-top:0">Liên kết không hợp lệ</h2><div class="notice bad" role="alert">Liên kết xác thực không đúng hoặc đã bị cắt khi sao chép.</div><p><a class="btn" href="login.html">Về đăng nhập</a></p>';
    return;
  }
  try {
    const r = await request('verify_email', { token });
    if (location.search) history.replaceState(null, '', location.pathname);
    box.innerHTML = `<h2 style="margin-top:0">Xác thực thành công</h2><p>Email <b>${esc(r.email)}</b> đã được xác thực. Bạn có thể đăng nhập ngay.</p><p><a class="btn" href="login.html?verified=1">Đăng nhập</a></p>`;
  } catch (err) {
    const canResend = err.code === 'TOKEN_EXPIRED' || err.code === 'TOKEN_REVOKED';
    box.innerHTML = `<h2 style="margin-top:0">Chưa thể xác thực</h2><div class="notice bad" role="alert">${esc(err.message)}</div>${canResend ? `<p class="muted">Nhập email để nhận liên kết mới:</p>${field('Email', 'email', 'email', '', 'autocomplete="email"')}<button class="btn" type="button" id="resend-verify">Gửi lại email xác thực</button>` : '<p><a class="btn" href="login.html">Về đăng nhập</a></p>'}`;
    const b = $('#resend-verify');
    if (b) {
      b.onclick = () => {
        const input = box.querySelector('input[name="email"]');
        const email = (input && input.value ? input.value : '').trim();
        if (!email) { notify('Nhập email của bạn.'); return; }
        b.dataset.email = email;
        resendVerify();
      };
    }
  }
}

// Xử lý nhấp: đăng xuất (chạy trong khối khóa state.busy).
export const authClickHandlers = {
  async logout() { await mutate('logout', {}, false); location.href = 'login.html'; },
};

// Xử lý gửi form: đăng ký, quên/đặt lại mật khẩu, đăng nhập, hồ sơ.
export const authFormHandlers = {
  async 'signup-form'(data) { const r = await request('signup', data); showVerifyGate(r.email, r.verifySent); },
  async 'forgot-form'(data) { await request('forgot_password', data); showResetRequested(data.email); },
  async 'reset-password-form'(data) { await request('reset_password', data); showResetComplete(); },
  async 'login-form'(data) {
    try { await mutate('login', data, false); nextAfterLogin(); }
    catch (err) { if (err.code === 'EMAIL_UNVERIFIED') { showLoginUnverified(data.email, err.message); return; } throw err; }
  },
  async 'profile-form'(data) { await mutate('profile', data); notify('Đã lưu hồ sơ'); },
};