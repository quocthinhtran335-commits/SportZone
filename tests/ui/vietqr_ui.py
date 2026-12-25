"""Offline browser test: mock order APIs and QR for manual/automatic payment.

Serve the repo with `python -m http.server 8787 --bind 127.0.0.1`.
Requires playwright, pillow, zxing-cpp>=2.3 and Chromium (Playwright default
or SPORTZONE_TEST_CHROMIUM pointing to an installed binary).
"""
import json
import os
import tempfile
import time
from datetime import datetime, timedelta, timezone
from io import BytesIO
from pathlib import Path
from urllib.parse import urlencode

import zxingcpp
from PIL import Image
from playwright.sync_api import expect, sync_playwright

BASE = 'http://127.0.0.1:8787'
ORDER = 'SZ-TEST-1'
BANK = 'SportZone Test Bank'
ACCOUNT = 'TESTACCT0001'
NAME = 'SPORTZONE TEST ACCOUNT'
AMOUNT = 125000
NOTE = 'SZTEST1'
QR_URL = 'https://qr.sportzone.test/mock.png?' + urlencode({'amount': AMOUNT, 'addInfo': NOTE, 'accountName': NAME})
# Intentionally NOT a payment payload: it cannot transfer money.
QR_CONTENT = f'SPORTZONE TEST ONLY | {BANK} | {ACCOUNT} | {AMOUNT} | {NOTE}'
qr = zxingcpp.create_barcode(QR_CONTENT, zxingcpp.BarcodeFormat.QRCode)
png = BytesIO()
Image.fromarray(zxingcpp.write_barcode_to_image(qr, scale=6)).save(png, format='PNG')

