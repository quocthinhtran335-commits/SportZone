// Thao tác đơn hàng: theo dõi, hủy/chuyển trạng thái và yêu cầu hoàn hàng.
import { state, request, mutate, notify } from './api.js';
import { trackMarkup } from './cart.js';

// Chạy ngay, không khóa state.busy.
export const orderClickHandlers = {
  async track(b) {
    const wrap = b.parentElement, panel = wrap.querySelector('.track-panel');
    if (panel.dataset.loaded === '1') { panel.hidden = !panel.hidden; b.textContent = panel.hidden ? 'Theo dõi đơn hàng' : 'Ẩn theo dõi'; return; }
    b.disabled = true; const old = b.textContent; b.textContent = 'Đang tải…';
    try { const t = await request('order_track', { id: b.dataset.id }); panel.innerHTML = trackMarkup(t); panel.dataset.loaded = '1'; panel.hidden = false; b.textContent = 'Ẩn theo dõi'; }
    catch (err) { notify(err.message); b.textContent = old; }
    finally { b.disabled = false; }
  },
};

// Chạy trong khối khóa state.busy.
async function orderAction(b, a) {
  if (a === 'cancel' && !confirm('Hủy đơn và hoàn lại số lượng vào kho?')) return;
  await mutate('order', { id: b.dataset.id, operation: a });
  notify('Đã cập nhật đơn hàng');
}
export const orderLockedClickHandlers = { advance: orderAction, cancel: orderAction };

// Form .return-form: tự quản lý state.busy.
export async function returnForm(f, e) {
  if (state.busy) return;
  const data = Object.fromEntries(new FormData(f));
  const button = e.submitter;
  state.busy = true; if (button) button.disabled = true;
  try {
    await mutate('order', { id: data.id, operation: 'return_request', reasonCode: data.reasonCode, reasonNote: data.reasonNote || '' });
    notify('Đã gửi yêu cầu hoàn hàng — chờ cửa hàng duyệt');
  } catch (err) { notify(err.message); }
  finally { state.busy = false; if (button) button.disabled = false; }
}
