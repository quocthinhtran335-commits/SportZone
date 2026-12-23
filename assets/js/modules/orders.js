// Lịch sử đơn hàng, theo dõi vận chuyển, hủy đơn và yêu cầu hoàn hàng.
import { state, esc, money, user, title, empty, request, mutate, notify } from './api.js';
import { accountMenu, requireLogin } from './auth.js';
import { image } from './products.js';

const statuses = ['Chờ xác nhận', 'Đang chuẩn bị', 'Đang giao hàng', 'Đã giao hàng'];
const returnReasons = [
  ['DEFECT', 'Hàng lỗi / hư hỏng'],
  ['NOT_AS_DESCRIBED', 'Không giống mô tả'],
  ['WRONG_SIZE', 'Sai kích thước / không vừa'],
  ['CHANGED_MIND', 'Đổi ý, không còn nhu cầu'],
  ['OTHER', 'Lý do khác'],
];
const paymentLabels = { cod: 'COD', bank: 'Chuyển khoản', vietqr: 'VietQR', vnpay: 'VNPAY-QR' };
const returnText = {
  REQUESTED: 'Đang chờ cửa hàng duyệt',
  APPROVED: 'Đã duyệt — chờ nhận lại hàng',
  REJECTED: 'Đã bị từ chối',
  RECEIVED: 'Cửa hàng đã nhận hàng',
  COMPLETED: 'Đã hoàn xong',
  CANCELLED: 'Yêu cầu đã hủy',
};

function returnHistory(o) {
  const r = o.return;
  if (r) {
    if (r.status === 'COMPLETED') {
      if (o.codStatus === 'NOT_REQUIRED' || r.codStatus === 'NOT_REQUIRED') {
        return '<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> Đã nhận lại hàng. Đơn 0đ không phát sinh hoàn tiền.</div>';
      }
      if (!o.paid) {
        return '<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> Đã nhận lại hàng. Đơn chưa thu tiền nên không phát sinh hoàn tiền.</div>';
      }
      return '<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> Đã nhận lại hàng.</div>';
    }
    if (r.status === 'RECEIVED') {
      const waitMsg = o.payment === 'cod' && (r.codStatus || o.codStatus) === 'PENDING_RECONCILIATION'
        ? 'Cửa hàng đã nhận hàng — đang chờ đối soát thu tiền COD'
        : returnText[r.status];
      return `<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> ${waitMsg}${r.reason ? `<br><small>${esc(r.reason)}</small>` : ''}</div>`;
    }
    if (r.status === 'REJECTED') return `<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> ${returnText[r.status]}${r.note ? ` — ${esc(r.note)}` : ''}</div>`;
    return `<div class="notice" style="margin-top:16px"><strong>Hoàn hàng:</strong> ${esc(Object.hasOwn(returnText, r.status) ? returnText[r.status] : r.status)}${r.reason ? `<br><small>${esc(r.reason)}</small>` : ''}</div>`;
  }
  return '';
}

function returnBlock(o) {
  const previous = returnHistory(o);
  if (o.statusCode !== 'DELIVERED') return previous;
  // State mới có cờ thời hạn tách riêng với quyền gửi yêu cầu.
  // Giữ hiển thị hồ sơ cũ; chỉ cho gửi mới khi dữ liệu mới xác nhận đủ điều kiện.
  if (previous && (!(o.withinReturnWindow === true && o.returnEligible === true)
      || !['CANCELLED', 'COMPLETED'].includes(o.return.status))) return previous;
  if (o.returnEligible === false) {
    const why = o.withinReturnWindow === true
      ? 'Đơn hàng chưa đủ điều kiện gửi yêu cầu hoàn hàng. Vui lòng liên hệ cửa hàng để được kiểm tra.'
      : o.deliveredAt ? 'Đơn hàng đã quá thời hạn 7 ngày đổi trả kể từ ngày giao hàng.'
        : 'Đơn hàng chưa có ngày giao để kiểm tra thời hạn đổi trả. Vui lòng liên hệ cửa hàng để được kiểm tra.';
    return previous + `<div class="notice" style="margin-top:16px">${why}</div>`;
  }
  return previous + `<form class="return-form"><h4 style="margin:0 0 8px">Yêu cầu hoàn hàng</h4><input type="hidden" name="id" value="${esc(o.id)}"><div class="return-row"><select name="reasonCode" required aria-label="Lý do hoàn hàng">${returnReasons.map(([v, l]) => `<option value="${v}">${l}</option>`).join('')}</select><input name="reasonNote" maxlength="300" placeholder="Ghi chú thêm (không bắt buộc)" aria-label="Ghi chú hoàn hàng"></div><button class="btn small" style="margin-top:10px">Gửi yêu cầu hoàn hàng</button><p style="margin:8px 0 0"><small>Hoàn toàn bộ đơn. Cửa hàng duyệt sau khi kiểm tra hàng trả và tạo yêu cầu hoàn tiền cho bạn (nếu đơn đã thu tiền).</small></p></form>`;
}

