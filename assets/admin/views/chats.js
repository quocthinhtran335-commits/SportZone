// Hội thoại trợ lý AI với khách (chỉ xem; nội dung do khách nhập nên luôn được escape).
import { api, html, mount, $, dt, table } from '../core.js';

const SENDER = { USER: 'Khách', AI: 'Trợ lý', STAFF: 'Nhân viên' };

export default {
  async render({ root }) {
    let rows = [];
    mount(root, html`<div class="panel"><div id="ch-list"></div><div id="ch-detail"></div></div>`);
    const list = $('#ch-list', root), detail = $('#ch-detail', root);
    function draw() {
      mount(list, html`${table([
        { h: 'Cập nhật', cell: r => html`<span class="nowrap">${dt(r.updated_at)}</span>` },
        { h: 'Khách', cell: r => r.user_id ? html`<strong>${r.full_name}</strong><span class="sub">${r.email}</span>` : html`<span class="muted">Khách vãng lai</span>` },
        { h: 'Số tin', cell: r => r.message_count },
        { h: 'Tin gần nhất', cell: r => html`<div style="white-space:pre-wrap;max-width:480px;overflow-wrap:anywhere">${r.last_message || ''}</div>` },
        { h: '', cell: r => html`<button type="button" class="btn sm" data-chat="${r.session_id}">Xem</button>` },
      ], rows, { empty: 'Chưa có hội thoại nào.' })}${rows.length >= 100 ? html`<p class="muted small mt-s">Hiển thị 100 phiên gần nhất.</p>` : ''}`);
    }
    async function open(id) {
      mount(detail, html`<p class="muted mt">Đang tải hội thoại…</p>`);
      try {
        const d = await api.get('chat', { id });
        const s = d.session;
        mount(detail, html`<div class="mt"><h3>Phiên #${s.session_id} — ${s.user_id ? html`${s.full_name} (${s.email})` : 'Khách vãng lai'}</h3>
          ${d.messages.length ? d.messages.map(m => html`<div class="mt-s"><strong>${SENDER[m.sender_type] || m.sender_type}</strong> <span class="muted small">${dt(m.created_at)}</span><div style="white-space:pre-wrap;overflow-wrap:anywhere">${m.message}</div></div>`) : html`<p class="muted">Phiên chưa có tin nhắn.</p>`}
        </div>`);
      } catch (e) { mount(detail, html`<div class="notice bad mt" role="alert">${e.message}</div>`); }
    }
    root.addEventListener('click', e => { const b = e.target.closest('[data-chat]'); if (b) open(+b.dataset.chat); });
    try { rows = (await api.get('chats')).rows; } catch (e) { return mount(list, html`<div class="notice bad" role="alert">${e.message}</div>`); }
    draw();
  },
};
