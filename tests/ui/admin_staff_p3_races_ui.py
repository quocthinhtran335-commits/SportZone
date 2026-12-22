"""Offline Chromium regression checks for P3 request ownership.
Run: CHROMIUM_PATH=/path/to/chromium python tests/ui/admin_staff_p3_races_ui.py
"""
import os
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
TRANSPORT = """
const originalFetch = window.fetch;
window.pending = [];
window.fetch = (url, opts) => {
  const q = Object.fromEntries(new URL(url, location.href).searchParams);
  if (['orders','order','products','product','inventory','inventory_history','shipments','coupons','coupon_usage','coupon_toggle','auth_test'].includes(q.action))
    return new Promise(resolve => pending.push({q, resolve}));
  return originalFetch(url, opts);
};
"""


def serve(route):
    url = urlsplit(route.request.url)
    if url.netloc != 'sportzone.test':
        return route.abort()
    if url.path in ('/api/admin.php', '/api/staff.php'):
        action = parse_qs(url.query)['action'][0]
        admin = url.path.endswith('/admin.php')
        data = {
            'me': {'csrf': 'local-fixture', 'isAdmin': admin,
                   'user': {'id': 9, 'name': 'Test', 'role': 'ADMIN' if admin else 'STAFF'}},
            'badges': {}, 'meta': {'categories': [{'category_id': 1, 'id': 1, 'name': 'Local'}], 'brands': []},
            'returns': {'rows': []},
            'reconcile': {'summary': {'methods': []}, 'counts': {}, 'checks': {}},
        }
        assert action in data, action
        return route.fulfill(json={'ok': True, 'data': data[action]})
    path = (ROOT / url.path.lstrip('/')).resolve()
    if not path.is_relative_to(ROOT) or not path.is_file():
        return route.abort()
    return route.fulfill(path=path, **({'content_type': 'text/javascript'} if path.suffix == '.js' else {}))


def page_for(browser, view, staff=False):
    p = browser.new_page()
    p.set_default_timeout(5000)
    errors = []
    p.on('pageerror', lambda err: errors.append(str(err)))
    p.route('**/*', serve)
    p.add_init_script(TRANSPORT)
    p.goto(BASE + '/admin/' + ('staff.html' if staff else 'admin.html') + '#/' + view,
           wait_until='domcontentloaded')
    return p, errors


def respond(page, action, data=None, match=None, *, status=200, code='', error='Local synthetic error'):
    wanted = {'action': action, **(match or {})}
    page.wait_for_function('want => pending.some(p => Object.entries(want).every(([k,v]) => p.q[k] === v))',
                           arg=wanted)
    page.evaluate("""async ([want, status, payload]) => {
      const index = pending.findIndex(p => Object.entries(want).every(([k,v]) => p.q[k] === v));
      pending.splice(index, 1)[0].resolve(new Response(JSON.stringify(payload), {status}));
      await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
    }""", [wanted, status, {'ok': True, 'data': data} if status == 200 else
           {'ok': False, 'error': error, 'code': code}])


def listing(rows):
    return {'page': 1, 'pages': 1, 'total': len(rows), 'rows': rows, 'counts': {}, 'summary': {}}


def row(which, i):
    label = 'local-' + str(i)
    if which == 'inventory':
        return {'variant_id': i, 'product_name': label, 'size': '42', 'color': 'DEFAULT',
                'stock_quantity': i, 'is_active': True}
    if which == 'products':
        return {'product_id': i, 'name': label, 'status': 'ACTIVE'}
    if which == 'coupons':
        return {'coupon_id': i, 'code': label.upper(), 'state': 'ACTIVE',
                'discount_type': 'FIXED', 'is_active': True}
    return {'order_code': label, 'order_status': 'PENDING', 'next': []}


def staff_lists(browser):
    for view, action, selector, attr, old, new in (
        ('inventory', 'inventory', '#iv-list', 'filter', 'out', 'low'),
        ('orders', 'orders', '#od-list', 'status', 'PENDING', 'DELIVERED'),
        ('shipping', 'shipments', '#sh-list', 'stage', 'failed', 'done'),
    ):
        p, errors = page_for(browser, view, staff=True)
        respond(p, action, listing([row(view, 0)]))
        body = p.locator(selector)
        for stale_status in (200, 500):
            p.locator(f'[data-{attr}="{old}"]').click()
            p.locator(f'[data-{attr}="{new}"]').click()
            respond(p, action, listing([row(view, 2)]), {attr: new})
            respond(p, action, listing([row(view, 1)]), {attr: old}, status=stale_status)
            expect(body).to_contain_text('local-2')
            expect(body).not_to_contain_text('local-1')
            expect(body).to_have_attribute('aria-busy', 'false')
        if view in ('inventory', 'orders'):
            p.locator(f'[data-{attr}="{old}"]').click()
            p.locator('input[name=q]').fill('current search')
            respond(p, action, listing([row(view, 1)]), {attr: old}, status=500)
            expect(body).to_have_attribute('aria-busy', 'true')
            respond(p, action, listing([row(view, 3)]), {'q': 'current search'})
            expect(body).to_contain_text('local-3')
        assert not errors, errors
        p.close()
        print('PASS: staff latest list', view)


