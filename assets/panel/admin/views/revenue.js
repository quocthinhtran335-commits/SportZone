// Chức năng 18 — Thống kê doanh thu. Số liệu tính theo giờ Việt Nam; "thực thu" = tiền đã thu − tiền đã hoàn.
import { html, mount, $, money, num, vnToday, tabs, table, METHOD_LABEL, ORDER_LABEL, debounce, field, select } from '../../shared/core.js';
import { loadRegion, exportButton } from '../../shared/load-region.js';
import { revenueChart, hbars } from '../../shared/charts.js';

const PRESETS = [
  { v: '7', label: '7 ngày', range: () => [vnToday(-6), vnToday()] },
  { v: '30', label: '30 ngày', range: () => [vnToday(-29), vnToday()] },
  { v: '90', label: '90 ngày', range: () => [vnToday(-89), vnToday()] },
  { v: 'month', label: 'Tháng này', range: () => [vnToday().slice(0, 8) + '01', vnToday()] },
  { v: 'year', label: 'Năm nay', range: () => [vnToday().slice(0, 5) + '01-01', vnToday()] },
  { v: 'custom', label: 'Tùy chọn' },
];
const fmtKey = (k, g) => g === 'month' ? 'Tháng ' + k.slice(5) + '/' + k.slice(0, 4) : k.slice(8) + '/' + k.slice(5, 7) + '/' + k.slice(0, 4);

