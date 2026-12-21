"""Run with python tests/ui/wishlist_ui.py (Playwright + Chromium).
The browser loads real SportZone pages from disk and only synthetic API data.
Set CHROMIUM_PATH to use an existing Chromium binary.
"""
import os
from copy import deepcopy
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
FIRST, SECOND = 'runner-1', 'runner-2'
USER = {'id': 1, 'name': 'Khách kiểm thử', 'role': 'CUSTOMER'}
PRESSED = ['Thêm vào yêu thích', 'Bỏ khỏi yêu thích']


def product(n, *, price=300000, brand='Test Brand', cat='running-shoes'):
    variants = [
        {'variantId': 10*n + 1, 'size': '42', 'price': price, 'originalPrice': price, 'stock': 5},
        {'variantId': 10*n + 2, 'size': '43', 'price': price + 200000, 'originalPrice': price + 250000, 'stock': 2},
        {'variantId': 10*n + 3, 'size': '44', 'price': price + 250000, 'originalPrice': price + 250000, 'stock': 0},
    ]
    return {
        'id': f'runner-{n}', 'productId': n, 'name': f'Runner {n}', 'brand': brand, 'cat': cat,
        'description': 'Giày thể thao', 'stock': 7, 'price': price, 'originalPrice': price,
        'variants': variants, 'sizes': [v['size'] for v in variants], 'image': 'assets/icons/product-placeholder.svg',
    }


class Shop:
    def __init__(self, browser, url, wishlist=(), user=USER):
        self.page = browser.new_page(viewport={'width': 1100, 'height': 500})
        self.errors, self.calls = [], []
        self.page.on('pageerror', lambda error: self.errors.append(str(error)))
        self.products = [
            product(1), product(2, price=400000), *[product(n, price=300000+n*10000) for n in range(3, 14)],
            product(14, price=1200000), product(15, brand='Other Brand'), product(16, cat='football-shoes'),
        ]
        self.wishlist = list(wishlist)
        self.user = user
        self.held, self.delayed = set(), {}
        self.rejected = set()
        self.page.route('**/*', self.serve)
        self.page.add_init_script('window.WebSocket = undefined')
        self.page.goto(BASE + '/user/' + url, wait_until='domcontentloaded')
        expect(self.page.locator('#main')).to_be_visible()
        self.page.evaluate("document.documentElement.style.scrollBehavior = 'auto'")

    def snapshot(self, wishlist=None):
        return {
            'csrf': 'synthetic-csrf', 'user': self.user, 'products': deepcopy(self.products),
            'categories': [{'slug': 'running-shoes', 'name': 'Giày chạy bộ'}, {'slug': 'football-shoes', 'name': 'Giày bóng đá'}],
            'wishlist': list(self.wishlist if wishlist is None else wishlist),
            'cart': [], 'totals': {'sub': 0, 'discount': 0, 'shipping': 0, 'total': 0},
        }

    def toggle(self, route, product_id, wishlist=None):
        if product_id in self.wishlist:
            self.wishlist.remove(product_id)
        else:
            self.wishlist.insert(0, product_id)
        route.fulfill(json={'ok': True, 'data': self.snapshot(wishlist)})

    def serve(self, route):
        url = urlsplit(route.request.url)
        if url.netloc != 'sportzone.test':
            return route.abort()
        if url.path == '/api/index.php':
            action = parse_qs(url.query)['action'][0]
            if action == 'state':
                self.calls.append('state')
                return route.fulfill(json={'ok': True, 'data': self.snapshot()})
            assert action == 'wishlist', action
            assert route.request.headers['x-csrf-token'] == 'synthetic-csrf'
            product_id = route.request.post_data_json['product']
            self.calls.append(product_id)
            if product_id in self.rejected:
                return route.fulfill(status=422, json={'ok': False, 'error': 'Không thể lưu sản phẩm thử.'})
            if product_id in self.held:
                self.delayed[product_id] = route
                return
            return self.toggle(route, product_id)
        path = (ROOT / url.path.lstrip('/')).resolve()
        if not path.is_relative_to(ROOT) or not path.is_file():
            return route.abort()
        if path.suffix in ('.js', '.mjs'):
            return route.fulfill(path=path, content_type='text/javascript')
        return route.fulfill(path=path)

    def heart(self, product_id=FIRST):
        return self.page.locator(f'button[data-action=wishlist][data-product={product_id}]')

    def scroll(self):
        return self.page.evaluate('window.scrollY')

    def done(self):
        assert not self.errors, self.errors
        self.page.close()


