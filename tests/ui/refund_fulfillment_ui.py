"""Offline Chromium checks for refund provenance and fulfillment flags."""
import copy
import os
from pathlib import Path
from urllib.parse import parse_qs, urlsplit
from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
NOW = '2026-12-23T00:00:00Z'
BLOCKED = 'Đơn đã/đang hoàn đủ tiền đã thu. Cần quản trị viên đối soát trước khi xác nhận hoặc bàn giao.'

def order(code, status):
    return {'order_code': code, 'order_status': status, 'order_id': 7, 'created_at': NOW,
            'recipient_name': 'Khách thử', 'recipient_phone': '0900000000', 'shipping_address': 'Địa chỉ thử',
            'item_qty': 1, 'payment_method': 'BANK_TRANSFER', 'payment_status': 'SUCCESS',
            'total_amount': 530000, 'final_amount': 530000, 'discount_amount': 0, 'shipping_fee': 0}

def detail(code, status, staff=False, saved=False):
    result = {'order': order(code, status), 'allowed': {'confirm': False,
              'confirm_blocked': BLOCKED if status == 'PENDING' else None,
              'ship': ['PENDING'] if status == 'PROCESSING' else [], 'ship_blocked': BLOCKED if status == 'PROCESSING' else None, 'cancel': not staff and status in ('PENDING','PROCESSING')},
              'items': [], 'tracking': [], 'shipment': None}
    if staff:
        result['fulfillment'] = {'payment_method': 'BANK_TRANSFER','payment_status': 'SUCCESS','cod_due': None}
    else:
        payment = {'payment_id': 71, 'payment_method': 'BANK_TRANSFER','payment_status': 'SUCCESS',
                   'amount': 530000,'paid_at': NOW,'refunded': 100000 if saved else 0,
                   'refundable': 430000 if saved else 530000,'can_confirm': False,'can_reject': False}
        result.update(payments=[payment], refunds=[], returns=[])
        if status == 'RETURNED':
            result['refunds'] = [{'refund_id': 72, 'payment_id': 71,'return_id': 73,'refund_method': 'BANK_TRANSFER',
                                  'amount': 530000, 'status': 'FAILED', 'reason': 'Hoàn thử không thành công',
                                  'created_at': NOW,'retryable':430000 if saved else 530000,'retry_of_refund_id':None}]
            if saved:
                result['refunds'].append({'refund_id': 74, 'payment_id': 71,'return_id': 73,'refund_method':'BANK_TRANSFER',
                                          'amount':100000,'status':'PENDING','reason':'Thử lại khoản hoàn','created_at':NOW,
                                          'retryable':0,'retry_of_refund_id':72})
            result['returns'] = [{'return_id':73,'status':'COMPLETED','created_at':NOW,'reason':'[DEFECT] Hàng lỗi',
                                  'refund':0,'refund_pending':100000 if saved else 0,'items':[]}]
    return result

def setup(browser, staff=False, shipping=False):
    page = browser.new_page()
    calls, errors = [], []
    saved = False
    page.on('pageerror', lambda error: errors.append(str(error)))
    def route(req):
        nonlocal saved
        url = urlsplit(req.request.url)
        if url.netloc != 'sportzone.test':
            return req.abort()
        if url.path.startswith('/api/'):
            args = parse_qs(url.query)
            action = args['action'][0]
            if action == 'order':
                code = args['code'][0]
                status = {'RF-PENDING':'PENDING','RF-SHIP':'PROCESSING','RF-RETURN':'RETURNED'}[code]
                data = detail(code, status, staff, saved)
            elif action == 'refund_create':
                calls.append(req.request.post_data_json)
                saved = True
                data = detail('RF-RETURN','RETURNED',False,saved)
            elif action == 'orders':
                rows = [order('RF-PENDING','PENDING')]
                if not staff: rows.append(order('RF-RETURN','RETURNED'))
                data = {'rows':rows,'total':len(rows),'page':1,'pages':1,'counts':{'PENDING':1}}
            elif action == 'shipments':
                row=order('RF-SHIP','PROCESSING')
                row.update(next=['PENDING'], ship_blocked=BLOCKED, shipping_status=None, cod_due=None)
                data={'rows':[row],'counts':{'prepare':1},'pendingConfirm':0}
            elif action == 'me':
                data={'isStaff':staff,'isAdmin':not staff,'csrf':'fixture','user':{'id':8,'name':'Fixture','email':'test@example.test','role':'STAFF' if staff else 'ADMIN'}}
            elif action == 'badges':
                data={}
            elif action == 'returns':
                data={'rows':[]}
            else:
                raise AssertionError(f'Unexpected API: {action}')
            return req.fulfill(json={'ok':True,'data':data})
        path=(ROOT / url.path.lstrip('/')).resolve()
        if not path.is_relative_to(ROOT) or not path.is_file(): return req.abort()
        return req.fulfill(path=path, **({'content_type':'text/javascript'} if path.suffix=='.js' else {}))
    page.route('**/*',route)
    page.goto(BASE + f'/admin/{"staff" if staff else "admin"}.html#/' + ('shipping' if shipping else 'orders'))
    expect(page.locator('#shell')).to_be_visible()
    return page,calls,errors

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
    for staff in (False,True):
        page,calls,errors=setup(browser,staff)
        page.locator('[data-open="RF-PENDING"]').first.click()
        expect(page.locator('#drawer')).to_contain_text(BLOCKED)
        expect(page.locator('#drawer [data-act=confirm]')).to_have_count(0)
        if not staff: expect(page.locator('#drawer [data-act=cancel]')).to_be_visible()
        assert not calls and not errors, errors
        page.close()
        page,calls,errors=setup(browser,staff,True)
        expect(page.locator('#sh-list')).to_contain_text(BLOCKED)
        page.locator('[data-ship="RF-SHIP"]').click()
        expect(page.locator('#dlg select[name=status] option')).to_have_count(1)
        expect(page.locator('#dlg select[name=status]')).to_have_value('PENDING')
        assert not calls and not errors, errors
        page.close()
        print('PASS: API flags and reason honored for ' + ('STAFF' if staff else 'ADMIN'))
    page,calls,errors=setup(browser)
    page.locator('[data-open="RF-RETURN"]').first.click()
    expect(page.locator('#drawer')).to_contain_text('Hồ sơ trả hàng #73')
    page.locator('#drawer [data-act=refund-retry][data-id="72"]').click()
    expect(page.locator('#dlg')).to_contain_text('Khoản hoàn thay thế thuộc hồ sơ trả hàng #73')
    expect(page.locator('#dlg input[name=amount]')).to_have_value('530000')
    page.locator('#dlg input[name=amount]').fill('100000')
    page.locator('#dlg textarea[name=reason]').fill('Thử lại khoản hoàn')
    page.locator('#dlg [data-submit]').click()
    expect(page.locator('#dlg')).not_to_be_visible()
    expect(page.locator('#drawer')).to_contain_text('Thử lại khoản #72')
    assert len(calls) == 1
    claim=calls[0]
    assert claim['retryRefundId']==72 and claim['paymentId']==71 and claim['amount']==100000 and isinstance(claim['key'],str),claim
    assert not errors, errors
    page.close()
    print('PASS: retry keeps explicit source and return association, displays result')
    browser.close()