export default {
  async render({ root }) {
    const st = { preset: '30', from: vnToday(-29), to: vnToday(), group: '' };
    let ro;
    mount(root, html`<div id="rv-top"></div><div id="rv-body"></div>`);
    const top = $('#rv-top', root), body = $('#rv-body', root);

    function controls() {
      mount(top, html`<div class="panel"><div class="filters" style="margin-bottom:0">
        <div class="field grow"><span>Khoảng thời gian</span>${tabs(PRESETS, st.preset, 'data-preset')}</div>
        ${field('Từ ngày', 'from', { type: 'date', value: st.from, attrs: `max="${vnToday()}"` })}
        ${field('Đến ngày', 'to', { type: 'date', value: st.to, attrs: `max="${vnToday()}"` })}
        ${select('Nhóm theo', 'group', [['', 'Tự động'], ['day', 'Ngày'], ['month', 'Tháng']], st.group)}
        <button type="button" class="btn" id="rv-csv" aria-disabled="true" disabled>Xuất đơn hàng (CSV)</button>
        <span class="muted small">Mỗi lần xuất CSV tối đa 366 ngày.</span>
      </div></div>`);
    }
    const fetchStats = loadRegion(body, 'stats', (data, range) => {
      draw(data);
      exportButton($('#rv-csv', top), 'orders', range);
    }, ({ from, to }) => {
      ro?.disconnect();
      exportButton($('#rv-csv', top), 'orders', null);
      if (!from || !to || from > to || to > vnToday()) return 'Khoảng ngày không hợp lệ.';
    });
    const load = () => fetchStats({ from: st.from, to: st.to, group: st.group });
    function draw(data) {
      const k = data.kpi, a = data.attention, r = data.range, s = data.series;
      const queue = [
        ['#/orders?status=PENDING', a.pendingOrders, 'đơn chờ xác nhận', ''],
        ['#/shipping?stage=prepare', a.toShip, 'đơn cần bàn giao vận chuyển', ''],
        ['#/shipping?stage=failed', a.shipFailed, 'đơn giao thất bại', 'bad'],
        ['#/reconcile', a.codUncollected, 'đơn COD đã giao chưa thu tiền', ''],
        ['#/reconcile', a.bankWaiting, 'đơn chuyển khoản chờ xác nhận', ''],
        ['#/reconcile', a.refundPending, 'khoản hoàn tiền cần xử lý', 'bad'],
        ['#/reconcile', a.mismatch, 'bất thường dữ liệu thanh toán', 'bad'],
        ['#/inventory', a.outStock, 'biến thể hết hàng', 'info'],
        ['#/inventory', a.lowStock, 'biến thể sắp hết (≤5)', 'info'],
        ['#/contacts', a.newContacts, 'liên hệ mới (7 ngày)', 'info'],
      ].filter(q => q[1] > 0);
      mount(body, html`
        <section class="panel mt" aria-labelledby="q-h"><div class="panel-head"><h2 id="q-h">Việc cần xử lý</h2></div>
          ${queue.length ? html`<div class="queue">${queue.map(([href, n, label, tone]) => html`<a class="${tone}" href="${href}"><b>${num(n)}</b><span>${label}</span></a>`)}</div>` : html`<div class="notice ok">Không có việc tồn đọng. Cửa hàng đang ổn.</div>`}</section>

        <div class="kpis mt">
          <div class="kpi primary"><span>Doanh thu thực thu</span><strong>${money(k.net)}</strong><small>Đã thu ${money(k.collected)} − đã hoàn ${money(k.refunded)}. COD chỉ tính khi quản trị xác nhận đã thu tiền.</small></div>
          <div class="kpi"><span>Đã thu (${num(k.paymentCount)} giao dịch)</span><strong>${money(k.collected)}</strong></div>
          <div class="kpi"><span>Đã hoàn tiền</span><strong>${money(k.refunded)}</strong></div>
          <div class="kpi"><span>Số đơn đặt</span><strong>${num(k.orders)}</strong><small>${num(k.delivered)} đã giao · ${num(k.cancelled)} hủy/trả</small></div>
          <div class="kpi"><span>Giá trị đơn chưa hủy</span><strong>${money(k.orderValue)}</strong><small>Theo ngày đặt, chưa phải tiền đã thu</small></div>
          <div class="kpi"><span>Trung bình mỗi đơn</span><strong>${money(k.avgOrder)}</strong><small>${num(k.validOrders)} đơn chưa hủy</small></div>
          <div class="kpi"><span>Khoảng thống kê</span><strong style="font-size:18px">${num(r.days)} ngày</strong><small>Theo ${r.group === 'month' ? 'tháng' : 'ngày'}, giờ Việt Nam</small></div>
        </div>

        <section class="panel" aria-labelledby="c-h"><div class="panel-head"><h2 id="c-h">Tiền thu và tiền hoàn theo ${r.group === 'month' ? 'tháng' : 'ngày'}</h2>
          <p>Cột lên là tiền đã thu, cột xuống là tiền đã hoàn. Di chuột hoặc dùng phím mũi tên để xem số liệu.</p></div>
          <div class="legend"><span><i style="background:var(--s-thu)"></i>Đã thu</span><span><i style="background:var(--s-hoan)"></i>Đã hoàn</span></div>
          <div class="chart" id="rv-chart"></div></section>

        <div class="row three mt">
          <section class="panel"><div class="panel-head"><h2>Theo phương thức thu</h2></div>
            ${hbars(data.methods.map(m => ({ label: METHOD_LABEL[m.method] || m.method, value: m.amount, sub: num(m.count) + ' giao dịch' })))}</section>
          <section class="panel"><div class="panel-head"><h2>Sản phẩm bán chạy</h2><p>Theo giá trị đơn chưa hủy trong kỳ.</p></div>
            ${hbars(data.topProducts.map(p => ({ label: p.name, value: p.revenue, sub: num(p.qty) + ' sản phẩm đã đặt' })))}</section>
          <section class="panel"><div class="panel-head"><h2>Theo danh mục</h2><p>Theo giá trị đơn chưa hủy trong kỳ.</p></div>
            ${hbars(data.byCategory.map(p => ({ label: p.name, value: p.revenue, sub: num(p.qty) + ' sản phẩm đã đặt' })))}</section>
        </div>

        <div class="row two mt">
          <section class="panel"><div class="panel-head"><h2>Đơn đặt theo trạng thái</h2></div>
            ${hbars(Object.entries(data.status).map(([s, v]) => ({ label: ORDER_LABEL[s] || s, value: v.count, sub: money(v.amount) })), num)}</section>
          <section class="panel"><div class="panel-head"><h2>Cách tính số liệu</h2></div>
            <ul class="small muted" style="margin:0;padding-left:18px;display:grid;gap:6px">
              <li><strong>Thực thu</strong> = tiền thanh toán thành công − tiền hoàn thành công, tính theo ngày xảy ra giao dịch.</li>
              <li>COD chỉ được tính sau khi bạn bấm xác nhận đã thu tiền; đơn đã giao nhưng chưa thu nằm ở mục Đối soát.</li>
              <li><strong>Giá trị đơn</strong> tính theo ngày đặt, loại đơn đã hủy hoặc trả hàng. Đây không phải tiền đã nhận.</li>
              <li>Đây là số liệu quản trị, không phải báo cáo kế toán hay lợi nhuận.</li></ul></section>
        </div>

        <section class="panel mt" aria-labelledby="t-h"><div class="panel-head"><h2 id="t-h">Chi tiết theo ${r.group === 'month' ? 'tháng' : 'ngày'}</h2></div>
          ${table([
            { h: r.group === 'month' ? 'Tháng' : 'Ngày', cell: p => fmtKey(p.key, r.group) },
            { h: 'Đã thu', cls: 'num', cell: p => money(p.collected) },
            { h: 'Đã hoàn', cls: 'num', cell: p => p.refunded ? money(p.refunded) : '—' },
            { h: 'Thực thu', cls: 'num', cell: p => html`<strong>${money(p.net)}</strong>` },
            { h: 'Số đơn đặt', cls: 'num', cell: p => num(p.orders) },
            { h: 'Giá trị đơn', cls: 'num', cell: p => money(p.orderValue) },
          ], [...s].reverse())}</section>`);
      const box = $('#rv-chart', body);
      const paint = () => revenueChart(box, s, r.group);
      paint();
      ro = new ResizeObserver(debounce(paint, 120)); ro.observe(box);
    }

    root.addEventListener('click', e => {
      const p = e.target.closest('[data-preset]'); if (!p) return;
      st.preset = p.dataset.preset;
      const def = PRESETS.find(x => x.v === st.preset);
      if (def.range) { [st.from, st.to] = def.range(); st.group = st.preset === 'year' ? 'month' : ''; }
      controls(); load();
    });
    function changeFilter(e) {
      const { name, value } = e.target;
      if (!['from', 'to', 'group'].includes(name) || st[name] === value) return;
      st[name] = value;
      if (name !== 'group') {
        st.preset = 'custom';
        // Đổi trạng thái tab mà không tạo lại ô ngày đang được nhập.
        for (const button of top.querySelectorAll('[data-preset]')) {
          button.setAttribute('aria-pressed', String(button.dataset.preset === st.preset));
        }
      }
      load();
    }
    top.addEventListener('input', changeFilter);
    top.addEventListener('change', changeFilter);
    controls(); await load();
  },
};
