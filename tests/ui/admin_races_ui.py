"""R2: reverse synthetic HTTP responses on the actual admin page.
Run: CHROMIUM_PATH=/path/to/chromium python3 tests/ui/admin_races_ui.py
"""
import os
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
# route: (API action, results, request key, old value, new value)
CASES = {
    'revenue': ('stats', '#rv-body', 'from', '2026-12-11', '2026-09-19'),
    'orders': ('orders', '#od-list', 'status', 'PENDING', 'DELIVERED'),
    'shipping': ('shipments', '#sh-list', 'stage', 'failed', 'done'),
    'inventory': ('inventory', '#iv-list', 'filter', 'out', 'low'),
    'products': ('products', '#pd-list', 'status', 'ACTIVE', 'HIDDEN'),
    'users': ('users', '#us-list', 'status', 'ACTIVE', 'BANNED'),
    'chats': ('chat', '#ch-detail', 'id', '1', '2'),
}
PAGED = ('orders', 'inventory', 'products', 'users')

# Keep real api.get(), URL generation and response parsing. No wall clock delays.
TRANSPORT = """
const originalFetch = window.fetch;
window.pending = [];
window.fetch = (url, opts) => {
  const q = Object.fromEntries(new URL(url, location.href).searchParams);
  if (!['stats','orders','shipments','inventory','products','users','chat'].includes(q.action))
    return originalFetch(url, opts);
  return new Promise(resolve => pending.push({q, resolve}));
};
"""


def serve(route):
    url = urlsplit(route.request.url)
    if url.netloc != 'sportzone.test':
        return route.abort()
    if url.path == '/api/admin.php':
        action = parse_qs(url.query)['action'][0]
        if action == 'export':
            assert route.request.method == 'POST'
            assert route.request.headers.get('x-csrf-token') == 'test-admin'
            return route.fulfill(content_type='text/csv', body='fixture\n')
        data = {
            'me': {'csrf': 'test-admin', 'isAdmin': True, 'user': {'id': 9, 'name': 'Kiểm thử', 'role': 'ADMIN'}},
            'badges': {}, 'meta': {'categories': [], 'brands': []},
            'reconcile': {'summary': {'methods': []}, 'counts': {}, 'checks': {}},
            'returns': {'rows': []}, 'chats': {'rows': [{'session_id': i} for i in (1, 2)]},
        }
        assert action in data, action
        return route.fulfill(json={'ok': True, 'data': data[action]})
    path = (ROOT / url.path.lstrip('/')).resolve()
    if not path.is_relative_to(ROOT) or not path.is_file():
        return route.abort()
    if path.suffix == '.js':
        return route.fulfill(path=path, content_type='text/javascript')
    return route.fulfill(path=path)


def fixture(view, i, page=1):
    name = f'fixture-{i}'
    if view == 'revenue':
        return {'kpi': {'net': i * 100000}, 'attention': {}, 'series': [], 'status': {},
                'range': {'days': 90 if i == 2 else 7, 'group': 'day'},
                'methods': [], 'topProducts': [], 'byCategory': []}
    if view == 'chats':
        return {'session': {'session_id': i}, 'messages': [{'message': name, 'sender_type': 'USER'}]}
    row = {
        'orders': dict(order_code=name, order_status='DELIVERED' if i == 2 else 'PENDING'),
        'shipping': dict(order_code=name, next=[], shipping_status='DELIVERED' if i == 2 else 'FAILED'),
        'inventory': dict(variant_id=i, product_name=name, stock_quantity=i, is_active=True),
        'products': dict(product_id=i, name=name, status='HIDDEN' if i == 2 else 'ACTIVE'),
        'users': dict(user_id=i, full_name=name, status='BANNED' if i == 2 else 'ACTIVE'),
    }
    return {'page': page, 'pages': 3, 'total': 52, 'rows': [row[view]], 'counts': {}, 'summary': {'units': i}}


def respond(p, view, expected, i, error=False, index=0):
    p.wait_for_function('index => pending.length > index', arg=index)
    params = p.evaluate('index => pending[index].q', index)
    assert params['action'] == CASES[view][0] and expected.items() <= params.items(), (params, expected)
    payload = {'ok': False, 'error': 'stale error'} if error else {
        'ok': True, 'data': fixture(view, i, int(params.get('page', '1')))}
    p.evaluate("""async ([index, json]) => {
      pending.splice(index, 1)[0].resolve(new Response(JSON.stringify(json), {status: json.ok ? 200 : 500}));
      await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
    }""", [index, payload])


def choose(p, view, new):
    _, _, key, old, latest = CASES[view]
    value = latest if new else old
    if view in ('products', 'users'):
        p.locator('select[name=status]').select_option(value)
    else:
        attr = {'revenue': 'preset', 'chats': 'chat'}.get(view, key)
        if view == 'revenue':
            value = '90' if new else '7'
        p.locator(f'[data-{attr}="{value}"]').click()


