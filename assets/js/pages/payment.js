'use strict';
const qrBrand = () => '<span class="vietqr-brand"><b>Viet<span>QR</span></b><small>CHUYỂN KHOẢN NGÂN HÀNG</small></span>';
const scanIcon = () => '<svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 3H3v7M22 3h7v7M3 22v7h7M29 22v7h-7M1 16h30"/><rect x="8" y="8" width="5" height="5" rx="1"/><rect x="19" y="8" width="5" height="5" rx="1"/><path d="M8 20h5v4H8zM19 20h5v4h-5z"/></svg>';
let qrTimer, qrClock, qrLoading = false, qrLastView = '', qrCurrent = null, qrPolls = 0;
let qrLifecycle, qrExpiryRefreshPending = false, qrExpiryKey = '';

const qrRemainingMs = p => Date.parse(p.expiresAt) - Date.parse(p.serverTime);
const qrPageIsCurrent = (lifecycle, content) => lifecycle === qrLifecycle && !lifecycle.signal.aborted && $('#qr-content') === content;
const setQRFeedback = text => { const node = $('#qr-feedback'); if (node) node.textContent = text; };

function resetQRPage() {
  qrLifecycle?.abort();
  qrLifecycle = null;
  clearTimeout(qrTimer); clearInterval(qrClock);
  qrLoading = false; qrPolls = 0; qrLastView = ''; qrCurrent = null;
  qrExpiryRefreshPending = false; qrExpiryKey = '';
}

function scheduleQRRefresh(lifecycle, content, delay, expiry = false) {
  clearTimeout(qrTimer);
  qrTimer = setTimeout(() => {
    if (!qrPageIsCurrent(lifecycle, content) || qrLoading) return;
    if (!expiry) qrPolls++;
    loadQR(false, expiry);
  }, delay);
}

function queueQRExpiryRefresh(lifecycle, content) {
  if (!qrExpiryRefreshPending || qrLoading || !qrPageIsCurrent(lifecycle, content)) return;
  qrExpiryRefreshPending = false;
  scheduleQRRefresh(lifecycle, content, 0, true);
}

function checkoutPaymentMethods() {
  const v = stateData?.vietqr || {};
  return `<fieldset class="payment-methods"><legend>Phương thức thanh toán</legend>
    <label class="payment-option"><input type="radio" name="payment" value="cod" checked><span class="payment-option-icon">${icon('truck')}</span><span class="payment-option-copy"><strong>Thanh toán khi nhận hàng</strong><small>Thanh toán tiền mặt khi đơn hàng được giao.</small></span><span class="payment-tag">COD</span></label>
    <label class="payment-option ${v.enabled ? '' : 'is-unavailable'}"><input type="radio" name="payment" value="vietqr" ${v.enabled ? '' : 'disabled'} aria-describedby="qr-availability"><span class="payment-option-icon vnpay-icon">${scanIcon()}</span><span class="payment-option-copy"><strong>Chuyển khoản qua VietQR</strong><small id="qr-availability">${v.enabled ? (v.automatic ? 'Quét mã · Tự động xác nhận khi nhận tiền.' : `Quét mã vào ${esc(v.bankName)} · Cửa hàng xác nhận khoản chuyển.`) : 'VietQR đang được thiết lập.'}</small></span>${qrBrand()}</label>
    ${stateData?.bank?.enabled ? `<label class="payment-option"><input type="radio" name="payment" value="bank"><span class="payment-option-copy"><strong>Chuyển khoản ngân hàng</strong><small>Cửa hàng kiểm tra và xác nhận khoản chuyển.</small></span></label>` : ''}
    <div id="payment-hint" class="payment-hint" aria-live="polite">Bạn thanh toán khi nhận hàng. Cửa hàng sẽ liên hệ xác nhận đơn.</div></fieldset>`;
}

