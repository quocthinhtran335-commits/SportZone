// Mỗi vùng đọc có bộ đếm riêng: tải danh sách đơn không hủy tải yêu cầu hoàn.
import { api, html, mount, vnToday } from './core.js';

export function loadRegion(target, action, draw, beforeLoad) {
  let sequence = 0, timer;
  return function load(filters = {}, delay = 0) {
    // Hủy kết quả cũ ngay lúc gõ, không đợi đến hết thời gian debounce.
    const id = ++sequence, snapshot = { ...filters };
    const current = () => id === sequence && target.isConnected !== false;
    clearTimeout(timer);
    if (!current()) return;

    function busy(value) {
      if (value) target.classList.add('loading');
      else target.classList.remove('loading');
      target.ariaBusy = String(value);
    }
    function error(message) {
      mount(target, html`<div class="notice bad" role="alert">${message}</div>`);
    }
    const invalid = beforeLoad?.(snapshot);
    if (invalid) { busy(false); error(invalid); return; }
    busy(true);
    // Gỡ cả nút thao tác cũ để không kích hoạt nhầm bằng bàn phím.
    mount(target, html`<div class="empty">Đang tải…</div>`);
    async function send() {
      if (!current()) return;
      try {
        const data = await api.get(action, snapshot);
        if (current()) draw(data, snapshot);
      } catch (e) {
        if (current()) error(e.message);
      } finally {
        if (current()) busy(false);
      }
    }
    if (delay) timer = setTimeout(send, delay);
    else return send();
  };
}

export function exportLink(link, type, range) {
  const from = range?.from || vnToday(-29);
  const to = range?.to || vnToday();
  const days = (Date.parse(to) - Date.parse(from)) / 864e5 + 1;
  if (range && days >= 1 && days <= 366) {
    link.href = api.url('export', { type, from: range.from, to: range.to });
    link.removeAttribute('aria-disabled');
    link.removeAttribute('title');
  } else {
    link.removeAttribute('href');
    link.setAttribute('aria-disabled', 'true');
    if (range && days > 366) link.setAttribute('title', 'Mỗi lần xuất CSV tối đa 366 ngày.');
    else link.removeAttribute('title');
  }
}
