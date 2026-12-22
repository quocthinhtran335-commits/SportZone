"""Reconcile date races on the actual admin page, with offline synthetic API replies.
Run: CHROMIUM_PATH=/path/to/chromium python3 tests/ui/reconcile_ui.py
"""
import os
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
INIT = ('2026-11-18', '2026-12-17')
OCT = ('2026-10-01', '2026-10-31')
NOV = ('2026-11-01', '2026-11-30')
OCT_NOV = (OCT[0], NOV[1])
ADMIN = {'csrf': 'test-token', 'isAdmin': True, 'user': {
    'id': 1, 'name': 'Quản trị thử', 'email': 'synthetic@example.test', 'role': 'ADMIN'
}}

# Keep the real api.get(), URL construction, and JSON/error parsing. Control the
# exact order of fetch responses without network timing or sleeps.
TRANSPORT = '''
const fallbackFetch = window.fetch;
window.pendingReports = [];
window.fetch = (url, opts) => {
  const request = new URL(url, location.href);
  if (request.pathname !== '/api/admin.php' || request.searchParams.get('action') !== 'reconcile') {
    return fallbackFetch(url, opts);
  }
  return new Promise(resolve => {
    pendingReports.push({
      from: request.searchParams.get('from'), to: request.searchParams.get('to'), resolve,
    });
  });
};
'''


class Reports:
    def __init__(self, browser):
        self.page = browser.new_page()
        self.page.set_default_timeout(4000)
        self.errors = []
        self.page.on('pageerror', lambda error: self.errors.append(str(error)))
        self.page.route('**/*', self.serve)
        self.page.clock.set_fixed_time(datetime(2026, 12, 17, 2, tzinfo=timezone.utc))
        self.page.add_init_script(TRANSPORT)
        self.page.goto(BASE + '/admin/admin.html#/reconcile', wait_until='domcontentloaded')
        self.link = self.page.get_by_text('Xuất dòng tiền theo ngày thu/hoàn (CSV)', exact=True)
        self.net = self.page.locator('#rc-body .kpi.primary strong')
        self.response(INIT, net=17)
        expect(self.net).to_contain_text('17')

    def serve(self, route):
        url = urlsplit(route.request.url)
        if url.netloc != 'sportzone.test':
            return route.abort()
        if url.path == '/api/admin.php':
            q = parse_qs(url.query)
            action = q['action'][0]
            if action == 'export':
                assert route.request.method == 'POST'
                assert route.request.headers.get('x-csrf-token') == ADMIN['csrf']
                return route.fulfill(headers={'Content-Type': 'text/csv',
                    'Content-Disposition': 'attachment; filename="sportzone-fixture.csv"'}, body='fixture only\n')
            assert action in ('me', 'badges'), action
            return route.fulfill(json={'ok': True, 'data': ADMIN if action == 'me' else {}})
        path = (ROOT / url.path.lstrip('/')).resolve()
        if not path.is_relative_to(ROOT) or not path.is_file():
            return route.abort()
        if path.suffix in ('.js', '.mjs'):
            return route.fulfill(path=path, content_type='text/javascript')
        return route.fulfill(path=path)

    def date(self, name, value):
        self.page.locator(f'#rc-filters input[name="{name}"]').fill(value)

    def response(self, dates, *, net=None, error=None):
        self.page.wait_for_function(
            '([f,t]) => pendingReports.some(x => x.from === f && x.to === t)', arg=dates)
        data = {'range': dict(zip(('from', 'to'), dates)), 'counts': {}, 'checks': {}, 'summary': {
            'net': net, 'collected': net, 'collectedCount': 1, 'methods': [],
            'refunded': 0, 'refundedCount': 0, 'dueAmount': 0, 'dueCount': 0,
        }}
        self.page.evaluate('''async ({ dates, json, status }) => {
          const index = pendingReports.findIndex(x => x.from === dates[0] && x.to === dates[1]);
          pendingReports.splice(index, 1)[0].resolve(
            new Response(JSON.stringify(json), {status, headers: {'Content-Type':'application/json'}})
          );
          // Let Response.json() and the view continuation complete.
          await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
        }''', {'dates': dates, 'json': {'ok': False, 'error': error} if error else {'ok': True, 'data': data},
              'status': 500 if error else 200})

    def choose_oct(self):
        self.date('from', OCT[0])
        self.date('to', OCT[1])

    def choose_nov(self):
        self.date('to', NOV[1])
        self.date('from', NOV[0])

    def pending(self, *dates):
        assert self.page.evaluate('pendingReports.map(x => [x.from,x.to])') == [list(d) for d in dates]

    def disabled(self, *, busy):
        expect(self.link).to_be_disabled()
        expect(self.link).to_have_attribute('aria-disabled', 'true')
        expect(self.page.locator('#rc-body')).to_have_attribute('aria-busy', str(busy).lower())
        expect(self.net).to_have_count(0)

    def loaded(self, dates, amount):
        expect(self.page.locator('#rc-filters input[name="from"]')).to_have_value(dates[0])
        expect(self.page.locator('#rc-filters input[name="to"]')).to_have_value(dates[1])
        expect(self.net).to_contain_text(amount)
        expect(self.link).to_be_enabled()
        return {'action': ['export'], 'type': ['cashflow'], 'from': [dates[0]], 'to': [dates[1]]}

    def done(self):
        assert not self.errors, self.errors
        self.page.close()