function updatePaymentChoice() {
  const method = $('#checkout-form input[name="payment"]:checked')?.value;
  const hint = $('#payment-hint'); if (!hint) return;
  hint.innerHTML = method === 'vietqr'
    ? `<div class="payment-hint-title">${icon('shield')} Quét mã ngay trên SportZone</div><p>Mã QR tự điền số tiền và nội dung chuyển khoản của đơn hàng. ${stateData?.vietqr?.automatic ? 'Trang sẽ tự cập nhật khi ngân hàng xác nhận tiền về qua PayOS.' : 'Cửa hàng kiểm tra tiền về trước khi xác nhận thanh toán.'}</p>`
    : method === 'bank' ? 'Thông tin chuyển khoản hiển thị sau khi đặt hàng. Cửa hàng kiểm tra khoản chuyển và xác nhận.'
    : 'Bạn thanh toán khi nhận hàng. Cửa hàng sẽ liên hệ xác nhận đơn.';
  if ($('#checkout-form[data-reload-cart]')) return;
  const label = $('#checkout-submit-label');
  if (label) label.textContent = method === 'vietqr' ? 'Đặt hàng & xem mã VietQR' : 'Xác nhận đặt hàng';
}

function paymentPage() {
  if (params.get('provider') === 'vnpay') return legacyVnpayPage();
  const code = params.get('order') || '';
  if (!user()) return title('Thanh toán VietQR') + empty('Đăng nhập để xem giao dịch', 'Xem mã QR và trạng thái của đơn hàng trong tài khoản của bạn.', 'login.html?next=' + encodeURIComponent('payment.html?order=' + encodeURIComponent(code)), 'Đăng nhập');
  return title('Quét mã. Hoàn tất đơn hàng.', 'Thanh toán nhanh bằng ứng dụng ngân hàng của bạn.') + `<div class="payment-layout"><section class="payment-panel" aria-labelledby="payment-heading"><div class="payment-panel-top">${qrBrand()}<span class="payment-secure">${icon('shield')} Đúng đơn · Đúng số tiền</span></div><div id="qr-content" aria-live="polite"><p class="payment-loading">Đang chuẩn bị mã thanh toán…</p></div></section><aside class="payment-guide"><div class="eyebrow">CHUYỂN KHOẢN VỚI VIETQR</div><h2>Mở app ngân hàng.<br>Quét là xong.</h2><ol><li><strong>Quét mã QR trên màn hình</strong><p>Mở ứng dụng ngân hàng, chọn Quét QR. Nếu dùng cùng điện thoại, lưu ảnh QR rồi chọn ảnh trong ứng dụng ngân hàng.</p></li><li><strong>Kiểm tra thông tin người nhận</strong><p>Đối chiếu tên chủ tài khoản, số tài khoản và số tiền. Giữ nguyên nội dung chuyển khoản để xác định đúng đơn.</p></li><li><strong>Xác nhận chuyển khoản</strong><p id="qr-guide-status">Quay lại trang này để theo dõi trạng thái thanh toán.</p></li></ol><div class="payment-guide-note">${icon('shield')}<p>SportZone không yêu cầu mật khẩu hoặc mã OTP ngân hàng của bạn.</p></div><a href="orders.html" class="link">Xem đơn hàng của tôi <i class="arr" aria-hidden="true"></i></a></aside></div>`;
}

function qrCopyRow(label, value, copyValue = value) {
  return `<div class="qr-info-row"><div><span>${label}</span><strong>${esc(value)}</strong></div><button type="button" class="qr-copy" data-qr-copy="${esc(copyValue)}" aria-label="Sao chép ${label.toLowerCase()}">Sao chép</button></div>`;
}

