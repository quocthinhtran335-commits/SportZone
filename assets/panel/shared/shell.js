// Khung dùng chung cho trang quản trị và nhân viên: kiểm tra quyền, thanh điều hướng, huy hiệu và định tuyến theo #hash.
import { api, html, raw, mount, $, $$, toast, drawer } from './core.js';
import { renderUserCard } from './usercard.js';

let badgeTimer = 0;
let activeBadgeCounts = () => ({});

export function refreshBadges() {
  clearTimeout(badgeTimer);
  if (api.accessLost) return;
  badgeTimer = setTimeout(async () => {
    try {
      const counts = activeBadgeCounts(await api.get('badges'));
      for (const [id, n] of Object.entries(counts)) {
        const b = $(`[data-badge="${id}"]`);
        if (b) { b.hidden = !n; b.textContent = n > 99 ? '99+' : n; }
      }
    } catch { /* huy hiệu chỉ là phụ trợ */ }
  }, 250);
}

export function createPanelApp({
  titleSuffix,
  area,
  loginNext,
  defaultRoute,
  icons,
  nav,
  meta,
  views,
  allowRole,
  loginTitle,
  loginText,
  forbiddenTitle,
  forbiddenText,
  extraGateAction = () => '',
  extraLinks = () => [],
  badgeCounts = () => ({}),
  authLostText,
}) {
  const icon = n => raw(`<svg viewBox="0 0 24 24" aria-hidden="true">${icons[n]}</svg>`);
  const main = $('#main');
  let token = 0, me = null, loggingOut = false;
  activeBadgeCounts = badgeCounts;

  async function logout() {
    if (loggingOut) return;
    loggingOut = true;
    try {
      const r = await fetch('../api/index.php?action=logout', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': api.csrf },
        body: '{}',
      });
      const j = await r.json();
      if (!r.ok || !j?.ok) throw new Error(j?.error || 'Máy chủ chưa xác nhận đăng xuất. Vui lòng thử lại.');
      location.href = `admin-login.html?next=${loginNext}`;
    } catch (err) {
      toast(
        err instanceof TypeError
          ? 'Không thể kết nối để đăng xuất. Vui lòng thử lại.'
          : (err instanceof SyntaxError ? 'Máy chủ chưa xác nhận đăng xuất. Vui lòng thử lại.' : err.message),
        'bad',
      );
    } finally {
      loggingOut = false;
    }
  }

  function gate(kind) {
    const g = $('#gate');
    $('#shell').hidden = true;
    g.hidden = false;
    const forbidden = kind === 'forbidden';
    mount(g, html`<div class="panel"><a class="rail-brand" href="../user/index.html"><b><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14.5 2-10 13h6.5l-2 7 10-13h-6.5Z"/></svg></b><span>SPORT<span>ZONE</span></span></a>
      <h1>${forbidden ? forbiddenTitle : loginTitle}</h1>
      <p>${forbidden ? forbiddenText(me) : loginText}</p>
      ${forbidden ? html`<button class="btn" id="g-logout">Đăng nhập tài khoản khác</button>` : html`<a class="btn primary" href="admin-login.html?next=${loginNext}">Đăng nhập</a>`}
      ${forbidden ? extraGateAction(me) : ''}
      <p class="mt"><a href="../user/index.html">Về cửa hàng</a></p></div>`);
    $('#g-logout')?.addEventListener('click', logout);
  }

  function buildShell() {
    $('#gate').hidden = true;
    $('#shell').hidden = false;
    mount($('#nav'), html`${nav.map(g => html`<div class="nav-label">${g.label}</div>${g.items.map(([id, label, ic]) => html`<a href="#/${id}" data-route="${id}">${icon(ic)}<span>${label}</span><span class="count" data-badge="${id}" hidden></span></a>`)}`)}`);
    renderUserCard({ user: me.user, logout, area, links: extraLinks(me) });
    const rail = $('#rail'), scrim = $('#scrim'), btn = $('#menu');
    const setRail = open => {
      rail.classList.toggle('open', open);
      scrim.classList.toggle('open', open);
      btn.setAttribute('aria-expanded', String(open));
    };
    btn.addEventListener('click', () => setRail(!rail.classList.contains('open')));
    scrim.addEventListener('click', () => setRail(false));
    rail.addEventListener('click', e => { if (e.target.closest('a[data-route]')) setRail(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') setRail(false); });
  }

  async function route() {
    if (api.accessLost) return;
    const [path, qs = ''] = location.hash.replace(/^#\/?/, '').split('?');
    const id = views[path] ? path : defaultRoute;
    if (!views[path] && path) history.replaceState(null, '', `#/${defaultRoute}`);
    const my = ++token;
    $$('#nav a').forEach(a => {
      if (a.dataset.route === id) a.setAttribute('aria-current', 'page');
      else a.removeAttribute('aria-current');
    });
    const [title, tag] = meta[id];
    $('#page-title').textContent = title;
    $('#page-tag').textContent = tag;
    document.title = `${title} | ${titleSuffix}`;
    for (const t of [$('#page-title'), $('#page-tag')]) {
      t.style.animation = 'none';
      void t.offsetWidth;
      t.style.animation = '';
    }
    const section = document.createElement('div');
    section.className = 'page';
    main.replaceChildren(section);
    mount(section, html`<div class="empty">Đang tải…</div>`);
    try {
      const mod = await views[id]();
      if (my !== token) return;
      section.replaceChildren();
      await mod.default.render({ root: section, params: new URLSearchParams(qs), refreshBadges });
    } catch (err) {
      if (my !== token) return;
      mount(section, html`<div class="panel"><div class="notice bad" role="alert"><strong>Không tải được trang.</strong> ${err.message}</div><p class="mt"><button class="btn" id="retry">Thử lại</button></p></div>`);
      $('#retry', section)?.addEventListener('click', route);
    }
    if (my === token) {
      refreshBadges();
      if (document.activeElement === document.body) main.focus({ preventScroll: true });
    }
  }

  async function boot() {
    api.onAuthLost = () => {
      if (api.accessLost) return;
      api.accessLost = true;
      api.csrf = '';
      ++token;
      clearTimeout(badgeTimer);
      me = null;
      $('#shell').hidden = true;
      main.replaceChildren();
      for (const id of ['#who', '#top-user', '#nav', '#page-title', '#page-tag']) $(id)?.replaceChildren();
      drawer.revision++;
      drawer.onClick = null;
      for (const el of $$('dialog')) {
        if (el.open) el.close();
        el.replaceChildren();
      }
      gate('login');
      toast(authLostText, 'bad');
      location.replace('admin-login.html?next=' + encodeURIComponent(loginNext));
    };
    try {
      me = await api.me();
    } catch (err) {
      if (api.accessLost) return;
      mount($('#gate'), html`<div class="panel"><h1>Chưa kết nối được máy chủ</h1><p>${err.message}</p><button class="btn primary" id="gate-retry" type="button">Thử lại</button></div>`);
      $('#gate-retry')?.addEventListener('click', () => location.reload());
      $('#gate').hidden = false;
      return;
    }
    if (!me.user) return gate('login');
    if (!allowRole(me)) return gate('forbidden');
    buildShell();
    addEventListener('hashchange', route);
    route();
  }

  boot();
}