state = {
    'csrf': 'test',
    'user': {'id': 1, 'name': 'Test Customer', 'phone': '0000000000', 'address': 'Test Street', 'email': 'test@example.test', 'role': 'CUSTOMER'},
    'products': [], 'cart': [{'variantId': 1, 'qty': 1}], 'coupon': '', 'cartFingerprint': 'test-cart-fingerprint',
    'totals': {'sub': AMOUNT, 'discount': 0, 'shipping': 0, 'total': AMOUNT},
    'orders': [], 'adminOrders': [], 'contacts': [], 'reviews': [], 'warning': '', 'bank': {'enabled': False},
    'vietqr': {'enabled': True, 'automatic': False, 'bankName': BANK},
}
payment = {
    'id': ORDER, 'amount': AMOUNT, 'status': 'PENDING', 'orderStatus': 'PENDING', 'provider': 'VIETQR', 'automatic': False,
    'transactionId': None, 'bankName': BANK, 'accountNo': ACCOUNT, 'accountName': NAME, 'description': NOTE,
    'imageUrl': QR_URL, 'qrPayload': None, 'checkoutUrl': None, 'expired': False, 'expiresAt': None,
}

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.getenv('SPORTZONE_TEST_CHROMIUM'), headless=True)
    context = browser.new_context(viewport={'width': 1440, 'height': 1100},
                                  permissions=['clipboard-read', 'clipboard-write'], service_workers='block')
    page = context.new_page()
    errors, submits, qr_requests = [], [], []
    page.on('pageerror', lambda e: errors.append(str(e)))

    def dispatch(route):
        url = route.request.url
        if url == QR_URL:
            qr_requests.append(url)
            route.fulfill(status=200, content_type='image/png', body=png.getvalue())
        elif url.startswith(BASE + '/api/index.php?'):
            action = url.split('action=')[-1]
            if action == 'state':
                data = state
            elif action in ('qr_payment', 'qr_prepare'):
                data = {**payment, 'serverTime': datetime.now(timezone.utc).isoformat()}
            elif action == 'checkout':
                submits.append(route.request.post_data_json)
                data = {'id': ORDER, 'payment': 'VIETQR'}
            else:
                raise AssertionError('Unexpected API: ' + action)
            route.fulfill(status=200, content_type='application/json', body=json.dumps({'ok': True, 'data': data}))
        elif url.startswith(BASE + '/'):
            route.continue_()
        else:
            route.abort()

    context.route('**/*', dispatch)
    page.goto(BASE+'/user/checkout.html',wait_until='networkidle')
    expect(page.locator('input[value="vnpay"]')).to_have_count(0)
    page.locator('input[value="vietqr"]').check()
    expect(page.locator('#checkout-submit-label')).to_have_text('Đặt hàng & xem mã VietQR')
    expect(page.locator('#payment-hint')).to_contain_text('Cửa hàng kiểm tra tiền về')
    page.locator('#checkout-form input[type="checkbox"]').check()
    page.locator('#checkout-form button:not([type])').click()
    page.wait_for_url('**/payment.html?order=SZ-TEST-1')
    expect(page.locator('#vietqr-image')).to_be_visible()
    page.wait_for_function('document.querySelector("#vietqr-image").naturalWidth>0')
    assert submits[0]['payment']=='vietqr' and submits[0]['expectedTotal']==AMOUNT and submits[0]['expectedCartFingerprint']=='test-cart-fingerprint'
    expect(page.locator('.qr-waiting')).to_have_text('Chờ cửa hàng xác nhận tiền về')
    images=Path(tempfile.mkdtemp(prefix='sportzone-vietqr-ui-'))
    page.locator('#vietqr-image').screenshot(path=str(images/'qr.png'))
    decoded=zxingcpp.read_barcode(Image.open(images/'qr.png'))
    assert qr_requests and decoded and decoded.text == QR_CONTENT, 'Mock VietQR image missing or wrong'
    print('PASS: synthetic manual QR rendered and decoded without an image service')
    page.screenshot(path=str(images/'payment-desktop.png'),full_page=True)
    page.get_by_role('button',name='Sao chép số tài khoản',exact=True).click()
    assert page.evaluate('navigator.clipboard.readText()') == ACCOUNT
    page.locator('[data-qr-refresh]').click()
    expect(page.locator('#payment-heading')).to_have_text('Quét mã để thanh toán')
    expect(page.locator('#qr-feedback')).to_contain_text('Cửa hàng chưa xác nhận')
    for width in [390,320]:
        page.set_viewport_size({'width':width,'height':844})
        page.evaluate('window.scrollTo(0,0)')
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth'),f'Overflow at {width}'
        if width==390:page.screenshot(path=str(images/'payment-mobile.png'),full_page=True)
    page.goto(BASE+'/user/checkout.html',wait_until='networkidle')
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth'),'Checkout overflow'
    # Auto mode renders the exact signed PayOS QR payload locally, without image services.
    manual_image_count = len(qr_requests)
    state['vietqr']['automatic']=True
    payment.update(provider='PAYOS',automatic=True,imageUrl=None,qrPayload=QR_CONTENT,expiresAt=(datetime.now(timezone.utc)+timedelta(minutes=15)).isoformat())
    page.goto(BASE+'/user/payment.html?order=SZ-TEST-1&status=PAID&code=00',wait_until='networkidle')
    expect(page.locator('#payment-heading')).to_have_text('Quét mã để thanh toán')
    page.locator('.sz-chat').evaluate('(e)=>e.style.display="none"')
    page.locator('#vietqr-image').screenshot(path=str(images/'payos-qr.png'))
    assert zxingcpp.read_barcode(Image.open(images/'payos-qr.png')).text == QR_CONTENT
    page.locator('#vietqr-image').evaluate('(e)=>e.dataset.identity="unchanged"')
    page.wait_for_timeout(2200)
    expect(page.locator('#vietqr-image')).to_have_attribute('data-identity','unchanged')
    payment.update(status='SUCCESS',transactionId='payos:TESTREF',qrPayload=None)
    start=time.monotonic()
    expect(page.locator('#payment-heading')).to_have_text('Thanh toán thành công',timeout=3000)
    assert time.monotonic()-start<3
    expect(page.locator('#vietqr-image')).to_have_count(0)
    # Closed / expired / no order states never offer another transfer.
    payment.update(status='PENDING',orderStatus='CANCELLED')
    page.reload(wait_until='networkidle')
    expect(page.locator('#payment-heading')).to_have_text('Đơn hàng đã đóng')
    expect(page.locator('.qr-bank-info')).to_have_count(0)
    payment.update(orderStatus='PENDING',expired=True)
    page.reload(wait_until='networkidle')
    expect(page.locator('#payment-heading')).to_have_text('Phiên thanh toán đã hết hạn')
    page.goto(BASE+'/user/payment.html',wait_until='networkidle')
    expect(page.locator('#payment-heading')).to_have_text('Chọn đơn hàng để xem QR')
    state['user']=None
    page.goto(BASE+'/user/payment.html?order=SZ-TEST-1',wait_until='networkidle')
    expect(page.get_by_role('link',name='Đăng nhập',exact=True)).to_be_visible()
    assert len(qr_requests) == manual_image_count, 'PayOS called the manual QR endpoint'
    assert not errors,errors
    print('PASS: checkout, manual confirmation messaging, copy, mobile, exact PayOS QR rendering, no fake success from URL, 2-second automatic update, paid/closed/expired/login states')
    print('Screenshots:',images)
    browser.close()
