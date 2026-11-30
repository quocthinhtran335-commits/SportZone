// Ngăn chi tiết đơn hàng cho NHÂN VIÊN: xem thông tin, xác nhận đơn, cập nhật vận chuyển.
// Không có thao tác về tiền (thu tiền, hoàn tiền) và không hủy đơn — các việc đó thuộc quản trị viên.
// Quy tắc nghiệp vụ vẫn do máy chủ quyết định (d.allowed trong api/staff.php → a_order()).
import { api, html, $, openDialog, drawer, confirmBox, toast, money, dt, num, orderBadge, payBadge, shipBadge, thumb, field, textarea, select, table, toInput,
  METHOD_LABEL, SHIP_LABEL, SHIP_ACTION } from '../../admin/core.js';

export const CARRIERS = ['GHN', 'GHTK', 'Viettel Post', 'J&T Express', 'Ninja Van', 'Giao hàng nội bộ'];

// ── Hộp thoại cập nhật vận chuyển (dùng cả ở trang Vận chuyển) ─────────────
export function shipDialog({ code, next, shipment, onDone }) {
  const s = shipment || {};
  const fresh = s.shipping_status === 'CANCELLED';
  const options = (next || []).filter(v => v !== 'RETURNED');
  if (!options.length) return;
  openDialog({
    title: 'Cập nhật vận chuyển · ' + code,
    submit: 'Cập nhật',
    body: html`<div class="stack">
      <p class="muted small">Đơn hàng hiện ${s.shipping_status ? html`có vận đơn <strong>${SHIP_LABEL[s.shipping_status]}</strong>` : 'chưa có vận đơn'}. Trạng thái đơn hàng tự đồng bộ theo vận chuyển.</p>
      ${select('Trạng thái vận chuyển mới', 'status', options.map(v => [v, SHIP_ACTION[v]]), options[0])}
      <div class="grid2">
        <label class="field"><span>Đơn vị vận chuyển</span><input name="carrier" list="carriers" value="${s.carrier_name || ''}" maxlength="100" placeholder="GHN, GHTK, Viettel Post…" autocomplete="off"><datalist id="carriers">${CARRIERS.map(c => html`<option value="${c}">`)}</datalist></label>
        ${field('Mã vận đơn', 'tracking', { value: fresh ? '' : (s.tracking_number || ''), attrs: 'maxlength="100" autocomplete="off"' })}
      </div>
      ${field('Dự kiến giao', 'eta', { type: 'datetime-local', value: fresh ? '' : toInput(s.estimated_delivery_at), hint: 'Giờ Việt Nam. Có thể để trống.' })}
      ${textarea('Ghi chú', 'note', { attrs: 'maxlength="300" rows="2"', hint: 'Bắt buộc khi giao thất bại. Ghi vào lịch sử đơn hàng.' })}
      ${s.shipping_status === 'FAILED' ? html`<div class="notice warn">Vận đơn đang giao thất bại. Thao tác <strong>Hoàn về kho (RETURNED)</strong> cần quản trị viên phê duyệt và thực hiện ở trang quản trị.</div>` : ''}
      <div data-only="DELIVERED" hidden class="notice">Đơn chuyển sang <strong>Đã giao hàng</strong>. Với đơn COD, quản trị viên sẽ xác nhận thu tiền ở trang quản trị.</div>
    </div>`,
    onOpen(form) {
      const sync = () => { const v = form.elements.status.value; form.querySelectorAll('[data-only]').forEach(n => { n.hidden = n.dataset.only !== v; }); };
      form.elements.status.addEventListener('change', sync); sync();
    },
    onSubmit: async (form, v) => {
      const r = await api.post('ship_update', {
        code, status: v.status, carrier: v.carrier || null, tracking: v.tracking || null, eta: v.eta || null, note: v.note || null,
      });
      toast('Đã cập nhật vận chuyển');
      onDone?.(r);
    },
  });
}