// Theo dõi khoản hoàn theo đơn, kể cả khi đơn hủy không có hồ sơ trả hàng.
function refundBlock(o) {
  const closed = o.cancelled || o.statusCode === 'RETURNED';
  // Tương thích với state cũ còn trong bộ nhớ trước khi tải lại API.
  if (!o.refundSummary && !o.return) return '';
  const summary = o.refundSummary || {
    paidAmount: o.paid ? o.total : 0,
    refunded: o.return?.refund || 0, pending: o.return?.refundPending || 0,
    remaining: closed && o.paid ? Math.max(0, o.total - (o.return?.refund || 0) - (o.return?.refundPending || 0)) : 0,
  };
  const { paidAmount, refunded, pending, remaining } = summary;
  if (!o.paid || (!refunded && !pending && (!closed || paidAmount <= 0))) return '';
  const parts = [];
  if (refunded > 0) parts.push(closed && refunded >= paidAmount ? `Đã hoàn xong ${money(refunded)}.` : `Đã hoàn ${money(refunded)}.`);
  else if (!pending) parts.push('Chưa hoàn tiền.');
  if (pending > 0) parts.push(`Đang chờ hoàn ${money(pending)}.`);
  if (closed && remaining > 0) parts.push(`Còn phải hoàn ${money(remaining)}.`);
  return `<div class="notice" style="margin-top:16px"><strong>Hoàn tiền:</strong> Đã thu ${money(paidAmount)}. ${parts.join(' ')}</div>`;
}

export function orders() {
  if (!user()) return title('Đơn hàng của tôi') + requireLogin();
  const os = [...state.data.orders].reverse();
  return title('Đơn hàng của tôi') +
    `<div class="account-layout">${accountMenu()}<div>${os.length ? os.map(o => `<article class="order"><div class="order-head"><div><h3>#${esc(o.id)}</h3><small>${new Date(o.date).toLocaleString('vi-VN')}</small></div><span class="status">${o.cancelled ? 'Đã hủy' : o.statusCode === 'RETURNED' ? 'Đã trả hàng' : statuses[o.status]}</span></div>${o.items.map(x => `<div class="cart-row">${image({ name: x.name, image: x.image })}<div><h3>${esc(x.name)}</h3><small>Size ${esc(x.size)} · SL ${x.qty}</small>${o.statusCode === 'DELIVERED' ? `<div><a class="link" href="product.html?id=${encodeURIComponent(x.id)}">Viết đánh giá</a></div>` : ''}</div><strong class="price">${money(x.price * x.qty)}</strong></div>`).join('')}<div class="sumline"><span>Tiền hàng</span><span>${money(o.sub)}</span></div><div class="sumline"><span>Giảm giá ${esc(o.coupon)}</span><span>−${money(o.discount)}</span></div><div class="sumline"><span>Giao hàng</span><span>${money(o.shipping)}</span></div><div class="sumline total"><span>Tổng thanh toán</span><span>${money(o.total)}</span></div><p>${esc(o.name)} · ${esc(o.phone)}<br>${esc(o.address)}<br>${esc(Object.hasOwn(paymentLabels, o.payment) ? paymentLabels[o.payment] : o.payment)} · ${o.codStatus === 'NOT_REQUIRED' ? 'Không cần thu tiền' : o.paid ? 'Đã thu tiền' : o.cancelled ? 'Đã hủy thanh toán' : 'Chưa thu tiền'}</p>${o.note ? `<p>Ghi chú: ${esc(o.note)}</p>` : ''}${o.payment === 'bank' && !o.paid && !o.cancelled && state.data.bank.enabled ? `<div class="notice">${esc(state.data.bank.name)} · ${esc(state.data.bank.account)} · ${esc(state.data.bank.owner)}<br>Nội dung chuyển khoản: ${esc(o.id)}. Chờ cửa hàng kiểm tra nhận tiền.</div>` : ''}${o.payment === 'vietqr' ? `<a class="btn small light" href="payment.html?order=${encodeURIComponent(o.id)}">${o.paid ? 'Xem thanh toán VietQR' : 'Xem mã QR / trạng thái'}</a>` : ''}${o.payment === 'vnpay' ? `<a class="btn small light" href="payment.html?provider=vnpay&order=${encodeURIComponent(o.id)}">${o.paid ? 'Xem giao dịch VNPAY' : o.cancelled ? 'Xem trạng thái VNPAY' : 'Thanh toán / kiểm tra VNPAY'}</a>` : ''}${returnBlock(o)}${refundBlock(o)}<div class="track-wrap"><button class="btn small light" data-action="track" data-id="${esc(o.id)}">Theo dõi đơn hàng</button><div class="track-panel" hidden></div></div><div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:20px">${!o.cancelled && o.status < 2 && !o.paid ? `<button class="link" data-action="cancel" data-id="${esc(o.id)}">Hủy đơn</button>` : ''}</div></article>`).join('') : empty('Chưa có đơn hàng', 'Đơn mới sẽ xuất hiện tại đây.', 'products.html', 'Xem sản phẩm')}</div></div>`;
}

