// Lõi dùng chung của trang quản trị: gọi API, mẫu HTML tự escape, định dạng, hộp thoại, bảng.
// Mọi dữ liệu chèn vào html`...` đều được escape tự động; chỉ raw() mới bỏ qua (dùng cho chuỗi do code tạo).

const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
export const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ESC[c]);
class Raw { constructor(s) { this.s = s; } toString() { return this.s; } }
export const raw = s => new Raw(String(s));
const part = v => v instanceof Raw ? v.s : Array.isArray(v) ? v.map(part).join('') : v == null || v === false ? '' : esc(v);
export const html = (st, ...v) => new Raw(st.reduce((o, s, i) => o + s + (i < v.length ? part(v[i]) : ''), ''));
export const mount = (el, t) => { el.innerHTML = t instanceof Raw ? t.s : String(t); return el; };
export const $ = (s, r = document) => r.querySelector(s);
export const $$ = (s, r = document) => [...r.querySelectorAll(s)];
export const debounce = (fn, ms = 300) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };
export const uid = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2, '0')).join('');

// ── API ────────────────────────────────────────────────────────────────────
export class ApiError extends Error { constructor(m, status, code = '') { super(m); this.status = status; this.code = code; } }
const sessionLost = () => new ApiError('Phiên làm việc đã kết thúc.', 401, 'SESSION_REPLACED');
async function panelFetch(url, opts) {
  if (api.accessLost) throw sessionLost();
  let response;
  try { response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', ...opts }); }
  catch { throw new ApiError('Không kết nối được máy chủ. Kiểm tra Apache và MySQL trong XAMPP.', 0); }
  if (api.accessLost) throw sessionLost();
  return response;
}
async function panelJson(response) {
  let data;
  try { data = await response.json(); }
  catch { throw new ApiError('API không trả về JSON hợp lệ. Kiểm tra Apache/PHP và thử lại.', response.status); }
  if (api.accessLost) throw sessionLost();
  if (!response.ok || !data?.ok) {
    if ((response.status === 401 || response.status === 403) && data?.code !== 'CSRF_INVALID') api.onAuthLost?.(data?.error, response.status);
    throw new ApiError(data?.error || 'Có lỗi xảy ra.', response.status, data?.code);
  }
  return data.data;
}
// Đường dẫn API: trang nhân viên đặt data-api-path="../api/staff.php" trên <html> (hoặc window.SZ_API_PATH).
const API_BASE = window.SZ_API_PATH || document.documentElement?.dataset?.apiPath || '../api/admin.php';
export const api = {
  csrf: '', onAuthLost: null, accessLost: false,
  async call(url, opts) { return panelJson(await panelFetch(url, opts)); },
  async exportCsv(type, range) {
    const r = await panelFetch(api.url('export', { type, ...range }), {
      method: 'POST', headers: { 'X-CSRF-Token': api.csrf },
    });
    if (!r.ok) {
      await panelJson(r);
      throw new ApiError('Không xuất được CSV.', r.status);
    }
    if (!/^text\/csv(?:\s*;|$)/i.test(r.headers.get('Content-Type') || '')) {
      throw new ApiError('Máy chủ không trả về tệp CSV hợp lệ.', r.status);
    }
    const blob = await r.blob();
    if (api.accessLost) throw sessionLost();
    const name = /^attachment;\s*filename="(sportzone-[\w-]+\.csv)"$/i.exec(r.headers.get('Content-Disposition') || '')?.[1];
    return { blob, name: name || ('sportzone-' + type + '.csv') };
  },
  get(action, params = {}) {
    const q = new URLSearchParams({ action });
    for (const [k, v] of Object.entries(params)) if (v !== '' && v != null) q.set(k, v);
    return api.call(API_BASE + '?' + q);
  },
  post(action, data = {}) {
    return api.call(API_BASE + '?action=' + encodeURIComponent(action), { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': api.csrf }, body: JSON.stringify(data) });
  },
  upload(file) {
    const fd = new FormData(); fd.append('file', file);
    return api.call(API_BASE + '?action=image_upload', { method: 'POST', headers: { 'X-CSRF-Token': api.csrf }, body: fd });
  },
  async me() { const d = await api.call(API_BASE + '?action=me'); api.csrf = d.csrf; return d; },
  url(action, params = {}) { return API_BASE + '?' + new URLSearchParams({ action, ...params }); },
};

// ── Định dạng (hiển thị theo giờ Việt Nam) ────────────────────────────────
const VND = new Intl.NumberFormat('vi-VN', { style: 'currency', currency: 'VND', maximumFractionDigits: 0 });
const NUM = new Intl.NumberFormat('vi-VN');
export const money = n => VND.format(Number(n) || 0);
export const num = n => NUM.format(Number(n) || 0);
export const compact = n => {
  const a = Math.abs(n), f = (x, d) => x.toLocaleString('vi-VN', { maximumFractionDigits: d });
  return a >= 1e9 ? f(n / 1e9, 1) + ' tỷ' : a >= 1e6 ? f(n / 1e6, 1) + ' tr' : a >= 1e3 ? f(n / 1e3, 0) + 'k' : String(n);
};
const TZ = 'Asia/Ho_Chi_Minh';
const DTF = new Intl.DateTimeFormat('vi-VN', { timeZone: TZ, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false });
const DF = new Intl.DateTimeFormat('vi-VN', { timeZone: TZ, day: '2-digit', month: '2-digit', year: 'numeric' });
export const dt = iso => iso ? DTF.format(new Date(iso)) : '—';
export const dd = iso => iso ? DF.format(new Date(iso)) : '—';
export const toInput = iso => iso ? new Date(new Date(iso).getTime() + 7 * 3600e3).toISOString().slice(0, 16) : '';
export const vnToday = (offset = 0) => new Date(Date.now() + 7 * 3600e3 + offset * 864e5).toISOString().slice(0, 10);
export const slugify = s => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

// ── Nhãn và màu trạng thái (luôn có chữ, không chỉ dựa vào màu) ────────────
export const ORDER_LABEL = { PENDING: 'Chờ xác nhận', PROCESSING: 'Đang chuẩn bị', SHIPPING: 'Đang giao hàng', DELIVERED: 'Đã giao hàng', CANCELLED: 'Đã hủy', RETURNED: 'Đã trả hàng' };
const ORDER_TONE = { PENDING: 'warn', PROCESSING: 'info', SHIPPING: 'info', DELIVERED: 'ok', CANCELLED: 'bad', RETURNED: '' };
export const PAY_LABEL = { PENDING: 'Chưa thu', SUCCESS: 'Đã thu', FAILED: 'Không nhận được tiền', CANCELLED: 'Đã hủy' };
const PAY_TONE = { PENDING: 'warn', SUCCESS: 'ok', FAILED: 'bad', CANCELLED: '' };
export const METHOD_LABEL = { COD: 'COD', BANK_TRANSFER: 'Chuyển khoản', VN_PAY: 'VNPAY-QR', MOMO: 'MoMo' };
export const SHIP_LABEL = { PENDING: 'Chờ lấy hàng', PICKED_UP: 'Đã bàn giao vận chuyển', IN_TRANSIT: 'Đang vận chuyển', DELIVERED: 'Giao thành công', FAILED: 'Giao thất bại', RETURNED: 'Hoàn về kho', CANCELLED: 'Đã hủy vận đơn' };
const SHIP_TONE = { PENDING: 'warn', PICKED_UP: 'info', IN_TRANSIT: 'info', DELIVERED: 'ok', FAILED: 'bad', RETURNED: 'bad', CANCELLED: '' };
export const SHIP_ACTION = { PENDING: 'Tạo vận đơn (chờ lấy hàng)', PICKED_UP: 'Đã bàn giao cho đơn vị vận chuyển', IN_TRANSIT: 'Đang vận chuyển', DELIVERED: 'Giao thành công', FAILED: 'Giao thất bại', RETURNED: 'Hàng đã hoàn về kho', CANCELLED: 'Hủy vận đơn' };
export const REFUND_LABEL = { PENDING: 'Chờ hoàn', SUCCESS: 'Đã hoàn', FAILED: 'Hoàn thất bại', CANCELLED: 'Đã hủy' };
const REFUND_TONE = { PENDING: 'warn', SUCCESS: 'ok', FAILED: 'bad', CANCELLED: '' };
export const REFUND_METHOD = { ORIGINAL_PAYMENT: 'Về phương thức gốc', BANK_TRANSFER: 'Chuyển khoản', CASH: 'Tiền mặt' };
export const PRODUCT_STATUS = { ACTIVE: 'Đang bán', HIDDEN: 'Đang ẩn', DISCONTINUED: 'Ngừng kinh doanh' };
const PRODUCT_TONE = { ACTIVE: 'ok', HIDDEN: 'warn', DISCONTINUED: 'bad' };
export const TARGET_LABEL = { UNISEX: 'Unisex', MEN: 'Nam', WOMEN: 'Nữ', KIDS: 'Trẻ em' };
export const ROLE_LABEL = { CUSTOMER: 'Khách hàng', STAFF: 'Nhân viên', ADMIN: 'Quản trị viên' };
export const badge = (tone, text) => html`<span class="badge ${tone}">${text}</span>`;
export const orderBadge = s => badge(ORDER_TONE[s] ?? '', ORDER_LABEL[s] ?? s);
export const payBadge = (s, codStatus) => codStatus === 'NOT_REQUIRED'
  ? badge('ok', 'Không cần thu tiền')
  : s ? badge(PAY_TONE[s] ?? '', PAY_LABEL[s] ?? s) : html`<span class="faint">—</span>`;
export const shipBadge = s => s ? badge(SHIP_TONE[s] ?? '', SHIP_LABEL[s] ?? s) : html`<span class="faint">Chưa có vận đơn</span>`;
export const refundBadge = s => badge(REFUND_TONE[s] ?? '', REFUND_LABEL[s] ?? s);
export const productBadge = s => badge(PRODUCT_TONE[s] ?? '', PRODUCT_STATUS[s] ?? s);
export const imgSrc = u => {
  const s = String(u ?? '').trim();
  if (/^(images|assets)\//.test(s)) return '../' + s;
  if (/^\.\.\/(images|assets)\//.test(s)) return s;
  if (!s) return '../assets/icons/product-placeholder.svg';
  try {
    const parsed = new URL(s, document.baseURI);
    if (parsed.protocol === 'http:' || parsed.protocol === 'https:') return parsed.href;
  } catch { /* fallback below */ }
  return '../assets/icons/product-placeholder.svg';
};
export const thumb = (u, alt = '') => html`<img class="thumb" src="${imgSrc(u)}" alt="${alt}" loading="lazy">`;
document.addEventListener('error', e => {
  const t = e.target;
  if (t && t.tagName === 'IMG' && !t.dataset.fb) { t.dataset.fb = '1'; t.src = '../assets/icons/product-placeholder.svg'; }
}, true);

// ── Thông báo ──────────────────────────────────────────────────────────────
let toastTimer;
export function toast(msg, kind = 'ok') {
  const t = $('#toast');
  t.className = 'toast ' + kind; t.textContent = msg; t.hidden = false;
  clearTimeout(toastTimer); toastTimer = setTimeout(() => { t.hidden = true; }, kind === 'bad' ? 6000 : 3500);
}

// ── Biểu mẫu ───────────────────────────────────────────────────────────────
export const field = (label, name, { type = 'text', value = '', attrs = '', hint = '', required = false, cls = '' } = {}) =>
  html`<label class="field ${cls}"><span>${label}</span><input name="${name}" type="${type}" value="${raw(esc(value))}" ${raw(required ? 'required ' : '')}${raw(attrs)}>${hint ? html`<small>${hint}</small>` : ''}</label>`;

export const textarea = (label, name, { value = '', attrs = '', hint = '', required = false, cls = '' } = {}) =>
  html`<label class="field ${cls}"><span>${label}</span><textarea name="${name}" ${raw(required ? 'required ' : '')}${raw(attrs)}>${raw(esc(value))}</textarea>${hint ? html`<small>${hint}</small>` : ''}</label>`;

export const select = (label, name, options, value = '', { attrs = '', hint = '', cls = '' } = {}) =>
  html`<label class="field ${cls}"><span>${label}</span><select name="${name}" ${raw(attrs)}>${options.map(([v, l]) => html`<option value="${v}" ${raw(String(v) === String(value) ? 'selected' : '')}>${l}</option>`)}</select>${hint ? html`<small>${hint}</small>` : ''}</label>`;

export const formObj = form => Object.fromEntries(new FormData(form));
export const intOrNull = v => v === '' || v == null ? null : Number(v);

// ── Hộp thoại dạng biểu mẫu, ngăn kéo, xác nhận ───────────────────────────
function wireBackdrop(d) {
  let down = false;
  d.addEventListener('mousedown', e => { down = e.target === d; });
  d.addEventListener('click', e => { if (down && e.target === d) d.close(); down = false; });
}
['#dlg', '#drawer', '#confirm'].forEach(s => wireBackdrop($(s)));

export function openDialog({ title, body, size = 'md', submit = 'Lưu', danger = false, cancel = 'Hủy', onSubmit, onOpen, canSubmit, footer = true }) {
  const d = $('#dlg'); d.className = 'modal ' + size;
  mount(d, html`<form class="dlg-form"><header><h2>${title}</h2><button type="button" class="x" data-close aria-label="Đóng">×</button></header>
    <div class="dlg-body">${body}<p class="form-error" role="alert" hidden></p></div>
    ${footer ? html`<footer><button type="button" class="btn" data-close>${cancel}</button><button class="btn ${danger ? 'danger solid' : 'primary'}" data-submit>${submit}</button></footer>` : ''}</form>`);
  const form = $('form', d), errBox = $('.form-error', d);
  const ownsDialog = () => d.open && form.parentElement === d;
  let submitting = false;
  form.addEventListener('click', e => { if (e.target.closest('[data-close]')) d.close(); });
  form.addEventListener('submit', async e => {
    e.preventDefault();
    if (!ownsDialog() || submitting || (canSubmit && !canSubmit(form))) return;
    if (!onSubmit) return d.close();
    submitting = true;
    const btn = $('[data-submit]', form); errBox.hidden = true; if (btn) btn.disabled = true;
    try { await onSubmit(form, formObj(form)); if (ownsDialog()) d.close(); }
    catch (err) { if (ownsDialog()) { errBox.textContent = err.message || 'Có lỗi xảy ra.'; errBox.hidden = false; errBox.scrollIntoView({ block: 'nearest' }); } }
    finally { submitting = false; if (btn) btn.disabled = false; }
  });
  if (!d.open) d.showModal();
  onOpen?.(form, d);
  const first = $('input:not([type=hidden]):not([readonly]),select,textarea', form); if (first && matchMedia('(pointer:fine)').matches) first.focus();
  return { form, close: () => { if (ownsDialog()) d.close(); } };
}

export const drawer = {
  el: $('#drawer'), onClick: null, revision: 0,
  open(title, body, onClick) {
    const d = drawer.el; drawer.onClick = onClick || null; drawer.revision++;
    mount(d, html`<header><h2 id="drawer-title">${title}</h2><button type="button" class="x" data-close aria-label="Đóng">×</button></header><div class="drawer-body">${body}</div>`);
    if (!d.open) d.showModal();
  },
  set(body, title) {
    const d = drawer.el, b = $('.drawer-body', d), top = b ? b.scrollTop : 0;
    if (title) $('#drawer-title', d).textContent = title;
    mount(b, body); b.scrollTop = top;
  },
  close() { drawer.el.close(); },
};
drawer.el.addEventListener('close', () => { if (!drawer.el.open) { drawer.revision++; drawer.onClick = null; } });
drawer.el.addEventListener('click', e => { if (e.target.closest('[data-close]')) return drawer.close(); drawer.onClick?.(e); });

export function confirmBox({ title, message, ok = 'Xác nhận', danger = false }) {
  return new Promise(resolve => {
    const d = $('#confirm');
    mount(d, html`<form method="dialog"><h2>${title}</h2><p>${message}</p><footer><button value="no" class="btn" formnovalidate>Hủy</button><button value="yes" class="btn ${danger ? 'danger solid' : 'primary'}">${ok}</button></footer></form>`);
    d.returnValue = ''; d.showModal();
    d.addEventListener('close', () => resolve(d.returnValue === 'yes'), { once: true });
  });
}

// ── Bảng và phân trang ─────────────────────────────────────────────────────
export function table(cols, rows, { empty = 'Không có dữ liệu.', emptyHint = '', key } = {}) {
  if (!rows.length) return html`<div class="empty"><strong>${empty}</strong>${emptyHint}</div>`;
  return html`<div class="tablewrap"><table><thead><tr>${cols.map(c => html`<th class="${c.cls || ''}" scope="col">${c.h}</th>`)}</tr></thead>
    <tbody>${rows.map(r => html`<tr ${key ? raw(`data-key="${esc(key(r))}"`) : ''}>${cols.map(c => html`<td class="${c.cls || ''}">${c.cell(r)}</td>`)}</tr>`)}</tbody></table></div>`;
}
export const pager = d => html`<nav class="pager" aria-label="Phân trang"><span>${num(d.total)} kết quả${d.pages > 1 ? html`, trang ${d.page}/${d.pages}` : ''}</span>${d.pages > 1 ? html`<div><button class="btn sm" data-page="${d.page - 1}" ${raw(d.page <= 1 ? 'disabled' : '')}>Trước</button><button class="btn sm" data-page="${d.page + 1}" ${raw(d.page >= d.pages ? 'disabled' : '')}>Sau</button></div>` : ''}</nav>`;

// Nhóm tab lọc: [{v, label, count?}]
export const tabs = (items, current, attr = 'data-tab') => html`<div class="tabs" role="group">${items.map(t => html`<button type="button" class="tab" ${raw(attr)}="${t.v}" aria-pressed="${String(String(t.v) === String(current))}">${t.label}${t.count != null ? html`<em>${num(t.count)}</em>` : ''}</button>`)}</div>`;

// Chọn danh mục theo cấp cha/con
export const catOptions = (cats, withAll = true) => {
  const kids = id => cats.filter(c => c.parentId === id), out = withAll ? [['', 'Tất cả danh mục']] : [];
  const walk = (list, depth) => list.forEach(c => { out.push([c.id, ' '.repeat(depth) + c.name + (c.isActive ? '' : ' (đang ẩn)')]); walk(kids(c.id), depth + 1); });
  walk(cats.filter(c => !c.parentId || !cats.some(p => p.id === c.parentId)), 0);
  return out;
};

let metaCache;
export async function meta(force = false) { if (!metaCache || force) metaCache = await api.get('meta'); return metaCache; }
export const resetMeta = () => { metaCache = null; };

export async function copyText(text) {
  const s = String(text ?? '');
  if (navigator.clipboard?.writeText) {
    try { await navigator.clipboard.writeText(s); return; } catch {}
  }
  const host = document.querySelector('dialog[open]') || document.body;
  const ta = document.createElement('textarea');
  ta.value = s;
  ta.readOnly = true;
  ta.setAttribute('aria-hidden', 'true');
  ta.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0';
  host.appendChild(ta);
  ta.select();
  ta.setSelectionRange(0, s.length);
  let ok = false;
  try { ok = document.execCommand('copy'); } catch {}
  ta.remove();
  if (!ok) throw new Error('Không thể tự động sao chép. Hãy bôi đen mật khẩu và sao chép thủ công (Ctrl+C).');
}
