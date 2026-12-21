"""Actual local PHP + MariaDB + Chromium; synthetic admin/customer/guest sessions.
Run via disposable DB, e.g. run-db-tests.sh tests/ui/variant_identity_ui.py;
set CHROMIUM_PATH if needed. The --restore flag is accepted from that helper.
"""
import os
import re
import secrets
import socket
import subprocess
import tempfile
import time
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


ROOT = Path(__file__).resolve().parents[2]
BUYER = 'variant-ui-customer@example.test'
ADMIN = 'variant-ui-admin@example.test'
PASSWORD = 'local-variant-ui-fixture-only'
URL = '/user/product.html?id=variant-ui-test'
OLD = {'id': 9810, 'sku': 'VUI-42', 'size': '42', 'color': 'DEFAULT', 'price': 400000}


def sql(source, db=None):
    args = ['mariadb', '--no-defaults', '--host=127.0.0.1', '--user=root',
            '--port=' + os.environ['DB_PORT'], '--default-character-set=utf8mb4']
    subprocess.run(args + ([db] if db else []), input=source.encode(), check=True)


def login(context, base, email):
    csrf = context.request.get(base + '/api/index.php?action=state').json()['data']['csrf']
    response = context.request.post(base + '/api/index.php?action=login',
                                    data={'email': email, 'password': PASSWORD},
                                    headers={'X-CSRF-Token': csrf})
    assert response.status == 200, response.text()
    return response.json()['data']['csrf']


def main():
    assert os.environ.get('DB_HOST') == '127.0.0.1' and os.environ.get('DB_USER') == 'root'
    assert 1024 < int(os.environ['DB_PORT']) <= 65535 and int(os.environ['DB_PORT']) != 3306
    db = 'sportzone_variant_ui_' + secrets.token_hex(6)
    sql(f'CREATE DATABASE {db} CHARACTER SET utf8mb4')
    try:
        schema = (ROOT / 'database/01_install_new.sql').read_text(encoding='utf-8')
        sql(re.sub(r'^(?:CREATE DATABASE|USE) [^\n]*\n', '', schema, flags=re.M), db)
        password_hash = subprocess.check_output(['php', '-r', 'echo password_hash($argv[1], PASSWORD_DEFAULT);',
                                                 PASSWORD], text=True)
        assert re.fullmatch(r'[A-Za-z0-9.$/]+', password_hash)
        sql(f"""
            INSERT INTO Users (user_id,email,password_hash,full_name,role,status,email_verified_at) VALUES
              (9810,'{BUYER}','{password_hash}','Khách thử','CUSTOMER','ACTIVE',UTC_TIMESTAMP()),
              (9811,'{ADMIN}','{password_hash}','Admin thử','ADMIN','ACTIVE',UTC_TIMESTAMP());
            INSERT INTO Categories (category_id,name,slug) VALUES (9810,'Giày thử','variant-ui-cat');
            INSERT INTO Products (product_id,category_id,name,slug) VALUES
              (9810,9810,'Giày thử A','variant-ui-test');
            INSERT INTO Product_Variants (variant_id,product_id,sku,size,color,price,stock_quantity) VALUES
              (9810,9810,'VUI-42','42','DEFAULT',400000,8);
        """, db)
        with tempfile.TemporaryDirectory(prefix='sportzone-variant-ui-') as tmp:
            with socket.socket() as reservation:
                reservation.bind(('127.0.0.1', 0))
                addr = f'127.0.0.1:{reservation.getsockname()[1]}'
            env = dict(os.environ, APP_ENV='local', DB_NAME=db, VNPAY_ENABLED='false',
                       MAIL_DRIVER='log', SPORTZONE_REALTIME_TOKEN='')
            with open(Path(tmp) / 'server.log', 'w') as log:
                with subprocess.Popen(['php', '-d', 'session.save_path=' + tmp, '-S', addr, '-t', str(ROOT)],
                                      env=env, stdout=log, stderr=log) as proc:
                    try:
                        for _ in range(100):
                            try:
                                with socket.create_connection(('127.0.0.1', int(addr.split(':')[1])), timeout=.1):
                                    break
                            except OSError:
                                assert proc.poll() is None
                                time.sleep(.025)
                        else:
                            raise AssertionError('Local HTTP test server not ready')
                        browser_checks('http://' + addr)
                    finally:
                        proc.terminate()
    finally:
        sql(f'DROP DATABASE {db}')


