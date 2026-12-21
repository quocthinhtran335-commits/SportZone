"""Offline Chromium checks for P3 admin/staff controls; no live APIs."""
import os
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
TEST_PASSWORD = 'local-dummy-password'


def account(i):
    return {'user_id': i, 'full_name': 'Người thử ' + str(i), 'email': f'user{i}@example.test',
            'role': 'CUSTOMER', 'status': 'ACTIVE', 'order_count': 0}


def start(browser, view, staff=False, deferred=False):
    page = browser.new_page()
    errors = []
    calls = {'logout': [], 'user_reset_password': [], 'category_delete': [], 'return_approve': []}
    modes = {'logout': 'offline', 'categories_fail': True, 'deleted': False, 'approved': False}
    page.on('pageerror', lambda error: errors.append(str(error)))
    if deferred:
        page.add_init_script("""
            const before = window.fetch;
            window.pendingUser = [];
            window.fetch = (url, opts) => {
              const q = new URL(url, location.href).searchParams;
              if (q.get('action') !== 'user') return before(url, opts);
              return new Promise(resolve => pendingUser.push({ id: q.get('id'), resolve }));
            };
        """)

    def serve(route):
        url = urlsplit(route.request.url)
        if url.netloc != 'sportzone.test':
            return route.abort()
        if url.path == '/admin/admin-login.html':
            return route.fulfill(body='Synthetic login destination')
        if url.path.startswith('/api/'):
            action = parse_qs(url.query)['action'][0]
            if action == 'logout':
                calls[action].append(route.request.post_data_json)
                mode = modes[action]
                if mode == 'offline':
                    return route.abort('failed')
                payload = {'ok': mode in {'http', 'success'}, 'error': 'Máy chủ chưa xác nhận: ' + mode}
                return route.fulfill(status=403 if mode == 'http' else 200, json=payload)
            if action == 'categories' and modes['categories_fail']:
                return route.fulfill(status=500, json={'ok': False, 'error': 'Danh mục tạm lỗi'})
            if action in calls:
                calls[action].append(route.request.post_data_json)
            if action == 'category_delete':
                modes['deleted'] = True
            if action == 'return_approve':
                modes['approved'] = True
            empty_list = {'rows': [], 'page': 1, 'pages': 1, 'total': 0, 'counts': {}}
            data = {
                'me': {'isStaff': staff, 'isAdmin': not staff, 'csrf': 'local-fixture',
                       'user': {'id': 9, 'name': 'Kiểm thử', 'email': 'test@example.test',
                                'role': 'STAFF' if staff else 'ADMIN'}},
                'badges': {},
                'users': {**empty_list, 'rows': [account(1), account(2)],
                          'summary': {'total': 2, 'active': 2, 'banned': 0, 'admins': 0}},
                'user_reset_password': {'password': TEST_PASSWORD},
                'categories': {'rows': [] if modes['deleted'] else [
                    {'category_id': 1, 'name': 'Danh mục thử', 'slug': 'danh-muc-thu',
                     'is_active': True, 'product_count': 0, 'child_count': 0}]},
                'brands': {'rows': []},
                'orders': empty_list,
                'returns': {'rows': [] if modes['approved'] else [
                    {'order_code': 'TEST-RETURN', 'recipient_name': 'Đơn giả', 'reason': 'Kiểm thử',
                     'status': 'REQUESTED', 'cod_status': 'NOT_COLLECTED'}]},
                'category_delete': {},
                'return_approve': {},
            }
            return route.fulfill(json={'ok': True, 'data': data[action]})
        path = (ROOT / url.path.lstrip('/')).resolve()
        if not path.is_relative_to(ROOT) or not path.is_file():
            return route.abort()
        return route.fulfill(path=path, **({'content_type': 'text/javascript'} if path.suffix == '.js' else {}))

    page.route('**/*', serve)
    page.goto(BASE + f'/admin/{"staff" if staff else "admin"}.html#/{view}')
    expect(page.locator('#shell')).to_be_visible()
    return page, errors, calls, modes


