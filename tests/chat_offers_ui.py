"""R7–R8: real SportZone UI with synthetic, manually ordered API replies only."""
import os
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import sync_playwright, expect

ROOT = Path(__file__).resolve().parents[1]
BASE = 'https://sportzone.test'
OFFER = {'code': 'TEST12', 'benefit': 'Giảm 12,5%', 'terms': 'Tối đa 75.000đ', 'expiresAt': '2099-01-01T00:00:00Z'}
HISTORY = [{'id': '1', 'sender': 'USER', 'message': 'Tin giống nhau'},
           {'id': '2', 'sender': 'AI', 'message': 'Trả lời cũ'}]
POST = {'userMessageId': '3', 'replyMessageId': '4', 'reply': 'Trả lời mới'}


def page_for(browser, offers=()):
    page = browser.new_page(permissions=['clipboard-write', 'clipboard-read'])
    page.set_default_timeout(2500)
    page.add_init_script('window.WebSocket = undefined')
    held = []
    def serve(route):
        url = urlsplit(route.request.url)
        if url.netloc != 'sportzone.test':
            return route.abort()
        if url.path == '/api/index.php':
            return route.fulfill(json={'ok': True, 'data': {'csrf': 'fixture', 'products': [], 'cart': [],
                                   'categories': [], 'user': None, 'publicOffers': offers}})
        if url.path == '/api/chat.php':
            held.append(route)
            return
        path = (ROOT / url.path.lstrip('/')).resolve()
        if not path.is_relative_to(ROOT) or not path.is_file():
            return route.abort()
        return route.fulfill(path=path, content_type='text/javascript' if path.suffix in ('.js', '.mjs') else None)
    page.route('**/*', serve)
    page.goto(BASE + '/user/index.html', wait_until='domcontentloaded')
    expect(page.locator('#main')).to_be_visible()
    return page, held


def promo(browser):
    page, _ = page_for(browser, [OFFER])
    expect(page.locator('.topline')).to_contain_text('TEST12')
    expect(page.locator('.newsletter')).to_contain_text('12,5%')
    expect(page.locator('.newsletter')).to_contain_text('75.000đ')
    page.locator('[data-action=copy-code]').click()
    assert page.evaluate('navigator.clipboard.readText()') == 'TEST12'
    # A non-rendering mutation accepting new state must retire the stale offers too.
    page.evaluate("""async () => (await import('../assets/js/modules/api.js')).acceptState({
        ...window.stateData, publicOffers: []})""")
    expect(page.locator('.topline')).not_to_contain_text('TEST12')
    expect(page.locator('[data-action=copy-code]')).not_to_be_visible()
    page.close()
    page, _ = page_for(browser)
    expect(page.locator('body')).not_to_contain_text('SPORT10')
    expect(page.locator('[data-action=copy-code]')).not_to_be_visible()
    page.close()


def history(browser, first_post):
    page, held = page_for(browser)
    page.locator('.sz-chat-launch').click()
    page.locator('#sz-chat-input').fill('Tin giống nhau')
    page.locator('.sz-chat-form button').click()
    expect(page.locator('.pending')).to_be_visible()
    get = next(r for r in held if r.request.method == 'GET')
    post = next(r for r in held if r.request.method == 'POST')
    recent = [{'id': '3', 'sender': 'USER', 'message': 'Tin giống nhau'},
              {'id': '4', 'sender': 'AI', 'message': 'Trả lời mới'}]
    if first_post:
        post.fulfill(json={'ok': True, 'data': POST})
        expect(page.locator('.pending')).to_have_count(0)
        get.fulfill(json={'ok': True, 'data': {'messages': HISTORY}})
    else:
        get.fulfill(json={'ok': True, 'data': {'messages': HISTORY + recent + [recent[-1]]}})
        post.fulfill(json={'ok': True, 'data': POST})
    bubbles = page.locator('.sz-chat-bubble:not(:first-child)')
    expect(bubbles).to_have_text(['Tin giống nhau', 'Trả lời cũ', 'Tin giống nhau', 'Trả lời mới'])
    page.close()


def retry(browser):
    page, held = page_for(browser)
    launch = page.locator('.sz-chat-launch')
    launch.click()
    with page.expect_event('requestfailed'):
        held[0].abort()
    page.locator('.sz-chat-close').click()
    with page.expect_request('**/api/chat.php?history=1'):
        launch.click()
    held[1].fulfill(json={'ok': True, 'data': {'messages': HISTORY}})
    expect(page.locator('.sz-chat-bubble:not(:first-child)')).to_have_text(['Tin giống nhau', 'Trả lời cũ'])
    page.close()


if __name__ == '__main__':
    with sync_playwright() as p:
        chromium = p.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        failed = []
        for name, test in [('late history', lambda b: history(b, True)), ('overlap', lambda b: history(b, False)),
                           ('retry', retry), ('public offers', promo)]:
            try:
                test(chromium)
                print('PASS:', name)
            except Exception as error:
                print('FAIL:', name, str(error)[:430])
                failed.append(name)
        chromium.close()
        assert not failed, failed