const orderLabels = { PENDING: 'Chờ xác nhận', PROCESSING: 'Đang chuẩn bị', SHIPPING: 'Đang giao hàng', DELIVERED: 'Đã giao hàng', CANCELLED: 'Đã hủy', RETURNED: 'Đã trả hàng' };
const shipLabels = { PENDING: 'Chờ lấy hàng', PICKED_UP: 'Đã bàn giao vận chuyển', IN_TRANSIT: 'Đang vận chuyển', DELIVERED: 'Giao thành công', FAILED: 'Giao thất bại', RETURNED: 'Hoàn về kho', CANCELLED: 'Đã hủy' };

export function trackMarkup(t) {
  const ship = t.shipment;
  const steps = t.timeline.length
    ? t.timeline.map(x => `<li><span class="dot"></span><div><strong>${esc(orderLabels[x.status] || x.status)}</strong><small>${new Date(x.at).toLocaleString('vi-VN')}</small>${x.note ? `<p>${esc(x.note)}</p>` : ''}</div></li>`).join('')
    : '<li><span class="dot"></span><div><strong>Chưa có cập nhật</strong></div></li>';
  return `<div class="track-head"><span class="status">${esc(orderLabels[t.status] || t.status)}</span><small>Đặt lúc ${new Date(t.createdAt).toLocaleString('vi-VN')}</small></div>${ship ? `<div class="ship-card"><strong>${esc(ship.carrier)}</strong>${ship.trackingNumber ? `<span>Mã vận đơn: <b>${esc(ship.trackingNumber)}</b></span>` : ''}<span>${esc(shipLabels[ship.status] || ship.status)}</span>${ship.estimatedDeliveryAt ? `<span>Dự kiến giao: ${new Date(ship.estimatedDeliveryAt).toLocaleDateString('vi-VN')}</span>` : ''}${ship.deliveredAt ? `<span>Đã giao: ${new Date(ship.deliveredAt).toLocaleDateString('vi-VN')}</span>` : ''}</div>` : '<p class="muted">Cửa hàng chưa bàn giao đơn cho đơn vị vận chuyển.</p>'}<ol class="timeline">${steps}</ol>`;
}

// Chạy ngay, không khóa state.busy.
export const orderClickHandlers = {
  async track(b) {
    const wrap = b.parentElement, panel = wrap.querySelector('.track-panel');
    if (panel.dataset.loaded === '1') { panel.hidden = !panel.hidden; b.textContent = panel.hidden ? 'Theo dõi đơn hàng' : 'Ẩn theo dõi'; return; }
    b.disabled = true; const old = b.textContent; b.textContent = 'Đang tải…';
    try { const t = await request('order_track', { id: b.dataset.id }); panel.innerHTML = trackMarkup(t); panel.dataset.loaded = '1'; panel.hidden = false; b.textContent = 'Ẩn theo dõi'; }
    catch (err) { notify(err.message); b.textContent = old; }
    finally { b.disabled = false; }
  },
};

// Chạy trong khối khóa state.busy.
async function cancelOrder(b) {
  if (!confirm('Hủy đơn và hoàn lại số lượng vào kho?')) return;
  await mutate('order', { id: b.dataset.id, operation: 'cancel' });
  notify('Đã cập nhật đơn hàng');
}
export const orderLockedClickHandlers = { cancel: cancelOrder };

// Form .return-form: tự quản lý state.busy.
export async function returnForm(f, e) {
  if (state.busy) return;
  const data = Object.fromEntries(new FormData(f));
  const button = e.submitter;
  state.busy = true; if (button) button.disabled = true;
  try {
    await mutate('order', { id: data.id, operation: 'return_request', reasonCode: data.reasonCode, reasonNote: data.reasonNote || '' });
    notify('Đã gửi yêu cầu hoàn hàng — chờ cửa hàng duyệt');
  } catch (err) { notify(err.message); }
  finally { state.busy = false; if (button) button.disabled = false; }
}
