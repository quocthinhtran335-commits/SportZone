'use strict';
const qrBrand = () => '<span class="vietqr-brand"><b>Viet<span>QR</span></b><small>CHUYỂN KHOẢN NGÂN HÀNG</small></span>';
const scanIcon = () => '<svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 3H3v7M22 3h7v7M3 22v7h7M29 22v7h-7M1 16h30"/><rect x="8" y="8" width="5" height="5" rx="1"/><rect x="19" y="8" width="5" height="5" rx="1"/><path d="M8 20h5v4H8zM19 20h5v4h-5z"/></svg>';
let qrTimer, qrClock, qrLoading = false, qrLastView = '', qrCurrent = null, qrPolls = 0;
let qrLifecycle, qrExpiryRefreshPending = false, qrExpiryKey = '';
let qrDeadline = null, qrDeadlineKey = '', qrDeadlineExpired = false;

const qrRemainingMs = p => Date.parse(p.expiresAt) - Date.parse(p.serverTime);
const qrClosed = p => ['CANCELLED', 'RETURNED'].includes(p.orderStatus) || p.status === 'CANCELLED';
const qrPayable = p => p && p.status === 'PENDING' && !qrClosed(p) && !p.expired && !p.reviewRequired;
const qrKey = p => JSON.stringify([p.id, p.expiresAt]);
const qrCanAct = () => qrPayable(qrCurrent) && (qrDeadline === null || Date.now() < qrDeadline);

// A delayed poll for the same deadline must never resurrect an expired QR.
// Only a new expiry observed from the server (or a new page lifecycle) resets it.
function observeQRDeadline(p) {
  const key = qrKey(p), remaining = qrRemainingMs(p);
  if (key !== qrDeadlineKey) {
    qrDeadlineKey = key;
    qrDeadline = null;
    qrDeadlineExpired = false;
    qrExpiryRefreshPending = false;
  }
  if (Number.isFinite(remaining)) {
    const next = Date.now() + Math.max(0, remaining);
    qrDeadline = qrDeadline === null ? next : Math.min(qrDeadline, next);
  }
  if (p.expired || (qrDeadline !== null && Date.now() >= qrDeadline)) qrDeadlineExpired = true;
  return qrDeadlineExpired ? { ...p, expired: true } : p;
}
const qrPageIsCurrent = (lifecycle, content) => lifecycle === qrLifecycle && !lifecycle.signal.aborted && $('#qr-content') === content;
const setQRFeedback = text => { const node = $('#qr-feedback'); if (node) node.textContent = text; };

