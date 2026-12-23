// Ngăn chi tiết đơn hàng cho NHÂN VIÊN: xem thông tin, xác nhận đơn, cập nhật vận chuyển.
// Không có thao tác về tiền (thu tiền, hoàn tiền) và không hủy đơn — các việc đó thuộc quản trị viên.
// Quy tắc nghiệp vụ vẫn do máy chủ quyết định (d.allowed trong api/staff.php → a_order()).
import { api, html, $, openDialog, drawer, confirmBox, toast, money, dt, num, orderBadge, payBadge, shipBadge, thumb, field, textarea, select, table, toInput,
  METHOD_LABEL, SHIP_LABEL, SHIP_ACTION } from '../../shared/core.js';

export const CARRIERS = ['GHN', 'GHTK', 'Viettel Post', 'J&T Express', 'Ninja Van', 'Giao hàng nội bộ'];

// ── Hộp thoại cập nhật vận chuyển (dùng cả ở trang Vận chuyển) ─────────────
export function shipDialog({ code, next, shipment, codStatus, onDone }) {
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
      <div data-only="DELIVERED" hidden class="notice">Đơn chuyển sang <strong>Đã giao hàng</strong>. ${codStatus === 'NOT_REQUIRED' ? 'Đơn 0đ không cần xác nhận thu tiền.' : 'Với đơn COD, quản trị viên sẽ xác nhận thu tiền ở trang quản trị.'}</div>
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
  const o = d.order, a = d.allowed, ship = d.shipment, f = d.fulfillment || {};
  const shipNext = (a.ship || []).filter(v => v !== 'RETURNED');
  return html`
    <div class="od-head"><h2 class="mono">#${o.order_code}</h2>${orderBadge(o.order_status)}<span class="muted small">Đặt lúc ${dt(o.created_at)}</span></div>
    ${a.confirm_blocked ? html`<div class="notice warn" style="margin-bottom:14px">${a.confirm_blocked} Việc xác nhận thu tiền do quản trị viên thực hiện ở trang quản trị.</div>` : ''}
    ${a.ship_blocked ? html`<div class="notice warn" role="alert" style="margin-bottom:14px">${a.ship_blocked}</div>` : ''}
    <div class="od-actions">
      ${a.confirm ? html`<button class="btn primary" data-act="confirm">Xác nhận đơn</button>` : ''}
      ${shipNext.length ? html`<button class="btn ${a.confirm ? '' : 'primary'}" data-act="ship">Cập nhật vận chuyển</button>` : ''}
    </div>

    ${o.recipient_name || o.recipient_phone || o.shipping_address ? html`<section class="panel"><div class="panel-head"><h2>Giao hàng</h2></div>
      <dl class="kv">
        <dt>Người nhận</dt><dd>${o.recipient_name}${o.recipient_phone ? ' · ' + o.recipient_phone : ''}</dd>
        <dt>Địa chỉ</dt><dd>${o.shipping_address || '—'}</dd>
        ${o.customer_note ? html`<dt>Ghi chú giao hàng</dt><dd>${o.customer_note}</dd>` : ''}
      </dl></section>` : ''}

    <section class="panel"><div class="panel-head"><h2>Sản phẩm</h2></div>
      ${table([
        { h: 'Sản phẩm', cell: i => html`<div class="cellrow">${thumb(i.image, i.product_name_snapshot)}<div><span class="name">${i.product_name_snapshot}</span><span class="sub">${i.size_snapshot}${i.color_snapshot !== 'DEFAULT' ? ' / ' + i.color_snapshot : ''} · <span class="mono">${i.sku_snapshot}</span></span></div></div>` },
        { h: 'SL', cls: 'num', cell: i => num(i.quantity) },
      ], d.items)}</section>

    <section class="panel"><div class="panel-head"><h2>Thanh toán phục vụ giao hàng</h2></div>
      ${f.payment_status ? html`<div class="paybox"><div class="top"><span>${METHOD_LABEL[f.payment_method] || '—'}</span>${payBadge(f.payment_status, f.cod_status)}
        ${f.cod_due != null ? html`<strong class="right">Thu hộ (COD): ${money(f.cod_due)}</strong>` : ''}</div></div>` : html`<p class="muted">Chưa có trạng thái thanh toán.</p>`}
      <p class="muted small" style="margin-top:10px">${f.cod_status === 'NOT_REQUIRED' ? 'Đơn 0đ không cần thu hay hoàn tiền.' : 'Xác nhận thu tiền và hoàn tiền do quản trị viên thực hiện.'}</p></section>

    <section class="panel"><div class="panel-head"><h2>Vận chuyển</h2>${shipNext.length ? html`<button class="btn sm right" data-act="ship">Cập nhật</button>` : ''}</div>
      ${ship ? html`<dl class="kv"><dt>Trạng thái</dt><dd>${shipBadge(ship.shipping_status)}</dd><dt>Đơn vị vận chuyển</dt><dd>${ship.carrier_name}</dd><dt>Mã vận đơn</dt><dd class="mono">${ship.tracking_number || '—'}</dd>
        <dt>Bàn giao lúc</dt><dd>${dt(ship.shipped_at)}</dd><dt>Dự kiến giao</dt><dd>${dt(ship.estimated_delivery_at)}</dd><dt>Giao xong lúc</dt><dd>${dt(ship.delivered_at)}</dd></dl>
        ${d.shipment?.shipping_status === 'FAILED' ? html`<div class="notice warn" style="margin-top:10px">Vận đơn đang giao thất bại. Thao tác <strong>Hoàn về kho (RETURNED)</strong> cần quản trị viên phê duyệt và thực hiện ở trang quản trị.</div>` : ''}`
        : html`<p class="muted">${o.order_status === 'PROCESSING' ? 'Chưa tạo vận đơn. Chọn “Cập nhật vận chuyển” để nhập đơn vị vận chuyển và mã vận đơn.' : 'Chưa có vận đơn.'}</p>`}</section>

    <section class="panel"><div class="panel-head"><h2>Lịch sử đơn hàng</h2></div>
      <ol class="timeline">${d.tracking.map(t => html`<li>${orderBadge(t.status_update)}<time>${dt(t.created_at)}</time></li>`)}</ol></section>`;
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
    const a = b.dataset.act;
    if (a === 'confirm') {
      if (!await confirmBox({ title: 'Xác nhận đơn hàng?', message: 'Đơn chuyển sang “Đang chuẩn bị”. Lượt dùng mã giảm giá (nếu có) được ghi nhận là đã dùng.', ok: 'Xác nhận đơn' })) return;
      return update(await api.post('order_confirm', { code: o().order_code }), 'Đã xác nhận đơn hàng');
    }
    if (a === 'ship') return shipDialog({ code: o().order_code, next: (d.allowed.ship || []).filter(v => v !== 'RETURNED'), shipment: d.shipment, codStatus: d.fulfillment?.cod_status, onDone: r => update(r) });
  }

  async function handleAction(e) {
    const b = e.target.closest('[data-act]'); if (!b || busy || !owned()) return;
    busy = true; b.disabled = true;
    try { await run(b); } catch (err) { toast(err.message, 'bad'); }
    finally { busy = false; b.disabled = false; }
  }
  drawer.open('Chi tiết đơn hàng', view(d), handleAction);
}
