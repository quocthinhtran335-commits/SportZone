// Ngăn chi tiết đơn hàng dùng chung cho Đơn hàng, Vận chuyển, Đối soát.
// Mọi quy tắc nghiệp vụ nằm ở máy chủ (api/admin/orders.php); giao diện chỉ hiển thị thao tác mà máy chủ cho phép (d.allowed).
import { api, html, raw, $, openDialog, drawer, confirmBox, toast, money, dt, num, badge, orderBadge, payBadge, shipBadge, refundBadge, thumb, field, textarea, select, table, uid, toInput,
  METHOD_LABEL, SHIP_LABEL, SHIP_ACTION, REFUND_METHOD } from '../../shared/core.js';

export const CARRIERS = ['GHN', 'GHTK', 'Viettel Post', 'J&T Express', 'Ninja Van', 'Giao hàng nội bộ'];

const RETURN_TEXT = { REQUESTED: 'Chờ duyệt', APPROVED: 'Đã duyệt — chờ nhận lại hàng', REJECTED: 'Đã từ chối', RECEIVED: 'Đã nhận hàng — chờ đối soát COD', COMPLETED: 'Đã hoàn tất', CANCELLED: 'Đã hủy' };

function codBadge(codStatus) {
  if (codStatus === 'COLLECTED') return badge('ok', 'COD: Đã thu');
  if (codStatus === 'NOT_REQUIRED') return badge('ok', 'COD: Không cần thu tiền');
  if (codStatus === 'NOT_COLLECTED') return badge('', 'COD: Đã xác nhận chưa thu');
  if (codStatus === 'PENDING_RECONCILIATION') return badge('warn', 'COD: Chờ đối soát');
  return '';
}

// ── Hộp thoại cập nhật vận chuyển (dùng cả ở trang Vận chuyển) ─────────────
export function shipDialog({ code, next, shipment, paid, codStatus, onDone }) {
  const s = shipment || {};
  const fresh = s.shipping_status === 'CANCELLED';
  openDialog({
    title: 'Cập nhật vận chuyển · ' + code,
    submit: 'Cập nhật',
    body: html`<div class="stack">
      <p class="muted small">Đơn hàng hiện ${s.shipping_status ? html`có vận đơn <strong>${SHIP_LABEL[s.shipping_status]}</strong>` : 'chưa có vận đơn'}. Trạng thái đơn hàng tự đồng bộ theo vận chuyển.</p>
      ${select('Trạng thái vận chuyển mới', 'status', next.map(v => [v, SHIP_ACTION[v]]), next[0])}
      <div class="grid2">
        <label class="field"><span>Đơn vị vận chuyển</span><input name="carrier" list="carriers" value="${s.carrier_name || ''}" maxlength="100" placeholder="GHN, GHTK, Viettel Post…" autocomplete="off"><datalist id="carriers">${CARRIERS.map(c => html`<option value="${c}">`)}</datalist></label>
        ${field('Mã vận đơn', 'tracking', { value: fresh ? '' : (s.tracking_number || ''), attrs: 'maxlength="100" autocomplete="off"' })}
      </div>
      ${field('Dự kiến giao', 'eta', { type: 'datetime-local', value: fresh ? '' : toInput(s.estimated_delivery_at), hint: 'Giờ Việt Nam. Có thể để trống.' })}
      ${textarea('Ghi chú', 'note', { attrs: 'maxlength="300" rows="2"', hint: 'Bắt buộc khi giao thất bại. Ghi vào lịch sử đơn hàng.' })}
      <div data-only="RETURNED" hidden class="stack">
        <label class="check"><input type="checkbox" name="restockConfirmed" value="1"> Tôi đã nhận lại hàng và kiểm tra, cho phép hoàn kho</label>
        <div class="notice warn">Đơn sẽ chuyển sang <strong>Đã hủy</strong>, số lượng hàng được cộng lại vào kho đúng một lần và lượt dùng mã giảm giá được trả lại.${paid ? ' Đơn đã thu tiền nên hệ thống tạo yêu cầu hoàn tiền chờ xử lý.' : ''}</div>
        ${paid ? select('Hình thức hoàn tiền', 'refundMethod', Object.entries(REFUND_METHOD), 'BANK_TRANSFER') : ''}
      </div>
      <div data-only="DELIVERED" hidden class="notice">Đơn chuyển sang <strong>Đã giao hàng</strong>. ${codStatus === 'NOT_REQUIRED' ? 'Đơn 0đ không cần xác nhận thu tiền.' : 'Với đơn COD, hãy vào mục thanh toán để xác nhận đã thu tiền.'}</div>
    </div>`,
    onOpen(form) {
      const sync = () => { const v = form.elements.status.value; form.querySelectorAll('[data-only]').forEach(n => { n.hidden = n.dataset.only !== v; }); };
      form.elements.status.addEventListener('change', sync); sync();
    },
    onSubmit: async (form, v) => {
      const r = await api.post('ship_update', {
        code, status: v.status, carrier: v.carrier || null, tracking: v.tracking || null, eta: v.eta || null, note: v.note || null,
        restockConfirmed: v.status === 'RETURNED' && !!v.restockConfirmed, refundMethod: v.refundMethod || 'BANK_TRANSFER',
      });
      toast('Đã cập nhật vận chuyển');
      onDone?.(r);
    },
  });
}