// ── Hiển thị chi tiết (chỉ xem thanh toán, không thao tác tiền) ─────────────
function view(d) {
  const o = d.order, a = d.allowed, ship = d.shipment;
  const shipNext = (a.ship || []).filter(v => v !== 'RETURNED');
  return html`
    <div class="od-head"><h2 class="mono">#${o.order_code}</h2>${orderBadge(o.order_status)}<span class="muted small">Đặt lúc ${dt(o.created_at)}</span></div>
    ${a.confirm_blocked ? html`<div class="notice warn" style="margin-bottom:14px">${a.confirm_blocked} Việc xác nhận thu tiền do quản trị viên thực hiện ở trang quản trị.</div>` : ''}
    <div class="od-actions">
      ${a.confirm ? html`<button class="btn primary" data-act="confirm">Xác nhận đơn</button>` : ''}
      ${shipNext.length ? html`<button class="btn ${a.confirm ? '' : 'primary'}" data-act="ship">Cập nhật vận chuyển</button>` : ''}
    </div>

    <section class="panel"><div class="panel-head"><h2>Khách hàng và giao hàng</h2></div>
      <dl class="kv">
        <dt>Tài khoản</dt><dd>${o.user_name} · <span class="muted">${o.email}</span></dd>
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
      ${d.payments.length ? d.payments.map(p => html`<div class="paybox">
        <div class="top"><strong>Thanh toán #${p.payment_id}</strong><span>${METHOD_LABEL[p.payment_method] || p.payment_method}</span>${payBadge(p.payment_status)}<strong class="right">${money(p.amount)}</strong></div>
        <dl class="kv" style="margin-top:8px">
          ${p.transaction_id ? html`<dt>Mã giao dịch</dt><dd class="mono">${p.transaction_id}</dd>` : ''}
          ${p.paid_at ? html`<dt>Đã thu lúc</dt><dd>${dt(p.paid_at)}</dd>` : ''}
          ${p.failure_reason ? html`<dt>Lý do không thu được</dt><dd>${p.failure_reason}</dd>` : ''}
        </dl></div>`) : html`<div class="notice bad">Đơn chưa có bản ghi thanh toán. Cần báo quản trị viên kiểm tra dữ liệu.</div>`}
      <p class="muted small" style="margin-top:10px">Nhân viên chỉ xem trạng thái thanh toán. Xác nhận thu tiền và hoàn tiền do quản trị viên thực hiện.</p></section>

    <section class="panel"><div class="panel-head"><h2>Vận chuyển</h2>${shipNext.length ? html`<button class="btn sm right" data-act="ship">Cập nhật</button>` : ''}</div>
      ${ship ? html`<dl class="kv"><dt>Trạng thái</dt><dd>${shipBadge(ship.shipping_status)}</dd><dt>Đơn vị vận chuyển</dt><dd>${ship.carrier_name}</dd><dt>Mã vận đơn</dt><dd class="mono">${ship.tracking_number || '—'}</dd>
        <dt>Bàn giao lúc</dt><dd>${dt(ship.shipped_at)}</dd><dt>Dự kiến giao</dt><dd>${dt(ship.estimated_delivery_at)}</dd><dt>Giao xong lúc</dt><dd>${dt(ship.delivered_at)}</dd></dl>
        ${d.shipment?.shipping_status === 'FAILED' ? html`<div class="notice warn" style="margin-top:10px">Vận đơn đang giao thất bại. Thao tác <strong>Hoàn về kho (RETURNED)</strong> cần quản trị viên phê duyệt và thực hiện ở trang quản trị.</div>` : ''}`
        : html`<p class="muted">${o.order_status === 'PROCESSING' ? 'Chưa tạo vận đơn. Chọn “Cập nhật vận chuyển” để nhập đơn vị vận chuyển và mã vận đơn.' : 'Chưa có vận đơn.'}</p>`}</section>

    <section class="panel"><div class="panel-head"><h2>Lịch sử đơn hàng</h2></div>
      <ol class="timeline">${d.tracking.map(t => html`<li>${orderBadge(t.status_update)}<span>${t.note || ''}</span><time>${dt(t.created_at)}${t.by_name ? ' · ' + t.by_name : ''}</time></li>`)}</ol></section>`;
}

// ── Mở ngăn và xử lý thao tác ──────────────────────────────────────────────
export async function openOrder(code, { onChange } = {}) {
  let d = await api.get('order', { code });
  let busy = false;
  const update = (nd, msg) => { d = nd; drawer.set(view(d)); if (msg) toast(msg); onChange?.(d); };
  const o = () => d.order;

  async function run(b) {
    const a = b.dataset.act;
    if (a === 'confirm') {
      if (!await confirmBox({ title: 'Xác nhận đơn hàng?', message: 'Đơn chuyển sang “Đang chuẩn bị”. Lượt dùng mã giảm giá (nếu có) được ghi nhận là đã dùng.', ok: 'Xác nhận đơn' })) return;
      return update(await api.post('order_confirm', { code: o().order_code }), 'Đã xác nhận đơn hàng');
    }
    if (a === 'ship') return shipDialog({ code: o().order_code, next: (d.allowed.ship || []).filter(v => v !== 'RETURNED'), shipment: d.shipment, onDone: r => update(r) });
  }

  drawer.open('Chi tiết đơn hàng', view(d), async e => {
    const b = e.target.closest('[data-act]'); if (!b || busy) return;
    busy = true; b.disabled = true;
    try { await run(b); } catch (err) { toast(err.message, 'bad'); }
    finally { busy = false; b.disabled = false; }
  });
}
