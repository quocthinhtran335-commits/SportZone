// Chức năng 13 — Mã giảm giá. Máy chủ khóa dòng khi sửa; mã đã có đơn chỉ tắt chứ không xóa, không đổi tên mã.
import { api, html, raw, mount, $, openDialog, confirmBox, toast, money, num, dt, toInput, vnToday, table, tabs, field, select, badge } from '../../shared/core.js';
import { loadRegion } from '../../shared/load-region.js';

const STATE = { ACTIVE: ['ok', 'Đang áp dụng'], SCHEDULED: ['info', 'Chưa bắt đầu'], EXPIRED: ['', 'Đã hết hạn'], DISABLED: ['warn', 'Đang tắt'], EXHAUSTED: ['bad', 'Hết lượt dùng'] };
const TYPE = { PERCENT: 'Giảm theo %', FIXED: 'Giảm số tiền', FREE_SHIPPING: 'Miễn phí vận chuyển' };
const FILTERS = [['', 'Tất cả'], ['ACTIVE', 'Đang áp dụng'], ['SCHEDULED', 'Chưa bắt đầu'], ['EXPIRED', 'Hết hạn'], ['DISABLED', 'Đang tắt'], ['EXHAUSTED', 'Hết lượt']];

const valueText = c => c.discount_type === 'PERCENT' ? html`${num(c.discount_value)}%${c.max_discount_amount ? html`<span class="sub">tối đa ${money(c.max_discount_amount)}</span>` : ''}`
  : c.discount_type === 'FIXED' ? money(c.discount_value) : 'Miễn phí ship';

