// Chức năng 16 — Xác thực và đối soát thanh toán. Chỉ hiển thị điểm bất thường; xử lý thật nằm ở ngăn chi tiết đơn.
import { api, html, mount, $, money, num, dt, vnToday, table, field, orderBadge, payBadge, badge, METHOD_LABEL, REFUND_METHOD } from '../../shared/core.js';
import { exportButton } from '../../shared/load-region.js';
import { openOrder } from './order-detail.js';

const age = h => h < 1 ? 'dưới 1 giờ' : h < 48 ? num(h) + ' giờ' : num(Math.floor(h / 24)) + ' ngày';
const orderCell = o => html`<a href="#" class="mono" data-open="${o.order_code}"><strong>${o.order_code}</strong></a><span class="sub">${o.recipient_name}</span>`;
const openBtn = o => html`<button class="btn sm primary" data-open="${o.order_code}">Xử lý</button>`;
const payCell = o => html`${payBadge(o.payment_status)}<span class="sub">${METHOD_LABEL[o.payment_method]}${o.transaction_id ? ' · ' + o.transaction_id : ''}</span>`;

// Mỗi mục kiểm tra: tiêu đề, giải thích, tone, cột bảng.
const SECTIONS = [
  { k: 'payos_reconcile', tone: 'bad', title: 'Liên kết PayOS cần đối soát', why: 'Liên kết hoặc mã QR chưa đủ bằng chứng để xác nhận thanh toán hay hủy đơn, hoặc giao dịch nhận được không khớp. Kiểm tra trên cổng PayOS trước khi xử lý đơn.',
    cols: [{ h: 'Đơn hàng', cell: orderCell }, { h: 'Số tiền', cls: 'num', cell: r => html`<strong>${money(r.final_amount)}</strong>` },
      { h: 'Lý do cần đối soát', cell: r => html`<span class="clip" style="max-width:300px" title="${r.failure_reason || ''}">${r.failure_reason || '—'}</span>` },
      { h: 'Thanh toán', cell: payCell }, { h: '', cls: 'num', cell: openBtn }] },
  { k: 'refund_pending', tone: 'bad', title: 'Khoản hoàn tiền chờ xử lý', why: 'Hệ thống đã ghi nhận cần hoàn tiền cho khách. Sau khi chuyển tiền thật, mở đơn và bấm “Đã hoàn”.',
    cols: [{ h: 'Đơn hàng', cell: r => html`<a href="#" class="mono" data-open="${r.order_code}"><strong>${r.order_code}</strong></a><span class="sub nowrap">${dt(r.created_at)}</span>` },
      { h: 'Số tiền hoàn', cls: 'num', cell: r => html`<strong>${money(r.amount)}</strong>` }, { h: 'Hình thức', cell: r => REFUND_METHOD[r.refund_method] || r.refund_method },
      { h: 'Lý do', cell: r => html`<span class="clip" style="max-width:280px" title="${r.reason || ''}">${r.reason || '—'}</span>` }, { h: '', cls: 'num', cell: openBtn }] },
  { k: 'need_refund', tone: 'bad', title: 'Đơn đã hủy nhưng đã thu tiền, chưa đủ hoàn tiền', why: 'Khách đã trả tiền cho đơn bị hủy hoặc trả hàng. Cần tạo khoản hoàn cho phần tiền còn lại.',
    cols: [{ h: 'Đơn hàng', cell: orderCell }, { h: 'Đã thu', cls: 'num', cell: r => money(r.pay_amount) }, { h: 'Đã/đang hoàn', cls: 'num', cell: r => money(r.refund_committed) },
      { h: 'Còn phải hoàn', cls: 'num', cell: r => html`<strong>${money(r.pay_amount - r.refund_committed)}</strong>` }, { h: 'Thanh toán', cell: payCell }, { h: '', cls: 'num', cell: openBtn }] },
  { k: 'amount_mismatch', tone: 'bad', title: 'Số tiền thanh toán khác giá trị đơn', why: 'Số tiền ghi trong thanh toán không bằng tổng tiền của đơn. Cần kiểm tra trước khi xác nhận thu tiền.',
    cols: [{ h: 'Đơn hàng', cell: orderCell }, { h: 'Giá trị đơn', cls: 'num', cell: r => money(r.final_amount) }, { h: 'Số tiền thanh toán', cls: 'num', cell: r => money(r.pay_amount) },
      { h: 'Chênh lệch', cls: 'num', cell: r => html`<strong>${money(r.pay_amount - r.final_amount)}</strong>` }, { h: 'Thanh toán', cell: payCell }, { h: '', cls: 'num', cell: openBtn }] },
  { k: 'cod_uncollected', tone: 'warn', title: 'Đơn COD đã giao nhưng chưa xác nhận thu tiền', why: 'Hàng đã giao. Khi shipper nộp tiền, mở đơn và xác nhận đã thu để tính vào doanh thu.',
    cols: [{ h: 'Đơn hàng', cell: orderCell }, { h: 'Đã giao lúc', cell: r => html`<span class="nowrap">${dt(r.delivered_at)}</span>` }, { h: 'Cần thu', cls: 'num', cell: r => html`<strong>${money(r.final_amount)}</strong>` },
      { h: 'Thanh toán', cell: payCell }, { h: '', cls: 'num', cell: openBtn }] },
  { k: 'cod_failed_active', tone: 'bad', title: 'COD đã đánh dấu chưa thu trước khi giao xong', why: 'Đơn COD đang hoạt động có thanh toán FAILED. Cần đối soát khoản thu trước khi bàn giao hoặc giao tiếp.',
    cols: [{ h: 'Đơn hàng', cell: orderCell }, { h: 'Trạng thái đơn', cell: r => orderBadge(r.order_status) }, { h: 'Cần thu', cls: 'num', cell: r => html`<strong>${money(r.pay_amount)}</strong>` },
      { h: 'Lý do', cell: r => html`<span class="clip" style="max-width:280px" title="${r.failure_reason || ''}">${r.failure_reason || '—'}</span>` },
      { h: 'Thanh toán', cell: payCell }, { h: '', cls: 'num', cell: openBtn }] },
  { k: 'bank_waiting', tone: 'warn', title: 'Chuyển khoản chưa xác nhận đã nhận tiền', why: 'Đối chiếu sao kê ngân hàng với số tiền và nội dung chuyển khoản, rồi nhập mã giao dịch để xác nhận.',
    cols: [{ h: 'Đơn hàng', cell: orderCell }, { h: 'Đặt lúc', cell: r => html`<span class="nowrap">${dt(r.created_at)}</span><span class="sub">${age(r.age_hours)} trước</span>` },
      { h: 'Cần nhận', cls: 'num', cell: r => html`<strong>${money(r.final_amount)}</strong>` }, { h: 'Thanh toán', cell: payCell }, { h: 'Đơn hàng', cell: r => orderBadge(r.order_status) }, { h: '', cls: 'num', cell: openBtn }] },
  { k: 'cancelled_pending', tone: 'warn', title: 'Đơn đã hủy còn thanh toán đang chờ', why: 'Đơn đã hủy nhưng thanh toán vẫn ở trạng thái chưa thu. Mở đơn để từ chối thanh toán nếu không còn chờ tiền.',
    cols: [{ h: 'Đơn hàng', cell: orderCell }, { h: 'Giá trị đơn', cls: 'num', cell: r => money(r.final_amount) }, { h: 'Thanh toán', cell: payCell }, { h: 'Đơn hàng', cell: r => orderBadge(r.order_status) }, { h: '', cls: 'num', cell: openBtn }] },
  { k: 'no_payment', tone: 'bad', title: 'Đơn chưa có bản ghi thanh toán', why: 'Đơn đang hoạt động nhưng thiếu dữ liệu thanh toán. Thường do dữ liệu nhập tay hoặc nhập từ hệ thống khác.',
    cols: [{ h: 'Đơn hàng', cell: orderCell }, { h: 'Đặt lúc', cell: r => html`<span class="nowrap">${dt(r.created_at)}</span>` }, { h: 'Giá trị đơn', cls: 'num', cell: r => money(r.final_amount) }, { h: 'Đơn hàng', cell: r => orderBadge(r.order_status) }, { h: '', cls: 'num', cell: openBtn }] },
];

