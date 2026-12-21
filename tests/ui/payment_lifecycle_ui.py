"""Offline Chromium regression tests for VietQR/VNPAY (P2 2.5).

Run python tests/ui/payment_lifecycle_ui.py with Playwright and Chromium installed,
or set SPORTZONE_TEST_CHROMIUM to a local Chromium binary. No HTTP server,
payment account, bank app, or external network is needed.
"""
import json
import os
from datetime import datetime, timezone
from mimetypes import guess_type
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
NOW = '2026-12-18T17:00:00Z'
LATER = '2026-12-18T17:01:00Z'
STATE = {
    'user': {'id': 1, 'name': 'Local Test', 'email': 'local@example.test', 'role': 'CUSTOMER'},
    'csrf': 'fake-csrf', 'categories': [], 'products': [], 'cart': [], 'orders': [],
    'reviews': [], 'coupon': '', 'totals': {'sub': 0, 'discount': 0, 'shipping': 0, 'total': 0},
    'bank': {'enabled': False}, 'vietqr': {'enabled': True, 'automatic': True},
}


def local_files(route):
    url = urlsplit(route.request.url)
    path = (ROOT / url.path.lstrip('/')).resolve()
    if url.scheme == 'https' and url.netloc == 'sportzone.test' and path.is_relative_to(ROOT) and path.is_file():
        mime = 'text/javascript' if path.suffix in {'.mjs', '.js'} else guess_type(path)[0]
        route.fulfill(status=200, body=path.read_bytes(), content_type=mime or 'application/octet-stream')
    else:
        route.abort()


def start(browser, legacy=False):
    context = browser.new_context(service_workers='block')
    context.route('**/*', local_files)
    page = context.new_page()
    page.clock.install(time=datetime(2026, 12, 18, 17, tzinfo=timezone.utc))
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.add_init_script(script='window.mockState = ' + json.dumps(STATE))
    page.add_init_script(script="""
        const realFetch = window.fetch.bind(window);
        window.paymentCalls = [];
        window.fetch = (input, options) => {
          const url = new URL(input, location.href);
          if (url.origin !== location.origin || url.pathname !== '/api/index.php') return realFetch(input, options);
          const action = url.searchParams.get('action');
          if (action === 'state') return Promise.resolve(Response.json({ok: true, data: window.mockState}));
          if (['qr_prepare', 'qr_payment', 'vnpay_payment'].includes(action)) {
            // Simulate a response already buffered when the abort signal arrives.
            return new Promise(resolve => window.paymentCalls.push({
              action, order: JSON.parse(options.body).id, signal: options.signal, resolve,
            }));
          }
          throw Error('Unexpected API: ' + action);
        };
    """)
    page.goto(BASE + '/user/payment.html?order=FIRST' + ('&provider=vnpay' if legacy else ''),
              wait_until='domcontentloaded')
    page.wait_for_function('window.paymentCalls.length === 1')
    return context, page, errors


def payment(order='FIRST', legacy=False, **overrides):
    return {
        'id': order, 'status': 'PENDING', 'orderStatus': 'PENDING',
        'amount': 125000, 'serverTime': NOW, 'automatic': not legacy,
        'available': legacy, 'url': BASE + '/no-provider' if legacy else None,
        'qrPayload': None if legacy else 'SPORTZONE TEST ONLY, NO PAYMENT',
        'bankName': 'Mock Bank', 'accountNo': 'TEST1234', 'accountName': 'LOCAL ONLY',
        'description': 'TEST ONLY', **overrides,
    }


def reply(page, index, data, code=200):
    page.evaluate("""
        ([index, data, code]) => paymentCalls[index].resolve(Response.json(
          code === 200 ? {ok: true, data} : {ok: false, code: 'TEST_ERROR', error: 'Old response'},
          {status: code}
        ))
    """, [index, data, code])


with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.getenv('SPORTZONE_TEST_CHROMIUM'))
    for legacy in (False, True):
        context, page, errors = start(browser, legacy)
        page.evaluate("document.querySelector('#qr-guide-status')?.remove()")
        reply(page, 0, payment(legacy=legacy))
        if legacy:
            expect(page.locator('#vnpay-open')).to_be_visible()
        else:
            expect(page.locator('#vietqr-image')).to_be_visible()
        expect(page.locator('#payment-heading')).to_be_visible()
        assert page.locator('#qr-countdown, #payment-countdown').count() == 0
        assert 'NaN:NaN' not in page.locator('main').inner_text()
        assert not errors, errors
        print('PASS: missing expiresAt does not render a countdown for', 'VNPAY' if legacy else 'VietQR')
        context.close()

    context, page, errors = start(browser)
    reply(page, 0, payment(expiresAt=NOW))
    page.clock.run_for(100)
    page.wait_for_function("paymentCalls.length === 2 && paymentCalls[1].action === 'qr_payment'")
    reply(page, 1, payment(expiresAt=NOW))
    page.clock.run_for(100)
    assert page.evaluate('paymentCalls.length') == 2
    expect(page.locator('#qr-countdown')).to_have_text('0:00')
    assert not errors, errors
    print('PASS: immediate expiry schedules a status refresh after loading, once per deadline')
    context.close()

    context, page, errors = start(browser)
    page.evaluate("() => { window.qrcode = () => { throw Error('Mock encoder unavailable'); }; }")
    reply(page, 0, payment(expiresAt=LATER, serverTime='invalid-clock'))
    expect(page.locator('#qr-image-error')).to_be_visible()
    expect(page.locator('.qr-bank-info')).to_be_visible()
    assert page.locator('#qr-countdown').count() == 0
    assert not errors, errors
    print('PASS: encoder failure and invalid server clock do not break the fallback')
    context.close()

    for legacy in (False, True):
        context, page, errors = start(browser, legacy)
        page.evaluate("params.set('order', 'SECOND'); window.initPaymentPage()")
        page.wait_for_function("paymentCalls.length === 2 && paymentCalls[1].order === 'SECOND'")
        assert page.evaluate('paymentCalls[0].signal.aborted')
        assert not page.evaluate('paymentCalls[1].signal.aborted')
        reply(page, 1, payment(order='SECOND', legacy=legacy, expiresAt=LATER))
        expect(page.locator('main')).to_contain_text('SECOND')
        reply(page, 0, payment(order='FIRST', legacy=legacy, status='FAILED'), code=409 if legacy else 200)
        assert page.evaluate("""async () => {
            await new Promise(resolve => queueMicrotask(() => queueMicrotask(resolve)));
            return document.querySelector('main').innerText.includes('SECOND')
              && !document.querySelector('main').innerText.includes('FIRST')
              && !document.querySelector('main').innerText.includes('Old response');
        }""")
        assert not errors, errors
        print('PASS: reinit aborts stale request and preserves the current', 'VNPAY' if legacy else 'VietQR', 'view')
        context.close()

    context, page, errors = start(browser, True)
    reply(page, 0, payment(legacy=True, expiresAt=NOW))
    expect(page.locator('#payment-countdown')).to_have_text('0:00')
    expect(page.locator('#vnpay-open')).to_have_attribute('aria-disabled', 'true')
    assert page.locator('#vnpay-open').get_attribute('href') is None
    assert not errors, errors
    print('PASS: expired VNPAY link becomes inactive while status remains available')
    context.close()
    browser.close()
