"""Mock order APIs, real VietQR image, browser flow and 2-second status polling.
Run PHP on 127.0.0.1:8787 first. Requires playwright, pillow and zxing-cpp.
No transfer or PayOS request is performed.
"""
import copy, json, tempfile, time
from datetime import datetime, timedelta, timezone
from pathlib import Path
from PIL import Image
import zxingcpp
from playwright.sync_api import sync_playwright, expect

BASE='http://127.0.0.1:8787'
state={'csrf':'test','user':{'id':1,'name':'Nguyễn Minh Anh','phone':'0901234567','address':'123 Nguyễn Trãi, Phường Bến Thành, TP.HCM','email':'test@example.test','role':'CUSTOMER'},
    'products':[],'cart':[{'variantId':1,'qty':1}],'coupon':'','cartFingerprint':'test-cart-fingerprint','totals':{'sub':125000,'discount':0,'shipping':0,'total':125000},'orders':[],'adminOrders':[],'contacts':[],'reviews':[],'warning':'','bank':{'enabled':False},'vietqr':{'enabled':True,'automatic':False,'bankName':'MB Bank'}}
payment={'id':'SZ-TEST-1','amount':125000,'status':'PENDING','orderStatus':'PENDING','provider':'VIETQR','automatic':False,'transactionId':None,'bankName':'MB Bank','accountNo':'0847706939','accountName':'TRAN QUOC THINH','description':'SZTEST1',
    'imageUrl':'https://img.vietqr.io/image/970422-0847706939-compact.png?amount=125000&addInfo=SZTEST1&accountName=TRAN%20QUOC%20THINH','qrPayload':None,'checkoutUrl':None,'expired':False,'expiresAt':None,'serverTime':datetime.now(timezone.utc).isoformat()}
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path='C:/Program Files/Google/Chrome/Application/chrome.exe',headless=True)
    context=browser.new_context(viewport={'width':1440,'height':1100},permissions=['clipboard-read','clipboard-write'])
    page=context.new_page(); errors=[]; submits=[]; requests=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    def api(route):
        action=route.request.url.split('action=')[-1];requests.append(action)
        if action=='state': data=state
        elif action in ['qr_payment','qr_prepare']:
            data={**payment,'serverTime':datetime.now(timezone.utc).isoformat()}
        elif action=='checkout':
            submits.append(route.request.post_data_json);data={'id':'SZ-TEST-1','payment':'VIETQR'}
        else: raise AssertionError('Unexpected API: '+action)
        route.fulfill(status=200,content_type='application/json',body=json.dumps({'ok':True,'data':data}))
    page.route('**/api/index.php?*',api)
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
    assert submits[0]['payment']=='vietqr' and submits[0]['expectedTotal']==125000 and submits[0]['expectedCartFingerprint']=='test-cart-fingerprint'
    expect(page.locator('.qr-waiting')).to_have_text('Chờ cửa hàng xác nhận tiền về')
    images=Path(tempfile.mkdtemp(prefix='sportzone-vietqr-ui-'))
    page.locator('#vietqr-image').screenshot(path=str(images/'qr.png'))
    decoded=zxingcpp.read_barcode(Image.open(images/'qr.png'))
    assert decoded and all(s in decoded.text for s in ['970422','0847706939','125000','SZTEST1']), 'Generated VietQR payload does not match this order'
    print('PASS: actual VietQR decoded: correct MB bank, account, amount, and order note')
    page.screenshot(path=str(images/'payment-desktop.png'),full_page=True)
    page.get_by_role('button',name='Sao chép số tài khoản',exact=True).click()
    assert page.evaluate('navigator.clipboard.readText()')=='0847706939'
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
    state['vietqr']['automatic']=True
    payment.update(provider='PAYOS',automatic=True,imageUrl=None,qrPayload=decoded.text,expiresAt=(datetime.now(timezone.utc)+timedelta(minutes=15)).isoformat())
    page.goto(BASE+'/user/payment.html?order=SZ-TEST-1&status=PAID&code=00',wait_until='networkidle')
    expect(page.locator('#payment-heading')).to_have_text('Quét mã để thanh toán')
    page.locator('.sz-chat').evaluate('(e)=>e.style.display="none"')
    page.locator('#vietqr-image').screenshot(path=str(images/'payos-qr.png'))
    assert zxingcpp.read_barcode(Image.open(images/'payos-qr.png')).text==decoded.text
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
    assert not errors,errors
    print('PASS: checkout, manual confirmation messaging, copy, mobile, exact PayOS QR rendering, no fake success from URL, 2-second automatic update, paid/closed/expired/login states')
    print('Screenshots:',images)
    browser.close()
