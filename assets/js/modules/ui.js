// Thao tác giao diện chung: thanh tìm kiếm, menu di động, sao chép mã ưu đãi.
import { $, notify } from './api.js';

export const uiClickHandlers = {
  search() {
    $('#searchbar').classList.toggle('open');
    if ($('#searchbar').classList.contains('open')) $('#searchbar input').focus();
  },
  menu() { $('#nav').classList.toggle('open'); },
  async 'copy-code'() {
    try { await navigator.clipboard.writeText('SPORT10'); notify('Đã sao chép mã SPORT10'); } catch { notify('Mã ưu đãi: SPORT10'); }
  },
};
