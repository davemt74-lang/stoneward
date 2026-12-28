"""Synthetic listener and artist accounts against a temporary SQLite install."""
import json
import os
import runpy
import tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

app = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))


def login(page, base, name):
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    result = page.request.post(base+'/api/auth.php', data={'action': 'login',
        'email': name+'@example.invalid', 'password': 'fixture-only-password'}, headers={'X-CSRF-Token': csrf})
    assert result.ok and result.json()['authenticated']


def exercise(browser, base, site):
    errors=[]
    listener=browser.new_page(viewport={'width':390,'height':844},service_workers='block')
    admin=browser.new_page(viewport={'width':1440,'height':900},service_workers='block')
    for p in [listener,admin]:
        p.set_default_timeout(5500)
        p.on('pageerror',lambda e:errors.append(str(e)))
    login(listener,base,'listener')
    login(admin,base,'artist')
    assert listener.request.get(base+'/admin/api/vinyl-requests.php').status==403
    assert listener.request.post(base+'/api/vinyl-requests.php',data={'action':'request'}).status==403
    listener.goto(base+'/?view=release&id=release-0')
    listener.click('[data-action=vinyl-request]')
    waitlist=site/'storage/fulfillment/vinyl-requests.json'
    expect(listener.locator("#vinylRequestConfirm")).to_have_text("Request vinyl")
    assert not waitlist.exists()
    with listener.expect_response(lambda r:r.url.endswith('vinyl-requests.php')) as response:
        listener.click('#vinylRequestConfirm')
    assert response.value.ok,response.value.text()
    assert len(json.loads(waitlist.read_text()))==1
    admin.goto(base+'/admin/?view=fulfillment')
    admin.click('#vinylRequestsOpen')
    admin.on('dialog', lambda dialog:dialog.accept())
    admin.click('[data-vinyl-accept]')
    expect(admin.locator('#vinylRequests')).to_contain_text('1 accepted')
    listener.click('[data-action=vinyl-request]')
    expect(listener.locator('#vinylRequestConfirm')).to_have_text('Withdraw request')
    with listener.expect_response(lambda r:r.url.endswith('vinyl-requests.php')) as response:
        listener.click('#vinylRequestConfirm')
    assert response.value.ok
    record=next(iter(json.loads(waitlist.read_text()).values()))
    assert [x['status'] for x in record['events']]==['requested','accepted','withdrawn']
    admin.click('#vinylRequestsOpen')
    expect(admin.locator('#vinylRequests')).to_contain_text('1 withdrawn')
    builder=dict(title='Fixture',coverFront='front',coverBack='back',theme='fixture',
        sides={'A':{'tracks':[{'id':'t1','title':'Fixture','audio_master':'private.fixture'}]},
               'B':{'tracks':[]}})
    order={'id':'SF-VINYL-MIX','user_id':2,'status':'paid_test','created_at':'2026-01-01T00:00:00Z',
        'customer':{'name':'Listener','email':'listener@example.invalid'},
        'payment':{'status':'test_paid','provider':'test'},'quote':{'physical':True,'currency':'USD',
            'total_cents':12300,'items':[
                {'type':'track','track_id':'t1'},
                {'type':'album_vinyl','format':'vinyl','release_id':'release-0','builder':builder},
                {'type':'custom_media','format':'cassette','builder':builder},
                {'type':'custom_media','format':'vinyl','builder':builder}]}}
    (site/'storage/orders').mkdir(exist_ok=True)
    (site/'storage/orders/SF-VINYL-MIX.json').write_text(json.dumps(order))
    app['cli'](site,'''$order=sf_read_order('SF-VINYL-MIX');
      sf_build_pod_handoffs($order['id'],$order['quote'],$order['customer']);''')
    admin.evaluate("SFFulfillmentAdmin.openOrder('SF-VINYL-MIX')")
    expect(admin.locator('#vinylLine option')).to_have_count(2)
    expect(admin.locator('#vinylLine')).to_have_value('1')
    admin.select_option('#vinylLine','3')
    expect(admin.locator('#vinylLine')).to_have_value('3')
    with admin.expect_response(lambda r:'vinyl-production.php' in r.url and r.request.method=='POST') as saved:
        admin.click('#vinylAdvanceForm [type=submit]')
    assert saved.value.ok,saved.value.text()
    payload=listener.request.get(base+'/api/customer-order.php?id=SF-VINYL-MIX').json()
    assert 'private.fixture' not in json.dumps(payload)
    lines=payload['vinyl_production']['lines']
    assert [(line['item_index'],line['status']) for line in lines]==[(1,'awaiting_artwork_review'),(3,'artwork_approved')]
    print('PASS Mixed basket lineup, per-line approval, private references, customer view')
    assert not errors,errors
    print('PASS Fan mobile request, artist waitlist acceptance, withdrawal and access controls')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site=Path(tmp)
        app['seed'](site)
        with app['server'](site) as base:
            browser=pw.chromium.launch(executable_path=os.environ.get('CHROMIUM') or None,
                args=['--no-sandbox','--disable-dev-shm-usage'])
            try:
                exercise(browser,base,site)
            finally:
                browser.close()