export default {
  async render({ root, params }) {
    const st = { filter: FILTERS.some(f => f[0] === params.get('state')) ? params.get('state') : '', q: '' };
    let rows = [];
    mount(root, html`<div class="panel"><div class="filters">
        ${field('Tìm mã', 'q', { cls: 'grow', attrs: 'type="search" placeholder="Nhập mã giảm giá…" autocomplete="off"' })}
        <button class="btn primary" data-act="new">+ Tạo mã giảm giá</button></div>
      <div id="cp-tabs"></div><div id="cp-list"></div></div>`);
    const list = $('#cp-list', root);

    const fetchList = loadRegion(list, 'coupons', value => { rows = value.rows; draw(); });
    const load = delay => fetchList({}, delay);
    function draw() {
      const counts = {}; rows.forEach(r => { counts[r.state] = (counts[r.state] || 0) + 1; });
      mount($('#cp-tabs', root), tabs(FILTERS.map(([v, label]) => ({ v, label, count: v ? counts[v] || 0 : rows.length })), st.filter, 'data-filter'));
      const q = st.q.toUpperCase(), shown = rows.filter(r => (!st.filter || r.state === st.filter) && (!q || r.code.includes(q)));
      mount(list, table([
        { h: 'Mã', cell: c => html`<strong class="mono">${c.code}</strong><span class="sub">${TYPE[c.discount_type]}</span>` },
        { h: 'Mức giảm', cls: 'num', cell: valueText },
        { h: 'Điều kiện', cell: c => html`${c.min_order_value ? 'Đơn từ ' + money(c.min_order_value) : 'Không yêu cầu tối thiểu'}<span class="sub">${num(c.per_user_limit)} lượt mỗi tài khoản</span>` },
        { h: 'Thời gian áp dụng', cell: c => html`<span class="nowrap">${dt(c.starts_at)}</span><span class="sub nowrap">đến ${dt(c.expiry_date)}</span>` },
        { h: 'Đã dùng', cls: 'num', cell: c => html`<strong>${num(c.used_count)}</strong>${c.usage_limit ? ' / ' + num(c.usage_limit) : ' / không giới hạn'}${c.reserved_count ? html`<span class="sub">${num(c.reserved_count)} đang giữ chỗ</span>` : ''}` },
        { h: 'Trạng thái', cell: c => badge(STATE[c.state][0], STATE[c.state][1]) },
        { h: 'Bật/tắt', cell: c => html`<label class="sw" title="${c.is_active ? 'Đang bật' : 'Đang tắt'}"><input type="checkbox" data-toggle="${c.coupon_id}" ${raw(c.is_active ? 'checked' : '')} aria-label="Bật mã ${c.code}"><i></i></label>` },
        { h: '', cls: 'num', cell: c => html`<div class="actions"><button class="btn sm" data-act="edit" data-id="${c.coupon_id}">Sửa</button><button class="btn sm ghost" data-act="usage" data-id="${c.coupon_id}">Lượt dùng</button><button class="btn sm danger" data-act="del" data-id="${c.coupon_id}" ${raw(c.order_count || c.used_count ? 'disabled title="Đã có đơn sử dụng: hãy tắt mã thay vì xóa"' : '')}>Xóa</button></div>` },
      ], shown, { empty: rows.length ? 'Không có mã phù hợp.' : 'Chưa có mã giảm giá.', emptyHint: rows.length ? '' : html`<p>Bấm “Tạo mã giảm giá” để bắt đầu.</p>` }));
    }

    function form(c) {
      const now = toInput(new Date().toISOString());
      const inWeek = toInput(new Date(Date.now() + 30 * 864e5).toISOString());
      const locked = !!c && (c.order_count > 0 || c.used_count > 0);
      openDialog({
        title: c ? 'Sửa mã giảm giá' : 'Tạo mã giảm giá',
        body: html`<div class="stack">
          ${field('Mã giảm giá', 'code', { value: c?.code || '', required: true, attrs: `maxlength="50" style="text-transform:uppercase" autocomplete="off" ${locked ? 'readonly' : ''}`, hint: locked ? 'Mã đã được dùng trong đơn hàng nên không đổi tên mã được.' : 'Chữ không dấu, số, gạch ngang hoặc gạch dưới (3–50 ký tự). Tự chuyển thành chữ hoa.' })}
          <div class="grid2">${select('Loại giảm giá', 'discountType', Object.entries(TYPE), c?.discount_type || 'PERCENT')}
            ${field('Giá trị giảm', 'discountValue', { type: 'number', value: c && c.discount_type !== 'FREE_SHIPPING' ? c.discount_value : '', attrs: 'min="0" step="1" inputmode="numeric"', cls: 'v-value' })}</div>
          <div class="grid2">${field('Giảm tối đa (đ)', 'maxDiscountAmount', { type: 'number', value: c?.max_discount_amount ?? '', attrs: 'min="1" step="1" inputmode="numeric"', hint: 'Không bắt buộc. Giới hạn số tiền được giảm.', cls: 'v-max' })}
            ${field('Đơn tối thiểu (đ)', 'minOrderValue', { type: 'number', value: c?.min_order_value ?? 0, attrs: 'min="0" step="1" inputmode="numeric"' })}</div>
          <div class="grid2">${field('Tổng số lượt dùng', 'usageLimit', { type: 'number', value: c?.usage_limit ?? '', attrs: 'min="1" step="1" inputmode="numeric"', hint: 'Để trống nếu không giới hạn.' })}
            ${field('Lượt dùng mỗi tài khoản', 'perUserLimit', { type: 'number', value: c?.per_user_limit ?? 1, required: true, attrs: 'min="1" step="1" inputmode="numeric"' })}</div>
          <div class="grid2">${field('Bắt đầu (giờ Việt Nam)', 'startsAt', { type: 'datetime-local', value: c ? toInput(c.starts_at) : now, required: true })}
            ${field('Kết thúc (giờ Việt Nam)', 'expiryDate', { type: 'datetime-local', value: c ? toInput(c.expiry_date) : inWeek, required: true })}</div>
          <label class="check"><input type="checkbox" name="isActive" value="1" ${raw(c && !c.is_active ? '' : 'checked')}> Bật mã này</label>
          <div class="notice" id="cp-hint"></div></div>`,
        onOpen(f) {
          const sync = () => {
            const t = f.elements.discountType.value, val = $('.v-value', f), max = $('.v-max', f);
            val.hidden = t === 'FREE_SHIPPING'; max.hidden = t === 'FREE_SHIPPING'; f.elements.discountValue.required = t !== 'FREE_SHIPPING';
            f.elements.discountValue.max = t === 'PERCENT' ? 100 : 2000000000;
            $('span', val).textContent = t === 'PERCENT' ? 'Giá trị giảm (%)' : 'Giá trị giảm (đ)';
            $('#cp-hint', f).textContent = t === 'PERCENT' ? 'Giảm theo phần trăm của tiền hàng, tối đa 100%. Nên đặt “Giảm tối đa” để tránh giảm quá nhiều ở đơn lớn.'
              : t === 'FIXED' ? 'Giảm số tiền cố định, không vượt quá tiền hàng.' : 'Phí vận chuyển của đơn được miễn khi áp mã này.';
          };
          f.elements.discountType.addEventListener('change', sync); sync();
          f.elements.code.addEventListener('input', e => { e.target.value = e.target.value.toUpperCase().replace(/\s+/g, ''); });
        },
        onSubmit: async (f, v) => {
          const free = v.discountType === 'FREE_SHIPPING';
          await api.post('coupon_save', {
            id: c?.coupon_id, code: v.code, discountType: v.discountType, discountValue: free ? 0 : v.discountValue === '' ? null : Number(v.discountValue),
            maxDiscountAmount: free || v.maxDiscountAmount === '' ? null : Number(v.maxDiscountAmount), minOrderValue: v.minOrderValue === '' ? 0 : Number(v.minOrderValue),
            usageLimit: v.usageLimit === '' ? null : Number(v.usageLimit), perUserLimit: Number(v.perUserLimit), startsAt: v.startsAt, expiryDate: v.expiryDate, isActive: !!v.isActive,
          });
          toast(c ? 'Đã lưu mã giảm giá' : 'Đã tạo mã giảm giá'); await load();
        },
      });
    }

    let usageSequence = 0;
    async function usage(c) {
      const my = ++usageSequence;
      const d = await api.get('coupon_usage', { id: c.coupon_id }).catch(err => {
        if (my === usageSequence && root.isConnected) throw err;
      });
      if (!d || my !== usageSequence || !root.isConnected) return;
      const L = { RESERVED: ['warn', 'Đang giữ chỗ'], USED: ['ok', 'Đã dùng'], RELEASED: ['', 'Đã trả lại'] };
      openDialog({
        title: 'Lượt dùng · ' + c.code, size: 'lg', footer: false,
        body: html`<p class="muted" style="margin-bottom:12px">50 lượt gần nhất. Tổng giảm trên đơn chưa hủy: <strong>${money(c.discount_total)}</strong></p>
          ${table([
            { h: 'Thời gian', cell: u => html`<span class="nowrap">${dt(u.created_at)}</span>` },
            { h: 'Đơn hàng', cell: u => html`<a href="#/orders?q=${u.order_code}" class="mono" data-close-link>${u.order_code}</a>` },
            { h: 'Khách hàng', cell: u => html`${u.full_name}<span class="sub">${u.email}</span>` },
            { h: 'Giảm', cls: 'num', cell: u => money(u.discount_amount) },
            { h: 'Trạng thái', cell: u => badge(...(L[u.status] || ['', u.status])) },
          ], d.rows, { empty: 'Chưa có ai dùng mã này.' })}`,
        onOpen(f, dlg) { f.addEventListener('click', e => { if (e.target.closest('[data-close-link]')) dlg.close(); }); },
      });
    }

    root.addEventListener('click', async e => {
      const t = e.target.closest('[data-filter]'); if (t) { st.filter = t.dataset.filter; if (list.ariaBusy !== 'true') draw(); return; }
      const b = e.target.closest('[data-act]'); if (!b) return;
      const c = rows.find(r => r.coupon_id === Number(b.dataset.id));
      b.disabled = true;
      try {
        if (b.dataset.act !== 'usage') usageSequence++;
        if (b.dataset.act === 'new') form(null);
        else if (b.dataset.act === 'edit') form(c);
        else if (b.dataset.act === 'usage') await usage(c);
        else if (b.dataset.act === 'del') {
          if (await confirmBox({ title: 'Xóa mã ' + c.code + '?', message: 'Mã chưa có đơn hàng nào dùng nên xóa được. Không thể hoàn tác.', ok: 'Xóa mã', danger: true })) { await api.post('coupon_delete', { id: c.coupon_id }); toast('Đã xóa mã giảm giá'); await load(); }
        }
      } catch (err) { toast(err.message, 'bad'); } finally { b.disabled = false; }
    });
    root.addEventListener('change', async e => {
      const id = e.target.dataset.toggle; if (!id) return;
      const box = e.target, want = box.checked; box.disabled = true;
      try { await api.post('coupon_toggle', { id: Number(id), isActive: want }); toast(want ? 'Đã bật mã giảm giá' : 'Đã tắt mã giảm giá'); await load(); }
      catch (err) { box.checked = !want; toast(err.message, 'bad'); } finally { box.disabled = false; }
    });
    root.addEventListener('input', e => { if (e.target.name === 'q' && e.target.closest('.filters')) { st.q = e.target.value.trim(); if (list.ariaBusy !== 'true') draw(); } });
    await load();
  },
};
