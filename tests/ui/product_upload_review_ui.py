"""Offline product-dialog upload/save race regression (no services or actual uploads).
Run: CHROMIUM_PATH=/path/to/chromium python tests/ui/product_upload_review_ui.py
"""
import os
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

ROOT = Path(os.getenv('SPORTZONE_FIXTURE_ROOT', Path(__file__).resolve().parents[2]))
BASE = 'https://sportzone.test'
TRANSPORT = """
const actualFetch = window.fetch;
window.jobs = [];
window.fetch = (url, opts) => {
  const action = new URL(url, location.href).searchParams.get('action');
  if (!['image_upload', 'product_save'].includes(action)) return actualFetch(url, opts);
  const payload = action === 'image_upload' ? opts.body.get('file').name : JSON.parse(opts.body);
  return new Promise(resolve => jobs.push({action, payload, resolve}));
};
"""


def serve(route):
    url = urlsplit(route.request.url)
    if url.netloc != 'sportzone.test':
        return route.abort()
    if url.path == '/api/admin.php':
        action = parse_qs(url.query)['action'][0]
        data = {
            'me': {'csrf': 'fixture', 'isAdmin': True, 'user': {'id': 9, 'name': 'Fixture', 'role': 'ADMIN'}},
            'badges': {}, 'meta': {'categories': [{'id': 1, 'name': 'Local', 'slug': 'local', 'isActive': True}], 'brands': []},
            'products': {'rows': [], 'page': 1, 'pages': 1, 'total': 0},
        }
        assert action in data, action
        return route.fulfill(json={'ok': True, 'data': data[action]})
    path = (ROOT / url.path.lstrip('/')).resolve()
    if not path.is_relative_to(ROOT.resolve()) or not path.is_file():
        return route.abort()
    return route.fulfill(path=path, **({'content_type': 'text/javascript'} if path.suffix == '.js' else {}))


def open_new(p):
    p.locator('[data-act=new]').click()
    form = p.locator('#dlg form')
    expect(form).to_be_visible()
    form.locator('[name=name]').fill('Fixture')
    form.locator('[data-f=sku]').fill('TEST-SKU')
    form.locator('[data-f=price]').fill('100000')
    return form


def files(form, *names):
    form.locator('#ifile').set_input_files([
        {'name': name, 'mimeType': 'image/png', 'buffer': b'synthetic content'} for name in names])


def wait_job(p, action):
    p.wait_for_function('action => jobs.some(j => j.action === action)', arg=action)
    return p.evaluate('action => jobs.find(j => j.action === action).payload', action)


def resolve(p, action, data=None, error=False):
    wait_job(p, action)
    p.evaluate("""async ([action, data, error]) => {
      const index = jobs.findIndex(j => j.action === action);
      jobs.splice(index, 1)[0].resolve(new Response(JSON.stringify(error ? {ok: false, error: 'Fixture upload failed'} : {ok: true, data}), {status: error ? 500 : 200}));
      await new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done)));
    }""", [action, data or {}, error])


def run(browser):
    p = browser.new_page()
    errors = []
    p.on('pageerror', lambda e: errors.append(str(e)))
    p.route('**/*', serve)
    p.add_init_script(TRANSPORT)
    p.goto(BASE + '/admin/admin.html#/products', wait_until='domcontentloaded')
    p.set_default_timeout(5000)
    form = open_new(p)
    save = form.locator('[data-submit]')
    files(form, 'one.png', 'two.png')
    assert wait_job(p, 'image_upload') == 'one.png'
    expect(save).to_be_disabled()
    expect(form.locator('#iup')).to_be_disabled()
    # An Enter/programmatic submit must not send an incomplete payload or unlock the button.
    form.evaluate("f => f.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true}))")
    assert p.evaluate("jobs.every(j => j.action !== 'product_save')")
    expect(save).to_be_disabled()
    resolve(p, 'image_upload', {'url': 'images/local-one.png'})
    assert wait_job(p, 'image_upload') == 'two.png'
    expect(save).to_be_disabled()
    resolve(p, 'image_upload', error=True)
    expect(save).to_be_enabled()
    expect(form.locator('#image-upload-status')).to_contain_text('two.png')
    expect(form.locator('#imgs input[data-f=url]')).to_have_value('images/local-one.png')
    # Retry failed image, without losing the successful one.
    files(form, 'two.png')
    resolve(p, 'image_upload', {'url': 'images/local-two.png'})
    expect(save).to_be_enabled()
    save.click()
    payload = wait_job(p, 'product_save')
    assert [im['url'] for im in payload['images']] == ['images/local-one.png', 'images/local-two.png']
    expect(form.locator('#iup')).to_be_disabled()
    expect(form.locator('#ifile')).to_be_disabled()
    resolve(p, 'product_save', error=True)
    expect(save).to_be_enabled()
    expect(form.locator('#iup')).to_be_enabled()
    expect(form.locator('#imgs input[data-f=url]')).to_have_count(2)
    save.click()
    assert wait_job(p, 'product_save') == payload
    resolve(p, 'product_save')
    expect(p.locator('#dlg')).to_be_hidden()
    print('PASS: delayed/failed multiupload, submit guard, retry, payload and save ownership')

    form = open_new(p)
    for n in range(11):
        form.locator('#iurl').fill(f'images/existing-{n}.png')
        form.locator('#iadd').click()
    files(form, 'too-many-one.png', 'too-many-two.png')
    expect(form.locator('#image-upload-status')).to_contain_text('Tối đa 12 ảnh')
    assert not p.evaluate('jobs.length')
    expect(form.locator('#imgs input[data-f=url]')).to_have_count(11)
    form.locator('header [data-close]').click()
    print('PASS: capacity is checked before any upload request')

    form = open_new(p)
    files(form, 'stale-one.png', 'stale-two.png')
    wait_job(p, 'image_upload')
    form.locator('header [data-close]').click()
    other = open_new(p)
    resolve(p, 'image_upload', {'url': 'images/stale.png'})
    expect(other.locator('#imgs input[data-f=url]')).to_have_count(0)
    expect(other.locator('[data-submit]')).to_be_enabled()
    assert not p.evaluate('jobs.length'), 'stale batch still starts another upload'
    assert not errors, errors
    print('PASS: closed/replaced dialog ignores late upload and stops remaining files')
    p.close()


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        run(browser)
        browser.close()
