"""Offline tests against the real cart and checkout pages. No real orders or payment calls."""
import os
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
DRAFT = {'name': 'Khách máy thử', 'phone': '0900000002', 'address': '123 Đường Kiểm Thử', 'note': 'Sau 17h'}
GOOD = dict(variantId=42, qty=1, stock=5, active=True, canBuy=True, purchaseIssue=None,
            name='Giày còn hàng', size='42', id='fixture-a', price=400000)
BAD = dict(variantId=43, qty=1, stock=0, active=True, canBuy=False, purchaseIssue='OUT_OF_STOCK',
           name='Giày thứ hai', size='43', id='fixture-b', price=700000)


def data(rows):
    sub = sum(row['qty'] * row['price'] for row in rows if row['canBuy'])
    shipping = 30000 if 0 < sub < 1000000 else 0
    return dict(csrf='raw-test-csrf', checkoutDraftScope='synthetic-opaque-checkout-scope', user=dict(id=9, name='Khách thử', role='CUSTOMER'),
                cart=rows, cartFingerprint='fixture-' + str(sub), products=[], categories=[], orders=[],
                coupon='', totals=dict(sub=sub, shipping=shipping, discount=0, total=sub + shipping),
                bank=dict(enabled=False), vietqr=dict(enabled=False))


class Shop:
    def __init__(self, browser, rows):
        self.page = browser.new_page()
        self.rows, self.orders, self.errors = rows, [], []
        self.first_checkout_conflict = False
        self.page.on('pageerror', lambda error: self.errors.append(str(error)))
        self.page.route('**/*', self.serve)

    def serve(self, route):
        url = urlsplit(route.request.url)
        if url.netloc != 'sportzone.test':
            return route.abort()
        if url.path == '/user/orders.html':
            return route.fulfill(content_type='text/html', body='<p>Đơn thử</p>')
        if url.path != '/api/index.php':
            path = (ROOT / url.path.lstrip('/')).resolve()
            if not path.is_relative_to(ROOT) or not path.is_file():
                return route.abort()
            if path.suffix in ('.js', '.mjs'):
                return route.fulfill(path=path, content_type='text/javascript')
            return route.fulfill(path=path)
        action = parse_qs(url.query)['action'][0]
        if action == 'cart':
            mutation = route.request.post_data_json
            assert mutation == dict(variantId=43, qty=0, mode='set', expectedQty=1), mutation
            self.rows = [row for row in self.rows if row['variantId'] != mutation['variantId']]
        elif action == 'checkout':
            self.orders.append(route.request.post_data_json)
            if self.first_checkout_conflict:
                self.first_checkout_conflict = False
                self.rows = [GOOD, BAD]
                return route.fulfill(status=409, json=dict(ok=False, code='CART_CHANGED', error='Đã hết hàng'))
            assert self.rows == [GOOD], 'Checkout must never send an unavailable cart'
            return route.fulfill(json=dict(ok=True, data=dict(id='TEST', payment='COD')))
        else:
            assert action == 'state', action
        return route.fulfill(json=dict(ok=True, data=data(self.rows)))

    def goto(self, page):
        self.page.goto(BASE + '/user/' + page + '.html')

    def assert_blocked(self, reason):
        expect(self.page.get_by_role('heading', name='Cần sửa giỏ hàng trước khi đặt')).to_be_visible()
        expect(self.page.locator('#main li').filter(has_text='Size 43')).to_contain_text(reason)
        expect(self.page.locator('#checkout-form')).to_have_count(0)
        expect(self.page.locator('.summary-item')).to_have_count(0)
        self.page.keyboard.press('Enter')


def blocked_cart(browser, rows, reason):
    shop = Shop(browser, rows)
    shop.goto('cart')
    expect(shop.page.locator('.cart-row[data-variant-id="43"]')).to_contain_text(reason)
    expect(shop.page.get_by_role('button', name='Tiến hành đặt hàng')).to_be_disabled()
    expect(shop.page.locator('#main a[href="checkout.html"]')).to_have_count(0)
    shop.goto('checkout')
    shop.assert_blocked(reason)
    assert shop.orders == [] and not shop.errors, (shop.orders, shop.errors)
    shop.page.close()


def stock_changed_after_open(browser):
    shop = Shop(browser, [GOOD, dict(BAD, stock=1, canBuy=True, purchaseIssue=None)])
    shop.first_checkout_conflict = True
    shop.goto('checkout')
    form = shop.page.locator('#checkout-form')
    for name, value in DRAFT.items():
        form.locator(f'[name={name}]').fill(value)
    form.locator('[data-checkout-confirm]').check()
    # Enter uses the same browser submit path.
    form.locator('[name=address]').press('Enter')
    shop.assert_blocked('hết hàng')
    assert len(shop.orders) == 1, shop.orders
    raw = shop.page.evaluate("sessionStorage.getItem('sportzone.checkout-draft')")
    assert raw and 'raw-test-csrf' not in raw and 'synthetic-opaque-checkout-scope' in raw
    shop.page.get_by_role('link', name='Sửa giỏ hàng').click()
    shop.page.get_by_role('button', name='Xóa Giày thứ hai size 43').click()
    expect(shop.page.locator('.cart-row')).to_have_count(1)
    expect(shop.page.locator('.sumline.total')).to_contain_text('430.000')
    shop.page.get_by_role('link', name='Tiến hành đặt hàng').click()
    for name, value in DRAFT.items():
        expect(form.locator(f'[name={name}]')).to_have_value(value)
    expect(shop.page.locator('.summary-item')).to_have_count(1)
    expect(shop.page.locator('.summary-item')).to_contain_text('Size 42')
    confirm = form.locator('[data-checkout-confirm]')
    expect(confirm).not_to_be_checked()
    form.locator('[name=address]').press('Enter')
    assert len(shop.orders) == 1, shop.orders
    confirm.check()
    form.locator('[name=address]').press('Enter')
    shop.page.wait_for_url('**/orders.html')
    assert len(shop.orders) == 2 and shop.orders[-1]['expectedTotal'] == 430000, shop.orders
    assert all(shop.orders[-1][name] == value for name, value in DRAFT.items())
    assert shop.page.evaluate("sessionStorage.getItem('sportzone.checkout-draft')") is None
    assert not shop.errors, shop.errors
    shop.page.close()


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        cases = [
            ('mixed', [GOOD, BAD], 'hết hàng'),
            ('all out of stock', [BAD], 'hết hàng'),
            ('stock quantity reduced', [dict(BAD, qty=2, stock=1, purchaseIssue='QUANTITY')], 'Chỉ còn 1 sản phẩm'),
            ('hidden category', [dict(BAD, stock=5, active=False, purchaseIssue='UNAVAILABLE')], 'không còn bán'),
        ]
        for label, rows, reason in cases:
            blocked_cart(browser, rows, reason)
            print('PASS:', label)
        stock_changed_after_open(browser)
        print('PASS: one conflict; repair cart, restore draft, confirm new total 430000')
        browser.close()
