// Yêu cầu liên hệ khách gửi từ trang Liên hệ (chỉ xem; nội dung do khách nhập nên luôn được escape).
import { api, html, mount, $, dt, table, field } from '../../shared/core.js';

export default {
  async render({ root }) {
    let rows = [], q = '';
    mount(root, html`<div class="panel"><div class="filters">${field('Tìm yêu cầu', 'q', { cls: 'grow', attrs: 'type="search" placeholder="Tên, email hoặc nội dung…" autocomplete="off"' })}</div><div id="ct-list"></div></div>`);
    const list = $('#ct-list', root);
    function draw() {
      const k = q.toLowerCase(), shown = rows.filter(r => !k || (r.full_name + ' ' + r.email + ' ' + r.message).toLowerCase().includes(k));
      mount(list, html`${table([
        { h: 'Thời gian', cell: r => html`<span class="nowrap">${dt(r.created_at)}</span>` },
        { h: 'Người gửi', cell: r => html`<strong>${r.full_name}</strong><span class="sub"><a href="mailto:${r.email}">${r.email}</a></span>` },
        { h: 'Nội dung', cell: r => html`<div style="white-space:pre-wrap;max-width:560px;overflow-wrap:anywhere">${r.message}</div>` },
      ], shown, { empty: rows.length ? 'Không có yêu cầu phù hợp.' : 'Chưa có yêu cầu liên hệ.' })}${rows.length >= 200 ? html`<p class="muted small mt-s">Hiển thị 200 yêu cầu gần nhất.</p>` : ''}`);
    }
    root.addEventListener('input', e => { if (e.target.name === 'q') { q = e.target.value.trim(); draw(); } });
    try { rows = (await api.get('contacts')).rows; } catch (e) { return mount(list, html`<div class="notice bad" role="alert">${e.message}</div>`); }
    draw();
  },
};