def check_latest(p, view):
    body = p.locator(CASES[view][1])
    text = body.inner_text()
    assert ('200.000' if view == 'revenue' else 'fixture-2') in text, text[:220]
    assert body.get_attribute('aria-busy') != 'true'
    if view == 'revenue':
        assert p.locator('[data-preset="90"][aria-pressed="true"]').count()
        assert p.locator('#rv-csv').is_enabled()
    elif view in ('orders', 'shipping'):
        assert body.locator('button[data-open="fixture-2"]').count()
        attr, selected = CASES[view][2], CASES[view][4]
        assert p.locator(f'[data-{attr}="{selected}"][aria-pressed=true]').count()
    elif view in ('inventory', 'products'):
        assert body.locator('button[data-id="2"]').count()
    elif view == 'users':
        assert body.locator('button[data-user="2"]').count()
    if view in ('products', 'users'):
        assert p.locator('select[name=status]').input_value() == CASES[view][4]
    if view == 'inventory':
        assert p.locator('[data-filter=low][aria-pressed=true]').count()
        assert p.locator('#iv-kpi .kpi strong').nth(1).inner_text() == '2'
    if view == 'chats':
        assert 'Phiên #2' in text


def run(browser, view):
    p = browser.new_page()
    errors = []
    p.on('pageerror', lambda e: errors.append(str(e)))
    p.set_default_timeout(4500)
    p.clock.set_fixed_time(datetime(2026, 12, 17, 2, tzinfo=timezone.utc))
    p.route('**/*', serve)
    p.add_init_script(TRANSPORT)
    p.goto(BASE + '/admin/admin.html#/' + view, wait_until='domcontentloaded')
    _, selector, key, old, new = CASES[view]
    if view != 'chats':
        respond(p, view, {}, 0)
    for error in (False, True):
        choose(p, view, False)
        choose(p, view, True)
        respond(p, view, {key: new}, 2, index=1)
        check_latest(p, view)
        respond(p, view, {key: old}, 1, error)
        check_latest(p, view)

    # A stale rejection cannot unblock B or restore an old export during B.
    choose(p, view, False)
    choose(p, view, True)
    respond(p, view, {key: old}, 1, error=True)
    assert p.locator(selector).get_attribute('aria-busy') == 'true'
    assert not p.locator('#main button[id*=-csv]:enabled, #main [role=alert]').count()
    respond(p, view, {key: new}, 2)
    check_latest(p, view)
    if view in PAGED:
        p.locator('[data-page="2"]').click()
        choose(p, view, False)
        respond(p, view, {key: old, 'page': '1'}, 1, index=1)
        respond(p, view, {key: new, 'page': '2'}, 2)
        assert 'fixture-1' in p.locator(selector).inner_text()
        # Invalidate at the keystroke, before the debounced search reaches fetch.
        choose(p, view, True)
        p.locator('input[name=q]').fill('runner')
        respond(p, view, {key: new}, 2)
        assert 'fixture-2' not in p.locator(selector).inner_text()
        respond(p, view, {'q': 'runner', 'page': '1'}, 3)
        assert 'fixture-3' in p.locator(selector).inner_text()
    if view in ('orders', 'revenue'):
        # Date-specific exports: invalidate a pending request, retry after a
        # latest error and make sure all links use the exact accepted period.
        start = p.locator('#main input[name=from]')
        end = p.locator('#main input[name=to]')
        start.fill('2026-10-01')
        end.fill('2026-09-30')
        respond(p, view, {'from': '2026-10-01'}, 1)
        assert p.locator('#main [role=alert]').count()
        assert not p.locator('#main button[id*=-csv]:enabled').count()
        end.fill('2026-10-31')
        respond(p, view, {'to': '2026-10-31'}, 1, error=True)
        assert not p.locator('#main button[id*=-csv]:enabled').count()
        end.fill('2026-11-30')
        start.fill('2026-11-01')
        assert not p.locator('#main button[id*=-csv]:enabled').count()
        respond(p, view, {'from': '2026-11-01', 'to': '2026-11-30'}, 2, index=1)
        respond(p, view, {'from': '2026-10-01'}, 1)
        types = ['orders', 'payments'] if view == 'orders' else ['orders']
        links = p.locator('#main button[id*=-csv]:enabled').all()
        assert len(links) == len(types)
        for link, kind in zip(links, types):
            with p.expect_request(lambda req: 'action=export' in req.url) as sent:
                with p.expect_download():
                    link.click()
            assert parse_qs(urlsplit(sent.value.url).query) == {
                'action': ['export'], 'type': [kind], 'from': ['2026-11-01'], 'to': ['2026-11-30']}
    choose(p, view, False)
    p.locator('#nav [data-route="reconcile"]').click()
    p.locator('#rc-filters').wait_for()
    respond(p, view, {key: old}, 1)
    assert p.locator('#rc-filters').count() and not p.locator(selector).count()
    assert not errors, errors
    p.close()


if __name__ == '__main__':
    failed = []
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        for view in CASES:
            try:
                run(browser, view)
                print('PASS:', view)
            except Exception as exc:
                print('FAIL:', view, exc)
                failed.append(view)
        browser.close()
    assert not failed, failed
