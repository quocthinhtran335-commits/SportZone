"""Run with python tests/ui/checkout_conflict_ui.py (Playwright + Chromium).
All pages, assets and API responses are served in memory. No server or payment account needed.
"""
import os
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
DRAFT = {'name': 'Khách kiểm thử', 'phone': '0900000002', 'address': '123 Đường Kiểm Thử', 'note': 'Giao sau 17h'}


def state(size, total, *, vietqr=True, bank=True, empty=False):
    return {
        'csrf': 'test', 'checkoutDraftScope': 'synthetic-opaque-checkout-scope', 'user': {'id': 1, 'name': 'Test', 'role': 'CUSTOMER'},
        'products': [], 'categories': [], 'coupon': '', 'cartFingerprint': f'fp-{size}',
        'cart': [] if empty else [{'variantId': size, 'qty': 1, 'name': 'Giày', 'size': str(size), 'price': total}],
        'totals': {'sub': total, 'discount': 0, 'shipping': 0, 'total': total},
        'bank': {'enabled': bank}, 'vietqr': {'enabled': vietqr, 'automatic': False, 'bankName': 'Test Bank'},
    }


def check_conflict(browser, method, *, total=125000, vietqr=True, bank=True, offline=False, empty=False, coupon=False):
    page = browser.new_page()
    errors, actions, orders = [], [], []
    page.on('pageerror', lambda error: errors.append(str(error)))

    def serve(route):
        url = urlsplit(route.request.url)
        if url.netloc != 'sportzone.test':
            return route.abort()
        if url.path in ('/user/payment.html', '/user/orders.html'):
            return route.fulfill(content_type='text/html', body='<p>Mock order</p>')
        if url.path != '/api/index.php':
            path = (ROOT / url.path.lstrip('/')).resolve()
            if not path.is_relative_to(ROOT) or not path.is_file():
                return route.abort()
            if path.suffix in ('.js', '.mjs'):
                return route.fulfill(path=path, content_type='text/javascript')
            return route.fulfill(path=path)

        action = parse_qs(url.query)['action'][0]
        actions.append(action)
        if action == 'state':
            if offline and actions.count('state') == 2:
                return route.abort('internetdisconnected')
            data = state(43, total, vietqr=vietqr, bank=bank, empty=empty) if orders else state(42, 125000)
            if coupon and not orders:
                data['coupon'] = 'FLASH'
                data['totals'].update(sub=total, discount=total-125000)
        elif action == 'checkout':
            orders.append(route.request.post_data_json)
            if len(orders) == 1:
                return route.fulfill(status=409, json={'ok': False, 'code': 'CART_CHANGED', 'error': 'Mã giảm giá đã hết lượt sử dụng.' if coupon else 'Giỏ đã đổi'})
            data = {'id': 'TEST', 'payment': orders[-1]['payment'].upper()}
        else:
            raise AssertionError(action)
        return route.fulfill(json={'ok': True, 'data': data})

    page.route('**/*', serve)
    page.goto(BASE + '/user/checkout.html')
    form = page.locator('#checkout-form')
    confirm = form.locator('[data-checkout-confirm]')
    submit = form.locator('button')
    label = form.locator('#checkout-submit-label')
    expect(page.locator('.summary-item')).to_contain_text('Size 42')
    for name, value in DRAFT.items():
        form.locator(f'[name={name}]').fill(value)
    form.locator(f'[value={method}]').check()
    confirm.check()
    submit.click()

    if coupon:
        expect(form.locator('#form-error')).to_contain_text('Mã giảm giá đã hết lượt sử dụng.')
        expect(page.locator('#coupon-form input[name=code]')).to_have_value('')
        assert len(orders) == 1, 'Không tự gửi lại khi tổng tiền tăng'
    if offline:
        expect(form.locator('#form-error')).to_contain_text('chưa tải được')
        expect(confirm).not_to_be_checked()
        expect(confirm).to_be_disabled()
        form.locator('[value=cod]').check()
        form.locator(f'[value={method}]').check()
        expect(label).to_have_text('Tải lại giỏ hàng')
        submit.click()  # Retry must only reload state, not submit the stale cart.
    if empty:
        expect(page.locator('.empty')).to_contain_text('Chưa có sản phẩm')
        expect(form).to_have_count(0)
        assert actions == ['state', 'checkout', 'state'] and not errors, (actions, errors)
        page.close()
        return

    expect(page.locator('.summary-item')).to_contain_text('Size 43')
    expect(page.locator('.sumline.total')).to_contain_text(f'{total:,}'.replace(',', '.'))
    expect(confirm).to_be_enabled()
    expect(confirm).not_to_be_checked()
    for name, value in DRAFT.items():
        expect(form.locator(f'[name={name}]')).to_have_value(value)
    selected = method if method == 'cod' or (total > 0 and {'vietqr': vietqr, 'bank': bank}[method]) else 'cod'
    expect(form.locator('[name=payment]:checked')).to_have_value(selected)
    if total == 0:
        expect(form.locator('[value=vietqr]')).to_be_disabled()
        if bank:
            expect(form.locator('[value=bank]')).to_be_disabled()
        expect(form.locator('#payment-hint')).to_contain_text('Không cần thanh toán')
    if not vietqr:
        expect(form.locator('[value=vietqr]')).to_be_disabled()
        expect(form.locator('#form-error')).to_contain_text('VietQR không còn khả dụng')
    if not bank:
        expect(form.locator('[value=bank]')).to_have_count(0)
        expect(form.locator('#form-error')).to_contain_text('không còn khả dụng')
    if selected == 'vietqr':
        expect(label).to_have_text('Đặt hàng & xem mã VietQR')
        expect(form.locator('#payment-hint')).to_contain_text('Quét mã ngay trên SportZone')
    elif selected == 'bank':
        expect(label).to_have_text('Xác nhận đặt hàng')
        expect(form.locator('#payment-hint')).to_contain_text('Thông tin chuyển khoản')
    else:
        expect(label).to_have_text('Xác nhận đặt hàng')
        expect(form.locator('#payment-hint')).to_contain_text('Không cần thanh toán' if total == 0 else 'Bạn thanh toán khi nhận hàng')
    submit.click()
    assert actions == ['state', 'checkout', 'state'] + (['state'] if offline else []), actions
    confirm.check()
    submit.click()
    page.wait_for_url(BASE + ('/user/payment.html?order=TEST' if selected == 'vietqr' else '/user/orders.html'))
    assert len(orders) == 2 and orders[0]['key'] == orders[1]['key'], orders
    for order, size, amount, choice in [(orders[0], 42, 125000, method), (orders[1], 43, total, selected)]:
        assert order['expectedCartFingerprint'] == f'fp-{size}' and order['expectedTotal'] == amount, order
        assert order['payment'] == choice and all(order[k] == v for k, v in DRAFT.items()), order
    assert not errors, errors
    page.close()


