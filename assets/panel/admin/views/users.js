// Chức năng 15 — Tài khoản người dùng. Khóa tài khoản có hiệu lực ngay; không hiển thị mật khẩu.
import { api, html, mount, $, openDialog, drawer, confirmBox, toast, money, num, dt, dd, table, pager, tabs, field, select, badge, orderBadge, ROLE_LABEL, copyText } from '../../shared/core.js';
import { loadRegion } from '../../shared/load-region.js';

const ROLE_TONE = { ADMIN: 'info', STAFF: 'warn', CUSTOMER: '' };

function showTemporaryPassword(password) {
  return new Promise(resolve => {
    openDialog({ title: 'Mật khẩu tạm', size: 'sm', footer: false,
      body: html`<div class="stack"><p>Gửi mật khẩu này cho khách qua kênh an toàn và yêu cầu đổi ngay sau khi đăng nhập.</p><p class="mono" data-temp-password style="font-size:22px;letter-spacing:.06em;user-select:all;padding:12px;border:1px dashed currentColor;border-radius:8px;text-align:center">${password}</p><p class="muted small">Mật khẩu chỉ hiển thị lần này. Đóng hộp thoại là không xem lại được.</p><div class="actions"><button type="button" class="btn" data-copy-password>Sao chép</button><button type="button" class="btn primary" data-close>Đã ghi lại</button></div><p role="status" data-copy-status></p></div>`,
      onOpen(form, dialog) {
        $('header [data-close]', form)?.remove();
        const cancel = e => e.preventDefault();
        const backdrop = e => { if (e.target === dialog) e.stopImmediatePropagation(); };
        dialog.addEventListener('cancel', cancel);
        dialog.addEventListener('click', backdrop, true);
        dialog.addEventListener('close', () => {
          dialog.removeEventListener('cancel', cancel);
          dialog.removeEventListener('click', backdrop, true);
          $('[data-temp-password]', form).textContent = '';
          resolve();
        }, { once: true });
        const button = $('[data-copy-password]', form), status = $('[data-copy-status]', form);
        button.focus();
        button.addEventListener('click', async () => {
          if (button.disabled) return;
          button.disabled = true;
          try { await copyText(password); status.textContent = 'Đã sao chép mật khẩu.'; }
          catch (err) { status.textContent = err.message; }
          finally { button.disabled = false; }
        });
      },
    });
  });
}