def late_success(browser):
    app = Reports(browser)
    app.choose_oct()
    app.choose_nov()
    app.response(NOV, net=1100000)
    expected = app.loaded(NOV, '1.100.000')
    app.response(OCT, net=1000000)
    app.loaded(NOV, '1.100.000')  # Actual regression: old October overwrote November.
    app.response(OCT_NOV, net=28)
    app.response((OCT[0], INIT[1]), net=29)
    app.loaded(NOV, '1.100.000')
    with app.page.expect_request(lambda req: 'action=export' in req.url) as sent:
        with app.page.expect_download() as download:
            app.link.click()
    assert parse_qs(urlsplit(sent.value.url).query) == expected
    assert sent.value.method == 'POST'
    assert download.value.suggested_filename == 'sportzone-fixture.csv'
    assert download.value.path().read_text() == 'fixture only\n'
    app.done()


def late_error_and_loading(browser):
    app = Reports(browser)
    app.choose_oct()
    app.choose_nov()
    app.pending((OCT[0], INIT[1]), OCT, OCT_NOV, NOV)
    app.disabled(busy=True)
    app.response(OCT_NOV, error='Lỗi cũ trong lúc đang tải')
    app.disabled(busy=True)
    assert 'Lỗi cũ' not in app.page.locator('#rc-body').inner_text()
    app.response(NOV, net=1100000)
    app.response(OCT, error='Lỗi cũ đến sau tháng 11')
    app.response((OCT[0], INIT[1]), error='Lỗi cũ lúc đổi ngày bắt đầu')
    app.loaded(NOV, '1.100.000')
    expect(app.page.locator('#rc-body [role="alert"]')).to_have_count(0)
    app.done()


def invalid_and_retry(browser):
    app = Reports(browser)
    app.choose_oct()
    app.date('to', '')
    app.disabled(busy=False)
    app.pending((OCT[0], INIT[1]), OCT)
    app.response(OCT, net=1000000)
    app.disabled(busy=False)
    expect(app.page.locator('#rc-body [role="alert"]')).to_contain_text('chọn đủ')
    app.date('to', '2026-09-30')
    app.disabled(busy=False)
    app.pending((OCT[0], INIT[1]))
    expect(app.page.locator('#rc-body [role="alert"]')).to_contain_text('không được sau')
    app.choose_nov()
    app.disabled(busy=True)
    app.response(NOV, error='Lỗi tra cứu đang chọn')
    app.disabled(busy=False)
    expect(app.page.locator('#rc-body [role="alert"]')).to_contain_text('Lỗi tra cứu đang chọn')
    app.response(OCT_NOV, net=1200000)
    app.response((OCT[0], INIT[1]), net=1300000)
    app.disabled(busy=False)
    app.date('from', '2026-11-02')
    corrected = ('2026-11-02', NOV[1])
    app.response(corrected, net=1110000)
    app.loaded(corrected, '1.110.000')
    app.done()


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        for case in (late_success, late_error_and_loading, invalid_and_retry):
            case(browser)
            print('PASS:', case.__name__)
        browser.close()