def check_heart(heart, on, *, detail=False):
    expect(heart).to_have_attribute('aria-pressed', str(on).lower())
    expect(heart).to_have_attribute('aria-label', PRESSED[on])
    assert heart.evaluate("e => e.classList.contains('on')") is on
    expect(heart).to_have_text(('♥ Đã yêu thích' if on else '♥ Yêu thích') if detail else '♥')
    expect(heart).to_be_enabled()


def click_at_current_scroll(page, locator):
    # A locator click may automatically scroll again while the hover transition runs.
    box = locator.bounding_box()
    x, y = box['x'] + box['width'] / 2, box['y'] + box['height'] / 2
    assert 0 < y < page.viewport_size['height']
    page.mouse.click(x, y)


def detail(browser):
    shop = Shop(browser, 'product.html?id=' + FIRST)
    page = shop.page
    size = page.locator('#add-form input[name=size]:checked')
    qty = page.locator('#add-form [name=qty]')
    price, stock = page.locator('#variant-price'), page.locator('#variant-stock')
    heart = shop.heart()
    purchase = page.locator('#add-form button[name=intent]')
    page.locator('input[value="43"]').check()
    qty.fill('2')
    heart.evaluate("e => e.scrollIntoView({block:'center', behavior:'instant'})")
    scroll = shop.scroll()
    assert scroll > 0
    page.evaluate("window.formBefore = document.querySelector('#add-form')")
    variant_price = price.inner_text()
    assert variant_price.startswith('500.000') and '550.000' in variant_price
    for on in (True, False):
        click_at_current_scroll(page, heart)
        check_heart(heart, on, detail=True)
        expect(size).to_have_value('43')
        expect(qty).to_have_value('2')
        expect(price).to_have_text(variant_price)
        expect(stock).to_have_text('Còn 2 sản phẩm')
        assert page.evaluate("document.querySelector('#add-form') === window.formBefore")
        assert shop.scroll() == scroll, (scroll, shop.scroll())
        for button in purchase.all():
            expect(button).to_be_enabled()

    page.locator('input[value="44"]').check()
    for button in purchase.all():
        expect(button).to_be_disabled()
    heart.click()
    check_heart(heart, True, detail=True)
    expect(size).to_have_value('44')
    expect(qty).to_have_value('2')
    expect(stock).to_have_text('Còn 0 sản phẩm')
    for button in purchase.all():
        expect(button).to_be_disabled()
    assert shop.calls == ['state', FIRST, FIRST, FIRST]
    shop.done()


def inventory(browser, remove=False):
    shop = Shop(browser, 'product.html?id=' + FIRST)
    page = shop.page
    page.locator('input[value="43"]').check()
    page.locator('[name="qty"]').fill('2')
    if remove:
        shop.products[0]['variants'].pop(1)
        shop.products[0]['sizes'].remove('43')
    else:
        shop.products[0]['variants'][1]['stock'] = 0
    shop.heart().click()
    check_heart(shop.heart(), True, detail=True)
    expect(page.locator('#toast')).to_contain_text('Size đã chọn không còn hàng')
    expect(page.locator('input[name=size]:checked')).to_have_value('43')
    expect(page.locator('[name=qty]')).to_have_value('2')
    for button in page.locator('#add-form button[name=intent]').all():
        expect(button).to_be_disabled()
    shop.done()


