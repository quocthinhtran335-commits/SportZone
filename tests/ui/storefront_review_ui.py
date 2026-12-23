"""Storefront review regression checks, synthetic API data and local assets only."""
import os
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright
from wishlist_ui import FIRST, SECOND, Shop


class OfferShop(Shop):
    def snapshot(self, wishlist=None):
        data = super().snapshot(wishlist)
        p = data['products'][0]
        p['variants'][0]['stock'] = 0
        p['variants'][1]['stock'] = 2
        p['stock'] = 2
        p['price'] = p['variants'][1]['price']
        p['originalPrice'] = p['variants'][1]['originalPrice']
        p['offerVariantId'] = p['variants'][1]['variantId']
        return data


class SoldOutShop(OfferShop):
    def snapshot(self, wishlist=None):
        data = super().snapshot(wishlist)
        p = data['products'][0]
        for v in p['variants']:
            v['stock'] = 0
        p.update(stock=0, price=p['variants'][0]['price'],
                 originalPrice=p['variants'][0]['originalPrice'],
                 offerVariantId=p['variants'][0]['variantId'])
        return data


def offer_defaults(browser):
    shop = OfferShop(browser, 'product.html?id=' + FIRST)
    page = shop.page
    expect(page.locator('#add-form input[name=size]:checked')).to_have_value('43')
    expect(page.locator('#variant-price')).to_contain_text('500.000')
    for button in page.locator('#add-form button[name=intent]').all():
        expect(button).to_be_enabled()
    page.locator('#add-form input[value="42"]').check()
    shop.heart().click()
    expect(shop.heart()).to_have_attribute('aria-pressed', 'true')
    expect(page.locator('#add-form input[name=size]:checked')).to_have_value('42')
    for button in page.locator('#add-form button[name=intent]').all():
        expect(button).to_be_disabled()
    shop.done()

    shop = SoldOutShop(browser, 'product.html?id=' + FIRST)
    page = shop.page
    expect(page.locator('#add-form input[name=size]:checked')).to_have_value('42')
    expect(page.locator('#variant-stock')).to_have_text('Còn 0 sản phẩm')
    expect(page.locator('#add-form input[name=qty]')).to_be_disabled()
    for button in page.locator('#add-form button[name=intent]').all():
        expect(button).to_be_disabled()
    shop.done()


class UnavailableShop(Shop):
    def snapshot(self, wishlist=None):
        data = super().snapshot(wishlist)
        # FIRST không nằm trong danh mục nhưng vẫn có trong wishlist của khách.
        data['products'] = [p for p in data['products'] if p['id'] != FIRST]
        data['wishlistItems'] = [{'id': i, 'name': 'Giày đã ẩn' if i == FIRST else 'Runner 2'} for i in data['wishlist']]
        return data

    def serve(self, route):
        url = urlsplit(route.request.url)
        if url.netloc == 'sportzone.test' and url.path == '/api/index.php' and parse_qs(url.query).get('action') == ['wishlist']:
            data = route.request.post_data_json
            if data.get('product') == FIRST:
                assert data.get('removeOnly') is True
                self.calls.append(FIRST)
                self.wishlist = [p for p in self.wishlist if p != FIRST]
                return route.fulfill(json={'ok': True, 'data': self.snapshot()})
        return super().serve(route)


def unavailable_wishlist(browser):
    shop = UnavailableShop(browser, 'wishlist.html', wishlist=[FIRST, SECOND])
    page = shop.page
    unavailable = page.locator('#wishlist-items [data-wish-unavailable]')
    expect(unavailable).to_have_count(1)
    expect(unavailable).to_contain_text('Giày đã ẩn')
    expect(unavailable.locator('a')).to_have_count(0)
    expect(unavailable.get_by_role('button', name='Bỏ khỏi yêu thích')).to_be_enabled()
    unavailable.get_by_role('button', name='Bỏ khỏi yêu thích').click()
    expect(unavailable).to_have_count(0)
    expect(page.locator('#wishlist-items .product')).to_have_count(1)
    expect(shop.heart(SECOND)).to_be_focused()
    shop.heart(SECOND).click()
    expect(page.locator('#wishlist-items .empty')).to_be_visible()
    assert shop.calls == ['state', FIRST, SECOND]
    shop.done()


class FilledCart(Shop):
    def snapshot(self, wishlist=None):
        data = super().snapshot(wishlist)
        p = data['products'][0]
        data['cart'] = [{'variantId': p['variants'][0]['variantId'], 'productId': p['productId'],
                         'id': FIRST, 'name': p['name'], 'size': '42', 'qty': 3, 'price': 300000,
                         'stock': 5, 'active': True, 'canBuy': True, 'image': p['image']}]
        data['totals'] = {'sub': 900000, 'discount': 0, 'shipping': 30000, 'total': 930000}
        return data


def small_viewports(browser):
    for url in ('index.html', 'products.html', 'product.html?id=' + FIRST, 'cart.html', 'login.html', 'wishlist.html'):
        shop = Shop(browser, url, wishlist=[FIRST])
        page = shop.page
        for width in (320, 360, 390, 1366):
            page.set_viewport_size({'width': width, 'height': 820})
            assert page.evaluate('document.documentElement.scrollWidth') <= width, (url, width)
        if url == 'products.html':
            page.set_viewport_size({'width': 320, 'height': 820})
            menu = page.get_by_role('button', name='Mở menu')
            box = menu.bounding_box()
            assert box['x'] >= 0 and box['x'] + box['width'] <= 320
            menu.click()
            expect(page.locator('#nav')).to_be_visible()
            menu.click()
            expect(page.locator('#nav')).to_be_hidden()
            filters = page.get_by_role('button', name='Bộ lọc sản phẩm')
            expect(page.locator('#filter-q')).to_be_hidden()
            filters.press('Enter')
            expect(filters).to_have_attribute('aria-expanded', 'true')
            page.locator('#filter-q').fill('Runner 2')
            expect(page.locator('#result-count')).to_have_text('1 sản phẩm')
            filters.press('Enter')
            expect(page.locator('#filter-q')).to_be_hidden()
            expect(page.locator('#result-count')).to_have_text('1 sản phẩm')
            launch = page.get_by_role('button', name='Mở trợ lý SportZone')
            assert launch.bounding_box()['width'] <= 48
            launch.click()
            expect(page.locator('.sz-chat-panel')).to_be_visible()
            page.get_by_role('button', name='Đóng chat').click()
            expect(page.locator('.sz-chat-panel')).to_be_hidden()
        shop.done()
    shop = FilledCart(browser, 'cart.html')
    for width in (320, 360, 390):
        shop.page.set_viewport_size({'width': width, 'height': 820})
        assert shop.page.evaluate('document.documentElement.scrollWidth') <= width
    expect(shop.page.locator('.cart-row')).to_have_count(1)
    shop.done()


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        for case in (offer_defaults, unavailable_wishlist, small_viewports):
            case(browser)
            print('PASS:', case.__name__, flush=True)
        browser.close()