def order_drawers(browser):
    for staff in (False, True):
        p, errors = page_for(browser, 'orders', staff)
        respond(p, 'orders', listing([row('orders', 1), row('orders', 2)]))
        for stale_status in (200, 500):
            a, b = 'local-1', 'local-2'
            p.locator(f'button[data-open="{a}"]').click()
            p.locator(f'button[data-open="{b}"]').click()
            def detail(code):
                return {'order': {'order_code': code, 'order_status': 'PENDING'},
                        'allowed': {'ship': []}, 'items': [], 'payments': [], 'tracking': []}
            respond(p, 'order', detail(b), {'code': b})
            respond(p, 'order', detail(a), {'code': a}, status=stale_status)
            expect(p.locator('#drawer')).to_contain_text('#' + b)
            expect(p.locator('#drawer')).not_to_contain_text('#' + a)
            p.locator('#drawer [data-close]').click()
        p.locator('button[data-open="local-1"]').click()
        p.locator('#nav [data-route=shipping]').click()
        p.locator('#sh-list').wait_for()
        respond(p, 'order', detail('local-1'), {'code': 'local-1'})
        assert not p.locator('#drawer[open]').count()
        assert not errors, errors
        p.close()
        print('PASS: latest order drawer plus navigation', 'staff' if staff else 'admin')


def inventory_history(browser):
    for staff in (False, True):
        p, errors = page_for(browser, 'inventory', staff)
        respond(p, 'inventory', listing([row('inventory', 1), row('inventory', 2)]))
        for index in (1, 2):
            p.locator(f'button[data-act=history][data-id="{index}"]').click()
        respond(p, 'inventory_history', {'variant': {'stock_quantity': 2, 'ledger': 2}, 'rows': []}, {'id': '2'})
        respond(p, 'inventory_history', {'variant': {'stock_quantity': 1, 'ledger': 1}, 'rows': []}, {'id': '1'})
        expect(p.locator('#dlg h2')).to_contain_text('local-2')
        assert not errors, errors
        p.close()
        print('PASS: latest inventory history', 'staff' if staff else 'admin')


def product_dialog(browser):
    p, errors = page_for(browser, 'products')
    respond(p, 'products', listing([row('products', 1), row('products', 2)]))
    for stale_status in (200, 500):
        p.locator('button[data-act=edit][data-id="1"]').click()
        p.locator('button[data-act=edit][data-id="2"]').click()
        respond(p, 'product', {'product': {'name': 'Latest product'}, 'variants': [], 'images': []}, {'id': '2'})
        respond(p, 'product', {'product': {'name': 'Old product'}, 'variants': [], 'images': []},
                {'id': '1'}, status=stale_status)
        expect(p.locator('#dlg input[name=name]')).to_have_value('Latest product')
        p.locator('#dlg header [data-close]').click()
    assert not errors, errors
    p.close()
    print('PASS: latest product edit dialog')


def coupon_dialog_and_list(browser):
    p, errors = page_for(browser, 'coupons')
    initial = listing([row('coupons', 1), row('coupons', 2)])
    respond(p, 'coupons', initial)
    p.locator('[data-act=usage][data-id="1"]').click()
    p.locator('[data-act=usage][data-id="2"]').click()
    respond(p, 'coupon_usage', {'rows': []}, {'id': '2'})
    respond(p, 'coupon_usage', {'rows': []}, {'id': '1'})
    expect(p.locator('#dlg header')).to_contain_text('LOCAL-2')
    p.locator('#dlg header [data-close]').click()
    p.locator('label:has(input[data-toggle="1"])').click()
    p.locator('label:has(input[data-toggle="2"])').click()
    respond(p, 'coupon_toggle', {})
    respond(p, 'coupon_toggle', {})
    p.wait_for_function("pending.filter(p => p.q.action === 'coupons').length === 2")
    p.evaluate("""async () => {
      const pair = pending.splice(0, 2);
      const reply = n => new Response(JSON.stringify({ok: true, data: {rows: [
        {coupon_id: n, code: 'LOCAL-' + n, state: 'ACTIVE', discount_type: 'FIXED', is_active: true}
      ]}}), {status: 200});
      pair[1].resolve(reply(4));
      await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
      pair[0].resolve(reply(3));
      await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
    }""")
    expect(p.locator('#cp-list')).to_contain_text('LOCAL-4')
    expect(p.locator('#cp-list')).not_to_contain_text('LOCAL-3')
    assert not errors, errors
    p.close()
    print('PASS: latest coupon usage and refresh')


