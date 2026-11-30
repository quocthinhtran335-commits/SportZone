// Đơn hàng cho NHÂN VIÊN — cùng danh sách như trang quản trị nhưng không xuất CSV,
// thao tác trong ngăn chi tiết chỉ gồm xác nhận đơn và cập nhật vận chuyển.
import { api, html, mount, $, money, num, dt, table, pager, tabs, field, select, orderBadge, payBadge, shipBadge, METHOD_LABEL, ORDER_LABEL, PAY_LABEL, SHIP_LABEL, debounce } from '../../admin/core.js';
import { openOrder } from './order-detail.js';

const STATUS_TABS = ['', 'PENDING', 'PROCESSING', 'SHIPPING', 'DELIVERED', 'CANCELLED', 'RETURNED'];
const pick = (v, allowed) => allowed.includes(v) ? v : '';

export default {
  async render({ root, params, refreshBadges }) {
    const st = {
      page: 1, q: params.get('q') || '', status: pick(params.get('status') || '', STATUS_TABS), pay: pick(params.get('pay') || '', ['PENDING', 'SUCCESS', 'FAILED', 'CANCELLED']),
      method: pick(params.get('method') || '', Object.keys(METHOD_LABEL)), ship: pick(params.get('ship') || '', Object.keys(SHIP_LABEL)), from: '', to: '',
    };
    let data;
    mount(root, html`<div class="panel"><div id="od-filters"></div><div id="od-tabs"></div><div id="od-list"></div></div>`);
    const list = $('#od-list', root);

    function filters() {
      mount($('#od-filters', root), html`<div class="filters">
        ${field('Tìm đơn hàng', 'q', { cls: 'grow', value: st.q, attrs: 'type="search" placeholder="Mã đơn, tên, SĐT hoặc email…" autocomplete="off"' })}
        ${select('Thanh toán', 'pay', [['', 'Mọi trạng thái'], ...Object.entries(PAY_LABEL)], st.pay)}
        ${select('Phương thức', 'method', [['', 'Mọi phương thức'], ...Object.entries(METHOD_LABEL)], st.method)}
        ${select('Vận chuyển', 'ship', [['', 'Mọi trạng thái'], ...Object.entries(SHIP_LABEL)], st.ship)}
        ${field('Từ ngày', 'from', { type: 'date', value: st.from })}
        ${field('Đến ngày', 'to', { type: 'date', value: st.to })}</div>`);
    }
    async function load() {
      list.classList.add('loading');
      try { data = await api.get('orders', st); }
      catch (e) { mount(list, html`<div class="notice bad" role="alert">${e.message}</div>`); list.classList.remove('loading'); return; }
      list.classList.remove('loading'); draw();
    }
    function draw() {
      const c = data.counts, all = Object.values(c).reduce((s, n) => s + n, 0);
      mount($('#od-tabs', root), tabs(STATUS_TABS.map(v => ({ v, label: v ? ORDER_LABEL[v] : 'Tất cả', count: v ? c[v] || 0 : all })), st.status, 'data-status'));
      mount(list, html`${table([
        { h: 'Đơn hàng', cell: o => html`<a href="#" class="mono" data-open="${o.order_code}"><strong>${o.order_code}</strong></a><span class="sub nowrap">${dt(o.created_at)}</span>` },
        { h: 'Khách hàng', cell: o => html`${o.recipient_name}<span class="sub">${o.recipient_phone}</span>` },
        { h: 'Tổng tiền', cls: 'num', cell: o => html`<strong>${money(o.final_amount)}</strong><span class="sub">${num(o.item_qty)} sản phẩm${o.coupon_code_snapshot ? ' · mã ' + o.coupon_code_snapshot : ''}</span>` },
        { h: 'Thanh toán', cell: o => html`${payBadge(o.payment_status)}<span class="sub">${METHOD_LABEL[o.payment_method] || '—'}${o.transaction_id ? ' · ' + o.transaction_id : ''}</span>` },
        { h: 'Đơn hàng', cell: o => orderBadge(o.order_status) },
        { h: 'Vận chuyển', cell: o => html`${shipBadge(o.shipping_status)}${o.carrier_name ? html`<span class="sub">${o.carrier_name}${o.tracking_number ? ' · ' + o.tracking_number : ''}</span>` : ''}` },
        { h: '', cls: 'num', cell: o => html`<button class="btn sm" data-open="${o.order_code}">Xử lý</button>` },
      ], data.rows, { empty: 'Không có đơn hàng phù hợp.', emptyHint: html`<p>Thử bỏ bớt bộ lọc hoặc đổi từ khóa.</p>` })}${pager(data)}`);
    }

    root.addEventListener('click', e => {
      const t = e.target.closest('[data-status]'); if (t) { st.status = t.dataset.status; st.page = 1; return load(); }
      const p = e.target.closest('[data-page]'); if (p) { st.page = Number(p.dataset.page); return load(); }
      const o = e.target.closest('[data-open]'); if (o) { e.preventDefault(); openOrder(o.dataset.open, { onChange: () => { load(); refreshBadges(); } }); }
    });
    const reload = debounce(() => { st.page = 1; load(); }, 300);
    root.addEventListener('input', e => { if (e.target.name === 'q' && e.target.closest('.filters')) { st.q = e.target.value.trim(); reload(); } });
    root.addEventListener('change', e => {
      const n = e.target.name; if (!e.target.closest('.filters') || !['pay', 'method', 'ship', 'from', 'to'].includes(n)) return;
      st[n] = e.target.value;
      if (st.from && st.to && st.from > st.to) { [st.from, st.to] = [st.to, st.from]; filters(); }
      st.page = 1; load();
    });
    filters(); await load();
  },
};