def check_zero_total(browser, method):
    page = browser.new_page()
    errors, orders, coupon_requests = [], [], []
    current = state(42, 125000)
    page.on('pageerror', lambda error: errors.append(str(error)))

    def serve(route):
        url = urlsplit(route.request.url)
        if url.netloc != 'sportzone.test':
            return route.abort()
        if url.path == '/user/orders.html':
            return route.fulfill(content_type='text/html', body='<p>Mock order</p>')
        if url.path != '/api/index.php':
            path = (ROOT / url.path.lstrip('/')).resolve()
            if not path.is_relative_to(ROOT) or not path.is_file():
                return route.abort()
            return route.fulfill(path=path, content_type='text/javascript' if path.suffix in ('.js', '.mjs') else None)
        action = parse_qs(url.query)['action'][0]
        if action == 'state':
            data = current
        elif action == 'coupon':
            code = route.request.post_data_json['code']
            coupon_requests.append(code)
            current.update(coupon=code, cartFingerprint='fp-free' if code else 'fp-42',
                           totals={'sub': 125000, 'discount': 125000 if code else 0,
                                   'shipping': 0, 'total': 0 if code else 125000})
            data = current
        elif action == 'checkout':
            orders.append(route.request.post_data_json)
            data = {'id': 'ZERO', 'payment': 'COD'}
        else:
            raise AssertionError(action)
        return route.fulfill(json={'ok': True, 'data': data})

    page.route('**/*', serve)
    page.goto(BASE + '/user/checkout.html')
    form = page.locator('#checkout-form')
    confirm = form.locator('[data-checkout-confirm]')
    for name, value in DRAFT.items():
        form.locator(f'[name={name}]').fill(value)
    form.locator(f'[value={method}]').check()
    confirm.check()
    page.locator('#coupon-form input[name=code]').fill('TESTFREE')
    page.locator('#coupon-form button').click()
    expect(form.locator('[value=vietqr]')).to_be_disabled()
    expect(form.locator('[value=bank]')).to_be_disabled()
    expect(form.locator('[value=cod]')).to_be_checked()
    expect(form.locator('#payment-hint')).to_contain_text('Không cần thanh toán')
    expect(confirm).not_to_be_checked()
    expect(form.locator('#form-error')).to_contain_text('tích xác nhận lại')
    for name, value in DRAFT.items():
        expect(form.locator(f'[name={name}]')).to_have_value(value)
    confirm.check()
    page.locator('[data-action=remove-coupon]').click()
    expect(form.locator('[value=vietqr]')).to_be_enabled()
    expect(form.locator('[value=bank]')).to_be_enabled()
    expect(form.locator('[value=cod]')).to_be_checked()
    expect(confirm).not_to_be_checked()
    assert not orders
    form.locator(f'[value={method}]').check()
    confirm.check()
    page.locator('#coupon-form input[name=code]').fill('TESTFREE')
    page.locator('#coupon-form button').click()
    expect(form.locator('[value=cod]')).to_be_checked()
    confirm.check()
    form.locator('button').click()
    page.wait_for_url(BASE + '/user/orders.html')
    assert len(orders) == 1 and orders[0]['payment'] == 'cod'
    assert orders[0]['expectedTotal'] == 0 and orders[0]['expectedCartFingerprint'] == 'fp-free'
    assert coupon_requests == ['TESTFREE', '', 'TESTFREE']
    assert not errors, errors
    page.close()


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        for method, options in [('vietqr', {}), ('vietqr', {'total': 135000}), ('vietqr', {'total': 0}), ('cod', {}), ('cod', {'coupon': True, 'total': 150000}), ('bank', {}), ('bank', {'bank': False}),
                                ('vietqr', {'vietqr': False}), ('vietqr', {'offline': True}), ('vietqr', {'empty': True, 'total': 0})]:
            check_conflict(browser, method, **options)
            print('PASS: checkout 409', method, options)
        for method in ['vietqr', 'bank']:
            check_zero_total(browser, method)
            print('PASS: checkout zero total and coupon transitions', method)
        browser.close()
