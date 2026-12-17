// Chức năng 14 — Đơn hàng và thanh toán. Thao tác chi tiết nằm trong ngăn bên (order-detail.js).
import { api, html, mount, $, toast, confirmBox, openDialog, textarea, money, num, dt, vnToday, table, pager, tabs, field, select, badge, orderBadge, payBadge, shipBadge, METHOD_LABEL, ORDER_LABEL, PAY_LABEL, SHIP_LABEL, debounce } from '../core.js';
import { openOrder } from './order-detail.js';

const STATUS_TABS = ['', 'PENDING', 'PROCESSING', 'SHIPPING', 'DELIVERED', 'CANCELLED', 'RETURNED'];
const RETURN_STATUS_TEXT = { REQUESTED: 'Chờ duyệt', RECEIVED: 'Chờ đối soát COD' };
const COD_STATUS_BADGE = {
  COLLECTED: () => badge('ok', 'COD: Đã thu'),
  NOT_COLLECTED: () => badge('', 'COD: Chưa thu'),
  PENDING_RECONCILIATION: () => badge('warn', 'COD: Chờ đối soát'),
};
const pick = (v, allowed) => allowed.includes(v) ? v : '';

export default {
  async render({ root, params, refreshBadges }) {
    const st = {
      page: 1, q: params.get('q') || '', status: pick(params.get('status') || '', STATUS_TABS), pay: pick(params.get('pay') || '', ['PENDING', 'SUCCESS', 'FAILED', 'CANCELLED']),
      method: pick(params.get('method') || '', Object.keys(METHOD_LABEL)), ship: pick(params.get('ship') || '', Object.keys(SHIP_LABEL)), from: '', to: '',
    };
    let data, retData;
    mount(root, html`<div id="od-returns"></div><div class="panel"><div id="od-filters"></div><div id="od-tabs"></div><div id="od-list"></div></div>`);
    const list = $('#od-list', root);

    function filters() {
      mount($('#od-filters', root), html`<div class="filters">
        ${field('Tìm đơn hàng', 'q', { cls: 'grow', value: st.q, attrs: 'type="search" placeholder="Mã đơn, tên, SĐT hoặc email…" autocomplete="off"' })}
        ${select('Thanh toán', 'pay', [['', 'Mọi trạng thái'], ...Object.entries(PAY_LABEL)], st.pay)}
        ${select('Phương thức', 'method', [['', 'Mọi phương thức'], ...Object.entries(METHOD_LABEL)], st.method)}
        ${select('Vận chuyển', 'ship', [['', 'Mọi trạng thái'], ...Object.entries(SHIP_LABEL)], st.ship)}
        ${field('Từ ngày', 'from', { type: 'date', value: st.from, attrs: `max="${vnToday()}"` })}
        ${field('Đến ngày', 'to', { type: 'date', value: st.to, attrs: `max="${vnToday()}"` })}</div>
        <div class="filters" style="margin-bottom:12px"><span class="muted small">Xuất dữ liệu (khoảng ngày bên trên, mặc định 30 ngày gần nhất):</span>
        <a class="btn sm" id="od-csv-o" href="#" download>Đơn hàng theo ngày tạo (CSV)</a><a class="btn sm" id="od-csv-p" href="#" download>Thanh toán theo ngày tạo (CSV)</a></div>`);
      csv();
    }
    function csv() {
      const r = { from: st.from || vnToday(-29), to: st.to || vnToday() };
      const a = $('#od-csv-o', root), b = $('#od-csv-p', root);
      if (a) a.href = api.url('export', { type: 'orders', ...r });
      if (b) b.href = api.url('export', { type: 'payments', ...r });
    }
    async function loadReturns() {
      try { retData = await api.get('returns'); } catch { retData = { rows: [] }; }
      drawReturns();
    }
    function drawReturns() {
      const rows = retData?.rows || [];
      mount($('#od-returns', root), html`<div class="panel" style="margin-bottom:16px;${rows.length ? 'border-color:#e3c96a;background:linear-gradient(180deg,#fffbe9,#fff)' : ''}">
        <div class="panel-head"><h2>Yêu cầu hoàn hàng (${rows.length})</h2></div>
        ${rows.length ? rows.map(r => {
          const codBadgeEl = COD_STATUS_BADGE[r.cod_status]?.() || '';
          const waitCod = r.cod_status === 'PENDING_RECONCILIATION';
          return html`<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:9px 0;border-top:1px solid var(--line)">
          <button class="btn sm ghost mono" data-ropen="${r.order_code}"><strong>#${r.order_code}</strong></button>
          <span>${r.recipient_name} · ${r.recipient_phone}</span>
          ${codBadgeEl}
          ${r.status === 'RECEIVED' ? badge('info', RETURN_STATUS_TEXT.RECEIVED) : ''}
          <span class="muted small" style="flex:1;min-width:180px">${r.reason}</span>
          <span class="muted small">${dt(r.created_at)}</span>
          <strong>${money(r.final_amount)}</strong>
          ${waitCod
            ? html`<button class="btn sm primary" data-ropen="${r.order_code}">Đối soát &amp; xử lý</button>`
            : html`<button class="btn sm primary" data-rapprove="${r.order_code}">${r.cod_status === 'NOT_COLLECTED' ? 'Hoàn tất trả hàng (không hoàn tiền)' : 'Duyệt — nhập kho &amp; tạo hoàn tiền'}</button>`}
          <button class="btn sm danger" data-rreject="${r.order_code}">Từ chối</button>
        </div>`;
        }) : html`<p class="muted">Chưa có yêu cầu hoàn hàng nào đang chờ.</p>`}
      </div>`);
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

    root.addEventListener('click', async e => {
      const ra = e.target.closest('[data-rapprove]');
      if (ra) {
        if (ra.disabled) return;
        if (!await confirmBox({ title: 'Duyệt yêu cầu hoàn hàng #' + ra.dataset.rapprove + '?', message: 'Hệ thống sẽ cộng hàng vào kho và tạo yêu cầu hoàn tiền ở trạng thái chờ xác nhận (nếu đơn đã thu tiền). Đơn chuyển sang “Đã trả hàng”.', ok: 'Duyệt hoàn hàng' })) return;
        ra.disabled = true;
        try { await api.post('return_approve', { code: ra.dataset.rapprove }); toast('Đã hoàn tất trả hàng'); loadReturns(); load(); refreshBadges(); }
        catch (err) { toast(err.message, 'bad'); }
        finally { ra.disabled = false; }
        return;
      }
      const rr = e.target.closest('[data-rreject]');
      if (rr) {
        return openDialog({
          title: 'Từ chối yêu cầu hoàn hàng #' + rr.dataset.rreject, submit: 'Từ chối yêu cầu', danger: true, size: 'sm',
          body: html`<div class="stack"><p class="muted">Khách sẽ thấy lý do này trong mục Đơn hàng của tôi.</p>${textarea('Lý do từ chối', 'note', { required: true, attrs: 'maxlength="500" rows="3" placeholder="Ví dụ: sản phẩm đã qua sử dụng, không còn nguyên tem…"' })}</div>`,
          onSubmit: async (f, v) => { await api.post('return_reject', { code: rr.dataset.rreject, note: v.note }); toast('Đã từ chối yêu cầu hoàn hàng'); loadReturns(); load(); refreshBadges(); },
        });
      }
      const ro = e.target.closest('[data-ropen]'); if (ro) { e.preventDefault(); openOrder(ro.dataset.ropen, { onChange: () => { load(); loadReturns(); refreshBadges(); } }); return; }
      const t = e.target.closest('[data-status]'); if (t) { st.status = t.dataset.status; st.page = 1; return load(); }
      const p = e.target.closest('[data-page]'); if (p) { st.page = Number(p.dataset.page); return load(); }
      const o = e.target.closest('[data-open]'); if (o) { e.preventDefault(); openOrder(o.dataset.open, { onChange: () => { load(); loadReturns(); refreshBadges(); } }); }
    });
    const reload = debounce(() => { st.page = 1; load(); }, 300);
    root.addEventListener('input', e => { if (e.target.name === 'q' && e.target.closest('.filters')) { st.q = e.target.value.trim(); reload(); } });
    root.addEventListener('change', e => {
      const n = e.target.name; if (!e.target.closest('.filters') || !['pay', 'method', 'ship', 'from', 'to'].includes(n)) return;
      st[n] = e.target.value;
      if (st.from && st.to && st.from > st.to) { [st.from, st.to] = [st.to, st.from]; filters(); }
      csv(); st.page = 1; load();
    });
    filters(); loadReturns(); await load();
  },
};
