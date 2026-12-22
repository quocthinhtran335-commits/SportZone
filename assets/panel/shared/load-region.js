// Mỗi vùng đọc có bộ đếm riêng: tải danh sách đơn không hủy tải yêu cầu hoàn.
import { api, html, mount, toast, vnToday } from './core.js';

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

const csvButtons = new WeakMap();
export function exportButton(button, type, range) {
  let entry = csvButtons.get(button);
  const update = () => {
    button.disabled = entry.busy || !entry.range;
    button.setAttribute('aria-disabled', String(button.disabled));
  };
  if (!entry) {
    entry = { busy: false, range: null };
    csvButtons.set(button, entry);
    button.addEventListener('click', async () => {
      if (entry.busy || !entry.range) return;
      const selected = entry.range;
      entry.busy = true;
      update();
      try {
        const { blob, name } = await api.exportCsv(type, selected);
        if (entry.range !== selected || !button.isConnected || api.accessLost) return;
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = name;
        a.hidden = true;
        document.body.append(a);
        try { a.click(); }
        finally {
          a.remove();
          setTimeout(() => URL.revokeObjectURL(url), 30000);
        }
      } catch (err) {
        if (entry.range === selected && button.isConnected && !api.accessLost) toast(err.message, 'bad');
      } finally {
        entry.busy = false;
        update();
      }
    });
  }
  const from = range?.from || vnToday(-29);
  const to = range?.to || vnToday();
  const days = (Date.parse(to) - Date.parse(from)) / 864e5 + 1;
  entry.range = range && days >= 1 && days <= 366 ? { from, to } : null;
  update();
  if (range && days > 366) button.title = 'Mỗi lần xuất CSV tối đa 366 ngày.';
  else button.removeAttribute('title');
}
