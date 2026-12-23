"""Offline browser checks for COD 0đ and return request eligibility."""
import os
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright
from wishlist_ui import Shop

ROOT = Path(__file__).resolve().parents[2]
BASE = 'https://sportzone.test'
CODE = 'LOCAL-FREE-COD'
WHEN = '2026-12-23T00:00:00Z'


class FreeShop(Shop):
    def snapshot(self, wishlist=None):
        data = super().snapshot(wishlist)
        free = {'id': CODE, 'date': WHEN, 'deliveredAt': WHEN, 'status': 3, 'statusCode': 'DELIVERED',
                'payment': 'cod', 'paymentStatus': 'PENDING', 'paid': False, 'codStatus': 'NOT_REQUIRED',
                'cancelled': False, 'items': [], 'name': 'Khách thử', 'phone': '0000000000', 'address': 'Test',
                'sub': 1000000, 'discount': 1000000, 'shipping': 0, 'total': 0,
                'return': None, 'withinReturnWindow': True, 'returnEligible': True,
                'refundSummary': {'paidAmount': 0, 'refunded': 0, 'pending': 0, 'remaining': 0}}
        rejected = dict(free, id='LOCAL-REJECTED', returnEligible=False,
                        **{'return': {'status': 'REJECTED', 'note': 'Lý do thử nghiệm'}})
        completed = dict(free, id='LOCAL-RETURNED', statusCode='RETURNED', returnEligible=False, withinReturnWindow=False,
                         **{'return': {'status': 'COMPLETED', 'codStatus': 'NOT_REQUIRED'}})
        data.update(orders=[free, rejected, completed], bank={'enabled': False})
        return data


def storefront(browser):
    shop = FreeShop(browser, 'orders.html')
    free = shop.page.locator('article.order').filter(has_text='#' + CODE)
    expect(free).to_contain_text('COD · Không cần thu tiền')
    expect(free.locator('.return-form')).to_be_visible()
    rejected = shop.page.locator('article.order').filter(has_text='#LOCAL-REJECTED')
    expect(rejected).to_contain_text('Lý do thử nghiệm')
    expect(rejected.locator('.return-form')).to_have_count(0)
    returned = shop.page.locator('article.order').filter(has_text='#LOCAL-RETURNED')
    expect(returned).to_contain_text('Đơn 0đ không phát sinh hoàn tiền')
    expect(returned.locator('.return-form')).to_have_count(0)
    shop.done()


