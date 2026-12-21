"""Offline product-detail render checks (Playwright + Chromium, CHROMIUM_PATH supported)."""
import os
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

from wishlist_ui import FIRST, Shop


class ReviewShop(Shop):
    def __init__(self, browser, *, no_variants=False):
        self.no_variants = no_variants
        super().__init__(browser, 'product.html?id=' + FIRST)

    def snapshot(self, wishlist=None):
        data = super().snapshot(wishlist)
        if self.no_variants:
            data['products'][0]['variants'] = []
            data['products'][0]['sizes'] = []
            data['products'][0]['stock'] = 0
        data['orders'] = [{'statusCode': 'DELIVERED', 'items': [{'id': FIRST}]}]
        data['reviews'] = [
            {'product': FIRST, 'name': 'Khách thử A', 'rating': 5, 'date': '2026-12-18T01:00:00Z',
             'text': 'Nhận xét của tài khoản thử.', 'isMine': True},
            {'product': FIRST, 'name': 'Khách thử B', 'rating': 4, 'date': '2026-12-18T01:00:00Z',
             'text': 'Nhận xét của người khác.', 'isMine': False},
        ]
        return data

    def serve(self, route):
        url = urlsplit(route.request.url)
        if url.netloc == 'sportzone.test' and url.path == '/api/index.php' and parse_qs(url.query).get('action') == ['review']:
            self.calls.append('review')
            return route.fulfill(json={'ok': True, 'data': self.snapshot()})
        return super().serve(route)


def submit_review(page):
    page.locator('#review-form textarea').fill('Nhận xét hợp lệ từ dữ liệu thử.')
    page.locator('#review-form button').click()
    expect(page.locator('#review-form textarea')).to_have_value('')


def initial_and_rerender(browser):
    shop = ReviewShop(browser)
    page = shop.page
    selected = page.locator('#add-form input[name=size]:checked')
    qty = page.locator('#add-form input[name=qty]')
    purchase = page.locator('#add-form button[name=intent]')
    expect(selected).to_have_value('42')
    expect(qty).to_have_attribute('max', '5')

    page.locator('#add-form input[value="43"]').check()
    qty.fill('2')
    shop.products[0]['variants'][1].update(stock=3, price=625000)
    submit_review(page)
    expect(selected).to_have_value('43')
    expect(qty).to_have_value('2')
    expect(qty).to_have_attribute('max', '3')
    expect(page.locator('#variant-price')).to_contain_text('625.000')
    expect(page.locator('#variant-stock')).to_have_text('Còn 3 sản phẩm')

    shop.products[0]['variants'][1]['stock'] = 0
    submit_review(page)
    expect(selected).to_have_value('43')
    expect(qty).to_have_value('2')
    for button in purchase.all():
        expect(button).to_be_disabled()
    expect(shop.heart()).to_be_enabled()

    shop.products[0]['variants'].pop(1)
    shop.products[0]['sizes'].remove('43')
    submit_review(page)
    expect(selected).to_have_count(0)
    for button in purchase.all():
        expect(button).to_be_disabled()

    expect(page.locator('.review').filter(has_text='Khách thử A')).to_contain_text('Đánh giá của bạn')
    expect(page.locator('.review').filter(has_text='Khách thử B')).not_to_contain_text('Đánh giá của bạn')
    assert shop.calls == ['state', 'review', 'review', 'review']
    shop.done()


def empty_variants(browser):
    shop = ReviewShop(browser, no_variants=True)
    page = shop.page
    expect(page.locator('#main h1')).to_have_text('Runner 1')
    expect(page.locator('#variant-stock')).to_contain_text('chưa có size')
    expect(page.locator('#add-form input[name=size]')).to_have_count(0)
    expect(page.locator('#add-form input[name=qty]')).to_be_disabled()
    for button in page.locator('#add-form button[name=intent]').all():
        expect(button).to_be_disabled()
    shop.heart().click()
    expect(shop.heart()).to_have_attribute('aria-pressed', 'true')
    shop.done()


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        for case in (initial_and_rerender, empty_variants):
            case(browser)
            print('PASS:', case.__name__, flush=True)
        browser.close()