function qrView(p) {
  const imageUrl = safePaymentUrl(p.imageUrl), checkoutUrl = safePaymentUrl(p.checkoutUrl);
  const closed = ['CANCELLED', 'RETURNED'].includes(p.orderStatus) || p.status === 'CANCELLED';
  const waiting = p.status === 'PENDING' && !closed && !p.expired;
  let heading = 'Quét mã để thanh toán', message = p.automatic ? 'Tự động cập nhật khi nhận xác nhận tiền về qua PayOS.' : 'Cửa hàng sẽ kiểm tra và xác nhận khoản chuyển của bạn.';
  if (p.status === 'SUCCESS') { heading = 'Thanh toán thành công'; message = closed ? 'Đã nhận tiền cho đơn đã đóng. Cửa hàng sẽ xử lý hoàn tiền cho bạn.' : 'Đã nhận đủ tiền. Cửa hàng sẽ sớm xác nhận và chuẩn bị đơn hàng.'; }
  else if (closed) { heading = 'Đơn hàng đã đóng'; message = 'Vui lòng không chuyển tiền cho đơn hàng này.'; }
  else if (p.expired) { heading = 'Phiên thanh toán đã hết hạn'; message = 'Nếu vừa chuyển tiền, hãy kiểm tra trạng thái hoặc liên hệ cửa hàng. Không chuyển khoản lần nữa.'; }
  else if (p.status === 'FAILED') { heading = 'Chưa xác nhận được thanh toán'; message = 'Vui lòng liên hệ cửa hàng nếu tài khoản đã bị trừ tiền.'; }
  return `<div class="payment-state ${p.status === 'SUCCESS' ? 'is-success' : closed || p.expired ? 'is-warning' : ''}">${p.status === 'SUCCESS' ? `<div class="payment-state-icon">${icon('shield')}</div>` : ''}<h2 id="payment-heading">${heading}</h2><p>${message}</p></div>
    ${waiting ? `<div class="qr-display"><div id="qr-code">${imageUrl ? `<img id="vietqr-image" src="${esc(imageUrl)}" alt="Mã VietQR thanh toán đơn ${esc(p.id)}" width="280" height="280" referrerpolicy="no-referrer">` : p.qrPayload ? '' : '<p>Liên kết thanh toán đã được tạo. Mở PayOS để xem mã QR.</p>'}</div><p id="qr-image-error" class="hidden" role="alert">Chưa tải được ảnh QR. Bạn có thể chuyển khoản bằng thông tin bên dưới hoặc tải lại ảnh.</p></div>` : ''}
    <div class="qr-amount"><span>Số tiền cần thanh toán</span><strong>${money(p.amount)}</strong><small>Đơn hàng #${esc(p.id)}</small></div>
    ${waiting && (imageUrl || p.qrPayload) ? `<div class="qr-bank"><span class="qr-bank-badge">${esc(p.bankName)}</span><span>Ngân hàng nhận tiền</span></div><div class="qr-bank-info">${qrCopyRow('Chủ tài khoản', p.accountName)}${qrCopyRow('Số tài khoản', p.accountNo)}${qrCopyRow('Số tiền', money(p.amount), String(p.amount))}${qrCopyRow('Nội dung chuyển khoản', p.description)}</div><p class="qr-exact-note">Giữ nguyên số tiền và nội dung để khoản chuyển được đối chiếu đúng đơn.</p>${Number.isFinite(qrRemainingMs(p)) ? '<p class="payment-expiry">Mã thanh toán còn <strong id="qr-countdown"></strong></p>' : ''}` : ''}
    ${p.transactionId ? `<p class="payment-caption">Mã giao dịch: ${esc(p.transactionId)}</p>` : ''}
    ${waiting ? `<div class="qr-waiting"><span class="qr-status-dot"></span>${p.automatic ? 'Đang chờ thanh toán · Tự cập nhật mỗi 2 giây' : 'Chờ cửa hàng xác nhận tiền về'}</div>` : ''}
    <div class="payment-actions">${waiting && (imageUrl || p.qrPayload) ? '<button type="button" class="btn light" data-qr-save>Lưu ảnh QR</button>' : ''}${waiting && checkoutUrl ? `<a class="btn lime" href="${esc(checkoutUrl)}" rel="noreferrer">Mở PayOS</a>` : ''}${p.status !== 'SUCCESS' && !closed ? '<button type="button" class="btn light" data-qr-refresh>Kiểm tra trạng thái</button>' : ''}<a class="${p.status === 'SUCCESS' ? 'btn lime' : 'link'}" href="orders.html">Xem đơn hàng <i class="arr" aria-hidden="true"></i></a></div><p id="qr-feedback" class="payment-feedback" role="status"></p>`;
}

