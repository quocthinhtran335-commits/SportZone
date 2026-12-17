// Thao tác giao diện chung: thanh tìm kiếm, menu di động, sao chép mã ưu đãi.
import { $, notify, state } from './api.js';

let offerTimer;
const activeOffers = () => (state.data.publicOffers || []).filter(o => Date.parse(o.expiresAt) > Date.now());

// Đồng bộ cả khi bấm tim/cập nhật giỏ chỉ thay state, không dựng lại trang.
export function syncOffers() {
  clearTimeout(offerTimer);
  const banner = $('[data-offer-banner]');
  if (!banner) return;
  const offers = activeOffers();
  const first = offers[0];
  const description = o => [o.code + ': ' + o.benefit, o.terms].filter(Boolean).join(' · ');
  banner.textContent = first ? description(first) : '';
  const policy = $('[data-offer-policy]');
  if (policy) policy.textContent = offers.map(description).join('. ');
  const card = $('[data-offer-card]');
  if (card) {
    card.classList.toggle('hidden', !first);
    $('[data-offer-code]').textContent = first?.code || '';
    $('[data-offer-benefit]').textContent = first?.benefit || '';
    $('[data-offer-terms]').textContent = [first?.terms, 'Áp dụng theo điều kiện ưu đãi.'].filter(Boolean).join(' · ');
  }
  if (first) {
    const expiry = Math.min(...offers.map(o => Date.parse(o.expiresAt)));
    offerTimer = setTimeout(syncOffers, Math.min(2_147_483_647, expiry - Date.now()));
  }
}

export const uiClickHandlers = {
  search() {
    $('#searchbar').classList.toggle('open');
    if ($('#searchbar').classList.contains('open')) $('#searchbar input').focus();
  },
  menu() { $('#nav').classList.toggle('open'); },
  async 'copy-code'(button) {
    const code = button.querySelector('[data-offer-code]')?.textContent;
    if (!activeOffers().some(o => o.code === code)) {
      syncOffers();
      notify('Ưu đãi không còn hiệu lực.');
      return;
    }
    try { await navigator.clipboard.writeText(code); notify('Đã sao chép mã ' + code); }
    catch { notify('Mã ưu đãi: ' + code); }
  },
};