export default {
  async render({ root, refreshBadges }) {
    const st = { page: 1, q: '', role: '', status: '' };
    let me = null, drawerSequence = 0;
    mount(root, html`<div id="us-kpi"></div><div class="panel mt"><div id="us-filters"></div><div id="us-list"></div></div>`);
    const list = $('#us-list', root);
    mount($('#us-filters', root), html`<div class="filters">
      ${field('Tìm tài khoản', 'q', { cls: 'grow', attrs: 'type="search" placeholder="Email, họ tên hoặc số điện thoại…" autocomplete="off"' })}
      ${select('Vai trò', 'role', [['', 'Tất cả vai trò'], ...Object.entries(ROLE_LABEL)], '')}
      ${select('Trạng thái', 'status', [['', 'Tất cả'], ['ACTIVE', 'Đang hoạt động'], ['BANNED', 'Đã khóa']], '')}</div>`);

    const fetchList = loadRegion(list, 'users', draw, () => {
      $('#us-kpi', root).textContent = '';
    });
    const load = delay => fetchList(st, delay);
    function draw(data) {
      const s = data.summary;
      mount($('#us-kpi', root), html`<div class="kpis">
        <div class="kpi"><span>Tổng tài khoản</span><strong>${num(s.total)}</strong></div>
        <div class="kpi"><span>Đang hoạt động</span><strong>${num(s.active)}</strong></div>
        <div class="kpi"><span>Đã khóa</span><strong>${num(s.banned)}</strong></div>
        <div class="kpi"><span>Quản trị viên</span><strong>${num(s.admins)}</strong></div></div>`);
      mount(list, html`${table([
        { h: 'Tài khoản', cell: u => html`<span class="name">${u.full_name}</span><span class="sub">${u.email}</span>` },
        { h: 'Điện thoại', cell: u => u.phone || '—' },
        { h: 'Vai trò', cell: u => badge(ROLE_TONE[u.role], ROLE_LABEL[u.role]) },
        { h: 'Trạng thái', cell: u => u.status === 'ACTIVE' ? badge('ok', 'Đang hoạt động') : badge('bad', 'Đã khóa') },
        { h: 'Đơn hàng', cls: 'num', cell: u => html`${num(u.order_count)}<span class="sub">${u.delivered_total ? money(u.delivered_total) + ' đã giao' : 'Chưa có đơn giao'}</span>` },
        { h: 'Ngày tạo', cell: u => html`<span class="nowrap small muted">${dd(u.created_at)}</span>` },
        { h: '', cls: 'num', cell: u => html`<button class="btn sm" data-user="${u.user_id}">Chi tiết</button>` },
      ], data.rows, { empty: 'Không có tài khoản phù hợp.' })}${pager(data)}`);
    }

    // ── Ngăn chi tiết tài khoản ───────────────────────────────────────────
    const view = d => {
      const u = d.user, self = !!(me && me.user && me.user.id === u.user_id);
      return html`<div class="stack">
        <div class="od-head"><div><h3>${u.full_name}</h3><p class="muted">${u.email}${u.phone ? ' · ' + u.phone : ''}</p></div>
          <div>${badge(ROLE_TONE[u.role], ROLE_LABEL[u.role])} ${u.status === 'ACTIVE' ? badge('ok', 'Đang hoạt động') : badge('bad', 'Đã khóa')}</div></div>
        ${self ? html`<div class="notice">Đây là tài khoản bạn đang đăng nhập. Không thể tự đổi vai trò, tự khóa hoặc đặt lại mật khẩu ở đây.</div>` : html`<div class="od-actions">
          <button class="btn sm ${u.status === 'ACTIVE' ? 'danger' : 'primary'}" data-uact="${u.status === 'ACTIVE' ? 'ban' : 'unban'}">${u.status === 'ACTIVE' ? 'Khóa tài khoản' : 'Mở khóa'}</button>
          <button class="btn sm" data-uact="role">Đổi vai trò</button><button class="btn sm" data-uact="reset">Đặt lại mật khẩu</button></div>`}
        <dl class="kv"><dt>Email xác minh</dt><dd>${u.email_verified_at ? dt(u.email_verified_at) : 'Chưa xác minh'}</dd><dt>Ngày tạo</dt><dd>${dt(u.created_at)}</dd><dt>Cập nhật</dt><dd>${dt(u.updated_at)}</dd></dl>
        <div class="kpis"><div class="kpi"><span>Số đơn</span><strong>${num(d.stats.orders)}</strong></div><div class="kpi"><span>Đã giao</span><strong>${num(d.stats.delivered)}</strong></div>
          <div class="kpi"><span>Đã hủy</span><strong>${num(d.stats.cancelled)}</strong></div><div class="kpi"><span>Giá trị đã giao</span><strong style="font-size:18px">${money(d.stats.delivered_total)}</strong></div></div>
        <section><h3>Địa chỉ giao hàng</h3>${d.addresses.length ? html`<ul class="plain">${d.addresses.map(a => html`<li><strong>${a.recipient_name}</strong> · ${a.recipient_phone}${a.is_default ? html` ${badge('ok', 'Mặc định')}` : ''}<br><span class="muted small">${a.address_line}, ${a.ward_commune}, ${a.province_city}</span></li>`)}</ul>` : html`<p class="muted small">Chưa lưu địa chỉ.</p>`}</section>
        <section><h3>Đơn gần đây</h3>${table([
          { h: 'Mã đơn', cell: o => html`<a href="#/orders?q=${o.order_code}" class="mono" data-close-link>${o.order_code}</a>` },
          { h: 'Ngày đặt', cell: o => html`<span class="nowrap">${dt(o.created_at)}</span>` },
          { h: 'Tổng', cls: 'num', cell: o => money(o.final_amount) },
          { h: 'Trạng thái', cell: o => orderBadge(o.order_status) },
        ], d.orders, { empty: 'Chưa có đơn hàng.' })}</section></div>`;
    };
    async function open(id) {
      const sequence = ++drawerSequence;
      const isLatest = () => sequence === drawerSequence && root.isConnected;
      let d;
      try { d = await api.get('user', { id }); }
      catch (err) { if (isLatest()) toast(err.message, 'bad'); return; }
      if (!isLatest()) return;

      let busy = false;
      const isCurrent = () => root.isConnected && drawer.el.open && drawer.onClick === handleAction;
      const setBusy = value => {
        busy = value;
        if (isCurrent()) drawer.el.querySelectorAll('[data-uact]').forEach(btn => { btn.disabled = value; });
      };
      async function handleAction(e) {
        if (e.target.closest('[data-close-link]')) return drawer.close();
        const b = e.target.closest('[data-uact]');
        if (!b || busy || !isCurrent()) return;
        setBusy(true);
        const u = d.user, a = b.dataset.uact;
        const apply = async patch => {
          d = await api.post('user_update', { id, ...patch });
          if (isCurrent()) { drawer.set(view(d)); setBusy(true); }
          if (root.isConnected) { load(); refreshBadges(); }
        };
        try {
          if (a === 'ban' && await confirmBox({ title: 'Khóa tài khoản?', message: `${u.email} sẽ bị đăng xuất ngay và không đăng nhập hoặc đặt hàng được cho đến khi mở khóa.`, ok: 'Khóa tài khoản', danger: true }) && isCurrent()) { await apply({ status: 'BANNED' }); toast('Đã khóa tài khoản'); }
          else if (a === 'unban') { await apply({ status: 'ACTIVE' }); toast('Đã mở khóa tài khoản'); }
          else if (a === 'role') {
            await new Promise(resolve => openDialog({ title: 'Đổi vai trò · ' + u.email, size: 'sm', submit: 'Lưu vai trò',
              body: html`<div class="stack">${select('Vai trò', 'role', Object.entries(ROLE_LABEL), u.role)}<div class="notice warn"><strong>Quản trị viên</strong> làm việc ở trang quản trị (admin.html). <strong>Nhân viên</strong> làm việc ở trang nhân viên (staff.html) với các chức năng được giới hạn: xác nhận đơn, cập nhật vận chuyển và tra cứu kho.</div></div>`,
              onOpen: (f, dialog) => dialog.addEventListener('close', resolve, { once: true }),
              onSubmit: async (f, v) => { if (isCurrent()) { await apply({ role: v.role }); toast('Đã đổi vai trò'); } } }));
          } else if (a === 'reset' && await confirmBox({ title: 'Đặt lại mật khẩu?', message: `Hệ thống tạo mật khẩu tạm cho ${u.email}. Mật khẩu cũ và các phiên đăng nhập hiện tại bị vô hiệu. Mật khẩu mới chỉ hiện một lần.`, ok: 'Đặt lại mật khẩu' }) && isCurrent()) {
            const r = await api.post('user_reset_password', { id });
            await showTemporaryPassword(r.password);
          }
        } catch (err) { toast(err.message, 'bad'); }
        finally { setBusy(false); }
      }
      drawer.open('Tài khoản #' + id, view(d), handleAction);
    }

    root.addEventListener('click', async e => {
      const p = e.target.closest('[data-page]'); if (p) { st.page = Number(p.dataset.page); return load(); }
      const b = e.target.closest('[data-user]'); if (!b) return;
      b.disabled = true; try { await open(Number(b.dataset.user)); } catch (err) { toast(err.message, 'bad'); } finally { b.disabled = false; }
    });
    const reload = () => { st.page = 1; load(300); };
    root.addEventListener('input', e => { if (e.target.name === 'q' && e.target.closest('.filters')) { st.q = e.target.value.trim(); reload(); } });
    root.addEventListener('change', e => { const n = e.target.name; if (e.target.closest('.filters') && ['role', 'status'].includes(n)) { st[n] = e.target.value; st.page = 1; load(); } });
    try { me = await api.me(); } catch { /* chỉ dùng để chặn tự thao tác; máy chủ vẫn kiểm tra */ }
    await load();
  },
};
