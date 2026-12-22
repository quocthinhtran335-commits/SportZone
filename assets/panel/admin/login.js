const $ = s => document.querySelector(s);
const errBox = $('#err'), noteBox = $('#who-note'), form = $('#login-form'), submit = $('#submit');
const next = new URLSearchParams(location.search).get('next');
const nextNorm = (next || '').replace(/^([a-z0-9-]+)\.php$/i, '$1.html');
let csrf = '';

const destFor = role => {
  if (role === 'ADMIN') return (nextNorm === 'admin.html' || nextNorm === 'staff.html') ? nextNorm : 'admin.html';
  if (role === 'STAFF') return 'staff.html';
  return null;
};

function showErr(msg) {
  errBox.textContent = msg;
  errBox.hidden = false;
  const p = $('#panel');
  p.classList.remove('shake');
  void p.offsetWidth;
  p.classList.add('shake');
}
function clearErr() { errBox.hidden = true; }

async function me() {
  const r = await fetch('../api/admin.php?action=me', { credentials: 'same-origin', cache: 'no-store' });
  const j = await r.json();
  if (r.ok && j?.ok) { csrf = j.data.csrf; return j.data.user; }
  return null;
}

// Đã đăng nhập sẵn bằng tài khoản nội bộ thì vào thẳng trang làm việc.
(async () => {
  try {
    const u = await me();
    if (!u) return;
    const dest = destFor(u.role);
    if (dest) { location.replace(dest); return; }
    noteBox.textContent = 'Bạn đang đăng nhập bằng tài khoản khách (' + u.email + '). Hãy nhập tài khoản nhân viên hoặc quản trị viên để vào khu vực làm việc.';
    noteBox.hidden = false;
  } catch { /* chưa kết nối được máy chủ — cứ để khách nhập form */ }
})();

$('#pw-eye').addEventListener('click', () => {
  const pw = $('#pw');
  const show = pw.type === 'password';
  pw.type = show ? 'text' : 'password';
  $('#pw-eye').textContent = show ? '🙈' : '👁';
  $('#pw-eye').setAttribute('aria-label', show ? 'Ẩn mật khẩu' : 'Hiện mật khẩu');
  pw.focus();
});

const syncCaps = e => { $('#caps').hidden = !(e.getModifierState && e.getModifierState('CapsLock')); };
$('#pw').addEventListener('keyup', syncCaps);
$('#pw').addEventListener('keydown', syncCaps);

form.addEventListener('submit', async e => {
  e.preventDefault();
  clearErr();
  const email = form.elements.email.value.trim();
  const password = form.elements.password.value;
  if (!email || !password) { showErr('Hãy nhập email và mật khẩu.'); return; }
  submit.disabled = true; submit.textContent = 'Đang đăng nhập…';
  try {
    if (!csrf) await me();
    if (!csrf) { showErr('Không lấy được phiên đăng nhập. Vui lòng thử lại.'); return; }
    const r = await fetch('../api/index.php?action=login', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ email, password }),
    });
    const j = await r.json().catch(() => null);
    if (r.status === 403 && j?.code === 'CSRF_INVALID') {
      csrf = '';
      try {
        const current = await me();
        const dest = current && destFor(current.role);
        if (dest) { location.replace(dest); return; }
      } catch { /* lần bấm tiếp theo sẽ thử lấy token mới */ }
      showErr('Phiên đăng nhập đã thay đổi. Vui lòng bấm Đăng nhập lại.');
      return;
    }
    if (!r.ok || !j || !j.ok) { showErr((j && j.error) || 'Không đăng nhập được. Kiểm tra lại email và mật khẩu.'); return; }
    const u = await me();
    const dest = u && destFor(u.role);
    if (dest) { location.replace(dest); return; }
    showErr('Tài khoản khách hàng không có quyền vào khu vực này. Hãy dùng tài khoản nhân viên hoặc quản trị viên.');
  } catch {
    showErr('Không kết nối được máy chủ. Kiểm tra Apache và MySQL trong XAMPP rồi thử lại.');
  } finally {
    submit.disabled = false; submit.textContent = 'Đăng nhập vào hệ thống';
  }
});