// ── Hiển thị chi tiết ─────────────────────────────────────────────────────
function view(d) {
  const o = d.order, a = d.allowed, ship = d.shipment;
  const unrefunded = o.order_status !== 'DELIVERED' && ['CANCELLED', 'RETURNED'].includes(o.order_status) && d.payments.some(p => p.payment_status === 'SUCCESS' && p.refundable > 0);
  return html`
    <div class="od-head"><h2 class="mono">#${o.order_code}</h2>${orderBadge(o.order_status)}<span class="muted small">Đặt lúc ${dt(o.created_at)}</span></div>
    ${unrefunded ? html`<div class="notice bad" role="alert" style="margin-bottom:14px"><strong>Đơn đã hủy nhưng khoản đã thu chưa được hoàn đủ.</strong> Tạo hoặc xử lý yêu cầu hoàn tiền ở mục Thanh toán bên dưới.</div>` : ''}
    ${a.confirm_blocked ? html`<div class="notice warn" style="margin-bottom:14px">${a.confirm_blocked}</div>` : ''}
    ${a.ship_blocked ? html`<div class="notice warn" role="alert" style="margin-bottom:14px">${a.ship_blocked}</div>` : ''}
    <div class="od-actions">
      ${a.confirm ? html`<button class="btn primary" data-act="confirm">Xác nhận đơn</button>` : ''}
      ${a.ship.length ? html`<button class="btn ${a.confirm ? '' : 'primary'}" data-act="ship">Cập nhật vận chuyển</button>` : ''}
      ${a.cancel ? html`<button class="btn danger" data-act="cancel">Hủy đơn</button>` : ''}
    </div>

    <section class="panel"><div class="panel-head"><h2>Khách hàng và giao hàng</h2></div>
      <dl class="kv">
        <dt>Tài khoản</dt><dd>${o.user_name} · <span class="muted">${o.email}</span>${o.user_status === 'BANNED' ? html` <span class="badge bad">Đã khóa</span>` : ''}</dd>
        <dt>Người nhận</dt><dd>${o.recipient_name} · ${o.recipient_phone}</dd>
        <dt>Địa chỉ</dt><dd>${o.shipping_address}</dd>
        ${o.customer_note ? html`<dt>Ghi chú của khách</dt><dd>${o.customer_note}</dd>` : ''}
        ${o.coupon_code_snapshot ? html`<dt>Mã giảm giá</dt><dd class="mono">${o.coupon_code_snapshot}</dd>` : ''}
        ${o.cancel_reason ? html`<dt>Lý do hủy</dt><dd>${o.cancel_reason}${o.cancelled_at ? html` <span class="muted">(${dt(o.cancelled_at)})</span>` : ''}</dd>` : ''}
        ${o.delivered_at ? html`<dt>Giao lúc</dt><dd>${dt(o.delivered_at)}</dd>` : ''}
      </dl></section>

    <section class="panel"><div class="panel-head"><h2>Sản phẩm</h2></div>
      ${table([
        { h: 'Sản phẩm', cell: i => html`<div class="cellrow">${thumb(i.image, i.product_name_snapshot)}<div><span class="name">${i.product_name_snapshot}</span><span class="sub">${i.size_snapshot}${i.color_snapshot !== 'DEFAULT' ? ' / ' + i.color_snapshot : ''} · <span class="mono">${i.sku_snapshot}</span></span></div></div>` },
        { h: 'SL', cls: 'num', cell: i => num(i.quantity) },
        { h: 'Đơn giá', cls: 'num', cell: i => money(i.unit_price) },
        { h: 'Giảm', cls: 'num', cell: i => i.discount_amount ? '−' + money(i.discount_amount) : '—' },
        { h: 'Thành tiền', cls: 'num', cell: i => money(i.line_total) },
      ], d.items)}
      <div class="sumlines"><div><span>Tiền hàng</span><span>${money(o.total_amount)}</span></div>
        <div><span>Giảm giá</span><span>−${money(o.discount_amount)}</span></div>
        <div><span>Phí giao hàng</span><span>${o.shipping_fee ? money(o.shipping_fee) : 'Miễn phí'}</span></div>
        <div class="total"><span>Tổng thanh toán</span><span>${money(o.final_amount)}</span></div></div></section>

    <section class="panel"><div class="panel-head"><h2>Thanh toán</h2></div>
      ${d.payments.length ? d.payments.map(p => payBox(p, d)) : html`<div class="notice bad">Đơn chưa có bản ghi thanh toán. Cần kiểm tra dữ liệu.</div>`}</section>

    <section class="panel"><div class="panel-head"><h2>Hoàn hàng</h2></div>
      ${d.returns && d.returns.length ? d.returns.map(r => html`<div class="paybox">
        <div class="top"><strong>Yêu cầu #${r.return_id}</strong><span>${r.status === 'COMPLETED' && r.refund_pending > 0 && !r.refund ? 'Đã nhận lại hàng – đang chờ hoàn tiền' : (r.status === 'RECEIVED' && r.cod_status === 'NOT_REQUIRED' ? 'Đã nhận lại hàng' : (RETURN_TEXT[r.status] || r.status))}</span>${codBadge(r.cod_status)}<span class="muted small right">${dt(r.created_at)}</span></div>
        <p class="small" style="margin-top:6px">Lý do khách chọn: ${r.reason}</p>
        ${r.admin_note ? html`<p class="small muted" style="margin-top:4px">Ghi chú của cửa hàng: ${r.admin_note}</p>` : ''}
        ${r.status === 'COMPLETED' && r.items?.length ? html`<p class="small">Đã nhập lại kho bán được ${num(r.items.reduce((n, i) => n + i.restock_quantity, 0))}/${num(r.items.reduce((n, i) => n + i.quantity, 0))} sản phẩm trả.</p>` : ''}
        ${r.status === 'COMPLETED' && r.refund ? html`<p class="small" style="margin-top:4px">Đã hoàn <strong>${money(r.refund)}</strong> cho khách — doanh thu đã trừ khoản này.</p>` : ''}
        ${r.status === 'COMPLETED' && r.refund_pending ? html`<p class="small" style="margin-top:4px">Đã nhận lại hàng – đang chờ hoàn <strong>${money(r.refund_pending)}</strong> (xác nhận đã chuyển ở mục Thanh toán bên trên).</p>` : ''}
        ${r.status === 'COMPLETED' && !r.refund && !r.refund_pending && ['NOT_COLLECTED', 'NOT_REQUIRED'].includes(r.cod_status) ? html`<p class="small muted" style="margin-top:4px">${r.cod_status === 'NOT_REQUIRED' ? 'Đơn 0đ không cần thu tiền, không tạo khoản hoàn.' : 'Đơn COD đã xác nhận chưa thu tiền nên không tạo khoản hoàn.'}</p>` : ''}
        ${r.cod_status === 'PENDING_RECONCILIATION' && ['REQUESTED', 'RECEIVED'].includes(r.status) ? html`<div class="notice warn" style="margin-top:10px">Đơn COD đang <strong>chờ đối soát thu tiền</strong>. Chỉ hoàn tất trả hàng sau khi xác nhận <em>Đã nhận tiền</em> hoặc <em>Xác nhận chưa thu COD</em> ở mục Thanh toán bên trên.</div>` : ''}
        ${r.can_receive_cod_wait || r.can_complete || r.can_reject ? html`<div class="od-actions" style="margin:10px 0 0">
          ${r.can_receive_cod_wait ? html`<button class="btn sm" data-act="return-receive">Đã nhận hàng — chờ đối soát COD</button>` : ''}
          ${r.can_complete ? html`<button class="btn sm primary" data-act="return-approve" data-id="${r.return_id}">${['NOT_COLLECTED', 'NOT_REQUIRED'].includes(r.cod_status) ? 'Hoàn tất trả hàng (không hoàn tiền)' : 'Hoàn tất trả hàng & hoàn tiền'}</button>` : ''}
          ${r.can_reject ? html`<button class="btn sm danger" data-act="return-reject">Từ chối</button>` : ''}
        </div>` : ''}
        ${r.can_complete ? html`<p class="muted small mt-s">${r.cod_status === 'NOT_REQUIRED' ? 'Đơn 0đ không có khoản hoàn tiền: chỉ nhập lại phần hàng còn bán được.' : r.cod_status === 'NOT_COLLECTED' ? 'Đơn COD đã xác nhận chưa thu tiền: chỉ nhập lại phần hàng còn bán được, không tạo khoản hoàn.' : 'Duyệt nghĩa là cửa hàng đã nhận lại hàng: xác nhận số lượng còn bán được để nhập kho, khoản hoàn tiền được xử lý riêng.'}</p>` : ''}
      </div>`) : html`<p class="muted">Đơn này chưa có yêu cầu hoàn hàng nào.</p>`}</section>

    <section class="panel"><div class="panel-head"><h2>Vận chuyển</h2>${a.ship.length ? html`<button class="btn sm right" data-act="ship">Cập nhật</button>` : ''}</div>
      ${ship ? html`<dl class="kv"><dt>Trạng thái</dt><dd>${shipBadge(ship.shipping_status)}</dd><dt>Đơn vị vận chuyển</dt><dd>${ship.carrier_name}</dd><dt>Mã vận đơn</dt><dd class="mono">${ship.tracking_number || '—'}</dd>
        <dt>Bàn giao lúc</dt><dd>${dt(ship.shipped_at)}</dd><dt>Dự kiến giao</dt><dd>${dt(ship.estimated_delivery_at)}</dd><dt>Giao xong lúc</dt><dd>${dt(ship.delivered_at)}</dd></dl>`
        : html`<p class="muted">${o.order_status === 'PROCESSING' ? 'Chưa tạo vận đơn. Chọn “Cập nhật vận chuyển” để nhập đơn vị vận chuyển và mã vận đơn.' : 'Chưa có vận đơn.'}</p>`}</section>

    <section class="panel"><div class="panel-head"><h2>Lịch sử đơn hàng</h2></div>
      <ol class="timeline">${d.tracking.map(t => html`<li>${orderBadge(t.status_update)}<span>${t.note || ''}</span><time>${dt(t.created_at)}${t.by_name ? ' · ' + t.by_name : ''}</time></li>`)}</ol></section>`;
}