def logout(browser, staff):
    page, errors, calls, modes = start(browser, 'orders', staff=staff)
    for outcome in ('offline', 'http', 'application'):
        page.locator('#toast').evaluate('(node) => node.hidden = true')
        modes['logout'] = outcome
        page.locator('.top-logout').click()
        page.locator('#confirm button[value=yes]').click()
        expect(page.locator('#toast')).to_be_visible()
        expect(page.locator('#toast')).to_contain_text(
            'Không thể kết nối' if outcome == 'offline' else 'Máy chủ chưa xác nhận: ' + outcome)
        assert 'admin-login.html' not in page.url
    modes['logout'] = 'success'
    page.locator('.top-logout').click()
    page.locator('#confirm button[value=yes]').click()
    page.wait_for_url('**/admin-login.html?next=' + ('staff.html' if staff else 'admin.html'))
    assert len(calls['logout']) == 4 and not errors, errors
    page.close()


def user_drawer(browser):
    page, errors, calls, _ = start(browser, 'users', deferred=True)
    page.evaluate("Object.defineProperty(navigator, 'clipboard', {value: {writeText: async text => window.copyResult = text}})")
    page.locator('button[data-user="1"]').click()
    page.locator('button[data-user="2"]').click()
    page.wait_for_function('pendingUser.length === 2')
    for i in (2, 1):
        page.evaluate("""async ([id, user]) => {
          pendingUser.find(x => x.id === String(id)).resolve(
            Response.json({ok: true, data: {user, stats: {}, orders: [], addresses: []}}));
          await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
        }""", [i, account(i)])
        expect(page.locator('#drawer-title')).to_have_text('Tài khoản #2')
    page.locator('#drawer [data-uact=reset]').click()
    assert page.locator('#drawer [data-uact]:not(:disabled)').count() == 0
    page.locator('#confirm button[value=yes]').click()
    expect(page.locator('#dlg [data-temp-password]')).to_have_text(TEST_PASSWORD)
    page.locator('#dlg [data-copy-password]').click()
    assert page.evaluate('window.copyResult') == TEST_PASSWORD
    expect(page.locator('#dlg [data-copy-status]')).to_contain_text('Đã sao chép')
    page.keyboard.press('Escape')
    expect(page.locator('#dlg')).to_be_visible()
    page.mouse.click(5, 5)
    expect(page.locator('#dlg')).to_be_visible()
    page.locator('#dlg').get_by_role('button', name='Đã ghi lại').click()
    expect(page.locator('#dlg')).not_to_be_visible()
    expect(page.locator('#dlg [data-temp-password]')).to_have_text('')
    expect(page.locator('#drawer [data-uact=reset]')).to_be_enabled()
    assert calls['user_reset_password'] == [{'id': 2}] and not errors, errors
    page.close()


def categories(browser):
    page, errors, calls, modes = start(browser, 'categories')
    expect(page.locator('#ct-body [role=alert]')).to_contain_text('Danh mục tạm lỗi')
    modes['categories_fail'] = False
    page.locator('#ct-body [data-act=retry]').click()
    delete = page.locator('[data-act=cat-del]')
    delete.click()
    expect(delete).to_be_disabled()
    page.locator('#confirm button[value=no]').click()
    expect(delete).to_be_enabled()
    delete.click()
    page.locator('#confirm button[value=yes]').click()
    expect(delete).to_have_count(0)
    assert calls['category_delete'] == [{'id': 1}] and not errors, errors
    page.close()


def returns(browser):
    page, errors, calls, _ = start(browser, 'orders')
    approve = page.locator('[data-rapprove]')
    approve.click()
    expect(approve).to_be_disabled()
    page.locator('#confirm button[value=no]').click()
    expect(approve).to_be_enabled()
    approve.click()
    page.locator('#confirm button[value=yes]').click()
    expect(approve).to_have_count(0)
    assert calls['return_approve'] == [{'code': 'TEST-RETURN'}] and not errors, errors
    page.close()


if __name__ == '__main__':
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        for name, run in [
            ('admin logout checks transport, HTTP status and response before redirect', lambda: logout(browser, False)),
            ('staff logout checks transport, HTTP status and response before redirect', lambda: logout(browser, True)),
            ('user drawer ignores stale response; copy does not dismiss temporary password', lambda: user_drawer(browser)),
            ('categories show retry after error and lock deletion before confirmation', lambda: categories(browser)),
            ('return approval locks while awaiting confirmation and unlocks on cancel', lambda: returns(browser)),
        ]:
            run()
            print('PASS:', name, flush=True)
        browser.close()