function resetQRPage() {
  qrLifecycle?.abort();
  qrLifecycle = null;
  clearTimeout(qrTimer); clearInterval(qrClock);
  qrLoading = false; qrPolls = 0; qrLastView = ''; qrCurrent = null;
  qrExpiryRefreshPending = false; qrExpiryKey = '';
  qrDeadline = null; qrDeadlineKey = ''; qrDeadlineExpired = false;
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

const zeroCheckoutTotal = total => total === 0 || total === '0';

function checkoutPaymentMethods(total = stateData?.totals?.total) {
  const v = stateData?.vietqr || {};
  const noPayment = zeroCheckoutTotal(total);
  const qrEnabled = v.enabled && !noPayment;
  return `<fieldset class="payment-methods"><legend>Phương thức thanh toán</legend>
    <label class="payment-option"><input type="radio" name="payment" value="cod" checked><span class="payment-option-icon">${icon('truck')}</span><span class="payment-option-copy"><strong>${noPayment ? 'Không cần thanh toán' : 'Thanh toán khi nhận hàng'}</strong><small>${noPayment ? 'Tổng đơn hàng là 0đ. Không cần chuyển khoản hoặc trả tiền khi nhận hàng.' : 'Thanh toán tiền mặt khi đơn hàng được giao.'}</small></span><span class="payment-tag">${noPayment ? '0đ' : 'COD'}</span></label>
    <label class="payment-option ${qrEnabled ? '' : 'is-unavailable'}"><input type="radio" name="payment" value="vietqr" ${qrEnabled ? '' : 'disabled'} aria-describedby="qr-availability"><span class="payment-option-icon vnpay-icon">${scanIcon()}</span><span class="payment-option-copy"><strong>Chuyển khoản qua VietQR</strong><small id="qr-availability">${noPayment ? 'Đơn hàng 0đ không cần chuyển khoản.' : v.enabled ? (v.automatic ? 'Quét mã · Tự động xác nhận khi nhận tiền.' : `Quét mã vào ${esc(v.bankName)} · Cửa hàng xác nhận khoản chuyển.`) : 'VietQR đang được thiết lập.'}</small></span>${qrBrand()}</label>
    ${stateData?.bank?.enabled ? `<label class="payment-option ${noPayment ? 'is-unavailable' : ''}"><input type="radio" name="payment" value="bank" ${noPayment ? 'disabled' : ''}><span class="payment-option-copy"><strong>Chuyển khoản ngân hàng</strong><small>${noPayment ? 'Đơn hàng 0đ không cần chuyển khoản.' : 'Cửa hàng kiểm tra và xác nhận khoản chuyển.'}</small></span></label>` : ''}
    <div id="payment-hint" class="payment-hint" aria-live="polite">${noPayment ? 'Không cần thanh toán cho đơn hàng 0đ.' : 'Bạn thanh toán khi nhận hàng. Cửa hàng sẽ liên hệ xác nhận đơn.'}</div></fieldset>`;
}

function updatePaymentChoice() {
  const method = $('#checkout-form input[name="payment"]:checked')?.value;
  const hint = $('#payment-hint'); if (!hint) return;
  const noPayment = zeroCheckoutTotal(stateData?.totals?.total);
  hint.innerHTML = noPayment ? 'Không cần thanh toán cho đơn hàng 0đ.'
    : method === 'vietqr'
    ? `<div class="payment-hint-title">${icon('shield')} Quét mã ngay trên SportZone</div><p>Mã QR tự điền số tiền và nội dung chuyển khoản của đơn hàng. ${stateData?.vietqr?.automatic ? 'Trang sẽ tự cập nhật khi ngân hàng xác nhận tiền về qua PayOS.' : 'Cửa hàng kiểm tra tiền về trước khi xác nhận thanh toán.'}</p>`
    : method === 'bank' ? 'Thông tin chuyển khoản hiển thị sau khi đặt hàng. Cửa hàng kiểm tra khoản chuyển và xác nhận.'
    : 'Bạn thanh toán khi nhận hàng. Cửa hàng sẽ liên hệ xác nhận đơn.';
  if ($('#checkout-form[data-reload-cart]')) return;
  const label = $('#checkout-submit-label');
  if (label) label.textContent = !noPayment && method === 'vietqr' ? 'Đặt hàng & xem mã VietQR' : 'Xác nhận đặt hàng';
}

// Called after a confirmed coupon/state update. Retain the selected method
// only if still allowed; the caller resets checkout confirmation first.
function syncCheckoutPaymentMethods(form, total, previousTotal) {
  const fieldset = form.querySelector('.payment-methods');
  if (!fieldset) return '';
  const previous = form.querySelector('input[name="payment"]:checked')?.value;
  fieldset.outerHTML = checkoutPaymentMethods(total);
  const options = [...form.querySelectorAll('input[name="payment"]:enabled')];
  const restored = options.find(input => input.value === previous);
  if (restored) restored.checked = true;
  updatePaymentChoice();
  if (zeroCheckoutTotal(total) !== zeroCheckoutTotal(previousTotal) || (previous && !restored)) {
    return (zeroCheckoutTotal(total) ? 'Đơn hàng hiện có tổng tiền 0đ, không cần thanh toán.' : 'Tổng tiền hoặc phương thức thanh toán đã thay đổi.')
      + ' Hãy kiểm tra và tích xác nhận lại.';
  }
  return '';
}

function paymentPage() {
  if (params.get('provider') === 'vnpay') return legacyVnpayPage();
  const code = params.get('order') || '';
  if (!user()) return title('Thanh toán VietQR') + empty('Đăng nhập để xem giao dịch', 'Xem mã QR và trạng thái của đơn hàng trong tài khoản của bạn.', 'login.html?next=' + encodeURIComponent('payment.html?order=' + encodeURIComponent(code)), 'Đăng nhập');
  return title('Quét mã. Hoàn tất đơn hàng.', 'Thanh toán nhanh bằng ứng dụng ngân hàng của bạn.') + `<div class="payment-layout"><section class="payment-panel" aria-labelledby="payment-heading"><div class="payment-panel-top">${qrBrand()}<span class="payment-secure">${icon('shield')} Đúng đơn · Đúng số tiền</span></div><div id="qr-content" aria-live="polite"><p class="payment-loading">Đang chuẩn bị mã thanh toán…</p></div></section><aside class="payment-guide"><div class="eyebrow">CHUYỂN KHOẢN VỚI VIETQR</div><h2>Mở app ngân hàng.<br>Quét là xong.</h2><ol id="qr-guide-steps"><li><strong>Quét mã QR trên màn hình</strong><p>Mở ứng dụng ngân hàng, chọn Quét QR. Nếu dùng cùng điện thoại, lưu ảnh QR rồi chọn ảnh trong ứng dụng ngân hàng.</p></li><li><strong>Kiểm tra thông tin người nhận</strong><p>Đối chiếu tên chủ tài khoản, số tài khoản và số tiền. Giữ nguyên nội dung chuyển khoản để xác định đúng đơn.</p></li><li><strong>Xác nhận chuyển khoản</strong><p id="qr-guide-status">Quay lại trang này để theo dõi trạng thái thanh toán.</p></li></ol><p id="qr-guide-warning" hidden>Không chuyển khoản lần nữa. Kiểm tra trạng thái hoặc liên hệ cửa hàng nếu đã chuyển tiền.</p><div class="payment-guide-note">${icon('shield')}<p>SportZone không yêu cầu mật khẩu hoặc mã OTP ngân hàng của bạn.</p></div><a href="orders.html" class="link">Xem đơn hàng của tôi <i class="arr" aria-hidden="true"></i></a></aside></div>`;
}

function qrCopyRow(label, value, copyValue = value) {
  return `<div class="qr-info-row"><div><span>${label}</span><strong>${esc(value)}</strong></div><button type="button" class="qr-copy" data-qr-copy="${esc(copyValue)}" aria-label="Sao chép ${label.toLowerCase()}">Sao chép</button></div>`;
}

function qrView(p) {
  const imageUrl = safePaymentUrl(p.imageUrl), checkoutUrl = safePaymentUrl(p.checkoutUrl);
  const closed = qrClosed(p);
  const waiting = qrPayable(p);
  let heading = 'Quét mã để thanh toán', message = p.automatic ? 'Tự động cập nhật khi nhận xác nhận tiền về qua PayOS.' : 'Cửa hàng sẽ kiểm tra và xác nhận khoản chuyển của bạn.';
  if (p.status === 'SUCCESS') { heading = 'Thanh toán thành công'; message = closed ? 'Đã nhận tiền cho đơn đã đóng. Cửa hàng sẽ xử lý hoàn tiền cho bạn.' : 'Đã nhận đủ tiền. Cửa hàng sẽ sớm xác nhận và chuẩn bị đơn hàng.'; }
  else if (closed) { heading = 'Đơn hàng đã đóng'; message = 'Vui lòng không chuyển tiền cho đơn hàng này.'; }
  else if (p.reviewRequired) { heading = 'Giao dịch cần đối soát'; message = 'Đã ghi nhận giao dịch cần kiểm tra. Vui lòng chờ cửa hàng đối soát; không chuyển khoản lần nữa.'; }
  else if (p.expired) { heading = 'Phiên thanh toán đã hết hạn'; message = 'Nếu vừa chuyển tiền, hãy kiểm tra trạng thái hoặc liên hệ cửa hàng. Không chuyển khoản lần nữa.'; }
  else if (p.status === 'FAILED') { heading = 'Chưa xác nhận được thanh toán'; message = 'Vui lòng liên hệ cửa hàng nếu tài khoản đã bị trừ tiền.'; }
  if (p.reviewRequired && (p.status === 'SUCCESS' || closed)) message += ' Có khoản chuyển cần đối soát thêm. Vui lòng liên hệ cửa hàng và không chuyển khoản lần nữa.';
  return `<div class="payment-state ${p.status === 'SUCCESS' ? 'is-success' : closed || p.expired || p.reviewRequired ? 'is-warning' : ''}">${p.status === 'SUCCESS' ? `<div class="payment-state-icon">${icon('shield')}</div>` : ''}<h2 id="payment-heading">${heading}</h2><p>${message}</p></div>
    ${waiting ? `<div class="qr-display"><div id="qr-code">${imageUrl ? `<img id="vietqr-image" src="${esc(imageUrl)}" alt="Mã VietQR thanh toán đơn ${esc(p.id)}" width="280" height="280" referrerpolicy="no-referrer">` : p.qrPayload ? '' : '<p>Liên kết thanh toán đã được tạo. Mở PayOS để xem mã QR.</p>'}</div><p id="qr-image-error" class="hidden" role="alert">Chưa tải được ảnh QR. Bạn có thể chuyển khoản bằng thông tin bên dưới hoặc tải lại ảnh.</p></div>` : ''}
    <div class="qr-amount"><span>${waiting ? 'Số tiền cần thanh toán' : 'Giá trị thanh toán của đơn'}</span><strong>${money(p.amount)}</strong><small>Đơn hàng #${esc(p.id)}</small></div>
    ${waiting && (imageUrl || p.qrPayload) ? `<div class="qr-bank"><span class="qr-bank-badge">${esc(p.bankName)}</span><span>Ngân hàng nhận tiền</span></div><div class="qr-bank-info">${qrCopyRow('Chủ tài khoản', p.accountName)}${qrCopyRow('Số tài khoản', p.accountNo)}${qrCopyRow('Số tiền', money(p.amount), String(p.amount))}${qrCopyRow('Nội dung chuyển khoản', p.description)}</div><p class="qr-exact-note">Giữ nguyên số tiền và nội dung để khoản chuyển được đối chiếu đúng đơn.</p>` : ''}
    ${waiting && (qrDeadline !== null || Number.isFinite(qrRemainingMs(p))) ? '<p class="payment-expiry">Mã thanh toán còn <strong id="qr-countdown"></strong></p>' : ''}
    ${p.transactionId ? `<p class="payment-caption">Mã giao dịch: ${esc(p.transactionId)}</p>` : ''}
    ${p.status === 'PENDING' && !closed && p.reviewRequired ? '<div class="qr-waiting">Đang chờ đối soát · Kiểm tra trạng thái thanh toán</div>' : ''}
    ${waiting ? `<div class="qr-waiting"><span class="qr-status-dot"></span>${p.automatic ? 'Đang chờ thanh toán · Tự cập nhật mỗi 2 giây' : 'Chờ cửa hàng xác nhận tiền về'}</div>` : ''}
    <div class="payment-actions">${waiting && (imageUrl || p.qrPayload) ? '<button type="button" class="btn light" data-qr-save>Lưu ảnh QR</button>' : ''}${waiting && checkoutUrl ? `<a class="btn lime" href="${esc(checkoutUrl)}" rel="noreferrer" data-qr-open>Mở PayOS</a>` : ''}${p.status !== 'SUCCESS' && !closed ? '<button type="button" class="btn light" data-qr-refresh>Kiểm tra trạng thái</button>' : ''}<a class="${p.status === 'SUCCESS' ? 'btn lime' : 'link'}" href="orders.html">Xem đơn hàng <i class="arr" aria-hidden="true"></i></a></div><p id="qr-feedback" class="payment-feedback" role="status"></p>`;
}

function updateQRGuide(p) {
  const waiting = qrPayable(p), steps = $('#qr-guide-steps'), warning = $('#qr-guide-warning');
  if (steps) steps.hidden = !waiting;
  if (warning) warning.hidden = waiting;
  const guide = $('#qr-guide-status');
  if (guide) guide.textContent = p.automatic
    ? 'Trang kiểm tra mỗi 2 giây và tự hiện thành công sau khi nhận webhook xác nhận. Thời gian nhận tiền phụ thuộc ngân hàng.'
    : 'Cửa hàng kiểm tra khoản chuyển và xác nhận. Trang tự cập nhật khi cửa hàng ghi nhận đã nhận tiền.';
}

function renderQR(p, lifecycle, content) {
  qrCurrent = p;
  const key = JSON.stringify([{...p, serverTime: null}, qrDeadline !== null || Number.isFinite(qrRemainingMs(p))]);
  if (key !== qrLastView) {
    content.innerHTML = qrView(p);
    qrLastView = key;
    if (qrLoading && $('[data-qr-refresh]')) $('[data-qr-refresh]').disabled = true;
    paintQR(p, lifecycle, content);
  }
  updateQRGuide(p);
}

function markQRExpired(lifecycle, content) {
  if (!qrPageIsCurrent(lifecycle, content) || !qrPayable(qrCurrent)) return;
  qrDeadlineExpired = true;
  renderQR({...qrCurrent, expired: true}, lifecycle, content);
  requestQRExpiryRefresh(lifecycle, content);
}

function requestQRExpiryRefresh(lifecycle, content) {
  const key = qrKey(qrCurrent);
  if (qrExpiryKey !== key) {
    qrExpiryKey = key;
    qrExpiryRefreshPending = true;
    queueQRExpiryRefresh(lifecycle, content);
  }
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
  if (qrDeadline === null || !qrPayable(p)) return;
  const tick = () => {
    if (!qrPageIsCurrent(lifecycle, content)) return false;
    const node = $('#qr-countdown');
    const seconds = Math.max(0, Math.ceil((qrDeadline - Date.now()) / 1000));
    if (!Number.isFinite(seconds)) return false;
    if (node) node.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
    if (seconds > 0) return true;
    // Hide all transfer actions immediately, even while a refresh is blocked
    // or offline. The status request may complete long after this deadline.
    markQRExpired(lifecycle, content);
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
    const view = observeQRDeadline(p);
    renderQR(view, lifecycle, content);
    if (qrPayable(p) && view.expired) requestQRExpiryRefresh(lifecycle, content);
    if (manual && p.status === 'PENDING') setQRFeedback(view.reviewRequired
      ? 'Giao dịch đang chờ đối soát. Không chuyển khoản lần nữa.'
      : view.expired ? 'Mã đã hết hạn. Nếu đã chuyển tiền, hãy chờ xác nhận; không chuyển khoản lần nữa.'
      : p.automatic ? 'Chưa nhận được xác nhận từ PayOS. Nếu đã chuyển, vui lòng chờ thêm.' : 'Cửa hàng chưa xác nhận khoản chuyển. Nếu đã chuyển tiền, bạn không cần chuyển lại.');
    if (p.status !== 'PENDING' || qrClosed(p) || p.reviewRequired) qrExpiryRefreshPending = false;
    if (p.status === 'PENDING' && !qrClosed(p) && qrPolls < 450) scheduleQRRefresh(lifecycle, content, p.automatic ? 2000 : 5000);
  } catch (err) {
    if (!qrPageIsCurrent(lifecycle, content) || err?.name === 'AbortError') return;
    if ($('#qr-feedback')) setQRFeedback(err.message);
    else content.innerHTML = `<div class="payment-state is-warning"><h2 id="payment-heading">Chưa tải được mã thanh toán</h2><p>${esc(err.message)}</p></div><div class="payment-actions"><button class="btn light" data-qr-refresh>Thử lại</button><a class="link" href="orders.html">Xem đơn hàng</a></div><p id="qr-feedback" class="payment-feedback" role="status"></p>`;
    if (!qrCurrent) updateQRGuide({ status: 'FAILED' });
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

document.addEventListener('change', e => {
  if (e.target.name !== 'payment') return;
  const confirm = $('#checkout-form [data-checkout-confirm]');
  if (confirm) confirm.checked = false;
  updatePaymentChoice();
});
document.addEventListener('click', async e => {
  const transfer = e.target.closest('[data-qr-open], [data-qr-copy], [data-qr-save]');
  if (transfer && !qrCanAct()) {
    e.preventDefault();
    if (qrLifecycle && $('#qr-content')) markQRExpired(qrLifecycle, $('#qr-content'));
    return;
  }
  const copy = e.target.closest('[data-qr-copy]');
  if (copy) {
    const lifecycle = qrLifecycle, content = $('#qr-content');
    if (!lifecycle || !content) return;
    let message;
    try { await navigator.clipboard.writeText(copy.dataset.qrCopy); message = 'Đã sao chép: '; }
    catch { message = 'Nội dung cần sao chép: '; }
    if (qrPageIsCurrent(lifecycle, content) && qrCanAct() && content.contains(copy)) setQRFeedback(message + copy.dataset.qrCopy);
  }
  if (e.target.closest('[data-qr-refresh]')) { qrPolls = 0; if ($('#vietqr-image')?.hidden) qrLastView = ''; loadQR(!qrCurrent, true); }
  if (e.target.closest('[data-qr-save]')) {
    const img = $('#vietqr-image'), lifecycle = qrLifecycle, content = $('#qr-content'), orderId = qrCurrent?.id;
    if (!img || !lifecycle || !content || !orderId) return;
    try {
      const response = await fetch(img.src, {signal: lifecycle.signal}); if (!response.ok) throw Error('QR image unavailable');
      const blob = await response.blob();
      if (!qrPageIsCurrent(lifecycle, content) || !qrCanAct() || $('#vietqr-image') !== img) return;
      const ext = blob.type.includes('svg') ? 'svg' : blob.type.includes('gif') ? 'gif' : 'png';
      const url = URL.createObjectURL(blob); const a = document.createElement('a');
      a.href = url; a.download = `VietQR-${orderId}.${ext}`; a.click(); setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch { if (qrPageIsCurrent(lifecycle, content) && qrCanAct() && $('#vietqr-image') === img) setQRFeedback('Nhấn giữ hoặc nhấp phải vào ảnh QR để lưu ảnh.'); }
  }
});
document.addEventListener('visibilitychange', () => {
  const content = $('#qr-content');
  if (!document.hidden && content && params.get('order')) {
    if (qrLifecycle && qrDeadline !== null && Date.now() >= qrDeadline) markQRExpired(qrLifecycle, content);
    qrPolls = 0; loadQR(!qrCurrent);
  }
});
window.addEventListener('pagehide', resetQRPage);
window.addEventListener('pageshow', e => { if (e.persisted && ($('#qr-content') || $('#payment-content'))) initPaymentPage(); });
