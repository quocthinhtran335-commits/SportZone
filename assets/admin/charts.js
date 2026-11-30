// Biểu đồ SVG viết tay (không cần thư viện): cột thu/hoàn tiền theo thời gian và danh sách thanh ngang.
// Quy cách: cột ≤ 24px, bo góc 4px ở đầu dữ liệu, khe 2px, lưới hairline, tooltip khi di chuột/focus bàn phím.
import { html, compact, money, num, esc } from './core.js';

const NS = 'http://www.w3.org/2000/svg';
const el = (name, attrs = {}, text) => {
  const n = document.createElementNS(NS, name);
  for (const [k, v] of Object.entries(attrs)) n.setAttribute(k, v);
  if (text != null) n.textContent = text;
  return n;
};

function niceStep(max, count = 4) {
  const rawStep = max / count, p = 10 ** Math.floor(Math.log10(rawStep)), f = rawStep / p;
  return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10) * p;
}

// "2026-11-05" → "05/11"; "2026-11" → "11/2026"
const label = (key, group) => group === 'month' ? key.slice(5) + '/' + key.slice(0, 4) : key.slice(8) + '/' + key.slice(5, 7);
const longLabel = (key, group) => group === 'month' ? 'Tháng ' + key.slice(5) + '/' + key.slice(0, 4) : key.slice(8) + '/' + key.slice(5, 7) + '/' + key.slice(0, 4);

