"""A 41-song review with denied artwork, missing receipts and rate limits. Loopback only."""
from collections import Counter
from pathlib import Path
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

publish = runpy.run_path(str(Path(__file__).with_name('vp3-music-publish-ui.py')))
app = publish['app']


def check(browser, base, width):
    page = browser.new_page(viewport=dict(width=width, height=844), is_mobile=width<600, has_touch=width<600)
    page.set_default_timeout(10000)
    errors, calls, covers, switched, sent = [], [], [], [], []
    page.on('pageerror',lambda e: errors.append(str(e)))
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    template = 'api/vp3-music.php?action=artwork&target={}&key={:064x}&v={:064x}'
    albums = [dict(title='Album '+str(i),source_key=f'{i:064x}',artwork=template.format('album',i,i)) for i in range(5)]
    songs = [dict(publish['songs'][0],track_id=str(i),title='Recording '+str(i),revision=f'{i:064x}',
                  album=albums[i%5],artwork=template.format('song',i,i),artwork_source='song') for i in range(41)]
    hosting = [dict(track_id=str(i), recording_id='r'+str(i), title='Linked '+str(i),
                    available=True, hosted=False) for i in range(41)]
    blocked=True
    mode='deny'

    def endpoint(route):
        req=route.request
        if req.method=='GET':
            if 'action=artwork' in req.url:
                covers.append(req.url)
                return route.fulfill(status=403 if blocked else 404,
                    content_type='text/html' if blocked else 'application/json',body='PRIVATE')
            return route.fulfill(json=dict(ok=True,connection=publish['connection'],pending=None))
        data=req.post_data_json
        action=data['action']
        calls.append(action)
        if action=='publish_catalog':
            return route.fulfill(json=dict(ok=True,enabled=True,catalog_sync=1,workspace_id=9,
                                           tracks=songs,excluded=[],hosting=hosting))
        i=int(data['track_id'])
        if action=='publish':
            sent.append(i)
            if len(sent)==7:
                return route.fulfill(status=403,content_type='text/html',body='PRIVATE')
            result=dict(status='published',recording_id='r'+str(i),catalog_track_id=i+1)
            songs[i]['published']=result
            return route.fulfill(json=dict(ok=True,published=result))
        assert action=='activate_hosting' and data['confirmed'] and data['recording_id']==hosting[i]['recording_id']
        assert not hosting[i]['hosted']
        switched.append(i)
        if mode=='deny':
            return route.fulfill(status=403,content_type='text/html',body='PRIVATE')
        if mode=='limited':
            return route.fulfill(status=429,headers={'Retry-After':'120'},content_type='text/html',body='PRIVATE')
        hosting[i].update(hosted=True,verified_ms=1770000000000)
        if mode=='lost':
            return route.abort()
        route.fulfill(json=dict(ok=True,**hosting[i]))

    page.route('**/admin/api/vp3-music.php*',endpoint)
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
        data=dict(action='login',email='artist@example.invalid',password='fixture-only-password')).ok
    page.goto(base+'/admin/?view=catalog')
    page.locator('#catalogVP3Publish').click()
    status=page.locator('#vp3CoverStatus')
    page.locator('.vp3-outgoing .vp3-cover').first.scroll_into_view_if_needed()
    expect(status).to_contain_text('HTTP 403')
    for tab in ('albums','songs'):
        page.locator('[data-catalog-tab="'+tab+'"]').click()
    page.locator('#vp3PublishAll').click()
    expect(page.locator('#vp3PublishCount')).to_have_text('41 selected')

    def submit():
        page.locator('#vp3PublishReview').click()
        page.locator('#vp3PublishRights').check()
        page.locator('#vp3PublishConfirm').click()

    submit()
    expect(page.locator('#vp3PublishCount')).to_have_text('35 selected')
    assert len(sent)==7
    submit()
    expect(page.locator('#vp3PublishPane')).to_contain_text('Upload complete',timeout=20000)
    assert len(sent)==42 and len(set(sent))==41 and set(sent[:6]).isdisjoint(sent[7:])
    assert 1<=len(covers)<=2 and len(covers)==len(set(covers)),covers
    denied=len(covers)
    blocked=False
    page.locator('#vp3RetryCovers').click()
    expect(status).to_contain_text('Some cover previews')
    page.locator('[data-catalog-tab="albums"]').click()
    page.locator('[data-catalog-tab="songs"]').click()
    page.wait_for_timeout(200)
    assert covers[denied:] and max(Counter(covers[denied:]).values())==1
    page.locator('#vp3HostAll').click()
    selected=page.locator('[data-host-row]:checked:enabled')
    report=page.locator('#vp3HostReport')

    def activate():
        page.locator('#vp3HostSwitch').click()
        page.locator('.sf-admin-confirm [data-accept]').click()

    activate()
    expect(report).to_contain_text('HTTP 403')
    expect(selected).to_have_count(41)
    assert switched==[0] and 'PRIVATE' not in report.inner_text()
    mode='lost'
    activate()
    expect(report).to_contain_text('Connection interrupted')
    expect(selected).to_have_count(41)
    assert switched==[0,0] and calls[-2:]==['publish_catalog','activate_hosting']
    mode='limited'
    activate()
    expect(report).to_contain_text('HTTP 429')
    expect(selected).to_have_count(40)
    assert switched==[0,0,1] and calls[-2:]==['publish_catalog','activate_hosting']
    count=len(calls)
    page.locator('#vp3HostSwitch').click()
    expect(report).to_contain_text('seconds')
    assert len(calls)==count and not errors,errors
    page.close()
    print('PASS',width,'41 songs,',denied,'denied preview requests, per-version fallback, explicit retry, '
          '403 pause, lost reply reconciliation, no activation replay, 120s hold')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site=Path(tmp)
        app['seed'](site)
        with app['server'](site) as base:
            for engine,width in [('chromium',1440),('webkit',375)]:
                browser=app['launch'](pw,engine)
                try: check(browser,base,width)
                finally: browser.close()