function paintQR(p, lifecycle, content) {
  const slot = $('#qr-code');
  if (p.qrPayload && slot) {
    try {
      const qr = qrcode(0, 'M'); qr.addData(p.qrPayload, 'Byte'); qr.make();
      const img = document.createElement('img'); img.id = 'vietqr-image'; img.alt = 'Mã VietQR thanh toán đơn ' + p.id;
      img.src = qr.createDataURL(6, 24); img.width = 280; img.height = 280;
      slot.replaceChildren(img);
    } catch {
      // Keep the server-provided image, or show the existing manual-transfer fallback.
      if (!$('#vietqr-image')) $('#qr-image-error')?.classList.remove('hidden');
    }
  }
  const img = $('#vietqr-image');
  if (img) img.addEventListener('error', () => {
    if (!qrPageIsCurrent(lifecycle, content) || $('#vietqr-image') !== img) return;
    img.hidden = true;
    $('#qr-image-error')?.classList.remove('hidden');
  }, {once:true});
  clearInterval(qrClock);
  const remaining = qrRemainingMs(p);
  if (!Number.isFinite(remaining) || !$('#qr-countdown')) return;
  const deadline = Date.now() + Math.max(0, remaining);
  const expiryKey = JSON.stringify([p.id, p.expiresAt]);
  const tick = () => {
    if (!qrPageIsCurrent(lifecycle, content)) return false;
    const node = $('#qr-countdown'); if (!node) return false;
    const seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
    if (!Number.isFinite(seconds)) return false;
    node.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
    if (seconds > 0) return true;
    if (qrExpiryKey !== expiryKey) {
      qrExpiryKey = expiryKey;
      qrExpiryRefreshPending = true;
      queueQRExpiryRefresh(lifecycle, content);
    }
    return false;
  };
  if (tick()) {
    const clock = setInterval(() => { if (!tick()) clearInterval(clock); }, 1000);
    qrClock = clock;
  }
}

async function loadQR(prepare = false, manual = false) {
  const lifecycle = qrLifecycle, content = $('#qr-content');
  if (!lifecycle || !content || qrLoading) return;
  clearTimeout(qrTimer); qrLoading = true;
  const button = $('[data-qr-refresh]'); if (button) button.disabled = true;
  try {
    const p = await request(prepare ? 'qr_prepare' : 'qr_payment', {id: params.get('order') || ''}, {signal: lifecycle.signal});
    if (!qrPageIsCurrent(lifecycle, content)) return;
    qrCurrent = p;
    const key = JSON.stringify([ {...p, serverTime: null}, Number.isFinite(qrRemainingMs(p)) ]);
    if (key !== qrLastView) { content.innerHTML = qrView(p); paintQR(p, lifecycle, content); qrLastView = key; }
    const guide = $('#qr-guide-status');
    if (guide) guide.textContent = p.automatic ? 'Trang kiểm tra mỗi 2 giây và tự hiện thành công sau khi nhận webhook xác nhận. Thời gian nhận tiền phụ thuộc ngân hàng.' : 'Cửa hàng kiểm tra khoản chuyển và xác nhận. Trang tự cập nhật khi cửa hàng ghi nhận đã nhận tiền.';
    if (manual && p.status === 'PENDING') setQRFeedback(p.automatic ? 'Chưa nhận được xác nhận từ PayOS. Nếu đã chuyển, vui lòng chờ thêm.' : 'Cửa hàng chưa xác nhận khoản chuyển. Nếu đã chuyển tiền, bạn không cần chuyển lại.');
    if (p.status !== 'PENDING' || ['CANCELLED', 'RETURNED'].includes(p.orderStatus)) qrExpiryRefreshPending = false;
    else if (qrPolls < 450) scheduleQRRefresh(lifecycle, content, p.automatic ? 2000 : 5000);
  } catch (err) {
    if (!qrPageIsCurrent(lifecycle, content) || err?.name === 'AbortError') return;
    if ($('#qr-feedback')) setQRFeedback(err.message);
    else content.innerHTML = `<div class="payment-state is-warning"><h2 id="payment-heading">Chưa tải được mã thanh toán</h2><p>${esc(err.message)}</p></div><div class="payment-actions"><button class="btn light" data-qr-refresh>Thử lại</button><a class="link" href="orders.html">Xem đơn hàng</a></div><p id="qr-feedback" class="payment-feedback" role="status"></p>`;
    if (qrCurrent && qrPolls < 450) scheduleQRRefresh(lifecycle, content, 5000);
  } finally {
    if (lifecycle === qrLifecycle) {
      qrLoading = false;
      if (qrPageIsCurrent(lifecycle, content)) {
        const button = $('[data-qr-refresh]'); if (button) button.disabled = false;
        queueQRExpiryRefresh(lifecycle, content);
      }
    }
  }
}