export default {
  async render({ root, refreshBadges }) {
    const today = vnToday();
    mount(root, html`<div class="panel"><div id="rc-filters" class="filters" style="margin-bottom:0">
      ${field('Từ ngày', 'from', { type: 'date', value: vnToday(-29), required: true, attrs: `max="${today}"` })}
      ${field('Đến ngày', 'to', { type: 'date', value: today, required: true, attrs: `max="${today}"` })}
      <button type="button" class="btn" id="rc-csv" aria-disabled="true" disabled>Xuất dòng tiền theo ngày thu/hoàn (CSV)</button>
      <p class="muted small grow" style="align-self:center">Khoảng ngày áp dụng cho phần tổng hợp và CSV dòng tiền (mỗi lần xuất tối đa 366 ngày). Các mục bất thường bên dưới luôn hiển thị toàn bộ.</p></div></div><div id="rc-body"></div>`);
    const body = $('#rc-body', root);
    const fromInput = $('input[name="from"]', root), toInput = $('input[name="to"]', root);
    const csv = $('#rc-csv', root);
    let loadSeq = 0, lastRange;

    function setBusy(busy) {
      body.classList.toggle('loading', busy);
      body.setAttribute('aria-busy', String(busy));
    }
    const setExport = range => exportButton(csv, 'cashflow', range);
    function showError(message) {
      mount(body, html`<div class="notice bad mt" role="alert">${message}</div>`);
    }

    async function load() {
      // Đổi khoảng (kể cả chưa hợp lệ) lập tức vô hiệu hóa phản hồi cũ.
      const seq = ++loadSeq;
      const range = lastRange = { from: fromInput.value, to: toInput.value };
      setExport(null);
      if (!fromInput.validity.valid || !toInput.validity.valid || range.from > range.to) {
        setBusy(false);
        showError(!range.from || !range.to ? 'Vui lòng chọn đủ hai ngày.'
          : !fromInput.validity.valid || !toInput.validity.valid ? 'Ngày đã chọn không hợp lệ hoặc nằm trong tương lai.'
          : 'Ngày bắt đầu không được sau ngày kết thúc.');
        return;
      }

      setBusy(true);
      mount(body, html`<div class="empty">Đang tải kết quả đối soát…</div>`);
      try {
        const data = await api.get('reconcile', range);
        if (seq !== loadSeq) return;
        draw(data);
        setExport(range);
      } catch (e) {
        if (seq === loadSeq) showError(e.message);
      } finally {
        if (seq === loadSeq) setBusy(false);
      }
    }
    function draw(data) {
      const s = data.summary, c = data.counts, total = SECTIONS.reduce((n, x) => n + (c[x.k] || 0), 0);
      mount(body, html`
        <div class="kpis mt">
          <div class="kpi primary"><span>Thực thu trong kỳ</span><strong>${money(s.net)}</strong><small>Đã thu ${money(s.collected)} − đã hoàn ${money(s.refunded)}</small></div>
          <div class="kpi"><span>Đã thu (${num(s.collectedCount)} giao dịch)</span><strong>${money(s.collected)}</strong><small>${s.methods.map(m => (METHOD_LABEL[m.method] || m.method) + ' ' + money(m.amount)).join(' · ') || 'Chưa có giao dịch'}</small></div>
          <div class="kpi"><span>Đã hoàn (${num(s.refundedCount)} khoản)</span><strong>${money(s.refunded)}</strong></div>
          <div class="kpi"><span>Đơn chưa thu tiền</span><strong>${money(s.dueAmount)}</strong><small>${num(s.dueCount)} đơn đang hoạt động, chưa có khoản thu thành công</small></div></div>
        ${total ? html`<div class="notice warn mt">Có <strong>${num(total)}</strong> điểm cần kiểm tra. Xử lý từ trên xuống: tiền phải hoàn và sai lệch số tiền được ưu tiên.</div>` : html`<div class="notice ok mt">Không phát hiện bất thường: mọi đơn đang hoạt động đều có thanh toán và số tiền khớp với giá trị đơn.</div>`}
        ${SECTIONS.map(x => {
          const rows = data.checks[x.k] || [], n = c[x.k] || 0;
          return html`<section class="panel mt" aria-labelledby="rc-${x.k}"><div class="panel-head"><h2 id="rc-${x.k}">${x.title} ${badge(n ? x.tone : 'ok', n ? num(n) : 'Ổn')}</h2><p>${x.why}</p></div>
            ${n ? html`${table(x.cols, rows)}${n > rows.length ? html`<p class="muted small mt-s">Hiển thị ${num(rows.length)} trên ${num(n)} dòng đầu tiên.</p>` : ''}` : html`<p class="muted small">Không có dòng nào.</p>`}</section>`;
        })}`);
    }

    root.addEventListener('click', e => {
      const o = e.target.closest('[data-open]'); if (!o) return;
      e.preventDefault(); openOrder(o.dataset.open, { onChange: () => { load(); refreshBadges(); } });
    });
    const dateChanged = e => {
      if (e.target !== fromInput && e.target !== toInput) return;
      // Date controls may fire both input and change for one selection.
      if (fromInput.value !== lastRange.from || toInput.value !== lastRange.to) load();
    };
    root.addEventListener('input', dateChanged);
    root.addEventListener('change', dateChanged);
    await load();
  },
};
