(()=>{
'use strict';

const vnpayBrand = () => '<span class="vnpay-brand" aria-label="VNPAY"><b>VN</b><b>PAY</b><span>QR</span></span>';
const scanIcon = () => '<svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M10 3H3v7M22 3h7v7M3 22v7h7M29 22v7h-7M1 16h30"/><rect x="8" y="8" width="5" height="5" rx="1"/><rect x="19" y="8" width="5" height="5" rx="1"/><path d="M8 20h5v4H8zM19 20h5v4h-5z"/></svg>';

let paymentTimer, paymentClock, paymentPollCount = 0, paymentLoading = false, paymentLifecycle;
const paymentRemainingMs = p => Date.parse(p.expiresAt) - Date.parse(p.serverTime);
const paymentPageIsCurrent = (lifecycle, content) => lifecycle === paymentLifecycle && !lifecycle.signal.aborted && $('#payment-content') === content;
const setPaymentFeedback = text => { const node = $('#payment-feedback'); if (node) node.textContent = text; };

function legacyVnpayReset() {
  paymentLifecycle?.abort();
  paymentLifecycle = null;
  clearTimeout(paymentTimer); clearInterval(paymentClock);
  paymentPollCount = 0; paymentLoading = false;
}

function legacyVnpayPage() {
  const code = params.get('order') || '';
  const sandbox = stateData?.vnpay?.sandbox;
  if (!user()) return title('Thanh toán VNPAY-QR') + empty('Đăng nhập để xem giao dịch', 'Theo dõi thanh toán và đơn hàng trong tài khoản của bạn.', 'login.html?next=' + encodeURIComponent('payment.html?provider=vnpay&order=' + encodeURIComponent(code)), 'Đăng nhập');
  return title(sandbox ? 'Thanh toán VNPAY Sandbox' : 'Thanh toán VNPAY-QR', sandbox ? 'Môi trường kiểm thử · Không thu tiền thật.' : 'Một lần quét. Sẵn sàng cho hành trình mới.') +
    `<div class="payment-layout"><section class="payment-panel" aria-labelledby="payment-heading"><div class="payment-panel-top">${vnpayBrand()}<span class="payment-secure">${icon('shield')} Kết nối bảo mật</span></div><div id="payment-content" aria-live="polite"><p class="payment-loading">Đang tải thông tin thanh toán…</p></div></section>
    <aside class="payment-guide"><div class="eyebrow">${sandbox ? 'VNPAY SANDBOX' : 'NHANH CHÓNG & THUẬN TIỆN'}</div><h2>Quét mã.<br>${sandbox ? 'Thử luồng thanh toán.' : 'Hoàn tất thanh toán.'}</h2><ol><li><strong>Mở cổng VNPAY${sandbox ? ' Sandbox' : ''}</strong><p>Mã QR của đơn hàng sẽ hiển thị trên trang thanh toán VNPAY.</p></li><li><strong>${sandbox ? 'Dùng công cụ kiểm thử' : 'Quét bằng ứng dụng ngân hàng'}</strong><p>${sandbox ? 'Sử dụng ứng dụng hoặc công cụ thử QR do VNPAY cung cấp. Không thanh toán bằng tài khoản ngân hàng thật trong môi trường này.' : 'Mở tính năng QR trong ứng dụng ngân hàng hoặc ví VNPAY hỗ trợ.'}</p></li><li><strong>Kiểm tra và xác nhận</strong><p>Kiểm tra số tiền, hoàn tất thanh toán rồi quay lại SportZone để xem kết quả.</p></li></ol><div class="payment-guide-note">${icon('shield')}<p>SportZone không yêu cầu bạn cung cấp mật khẩu ngân hàng hoặc mã OTP.</p></div><a class="link" href="orders.html">Xem đơn hàng của tôi <i class="arr" aria-hidden="true"></i></a></aside></div>`;
}

function paymentStateView(p) {
  const returned = params.get('result');
  const inactive = ['CANCELLED', 'RETURNED'].includes(p.orderStatus);
  let tone = '', heading = 'Sẵn sàng thanh toán', message = 'Mở cổng VNPAY để nhận mã QR dành riêng cho đơn hàng này.';
  if (p.status === 'SUCCESS') {
    tone = 'is-success'; heading = 'Thanh toán thành công';
    message = inactive ? 'Khoản thanh toán đã được ghi nhận. Đơn đã hủy / trả hàng; cửa hàng sẽ xử lý hoàn tiền cho bạn.' : 'SportZone đã nhận được thanh toán. Cửa hàng sẽ sớm xác nhận và chuẩn bị đơn hàng của bạn.';
  } else if (inactive || p.status === 'CANCELLED') { tone = 'is-warning'; heading = 'Đơn hàng đã đóng'; message = 'Đơn hàng này không còn tiếp nhận thanh toán.';
  } else if (p.status === 'FAILED') { tone = 'is-warning'; heading = 'Thanh toán chưa thành công'; message = 'Giao dịch đã bị hủy hoặc không được hoàn tất. Bạn có thể vào Đơn hàng để hủy đơn và đặt lại. Nếu tài khoản đã bị trừ tiền, hãy liên hệ cửa hàng trước khi thanh toán tiếp.';
  } else if (!p.available) { tone = 'is-warning'; heading = 'VNPAY tạm thời chưa sẵn sàng'; message = 'Vui lòng quay lại sau hoặc liên hệ cửa hàng để được hỗ trợ đơn hàng này.';
  } else if (returned === 'pending') { heading = 'Đang xác nhận thanh toán'; message = 'Đang chờ xác nhận từ VNPAY. Trạng thái sẽ tự cập nhật; bạn không cần thanh toán lại.';
  } else if (returned === 'cancelled' || returned === 'failed') { tone = 'is-warning'; heading = returned === 'cancelled' ? 'Bạn đã hủy thanh toán' : 'Thanh toán chưa hoàn tất'; message = 'Đang chờ cập nhật giao dịch từ VNPAY. Bạn có thể kiểm tra lại trạng thái hoặc xem đơn hàng.';
  } else if (p.expired) { tone = 'is-warning'; heading = 'Phiên thanh toán đã hết hạn'; message = 'Nếu chưa thanh toán, hãy vào Đơn hàng để hủy đơn và đặt lại. Nếu đã trả tiền, vui lòng kiểm tra trạng thái hoặc liên hệ cửa hàng.'; }
  const url = safePaymentUrl(p.url);
  const payLink = url && !returned && p.status === 'PENDING' && !inactive && !p.expired;
  return `<div class="payment-state ${tone}"><div class="payment-state-icon">${p.status === 'SUCCESS' ? icon('shield') : scanIcon()}</div><h2 id="payment-heading">${heading}</h2><p>${message}</p></div>
    ${p.sandbox ? '<div class="sandbox-note">VNPAY Sandbox · Không thu tiền thật</div>' : ''}
    <div class="payment-receipt"><span>Số tiền thanh toán</span><strong>${money(p.amount)}</strong><div><span>Mã đơn hàng</span><b>${esc(p.id)}</b></div>${p.transactionId ? `<div><span>Mã giao dịch VNPAY</span><b>${esc(p.transactionId)}</b></div>` : ''}</div>
    ${payLink ? `${Number.isFinite(paymentRemainingMs(p)) ? '<div class="payment-expiry">Thời gian còn lại <strong id="payment-countdown"></strong></div>' : ''}<a class="btn lime payment-primary" id="vnpay-open" href="${esc(url)}" rel="noreferrer">Mở VNPAY để quét mã ${scanIcon()}</a><p class="payment-caption">Mã QR hiển thị tại cổng thanh toán VNPAY.</p>` : ''}
    <div class="payment-actions">${p.status !== 'SUCCESS' && !inactive ? '<button type="button" class="btn light" data-payment-refresh>Kiểm tra trạng thái</button>' : ''}<a class="${p.status === 'SUCCESS' ? 'btn lime' : 'link'}" href="orders.html">Xem đơn hàng <i class="arr" aria-hidden="true"></i></a></div><p class="payment-feedback" id="payment-feedback" role="status"></p>`;
}

async function loadPayment(manual = false) {
  const lifecycle = paymentLifecycle, content = $('#payment-content');
  if (!lifecycle || !content || paymentLoading) return;
  clearTimeout(paymentTimer);
  paymentLoading = true;
  const button = $('[data-payment-refresh]');
  if (button) { button.disabled = true; button.textContent = 'Đang kiểm tra…'; }
  try {
    const p = await request('vnpay_payment', {id: params.get('order') || ''}, {signal: lifecycle.signal});
    if (!paymentPageIsCurrent(lifecycle, content)) return;
    content.innerHTML = paymentStateView(p);
    clearInterval(paymentClock);
    const remaining = paymentRemainingMs(p);
    const deadline = Date.now() + Math.max(0, remaining);
    const tick = () => {
      if (!paymentPageIsCurrent(lifecycle, content)) return false;
      const node = $('#payment-countdown');
      if (!node) return false;
      const seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
      if (!Number.isFinite(seconds)) return false;
      node.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
      if (seconds > 0) return true;
      const link = $('#vnpay-open');
      if (link) { link.removeAttribute('href'); link.setAttribute('aria-disabled', 'true'); link.textContent = 'Phiên thanh toán đã hết hạn'; }
      setPaymentFeedback('Phiên đã hết hạn. Kiểm tra trạng thái nếu bạn vừa thanh toán.');
      return false;
    };
    if (manual && p.status === 'PENDING') setPaymentFeedback('Chưa nhận được xác nhận thanh toán. Vui lòng kiểm tra lại sau.');
    if (Number.isFinite(remaining) && tick()) {
      const clock = setInterval(() => { if (!tick()) clearInterval(clock); }, 1000);
      paymentClock = clock;
    }
    if (p.status === 'PENDING' && !['CANCELLED', 'RETURNED'].includes(p.orderStatus) && paymentPollCount < 24) {
      paymentTimer = setTimeout(() => {
        if (!paymentPageIsCurrent(lifecycle, content) || paymentLoading) return;
        paymentPollCount++; loadPayment();
      }, 5000);
    }
  } catch (err) {
    if (!paymentPageIsCurrent(lifecycle, content) || err?.name === 'AbortError') return;
    if ($('#payment-feedback')) setPaymentFeedback(err.message);
    else content.innerHTML = `<div class="payment-state is-warning"><h2 id="payment-heading">Chưa tải được giao dịch</h2><p>${esc(err.message)}</p></div><div class="payment-actions"><button class="btn light" data-payment-refresh>Thử lại</button><a class="link" href="orders.html">Xem đơn hàng</a></div>`;
  } finally {
    if (lifecycle === paymentLifecycle) {
      paymentLoading = false;
      const refreshButton = paymentPageIsCurrent(lifecycle, content) && $('[data-payment-refresh]');
      if (refreshButton) { refreshButton.disabled = false; refreshButton.textContent = 'Kiểm tra trạng thái'; }
    }
  }
}

function legacyVnpayInit() {
  legacyVnpayReset();
  const content = $('#payment-content');
  if (!user() || !content) return;
  if (!params.get('order')) {
    content.innerHTML = `<div class="payment-state is-warning"><h2 id="payment-heading">Chưa xác minh được giao dịch</h2><p>Vui lòng mở đơn hàng để kiểm tra trạng thái thanh toán.</p></div><a class="btn light payment-primary" href="orders.html">Xem đơn hàng của tôi</a>`;
    return;
  }
  paymentLifecycle = new AbortController();
  loadPayment();
}

document.addEventListener('click', e => { if (e.target.closest('[data-payment-refresh]')) { paymentPollCount = 0; loadPayment(true); } });

window.addEventListener('pagehide', legacyVnpayReset);

window.legacyVnpayPage = legacyVnpayPage;
window.legacyVnpayInit = legacyVnpayInit;
window.legacyVnpayReset = legacyVnpayReset;
})();