def stable_auth_and_dialog_ownership(browser):
    p, errors = page_for(browser, 'coupons')
    respond(p, 'coupons', listing([]))
    p.evaluate("""async () => {
      const {api, openDialog, html} = await import('/assets/panel/shared/core.js');
      window.authLost = [];
      api.onAuthLost = (message, status) => authLost.push([message, status]);
      window.checkAuth = () => api.get('auth_test').catch(e => { window.latestCode = e.code; });
      openDialog({title:'First', body:html`<p>First</p>`,
        onSubmit: () => new Promise(resolve => { window.firstDone = resolve; })});
      document.querySelector('#dlg button[data-submit]').click();
      openDialog({title:'Second', body:html`<p>Second</p>`});
      firstDone();
    }""")
    expect(p.locator('#dlg')).to_be_visible()
    expect(p.locator('#dlg h2')).to_have_text('Second')
    for status, code, error in (
        (403, 'CSRF_INVALID', 'Changed token'),
        (401, 'SESSION_REPLACED', 'Replaced'),
        (403, '', 'Phiên này không có quyền'),
    ):
        p.evaluate('() => { checkAuth(); }')
        respond(p, 'auth_test', status=status, code=code, error=error)
        assert p.evaluate('latestCode') == code
    assert p.evaluate('authLost') == [['Replaced', 401], ['Phiên này không có quyền', 403]]
    assert not errors, errors
    p.close()
    print('PASS: stable auth codes and stale submit cannot close the active dialog')


def revoked_session_clears_panel(browser):
    for staff in (False, True):
        p, errors = page_for(browser, 'orders', staff=staff)
        respond(p, 'orders', listing([row('orders', 0)]))
        # Observe the DOM when navigation is requested, while leaving the
        # backend and all records synthetic.
        cleared = []
        def check_then_show_login(route):
            route.fulfill(status=204)
            cleared.append(True)
        p.route('**/admin/admin-login.html?*', check_then_show_login)
        p.evaluate("""async () => {
          const {api, drawer, html} = await import('/assets/panel/shared/core.js');
          drawer.open('Private synthetic detail', html`<p>Should disappear</p>`, () => {});
          window.checkAuth = () => api.get('auth_test').catch(() => {});
        }""")
        expect(p.locator('#drawer')).to_be_visible()
        p.evaluate('() => { checkAuth(); }')
        respond(p, 'auth_test', status=401, code='SESSION_REPLACED')
        expect(p.locator('#shell')).to_be_hidden()
        expect(p.locator('#drawer')).to_be_hidden()
        expect(p.locator('#drawer')).to_have_text('')
        expect(p.locator('#main')).to_have_text('')
        expect(p.locator('#gate')).to_be_visible()
        assert cleared and not errors, errors
        p.close()
    print('PASS: server session replacement clears panel and open drawer for ADMIN and STAFF')


def stale_login_token_recovers(browser):
    p = browser.new_page()
    calls = []
    def login_route(route):
        url = urlsplit(route.request.url)
        if url.path == '/api/admin.php':
            calls.append('me')
            return route.fulfill(json={'ok': True, 'data': {'user': None,
                'csrf': 'first-fixture' if calls.count('me') == 1 else 'second-fixture'}})
        if url.path == '/api/index.php':
            calls.append(route.request.headers.get('x-csrf-token'))
            data = {'ok': False, 'code': 'CSRF_INVALID'} if calls[-1] == 'first-fixture' else {'ok': False, 'error': 'Test credentials rejected'}
            return route.fulfill(json=data, status=403 if data.get('code') else 401)
        serve(route)
    p.route('**/*', login_route)
    p.goto(BASE + '/admin/admin-login.html', wait_until='networkidle')
    p.locator('input[name=email]').fill('user@fixture.test')
    p.locator('input[name=password]').fill('fixture')
    p.locator('#submit').click()
    expect(p.locator('#err')).to_contain_text('bấm Đăng nhập lại')
    assert calls == ['me', 'first-fixture', 'me'], calls
    p.locator('#submit').click()
    expect(p.locator('#err')).to_contain_text('Test credentials rejected')
    assert calls == ['me', 'first-fixture', 'me', 'second-fixture'], calls
    p.close()
    print('PASS: stale login CSRF refreshes once and second human submit sends new token')


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        for suite in (staff_lists, order_drawers, inventory_history, product_dialog, coupon_dialog_and_list, stable_auth_and_dialog_ownership, revoked_session_clears_panel, stale_login_token_recovers):
            suite(browser)
        browser.close()
