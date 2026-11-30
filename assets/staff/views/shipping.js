// Cập nhật trạng thái vận chuyển cho NHÂN VIÊN — cùng hàng đợi vận chuyển như trang quản trị.
// Quy tắc chuyển trạng thái do máy chủ quyết định (field `next`).
import { api, html, mount, $, toast, money, num, dt, table, tabs, orderBadge, shipBadge, payBadge, METHOD_LABEL, SHIP_ACTION } from '../../admin/core.js';
import { openOrder, shipDialog } from './order-detail.js';

const STAGES = [
  ['prepare', 'Cần bàn giao', 'Đơn đã xác nhận, chờ tạo vận đơn hoặc bàn giao cho đơn vị vận chuyển.'],
  ['shipping', 'Đang giao', 'Đơn đã bàn giao hoặc đang trên đường tới khách.'],
  ['failed', 'Giao thất bại', 'Cần giao lại hoặc nhận hàng hoàn về kho.'],
  ['done', 'Đã giao', '60 đơn giao thành công gần nhất.'],
  ['returned', 'Hoàn về kho', '60 vận đơn hoàn về kho gần nhất.'],
];

export default {
  async render({ root, params, refreshBadges }) {
    const st = { stage: STAGES.some(s => s[0] === params.get('stage')) ? params.get('stage') : 'prepare' };
    let data;
    mount(root, html`<div id="sh-tabs"></div><div class="panel"><div id="sh-info"></div><div id="sh-list"></div></div>`);
    const list = $('#sh-list', root);

    async function load() {
      list.classList.add('loading');
      try { data = await api.get('shipments', { stage: st.stage }); }
      catch (e) { mount(list, html`<div class="notice bad" role="alert">${e.message}</div>`); list.classList.remove('loading'); return; }
      list.classList.remove('loading'); draw();
    }
    function draw() {
      mount($('#sh-tabs', root), tabs(STAGES.map(([v, label]) => ({ v, label, count: data.counts[v] })), st.stage, 'data-stage'));
      const info = STAGES.find(s => s[0] === st.stage)[2];
      mount($('#sh-info', root), html`<p class="muted" style="margin-bottom:12px">${info}${st.stage === 'prepare' && data.pendingConfirm ? html` Còn <a href="#/orders?status=PENDING">${num(data.pendingConfirm)} đơn chờ xác nhận</a> chưa vào bước này.` : ''}</p>`);
      mount(list, table([
        { h: 'Đơn hàng', cell: o => html`<a href="#" class="mono" data-open="${o.order_code}"><strong>${o.order_code}</strong></a><span class="sub nowrap">${dt(o.created_at)}</span>` },
        { h: 'Người nhận', cell: o => html`${o.recipient_name}<span class="sub">${o.recipient_phone}</span><span class="sub clip" style="max-width:260px" title="${o.shipping_address}">${o.shipping_address}</span>` },
        { h: 'Cần thu', cls: 'num', cell: o => o.payment_method === 'COD' && o.payment_status !== 'SUCCESS' ? html`<strong>${money(o.final_amount)}</strong><span class="sub">Thu hộ (COD)</span>` : html`${payBadge(o.payment_status)}<span class="sub">${METHOD_LABEL[o.payment_method] || '—'}</span>` },
        { h: 'Vận chuyển', cell: o => html`${shipBadge(o.shipping_status)}${o.carrier_name ? html`<span class="sub">${o.carrier_name}${o.tracking_number ? ' · ' + o.tracking_number : ''}</span>` : ''}${o.estimated_delivery_at ? html`<span class="sub nowrap">Dự kiến ${dt(o.estimated_delivery_at)}</span>` : ''}` },
        { h: 'Đơn hàng', cell: o => html`${orderBadge(o.order_status)}${o.delivered_at || o.order_delivered_at ? html`<span class="sub nowrap">Giao ${dt(o.delivered_at || o.order_delivered_at)}</span>` : ''}` },
        { h: '', cls: 'num', cell: o => html`<div class="actions">${o.next.length ? html`<button class="btn sm primary" data-ship="${o.order_code}">${SHIP_ACTION[o.next[0]] === undefined ? 'Cập nhật' : 'Cập nhật vận chuyển'}</button>` : ''}<button class="btn sm ghost" data-open="${o.order_code}">Chi tiết</button></div>` },
      ], data.rows, { empty: 'Không có đơn nào ở bước này.', emptyHint: html`<p>Đơn mới xuất hiện sau khi được xác nhận ở mục Đơn hàng.</p>` }));
    }

    const done = () => { load(); refreshBadges(); };
    root.addEventListener('click', e => {
      const t = e.target.closest('[data-stage]'); if (t) { st.stage = t.dataset.stage; history.replaceState(null, '', '#/shipping?stage=' + st.stage); return load(); }
      const o = e.target.closest('[data-open]'); if (o) { e.preventDefault(); return openOrder(o.dataset.open, { onChange: done }); }
      const s = e.target.closest('[data-ship]'); if (!s) return;
      const row = data.rows.find(r => r.order_code === s.dataset.ship); if (!row) return;
      shipDialog({ code: row.order_code, next: row.next, shipment: row.shipping_status ? { shipping_status: row.shipping_status, carrier_name: row.carrier_name, tracking_number: row.tracking_number, estimated_delivery_at: row.estimated_delivery_at } : null, paid: row.payment_status === 'SUCCESS', onDone: done });
    });
    await load();
  },
};