function payBox(p, d) {
  const refunds = d.refunds.filter(r => r.payment_id === p.payment_id);
  return html`<div class="paybox">
    <div class="top"><strong>Thanh toán #${p.payment_id}</strong><span>${METHOD_LABEL[p.payment_method] || p.payment_method}</span>${payBadge(p.payment_status, p.cod_status)}<strong class="right">${money(p.amount)}</strong></div>
    <dl class="kv" style="margin-top:8px">
      ${p.transaction_id ? html`<dt>Mã giao dịch</dt><dd class="mono">${p.transaction_id}</dd>` : ''}
      ${p.paid_at ? html`<dt>Đã thu lúc</dt><dd>${dt(p.paid_at)}</dd>` : ''}
      ${p.failure_reason ? html`<dt>Lý do không thu được</dt><dd>${p.failure_reason}</dd>` : ''}
      ${p.payment_status === 'SUCCESS' ? html`<dt>Đã/đang hoàn</dt><dd>${money(p.refunded)} · còn có thể hoàn ${money(p.refundable)}</dd>` : ''}
    </dl>
    ${p.can_confirm || p.can_reject || p.can_payos_reconcile || p.can_payos_resolve_review || (p.payment_status === 'SUCCESS' && p.refundable > 0) ? html`<div class="od-actions" style="margin:10px 0 0">
      ${p.can_payos_reconcile ? html`<button class="btn sm primary" data-act="payos-reconcile" data-id="${p.payment_id}">Đối soát lại PayOS</button>` : ''}
    ${p.can_payos_resolve_review ? html`<button class="btn sm" data-act="payos-resolve-review" data-id="${p.payment_id}">Đánh dấu đã đối soát</button>` : ''}
      ${p.can_confirm ? html`<button class="btn sm primary" data-act="pay-confirm" data-id="${p.payment_id}">Xác nhận đã nhận tiền</button>` : ''}
      ${p.can_reject ? html`<button class="btn sm danger" data-act="pay-reject" data-id="${p.payment_id}">${p.payment_method === 'COD' ? 'Xác nhận chưa thu COD' : 'Không nhận được tiền'}</button>` : ''}
      ${p.payment_status === 'SUCCESS' && p.refundable > 0 ? html`<button class="btn sm" data-act="refund-new" data-id="${p.payment_id}">Tạo khoản hoàn riêng của đơn</button>` : ''}
    </div>` : ''}
    ${p.can_confirm ? html`<p class="muted small mt-s">${p.confirm_hint}</p>` : ''}
    ${refunds.length ? html`<div class="mt-s">${refunds.map(r => html`<div class="paybox" style="background:#fff">
      <div class="top">${refundBadge(r.status)}<span>Hoàn ${money(r.amount)} · ${REFUND_METHOD[r.refund_method]}</span><span class="muted small right">${dt(r.refunded_at || r.created_at)}</span></div>
      <p class="small muted" style="margin-top:4px">${r.return_id != null ? 'Hồ sơ trả hàng #' + r.return_id : 'Hoàn tiền riêng của đơn'}${r.retry_of_refund_id != null ? ' · Thử lại khoản #' + r.retry_of_refund_id : ''}</p>
      <p class="small muted" style="margin-top:4px">${r.reason}${r.provider_refund_id ? html` · mã <span class="mono">${r.provider_refund_id}</span>` : ''}</p>
      ${r.retryable > 0 ? html`<div class="od-actions" style="margin:8px 0 0"><button class="btn sm" data-act="refund-retry" data-id="${r.refund_id}">Thử lại khoản hoàn</button><span class="small muted">Còn có thể thử lại ${money(r.retryable)}</span></div>` : ''}
      ${r.status === 'PENDING' ? html`<div class="od-actions" style="margin:8px 0 0"><button class="btn sm primary" data-act="refund-done" data-id="${r.refund_id}">Đã hoàn xong</button><button class="btn sm" data-act="refund-fail" data-id="${r.refund_id}">Hoàn thất bại</button><button class="btn sm ghost" data-act="refund-cancel" data-id="${r.refund_id}">Hủy yêu cầu</button></div>` : ''}</div>`)}</div>` : ''}
  </div>`;
}