def browser_checks(base):
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        admin = browser.new_context()
        csrf = login(admin, base, ADMIN)

        def save(variants, status=200):
            response = admin.request.post(base + '/api/admin.php?action=product_save', data={
                'id': 9810, 'name': 'Giày thử A', 'slug': 'variant-ui-test', 'categoryId': 9810,
                'targetGroup': 'UNISEX', 'status': 'ACTIVE', 'variants': variants,
            }, headers={'X-CSRF-Token': csrf})
            assert response.status == status, response.text()
            return response.json()

        shoppers = []
        for email in (None, BUYER):
            context = browser.new_context(service_workers='block')
            context.route('**/*', lambda route: route.continue_()
                          if route.request.url.startswith(base + '/') else route.abort())
            if email:
                login(context, base, email)
            page = context.new_page()
            page.add_init_script('window.WebSocket = undefined;')
            page.goto(base + URL)
            expect(page.locator('#add-form input[name="size"]:checked')).to_have_value('42')
            shoppers.append((context, page, 'customer' if email else 'guest'))

        for field, value in [('sku', 'VUI-CHANGED'), ('color', 'Xanh'), ('size', '44')]:
            result = save([{**OLD, field: value}], 409)
            assert result['code'] == 'VARIANT_IDENTITY_LOCKED', result
        for context, page, actor in shoppers:
            for button in ('add', 'buy'):
                with page.expect_response(lambda r: 'action=cart' in r.url) as response:
                    page.locator(f'#add-form button[value="{button}"]').click()
                assert response.value.status == 200, response.value.text()
                if button == 'buy':
                    page.wait_for_url('**/user/cart.html')
                rows = context.request.get(base + '/api/index.php?action=state').json()['data']['cart']
                assert [(r['rawSize'], r['qty']) for r in rows] == [('42', 1 if button == 'add' else 2)]
            page.goto(base + URL)
            expect(page.locator('#add-form input[name="size"]:checked')).to_have_value('42')
            print(f'PASS: {actor} both actions keep originally selected 42 after admin identity edits are rejected')

        save([{**OLD, 'isActive': False}, {'sku': 'VUI-44', 'size': '44', 'color': 'DEFAULT',
                                         'price': 400000, 'stock': 8}])
        for context, page, actor in shoppers:
            for button in ('add', 'buy'):
                with page.expect_response(lambda r: 'action=cart' in r.url) as response:
                    page.locator(f'#add-form button[value="{button}"]').click()
                assert response.value.status == 409, response.value.text()
                assert response.value.json()['code'] == 'CART_STOCK_CHANGED'
                expect(page.locator('#toast').filter(has_text='Sản phẩm không còn bán')).to_be_visible()
                assert page.url == base + URL, page.url
            state = context.request.get(base + '/api/index.php?action=state').json()['data']
            assert [(r['variantId'], r['rawSize'], r['qty'], r['active']) for r in state['cart']] == [(9810, '42', 2, False)]
            page.reload()
            expect(page.locator('#add-form input[name="size"]:checked')).to_have_value('44')
            with page.expect_response(lambda r: 'action=cart' in r.url) as response:
                page.locator('#add-form button[value="add"]').click()
            assert response.value.status == 200
            assert [r['rawSize'] for r in response.value.json()['data']['cart']] == ['42', '44']
            print(f'PASS: {actor} retired 42 rejects stale Add and Buy Now, preserves cart, and new 44 adds after reload')


if __name__ == '__main__':
    main()