def panel(browser, staff):
    page = browser.new_page()
    errors, submitted = [], []
    page.on('pageerror', lambda error: errors.append(str(error)))
    row = {'order_id': 1, 'order_code': CODE, 'order_status': 'SHIPPING' if staff else 'DELIVERED', 'created_at': WHEN,
           'recipient_name': 'Khách thử', 'recipient_phone': '0000000000', 'recipient_address': 'Test',
           'payment_method': 'COD', 'payment_status': 'PENDING', 'cod_status': 'NOT_REQUIRED', 'shipping_status': 'PICKED_UP',
           'carrier_name': 'Fixture', 'tracking_number': 'LOCAL', 'next': ['DELIVERED'], 'est_delivery_at': WHEN, 'item_qty': 1}
    if staff:
        row['cod_due'] = None
    else:
        row['final_amount'] = 0
    pay = {'payment_id': 2, 'payment_method': 'COD', 'payment_status': 'PENDING', 'cod_status': 'NOT_REQUIRED',
           'amount': 0, 'can_confirm': False, 'can_reject': False, 'refundable': 0}
    ret = {'return_id': 3, 'status': 'REQUESTED', 'reason': '[DEFECT] Fixture', 'cod_status': 'NOT_REQUIRED',
           'can_complete': True, 'can_receive_cod_wait': False, 'items': [
               {'return_item_id': 4, 'product_name_snapshot': 'Giày thử', 'sku_snapshot': 'LOCAL42',
                'size_snapshot': '42', 'color_snapshot': 'DEFAULT', 'quantity': 1, 'default_restock_quantity': 0,
                'restock_quantity': 0}]}
    order = {'order_code': CODE, 'order_status': row['order_status'], 'created_at': WHEN,
             'total_amount': 1000000, 'discount_amount': 1000000, 'shipping_fee': 0, 'final_amount': 0}
    detail = {'order': order, 'items': [], 'shipment': {'shipping_status': 'PICKED_UP', 'carrier_name': 'Fixture'},
              'tracking': [], 'allowed': {'confirm': False, 'ship': row['next'] if staff else [], 'cancel': False}}
    if staff:
        detail['fulfillment'] = {'payment_method': 'COD', 'payment_status': 'PENDING', 'cod_due': None, 'cod_status': 'NOT_REQUIRED'}
    else:
        detail.update(payments=[pay], refunds=[], returns=[ret], cod_status='NOT_REQUIRED')
    calls = {
        'me': {'csrf': 'fixture', 'isStaff': staff, 'isAdmin': not staff, 'user': {'id': 9, 'name': 'Test',
               'email': 'test@example.test', 'role': 'STAFF' if staff else 'ADMIN'}},
        'badges': {}, 'orders': {'rows': [row], 'counts': {}, 'page': 1, 'pages': 1, 'total': 1},
        'returns': {'rows': [dict(row, reason=ret['reason'], status='REQUESTED')]},
        'shipments': {'rows': [row], 'counts': {'prepare': 0, 'shipping': 1, 'failed': 0, 'done': 0, 'returned': 0}, 'pendingConfirm': 0},
        'order': detail,
    }

    def serve(route):
        u = urlsplit(route.request.url)
        if u.netloc != 'sportzone.test':
            return route.abort()
        if u.path in ('/api/admin.php','/api/staff.php'):
            action = parse_qs(u.query)['action'][0]
            if action == 'return_approve':
                submitted.append(route.request.post_data_json)
                order['order_status'] = 'RETURNED'
                ret.update(status='COMPLETED', can_complete=False, refund=0, refund_pending=0)
                calls['returns']['rows'] = []
                return route.fulfill(json={'ok': True, 'data': detail})
            return route.fulfill(json={'ok': True, 'data': calls[action]})
        path = (ROOT / u.path.lstrip('/')).resolve()
        if not path.is_relative_to(ROOT) or not path.is_file():
            return route.abort()
        return route.fulfill(path=path, **({'content_type': 'text/javascript'} if path.suffix == '.js' else {}))

    page.route('**/*', serve)
    path = '/admin/staff.html#/shipping?stage=shipping' if staff else '/admin/admin.html#/orders'
    page.goto(BASE + path)
    expect(page.locator('#shell')).to_be_visible()
    if staff:
        expect(page.locator('#sh-list')).to_contain_text('Không cần thu tiền')
        expect(page.locator('#sh-list')).not_to_contain_text('Thu hộ (COD)')
        page.locator('[data-ship]').click()
        expect(page.locator('#dlg')).to_contain_text('Đơn 0đ không cần xác nhận thu tiền')
        page.locator('#dlg [data-close]').first.click()
        page.locator('#sh-list [data-open]').first.click()
        expect(page.locator('#drawer')).to_contain_text('Đơn 0đ không cần thu hay hoàn tiền')
    else:
        expect(page.locator('#od-list')).to_contain_text('Không cần thu tiền')
        expect(page.locator('#od-returns')).to_contain_text('không hoàn tiền')
        page.locator('[data-rapprove]').click()
        drawer = page.locator('#drawer')
        expect(drawer).to_contain_text('COD: Không cần thu tiền')
        expect(drawer.locator('[data-act=pay-confirm],[data-act=pay-reject],[data-act=return-receive]')).to_have_count(0)
        drawer.locator('[data-act=return-approve]').click()
        expect(page.locator('#dlg')).to_contain_text('Đơn 0đ không có khoản hoàn tiền')
        page.locator('#dlg [name=inspected]').check()
        page.locator('#dlg [data-submit]').click()
        expect(drawer).to_contain_text('Đơn 0đ không cần thu tiền, không tạo khoản hoàn')
        assert submitted == [{'code': CODE, 'returnId': 3, 'restock': [{'returnItemId': 4, 'quantity': 0}]}], submitted
    assert not errors, errors
    page.close()


if __name__ == '__main__':
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
        storefront(browser)
        print('PASS: customer zero COD and existing return eligibility', flush=True)
        panel(browser, False)
        print('PASS: admin free return requires no receipt, approves with checked quantities', flush=True)
        panel(browser, True)
        print('PASS: staff delivery distinguishes zero COD and no collection', flush=True)
        browser.close()