function initPaymentPage() {
  resetQRPage();
  if (params.get('provider') === 'vnpay') return legacyVnpayInit();
  window.legacyVnpayReset?.();
  const content = $('#qr-content');
  if (!user() || !content) return;
  if (!params.get('order')) { content.innerHTML = '<div class="payment-state is-warning"><h2 id="payment-heading">Chọn đơn hàng để xem QR</h2><p>Mở đơn hàng của bạn để kiểm tra số tiền và trạng thái.</p></div><a class="btn light payment-primary" href="orders.html">Xem đơn hàng</a>'; return; }
  qrLifecycle = new AbortController();
  loadQR(true);
}

document.addEventListener('change', e => { if (e.target.name === 'payment') updatePaymentChoice(); });
document.addEventListener('click', async e => {
  const copy = e.target.closest('[data-qr-copy]');
  if (copy) {
    const lifecycle = qrLifecycle, content = $('#qr-content');
    if (!lifecycle || !content) return;
    let message;
    try { await navigator.clipboard.writeText(copy.dataset.qrCopy); message = 'Đã sao chép: '; }
    catch { message = 'Nội dung cần sao chép: '; }
    if (qrPageIsCurrent(lifecycle, content)) setQRFeedback(message + copy.dataset.qrCopy);
  }
  if (e.target.closest('[data-qr-refresh]')) { qrPolls = 0; if ($('#vietqr-image')?.hidden) qrLastView = ''; loadQR(!qrCurrent, true); }
  if (e.target.closest('[data-qr-save]')) {
    const img = $('#vietqr-image'), lifecycle = qrLifecycle, content = $('#qr-content'), orderId = qrCurrent?.id;
    if (!img || !lifecycle || !content || !orderId) return;
    try {
      const response = await fetch(img.src, {signal: lifecycle.signal}); if (!response.ok) throw Error('QR image unavailable');
      const blob = await response.blob();
      if (!qrPageIsCurrent(lifecycle, content)) return;
      const ext = blob.type.includes('svg') ? 'svg' : blob.type.includes('gif') ? 'gif' : 'png';
      const url = URL.createObjectURL(blob); const a = document.createElement('a');
      a.href = url; a.download = `VietQR-${orderId}.${ext}`; a.click(); setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch { if (qrPageIsCurrent(lifecycle, content)) setQRFeedback('Nhấn giữ hoặc nhấp phải vào ảnh QR để lưu ảnh.'); }
  }
});
document.addEventListener('visibilitychange', () => { if (!document.hidden && $('#qr-content') && params.get('order')) { qrPolls = 0; loadQR(!qrCurrent); } });
window.addEventListener('pagehide', resetQRPage);
window.addEventListener('pageshow', e => { if (e.persisted && ($('#qr-content') || $('#payment-content'))) initPaymentPage(); });
