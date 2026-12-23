// Chức năng 19 — Số lượng hàng còn lại. Máy chủ chỉ ghi biến động nếu số lượng trên sổ kho thay đổi.
import { api, html, raw, mount, $, openDialog, toast, money, num, dt, table, pager, tabs, field, textarea, select, catOptions, meta, thumb, badge, uid } from '../../shared/core.js';
import { loadRegion } from '../../shared/load-region.js';

const FILTERS = [['', 'Tất cả'], ['out', 'Hết hàng'], ['low', 'Sắp hết'], ['ok', 'Còn đủ'], ['inactive', 'Ngừng bán'], ['mismatch', 'Lệch sổ kho']];
const TYPE_LABEL = { OPENING: 'Tồn đầu kỳ', RECEIPT: 'Nhập kho', SALE: 'Bán hàng', CANCEL: 'Hoàn kho (hủy đơn)', RETURN: 'Khách trả hàng', ADJUSTMENT: 'Điều chỉnh kiểm kê' };

export default {
  async render({ root, refreshBadges }) {
    const m = await meta();
    const st = { page: 1, q: '', category: '', brand: '', filter: '', low: 5, sort: 'stock_asc' };
    let data;
    mount(root, html`<div id="iv-kpi"></div><div class="panel mt"><div id="iv-filters"></div><div id="iv-list"></div></div>`);
    const kpi = $('#iv-kpi', root), list = $('#iv-list', root);

    $('#iv-filters', root).outerHTML = html`<div id="iv-filters"><div class="filters">
      ${field('Tìm sản phẩm hoặc SKU', 'q', { cls: 'grow', attrs: 'type="search" placeholder="Tên sản phẩm, SKU…" autocomplete="off"' })}
      ${select('Danh mục', 'category', catOptions(m.categories), '')}
      ${select('Thương hiệu', 'brand', [['', 'Tất cả thương hiệu'], ...m.brands.map(b => [b.id, b.name])], '')}
      ${field('Ngưỡng sắp hết (≤)', 'low', { type: 'number', value: 5, attrs: 'min="0" max="10000" style="width:110px"' })}
      ${select('Sắp xếp', 'sort', [['stock_asc', 'Tồn ít → nhiều'], ['stock_desc', 'Tồn nhiều → ít'], ['name', 'Tên sản phẩm']], 'stock_asc')}
    </div><div id="iv-tabs"></div></div>`.s;

    const fetchList = loadRegion(list, 'inventory', draw, ({ filter }) => {
      kpi.textContent = '';
      drawTabs(filter);
    });
    const load = delay => fetchList(st, delay);
    function drawTabs(filter, counts = {}) {
      mount($('#iv-tabs', root), tabs(FILTERS.map(([v, label]) => ({ v, label, count: counts[v] })), filter, 'data-filter'));
    }
    function draw(result, { filter, low }) {
      data = result;
      const s = data.summary;
      mount(kpi, html`<div class="kpis six">
        <div class="kpi"><span>Biến thể đang bán</span><strong>${num(s.variants)}</strong></div>
        <div class="kpi"><span>Tổng số lượng tồn</span><strong>${num(s.units)}</strong><small>Sản phẩm sẵn sàng bán</small></div>
        <div class="kpi"><span>Giá trị tồn (theo giá bán)</span><strong>${money(s.value)}</strong><small>Không phải giá vốn</small></div>
        <div class="kpi"><span>Hết hàng</span><strong>${num(s.out)}</strong><small>Khách không đặt được</small></div>
      </div>`);
      drawTabs(filter, { out: s.out, low: s.low, mismatch: s.mismatch });
      mount(list, html`${table([
        { h: 'Sản phẩm', cell: r => html`<div class="cellrow">${thumb(r.image, r.product_name)}<div><span class="name">${r.product_name}</span><span class="sub">${r.size}${r.color !== 'DEFAULT' ? ' / ' + r.color : ''} · <span class="mono">${r.sku}</span></span></div></div>` },
        { h: 'Danh mục', cell: r => html`<span class="clip">${r.category_name || '—'}</span><span class="sub">${r.brand_name || ''}</span>` },
        { h: 'Còn lại', cls: 'num', cell: r => html`<strong>${num(r.stock_quantity)}</strong>${stockBadge(r, low)}` },
        { h: 'Bán 30 ngày', cls: 'num', cell: r => num(r.sold_30d) },
        { h: 'Giá bán', cls: 'num', cell: r => money(r.price) },
        { h: '', cls: 'num', cell: r => html`<div class="actions"><button class="btn sm primary" data-act="receipt" data-id="${r.variant_id}">Nhập kho</button><button class="btn sm" data-act="count" data-id="${r.variant_id}">Kiểm kê</button><button class="btn sm ghost" data-act="history" data-id="${r.variant_id}">Lịch sử</button></div>` },
      ], data.rows, { empty: 'Không có biến thể phù hợp.', emptyHint: html`<p>Thử đổi bộ lọc hoặc từ khóa.</p>` })}${pager(data)}`);
    }
    const stockBadge = (r, low) => (!r.is_active || r.product_status === 'DISCONTINUED') ? html` ${badge('', 'Ngừng bán')}` : r.stock_quantity === 0 ? html` ${badge('bad', 'Hết hàng')}` : r.stock_quantity <= low ? html` ${badge('warn', 'Sắp hết')}` : '';

    const byId = id => data.rows.find(r => r.variant_id === Number(id));
    function label(r) { return r.product_name + ' · ' + r.size + (r.color !== 'DEFAULT' ? ' / ' + r.color : ''); }

    function stockDialog(r, mode) {
      if (mode === 'count' && !r.stock_version) {
        toast('Thiếu phiên bản tồn kho. Hãy tải lại trang và kiểm tra cập nhật máy chủ.', 'bad');
        return;
      }
      // Một khóa cho mỗi nội dung trong hộp thoại. Mở phiếu mới luôn có khóa mới.
      const keys = new Map(), receipt = mode === 'receipt';
      openDialog({
        title: (receipt ? 'Nhập kho' : 'Kiểm kê') + ' · ' + label(r), size: 'sm', submit: receipt ? 'Nhập kho' : 'Lưu kiểm kê',
        body: html`<div class="stack"><div class="notice">Tồn hiện tại: <strong>${num(r.stock_quantity)}</strong>${r.ledger !== r.stock_quantity ? html` · <strong>Sổ kho đang ghi ${num(r.ledger)}</strong> (lệch). Kiểm kê sẽ đồng bộ lại.` : ''}</div>
          ${field(receipt ? 'Số lượng nhập thêm' : 'Số lượng thực tế đếm được', 'quantity', { type: 'number', required: true, attrs: `min="${receipt ? 1 : 0}" max="1000000" step="1" inputmode="numeric"` })}
          ${textarea(receipt ? 'Ghi chú (nhà cung cấp, số phiếu…)' : 'Lý do điều chỉnh', 'note', { required: !receipt, attrs: 'maxlength="400" rows="2"' + (receipt ? '' : ' placeholder="Ví dụ: kiểm kê cuối tháng, hàng hỏng, thất lạc…"') })}
          <p class="muted small" id="sd-after"></p></div>`,
        onOpen(form) {
          const q = form.elements.quantity, out = $('#sd-after', form);
          q.addEventListener('input', () => { const v = Number(q.value); out.textContent = q.value === '' ? '' : receipt ? 'Sau khi nhập: ' + num(r.stock_quantity + v) : 'Chênh lệch: ' + (v - r.stock_quantity > 0 ? '+' : '') + num(v - r.stock_quantity); });
        },
        onSubmit: async (f, v) => {
          const payload = { variantId: r.variant_id, mode, quantity: Number(v.quantity), note: v.note?.trim() || null,
            ...(!receipt ? { expectedStockVersion: r.stock_version } : {}) };
          const signature = JSON.stringify(payload);
          if (!keys.has(signature)) keys.set(signature, uid());
          let res;
          try {
            res = await api.post('stock_adjust', { ...payload, key: keys.get(signature) });
          } catch (e) {
            // Giữ số đếm và phiên bản của phiếu cũ; chỉ cập nhật danh sách bên ngoài.
            // Không tự đổi phiên bản rồi gửi số đếm cũ. Người dùng phải kiểm đếm lại.
            if (e.code === 'STOCK_CHANGED' || e.code === 'STOCK_VERSION_REQUIRED') await load();
            if (e.status === 0 || e.status >= 500) {
              throw new Error('Chưa xác nhận được kết quả. Giữ nguyên nội dung và gửi lại ngay trong cửa sổ này để tránh ghi hai lần.');
            }
            throw e;
          }
          toast(res.duplicate ? 'Yêu cầu đã được ghi nhận trước đó. Tồn hiện tại: ' + num(res.stock)
            : (receipt ? 'Đã nhập kho. Tồn mới: ' : 'Đã lưu kiểm kê. Tồn mới: ') + num(res.stock));
          await load(); refreshBadges();
        },
      });
    }
    let historySequence = 0;
    async function history(r) {
      const my = ++historySequence;
      const h = await api.get('inventory_history', { id: r.variant_id }).catch(err => {
        if (my === historySequence && root.isConnected) throw err;
      });
      if (!h || my !== historySequence || !root.isConnected) return;
      openDialog({
        title: 'Lịch sử kho · ' + label(r), size: 'lg', footer: false,
        body: html`<p class="muted" style="margin-bottom:12px">Tồn hiện tại <strong>${num(h.variant.stock_quantity)}</strong> · Tổng sổ kho <strong>${num(h.variant.ledger)}</strong> ${h.variant.ledger === h.variant.stock_quantity ? badge('ok', 'Khớp') : badge('bad', 'Lệch sổ')}</p>
          ${table([
            { h: 'Thời gian', cell: x => html`<span class="nowrap">${dt(x.created_at)}</span>` },
            { h: 'Loại', cell: x => TYPE_LABEL[x.movement_type] || x.movement_type },
            { h: 'Thay đổi', cls: 'num', cell: x => html`<strong style="color:${x.quantity_change > 0 ? 'var(--ok)' : 'var(--bad)'}">${x.quantity_change > 0 ? '+' : ''}${num(x.quantity_change)}</strong>` },
            { h: 'Ghi chú', cell: x => html`${x.note || ''}${x.order_code ? html` <span class="mono muted">#${x.order_code}</span>` : ''}` },
            { h: 'Người thực hiện', cell: x => x.created_by_name || '—' },
          ], h.rows, { empty: 'Chưa có biến động kho.' })}`,
      });
    }

    root.addEventListener('click', async e => {
      const t = e.target.closest('[data-filter]'); if (t) { st.filter = t.dataset.filter; st.page = 1; return load(); }
      const p = e.target.closest('[data-page]'); if (p) { st.page = Number(p.dataset.page); return load(); }
      const b = e.target.closest('[data-act]'); if (!b) return;
      const r = byId(b.dataset.id); if (!r) return;
      try { if (b.dataset.act === 'history') await history(r); else { historySequence++; stockDialog(r, b.dataset.act); } } catch (err) { toast(err.message, 'bad'); }
    });
    const reload = () => { st.page = 1; load(300); };
    root.addEventListener('input', e => { if (e.target.name === 'q') { st.q = e.target.value.trim(); reload(); } if (e.target.name === 'low') { st.low = Math.max(0, Number(e.target.value) || 0); reload(); } });
    root.addEventListener('change', e => { const n = e.target.name; if (['category', 'brand', 'sort'].includes(n)) { st[n] = e.target.value; st.page = 1; load(); } });
    await load();
  },
};