// ── Mở ngăn và xử lý thao tác ──────────────────────────────────────────────
let orderOpenSequence = 0;
export async function openOrder(code, { onChange } = {}) {
  const my = ++orderOpenSequence, origin = location.hash, revision = drawer.revision;
  const current = () => my === orderOpenSequence && origin === location.hash;
  let d;
  try { d = await api.get('order', { code }); }
  catch (err) { if (current() && drawer.revision === revision) toast(err.message, 'bad'); return; }
  if (!current() || drawer.revision !== revision) return;
  let busy = false;
  const owned = () => origin === location.hash && drawer.el.open && drawer.onClick === handleAction;
  const update = (nd, msg) => { d = nd; if (owned()) drawer.set(view(d)); if (msg) toast(msg); onChange?.(d); };
  const o = () => d.order;

  async function run(b) {
    const a = b.dataset.act, id = Number(b.dataset.id), pay = d.payments.find(p => p.payment_id === id);
    if (a === 'confirm') {
      if (!await confirmBox({ title: 'Xác nhận đơn hàng?', message: 'Đơn chuyển sang “Đang chuẩn bị”. Lượt dùng mã giảm giá (nếu có) được ghi nhận là đã dùng.', ok: 'Xác nhận đơn' })) return;
      return update(await api.post('order_confirm', { code: o().order_code }), 'Đã xác nhận đơn hàng');
    }
    if (a === 'ship') return shipDialog({ code: o().order_code, next: d.allowed.ship, shipment: d.shipment, paid: d.allowed.cancel_needs_refund, codStatus: d.cod_status, onDone: r => update(r) });
    if (a === 'cancel') {
      const paid = d.allowed.cancel_needs_refund;
      return openDialog({
        title: 'Hủy đơn #' + o().order_code, submit: 'Hủy đơn', danger: true, cancel: 'Không hủy', size: 'sm',
        body: html`<div class="stack"><div class="notice warn">Hàng trong đơn được hoàn lại kho đúng một lần, mã giảm giá được trả lượt dùng.${paid ? ' Đơn đã thu tiền: hệ thống tạo yêu cầu hoàn tiền chờ xử lý.' : ''}</div>
          ${textarea('Lý do hủy', 'reason', { required: true, attrs: 'maxlength="400" rows="3" placeholder="Ví dụ: khách yêu cầu hủy, hết hàng thực tế…"' })}
          ${paid ? select('Hình thức hoàn tiền', 'refundMethod', Object.entries(REFUND_METHOD), 'BANK_TRANSFER') : ''}</div>`,
        onSubmit: async (f, v) => update(await api.post('order_cancel', { code: o().order_code, reason: v.reason, refundMethod: v.refundMethod || 'BANK_TRANSFER' }), 'Đã hủy đơn và hoàn kho'),
      });
    }
    if (a === 'pay-confirm' && pay) {
      const cod = pay.payment_method === 'COD';
      return openDialog({
        title: 'Xác nhận đã nhận tiền', submit: 'Xác nhận đã nhận tiền', size: 'sm',
        body: html`<div class="stack"><div class="notice">Cần thu: <strong>${money(pay.amount)}</strong> · ${METHOD_LABEL[pay.payment_method]}. Chỉ xác nhận khi tiền đã thực sự về tài khoản hoặc đã thu tiền mặt.</div>
          ${field('Số tiền thực nhận (VND)', 'amount', { type: 'number', required: true, attrs: 'min="0" step="1" inputmode="numeric"', hint: 'Nhập đúng số trên sao kê hoặc biên nhận. Sai số tiền thì hệ thống không ghi nhận.' })}
          ${field(cod ? 'Mã phiếu thu COD / mã đối soát (nếu có)' : 'Mã giao dịch ngân hàng', 'transactionId', { required: !cod, attrs: 'maxlength="100" autocomplete="off"', hint: cod ? '' : 'Dùng để đối chiếu và chống ghi nhận trùng một giao dịch.' })}</div>`,
        onSubmit: async (f, v) => update(await api.post('pay_confirm', { paymentId: id, amount: v.amount === '' ? -1 : Number(v.amount), transactionId: v.transactionId || null }), 'Đã ghi nhận thanh toán'),
      });
    }
    if (a === 'payos-reconcile' && pay) {
      try {
        return update(await api.post('payos_reconcile', { paymentId: id }), 'Đã đối soát và cập nhật từ PayOS');
      } catch (err) {
        try { update(await api.get('order', { code: o().order_code })); } catch {}
        throw err;
      }
    }
    if (a === 'payos-resolve-review' && pay) {
      return openDialog({
        title: 'Xác nhận đã đối soát giao dịch PayOS', submit: 'Đánh dấu đã đối soát', size: 'sm',
        body: html`<div class="stack"><p class="muted">Chỉ xác nhận sau khi đã kiểm tra giao dịch và xử lý xong khoản tiền liên quan.</p>${textarea('Ghi chú đối soát', 'note', { required: true, attrs: 'maxlength="400" rows="3" minlength="3" placeholder="Ví dụ: Đã kiểm tra sao kê và hoàn tiền cho khách…"' })}</div>`,
        onSubmit: async (f, v) => {
          if ((v.note || '').trim().length < 3) throw new Error('Ghi chú đối soát phải có ít nhất 3 ký tự.');
          update(await api.post('payos_resolve_review', { paymentId: id, note: v.note }), 'Đã đóng cờ đối soát PayOS');
        },
      });
    }
    if (a === 'pay-reject' && pay) {
      const cod = pay.payment_method === 'COD';
      return openDialog({
        title: cod ? 'Xác nhận chưa thu tiền COD' : 'Không nhận được tiền', submit: 'Ghi nhận', danger: true, size: 'sm',
        body: html`<div class="stack"><p class="muted">${cod ? `Xác nhận khoản COD #${id} chưa thu được tiền (khách không trả tiền / trả hàng chưa thu COD). Khi hoàn tất trả hàng sẽ không tạo yêu cầu hoàn tiền.` : `Đánh dấu thanh toán #${id} là không thành công. Đơn vẫn giữ nguyên; bạn có thể xác nhận lại nếu tiền về sau hoặc hủy đơn.`}</p>${textarea('Lý do', 'reason', { required: true, attrs: 'maxlength="400" rows="3"', placeholder: cod ? 'Ví dụ: đối soát shipper xác nhận chưa thu tiền COD' : 'Ví dụ: chưa thấy tiền về sau 24 giờ' })}</div>`,
        onSubmit: async (f, v) => update(await api.post('pay_reject', { paymentId: id, reason: v.reason }), 'Đã ghi nhận'),
      });
    }
    if (a === 'refund-new' || a === 'refund-retry') {
      const retry = a === 'refund-retry' ? d.refunds.find(r => r.refund_id === id) : null;
      const refundPay = retry ? d.payments.find(p => p.payment_id === retry.payment_id) : pay;
      const max = retry ? retry.retryable : refundPay?.refundable;
      if (!refundPay || !max || (a === 'refund-retry' && !retry)) return toast('Khoản hoàn không còn khả dụng. Hãy tải lại đơn.', 'bad');
      const key = uid();
      return openDialog({
        title: retry ? 'Thử lại khoản hoàn #' + retry.refund_id : 'Tạo khoản hoàn riêng của đơn', submit: 'Tạo yêu cầu', size: 'sm',
        body: html`<div class="stack"><div class="notice">${retry ? (retry.return_id != null ? 'Khoản hoàn thay thế thuộc hồ sơ trả hàng #' + retry.return_id + '. ' : 'Thử lại khoản hoàn riêng của đơn. ') : 'Nếu thay thế khoản hoàn đã thất bại của hồ sơ trả hàng, hãy dùng nút Thử lại ở khoản đó. '}Còn có thể hoàn: <strong>${money(max)}</strong>. Yêu cầu ở trạng thái chờ cho đến khi bạn xác nhận đã hoàn tiền thật.</div>
          ${field('Số tiền hoàn (VND)', 'amount', { type: 'number', value: max, required: true, attrs: `min="1" max="${max}" step="1"` })}
          ${select('Hình thức hoàn', 'method', Object.entries(REFUND_METHOD), retry?.refund_method || (refundPay.payment_method === 'COD' ? 'CASH' : 'BANK_TRANSFER'))}
          ${textarea('Lý do', 'reason', { required: true, attrs: 'maxlength="400" rows="2"' })}</div>`,
        onSubmit: async (f, v) => update(await api.post('refund_create', {
          paymentId: refundPay.payment_id, amount: Number(v.amount), method: v.method, reason: v.reason, key,
          ...(retry ? { retryRefundId: retry.refund_id } : {}),
        }), 'Đã tạo yêu cầu hoàn tiền'),
      });
    }
    if (a === 'return-receive') {
      return openDialog({
        title: 'Đã nhận hàng — chờ đối soát COD #' + o().order_code, submit: 'Ghi nhận chờ đối soát', size: 'sm',
        body: html`<div class="stack"><div class="notice warn">Đơn COD chưa xác nhận thu tiền. Hệ thống sẽ lưu trạng thái <strong>Đã nhận hàng — chờ đối soát COD</strong> và chưa nhập kho hay tạo hoàn tiền cho đến khi xác nhận tình trạng thu tiền.</div>${textarea('Ghi chú (không bắt buộc)', 'note', { attrs: 'maxlength="500" rows="2" placeholder="Ví dụ: Đã nhận hàng hoàn, chờ kế toán đối soát shipper"' })}</div>`,
        onSubmit: async (f, v) => update(await api.post('return_receive', { code: o().order_code, note: v.note || null }), 'Đã ghi nhận chờ đối soát COD'),
      });
    }
    if (a === 'return-approve') {
      const ret = d.returns.find(r => r.return_id === id && r.can_complete);
      if (!ret || !ret.items?.length) return toast('Thiếu thông tin hàng trả. Hãy tải lại chi tiết đơn.', 'bad');
      const codNotCollected = ret.cod_status === 'NOT_COLLECTED';
      const noCollection = ret.cod_status === 'NOT_REQUIRED';
      const code = o().order_code;
      return openDialog({
        title: 'Hoàn tất yêu cầu hoàn hàng #' + code, submit: 'Hoàn tất trả hàng',
        body: html`<div class="stack">
          <div class="notice warn">Chỉ nhập kho số lượng đã kiểm tra, còn đủ điều kiện bán. Hàng hỏng hoặc không bán được phải để số nhập kho là 0. ${noCollection ? 'Đơn 0đ không có khoản hoàn tiền.' : codNotCollected ? 'Đơn COD đã xác nhận chưa thu, không tạo khoản hoàn.' : 'Số lượng nhập kho không làm thay đổi số tiền phải hoàn cho khách.'}</div>
          ${ret.items.map(i => html`<div class="paybox"><strong>${i.product_name_snapshot}</strong><p class="small muted">SKU ${i.sku_snapshot} · ${i.size_snapshot}${i.color_snapshot !== 'DEFAULT' ? ' / ' + i.color_snapshot : ''} · SL trả: ${num(i.quantity)}</p>
            ${field('Số lượng còn bán được', 'restock-' + i.return_item_id, { type: 'number', value: i.default_restock_quantity, required: true, attrs: `min="0" max="${i.quantity}" step="1"` })}</div>`)}
          <label class="check"><input type="checkbox" name="inspected" value="1" required> Tôi đã nhận và kiểm tra hàng trả, xác nhận số lượng trên thực sự đủ điều kiện bán.</label>
        </div>`,
        onSubmit: async (f, v) => {
          const restock = ret.items.map(i => {
            const text = v['restock-' + i.return_item_id];
            const quantity = Number(text);
            if (text === '' || text == null || !Number.isInteger(quantity) || quantity < 0 || quantity > i.quantity) throw new Error('Số lượng nhập lại phải là số nguyên trong phạm vi hàng trả.');
            return { returnItemId: i.return_item_id, quantity };
          });
          if (!v.inspected) throw new Error('Hãy xác nhận đã kiểm tra hàng trả.');
          update(await api.post('return_approve', { code, returnId: ret.return_id, restock }), 'Đã hoàn tất trả hàng');
        },
      });
    }
    if (a === 'return-reject') {
      return openDialog({
        title: 'Từ chối yêu cầu hoàn hàng #' + o().order_code, submit: 'Từ chối yêu cầu', danger: true, size: 'sm',
        body: html`<div class="stack"><p class="muted">Khách sẽ thấy lý do này trong mục Đơn hàng của tôi.</p>${textarea('Lý do từ chối', 'note', { required: true, attrs: 'maxlength="500" rows="3" placeholder="Ví dụ: sản phẩm đã qua sử dụng, không còn nguyên tem…"' })}</div>`,
        onSubmit: async (f, v) => update(await api.post('return_reject', { code: o().order_code, note: v.note }), 'Đã từ chối yêu cầu hoàn hàng'),
      });
    }
    if (a === 'refund-done') {
      return openDialog({
        title: 'Xác nhận đã hoàn tiền', submit: 'Đã hoàn xong', size: 'sm',
        body: html`<div class="stack"><p class="muted">Chỉ xác nhận khi tiền đã được chuyển trả cho khách.</p>${field('Mã giao dịch hoàn tiền (nếu có)', 'providerRefundId', { attrs: 'maxlength="100" autocomplete="off"' })}</div>`,
        onSubmit: async (f, v) => update(await api.post('refund_update', { refundId: id, status: 'SUCCESS', providerRefundId: v.providerRefundId || null }), 'Đã ghi nhận hoàn tiền'),
      });
    }
    if (a === 'refund-fail' || a === 'refund-cancel') {
      const fail = a === 'refund-fail';
      if (!await confirmBox({ title: fail ? 'Đánh dấu hoàn tiền thất bại?' : 'Hủy yêu cầu hoàn tiền?', message: fail ? 'Dùng khi ngân hàng/kênh thanh toán từ chối. Bạn có thể dùng Thử lại khoản hoàn để giữ liên kết với hồ sơ trả hàng (nếu có).' : 'Yêu cầu sẽ đóng lại, không hoàn tiền.', ok: fail ? 'Đánh dấu thất bại' : 'Hủy yêu cầu', danger: true })) return;
      return update(await api.post('refund_update', { refundId: id, status: fail ? 'FAILED' : 'CANCELLED' }), 'Đã cập nhật yêu cầu hoàn tiền');
    }
  }

  async function handleAction(e) {
    const b = e.target.closest('[data-act]'); if (!b || busy || !owned()) return;
    busy = true; b.disabled = true;
    try { await run(b); } catch (err) { toast(err.message, 'bad'); }
    finally { busy = false; b.disabled = false; }
  }
  drawer.open('Chi tiết đơn hàng', view(d), handleAction);
}