export function revenueChart(box, series, group) {
  box.replaceChildren();
  const n = series.length, empty = series.every(p => p.collected === 0 && p.refunded === 0);
  const maxUp = Math.max(0, ...series.map(p => p.collected)), maxDown = Math.max(0, ...series.map(p => p.refunded));
  const step = niceStep(Math.max(maxUp, maxDown, empty ? 1 : 0) || 1);
  const up = Math.max(1, Math.ceil(maxUp / step)) * step, down = Math.ceil(maxDown / step) * step;
  const W = Math.max(280, box.clientWidth || 640), H = 300, ml = 52, mr = 8, mt = 10, mb = 28;
  const pw = W - ml - mr, ph = H - mt - mb, k = ph / (up + down), y0 = mt + up * k, band = pw / n;
  const barW = Math.max(1, Math.min(24, band - 2));
  const svg = el('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': 'Biểu đồ tiền thu và tiền hoàn theo ' + (group === 'month' ? 'tháng' : 'ngày') + '. Xem bảng bên dưới để đọc số liệu.' });
  for (let v = -down; v <= up + 1e-6; v += step) {
    const y = y0 - v * k;
    svg.append(el('line', { x1: ml, x2: W - mr, y1: y, y2: y, class: v === 0 ? 'axis' : 'grid' }));
    svg.append(el('text', { x: ml - 8, y: y + 4, 'text-anchor': 'end' }, (v < 0 ? '−' : '') + (v === 0 ? '0' : compact(Math.abs(v)))));
  }
  const every = Math.max(1, Math.ceil(56 / band));
  series.forEach((p, i) => { if (i % every === 0) svg.append(el('text', { x: ml + band * (i + .5), y: H - 8, 'text-anchor': 'middle' }, label(p.key, group))); });
  const bands = [];
  series.forEach((p, i) => {
    const x = ml + band * i, bx = x + (band - barW) / 2;
    const b = el('rect', { x, y: mt, width: band, height: ph, class: 'band' }); svg.append(b); bands.push(b);
    if (p.collected > 0) { // đầu cột phía trên bo góc, chân cột vuông tại đường gốc
      const h = Math.max(2, p.collected * k), r = Math.min(4, h, barW / 2), y = y0 - h;
      svg.append(el('path', { d: `M${bx},${y0}V${y + r}Q${bx},${y} ${bx + r},${y}H${bx + barW - r}Q${bx + barW},${y} ${bx + barW},${y + r}V${y0}Z`, fill: 'var(--s-thu)', class: 'bar' }));
    }
    if (p.refunded > 0) {
      const h = Math.max(2, p.refunded * k), r = Math.min(4, h, barW / 2), y = y0 + h;
      svg.append(el('path', { d: `M${bx},${y0}V${y - r}Q${bx},${y} ${bx + r},${y}H${bx + barW - r}Q${bx + barW},${y} ${bx + barW},${y - r}V${y0}Z`, fill: 'var(--s-hoan)', class: 'bar' }));
    }
  });
  if (empty) svg.append(el('text', { x: ml + pw / 2, y: y0 - 14, 'text-anchor': 'middle' }, 'Chưa có khoản thu hoặc hoàn tiền trong khoảng này.'));
  box.append(svg);

  const tip = document.createElement('div'); tip.className = 'tip'; tip.hidden = true; box.append(tip);
  let cur = -1;
  const show = i => {
    if (i < 0 || i >= n) return hide();
    cur = i; bands.forEach((b, j) => b.classList.toggle('on', j === i));
    const p = series[i];
    tip.replaceChildren();
    const h = document.createElement('h4'); h.textContent = longLabel(p.key, group); tip.append(h);
    for (const [color, name, val] of [['var(--s-thu)', 'Đã thu', money(p.collected)], ['var(--s-hoan)', 'Đã hoàn', money(p.refunded)]]) {
      const row = document.createElement('p'), key = document.createElement('i'), nm = document.createElement('span'), v = document.createElement('strong');
      key.style.background = color; nm.textContent = name; v.textContent = val; row.append(key, nm, v); tip.append(row);
    }
    const net = document.createElement('p'), nn = document.createElement('span'), nv = document.createElement('strong');
    nn.textContent = 'Thực thu'; nv.textContent = money(p.net); net.style.cssText = 'border-top:1px solid var(--line);padding-top:6px;margin-top:6px'; net.append(nn, nv); tip.append(net);
    const ord = document.createElement('p'), on = document.createElement('span'), ov = document.createElement('strong');
    on.textContent = 'Đơn đặt'; ov.textContent = num(p.orders); ord.append(on, ov); tip.append(ord);
    tip.hidden = false;
    const bw = tip.offsetWidth, cx = ml + band * (i + .5), left = cx + 14 + bw > box.clientWidth ? cx - bw - 14 : cx + 14;
    tip.style.left = Math.max(0, left) + 'px'; tip.style.top = '8px';
  };
  const hide = () => { cur = -1; tip.hidden = true; bands.forEach(b => b.classList.remove('on')); };
  const at = e => { const r = svg.getBoundingClientRect(), x = (e.clientX - r.left) * (W / r.width); return Math.floor((x - ml) / band); };
  svg.addEventListener('pointermove', e => show(at(e)));
  svg.addEventListener('pointerleave', hide);
  box.tabIndex = 0; box.setAttribute('role', 'group');
  box.onkeydown = e => {
    if (e.key === 'ArrowRight') { e.preventDefault(); show(Math.min(n - 1, cur + 1)); }
    else if (e.key === 'ArrowLeft') { e.preventDefault(); show(Math.max(0, cur < 0 ? n - 1 : cur - 1)); }
    else if (e.key === 'Escape') hide();
  };
  box.onfocus = () => { if (cur < 0) show(n - 1); };
  box.onblur = hide;
}

// Danh sách thanh ngang (một chuỗi dữ liệu → một màu). items: [{label, value, sub}]
export function hbars(items, fmt = money) {
  if (!items.length) return html`<div class="empty">Chưa có dữ liệu trong khoảng này.</div>`;
  const max = Math.max(...items.map(i => i.value), 1);
  return html`<ul class="hbars">${items.map(i => html`<li><span class="lbl" title="${i.label}">${i.label}</span><span class="val">${fmt(i.value)}</span><span class="track"><i style="width:${Math.max(2, i.value / max * 100)}%"></i></span>${i.sub ? html`<small>${i.sub}</small>` : ''}</li>`)}</ul>`;
}