def catalogue(browser):
    shop = Shop(browser, 'products.html')
    page = shop.page
    filters = {'q': 'runner', 'cat': 'running-shoes', 'brand': 'Test Brand', 'price': 'under-1m', 'sort': 'high'}
    page.locator('#filter-q').fill(filters['q'])
    for control, value in list(filters.items())[1:]:
        page.locator('#filter-' + control).select_option(value)
    hero = shop.heart('runner-6')
    hero.evaluate("e => e.scrollIntoView({block:'center', behavior:'instant'})")
    scroll = shop.scroll()
    assert scroll > 0
    ids = page.locator('#results .wish').evaluate_all('(buttons) => buttons.map(b => b.dataset.product)')
    assert ids[0] == 'runner-13' and len(ids) == 13 and set(ids) == {f'runner-{n}' for n in range(1, 14)}
    page.evaluate("window.resultsBefore = document.querySelector('#results'); window.cardsBefore = Array.from(resultsBefore.children)")
    click_at_current_scroll(page, hero)
    check_heart(hero, True)
    for control, value in filters.items():
        expect(page.locator('#filter-' + control)).to_have_value(value)
    expect(page.locator('#result-count')).to_have_text('13 sản phẩm')
    assert ids == page.locator('#results .wish').evaluate_all('(buttons) => buttons.map(b => b.dataset.product)')
    assert page.evaluate("window.resultsBefore === document.querySelector('#results') && cardsBefore.every((card, i) => card === resultsBefore.children[i])")
    assert shop.scroll() == scroll, (scroll, shop.scroll())
    shop.done()


def wishlist(browser):
    shop = Shop(browser, 'wishlist.html', wishlist=[FIRST, SECOND])
    page = shop.page
    page.evaluate("window.otherHeart = document.querySelector('[data-product=runner-2]')")
    check_heart(shop.heart(FIRST), True)
    check_heart(shop.heart(SECOND), True)
    shop.heart(FIRST).click()
    expect(shop.heart(FIRST)).to_have_count(0)
    assert shop.heart(SECOND).evaluate('e => e === window.otherHeart')
    expect(page.locator('#wishlist-items .product')).to_have_count(1)
    shop.heart(SECOND).press('Enter')
    expect(page.locator('#wishlist-items .empty h2')).to_have_text('Chưa có sản phẩm yêu thích')
    expect(page.locator('#wishlist-items .empty a')).to_be_focused()
    expect(page.locator('#wishlist-items .product')).to_have_count(0)
    shop.done()


def rejected(browser):
    shop = Shop(browser, 'product.html?id=' + FIRST, wishlist=[FIRST])
    shop.rejected.add(FIRST)
    shop.heart().click()
    expect(shop.page.locator('#toast')).to_contain_text('Không thể lưu sản phẩm thử')
    check_heart(shop.heart(), True, detail=True)
    assert shop.calls == ['state', FIRST]
    shop.done()


def anonymous(browser):
    shop = Shop(browser, 'product.html?id=' + FIRST, user=None)
    shop.heart().click()
    shop.page.wait_for_url('**/login.html?next=product.html%3Fid%3Drunner-1')
    assert FIRST not in shop.calls
    shop.done()


def overlapping(browser):
    shop = Shop(browser, 'products.html')
    page = shop.page
    shop.held.update([FIRST, SECOND])
    first, second = shop.heart(), shop.heart(SECOND)
    first.click()
    expect(first).to_be_disabled()
    expect(second).to_be_enabled()
    # A filter render won't unlock pending hearts. Simulate a second visible heart for the same product.
    page.locator('#filter-q').fill('runner')
    expect(first).to_be_disabled()
    page.evaluate("""() => {
        const original = document.querySelector('button[data-product=runner-1]');
        const copy = original.cloneNode(true);
        original.after(copy);
    }""")
    expect(first).to_have_count(2)
    first.last.dispatch_event('click')
    second.click()
    expect(second).to_be_disabled()
    assert shop.calls == ['state', FIRST, SECOND]

    # The newer request finishes first. The stale response later omits the newer mutation.
    shop.toggle(shop.delayed.pop(SECOND), SECOND)
    check_heart(second, True)
    for button in first.all():
        expect(button).to_be_disabled()
        expect(button).to_have_attribute('aria-pressed', 'false')
    shop.toggle(shop.delayed.pop(FIRST), FIRST, wishlist=[FIRST])
    check_heart(first.first, True)
    check_heart(first.last, True)
    check_heart(second, True)
    assert shop.calls == ['state', FIRST, SECOND, 'state']
    shop.done()


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        for case in (detail, inventory, lambda b: inventory(b, remove=True), catalogue, wishlist, rejected, anonymous, overlapping):
            case(browser)
            print('PASS:', case.__name__)
        browser.close()
