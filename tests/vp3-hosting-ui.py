"""Admin host-switch UX against simulated responses. No provider network or real audio."""
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

publish = runpy.run_path(str(Path(__file__).with_name('vp3-music-publish-ui.py')))
app = publish['app']


def check(browser, base, width):
    mobile = width < 600
    page = browser.new_page(viewport=dict(width=width, height=844), is_mobile=mobile, has_touch=mobile, service_workers='block')
    page.set_default_timeout(9000)
    errors, requests, pending = [], [], []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base + '/') else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda r: r.fulfill(json=dict(ok=True, models=[])))
    hosted = [dict(track_id=str(i), recording_id='recording-'+str(i), title='Recording '+str(i),
                   available=i!=12, hosted=i not in (0,20,21,42), verified_ms=1770000000000)
              for i in range(43)]
    hosted[0]['title'] = 'First song <img src=x>'
    hosted[42]['title'] = 'Last song '+'a'*80
    enabled = True

    def endpoint(route):
        request = route.request
        if request.method == 'GET':
            return route.fulfill(json=dict(ok=True, connection=publish['connection'], pending=None))
        assert request.headers.get('x-csrf-token')
        body = request.post_data_json
        if body['action'] == 'publish_catalog':
            tracks = [dict(publish['songs'][3], track_id=row['track_id'], title=row['title'])
                      for row in hosted if not row['hosted']]
            return route.fulfill(json=dict(ok=True, enabled=enabled, tracks=tracks, hosting=hosted,
                                           excluded=[], workspace_id=9))
        track = int(body['track_id'])
        expected = dict(action='activate_hosting', expected_revision=7, confirmed=True, track_id=str(track),
                        recording_id=hosted[track]['recording_id'])
        if 'review' in hosted[track]: expected['review'] = hosted[track]['review']
        assert body == expected
        assert (not hosted[track]['hosted'] or hosted[track]['status'] in ['pending', 'needs_verification']) and hosted[track]['available']
        assert not pending
        requests.append(track)
        pending.append(route)

    def reply(index, outcome='ok'):
        # The visible progress label may paint just before Playwright receives the route.
        for _ in range(100):
            if pending: break
            page.wait_for_timeout(20)
        assert pending and requests[-1] == index, (index, requests)
        route = pending.pop(0)
        if outcome == 'fail':
            return route.fulfill(status=409, json=dict(ok=False, code='preview_unavailable', message='Verification failed. Try again.'))
        result = dict(ok=True, hosted=True, verified_ms=1770000000000, recording_id=hosted[index]['recording_id'],
                      activity_pending=outcome == 'pending')
        if outcome == 'wrong':
            result['recording_id'] = 'different-song'
        elif outcome == 'missing':
            del result['verified_ms']
        else:
            hosted[index]['hosted'] = True
            hosted[index]['status'] = 'current'
        route.fulfill(json=result)

    page.route('**/admin/api/vp3-music.php*', endpoint)
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token':csrf},
          data=dict(action='login', email='artist@example.invalid', password='fixture-only-password')).ok
    page.goto(base+'/admin/?view=catalog')
    page.locator('#catalogVP3Publish').click()
    panel = page.locator('.vp3-hosting')
    report = panel.locator('#vp3HostReport')
    switch = panel.locator('#vp3HostSwitch')
    all_songs = panel.locator('#vp3HostAll')
    selected = panel.locator('[data-host-row]:checked:enabled')
    row = lambda i: panel.locator('[data-host-row="'+str(i)+'"]')
    accept = page.locator('.sf-admin-confirm [data-accept]')

    def layout(name):
        assert page.evaluate("""() => document.documentElement.scrollWidth <= innerWidth+1 &&
            [...document.querySelectorAll('.vp3-hosting,.vp3-host-list,.vp3-host-row,.vp3-host-actions button')]
                .every(el=>el.scrollWidth<=el.clientWidth+1 && el.getBoundingClientRect().right<=innerWidth+1)""")
        if os.getenv('SF_VP3_CAPTURE'):
            panel.locator('h3').scroll_into_view_if_needed()
            page.screenshot(path=os.environ['SF_VP3_CAPTURE']+'-'+str(width)+'-'+name+'.png')

    expect(panel).to_contain_text('39 of 43 linked songs')
    expect(panel).to_contain_text('1 unavailable')
    expect(panel.locator('img')).to_have_count(0)
    expect(row(12)).to_be_disabled()
    expect(row(12)).to_be_checked()
    expect(switch).to_be_disabled()
    row(0).check()
    expect(switch).to_contain_text('(1)')
    switch.click()
    expect(page.locator('#sfAdminConfirmTitle')).to_contain_text('1 song only from VP3')
    expect(page.locator('#sfAdminConfirmDescription')).to_contain_text('never falls back')
    page.get_by_role('button', name='Cancel', exact=True).click()
    expect(accept).not_to_be_visible()
    assert not requests
    all_songs.click()
    expect(selected).to_have_count(4)
    all_songs.click()
    expect(selected).to_have_count(0)
    all_songs.click()
    expect(switch).to_contain_text('(4)')
    layout('host-select')
    switch.click()
    expect(page.locator('#sfAdminConfirmTitle')).to_contain_text('4 songs')
    accept.click()
    expect(report).to_contain_text('Checking 1 of 4')
    expect(panel.locator('.checking')).to_have_count(1)
    expect(page.locator('#vp3PublishRefresh')).to_be_disabled()
    expect(page.locator('#vp3BackCatalog')).to_be_disabled()
    expect(switch).to_be_disabled()
    reply(0,'pending')
    expect(report).to_contain_text('Checking 2 of 4')
    reply(20,'fail')
    expect(report).to_contain_text('Checking 3 of 4')
    reply(21,'wrong')
    expect(report).to_contain_text('Paused')
    assert requests == [0,20,21]
    expect(report).to_contain_text('1 of 4 switched')
    expect(report).to_contain_text('Chat updates are pending')
    expect(panel).to_contain_text('Verification failed')
    expect(panel).to_contain_text('Refresh to confirm hosting')
    expect(row(0)).to_be_disabled()
    expect(selected).to_have_count(3)
    expect(switch).to_be_enabled()
    layout('host-partial')
    switch.click()
    accept.click()
    for position,index in enumerate([20,21,42], 1):
        expect(report).to_contain_text('Checking '+str(position)+' of 3')
        reply(index,'missing' if index==42 else 'ok')
    expect(report).to_contain_text('Paused')
    expect(selected).to_have_count(1)
    switch.click()
    accept.click()
    expect(report).to_contain_text('Checking 1 of 1')
    reply(42)
    expect(report).to_contain_text('1 of 1 switched')
    expect(panel).to_contain_text('43 of 43 linked songs')
    expect(page.locator('.vp3-outbound')).not_to_contain_text('No eligible songs')
    expect(panel).not_to_contain_text('Invalid Date')
    expect(panel.locator('[data-host-row]:checked:disabled')).to_have_count(43)
    expect(switch).to_have_count(0)
    expect(all_songs).to_have_count(0)
    layout('host-complete')
    page.locator('#vp3PublishRefresh').click()
    expect(report).to_be_empty()
    expect(panel).to_contain_text('43 of 43 linked songs')
    enabled = False
    page.locator('#vp3PublishRefresh').click()
    expect(page.locator('.vp3-outbound')).to_contain_text('Enable publishing')
    expect(panel).to_contain_text('43 of 43 linked songs')
    assert not errors and requests == [0,20,21,20,21,42,42], (errors, requests)
    hosted[0].update(status='needs_verification', review='a'*64)
    hosted[1].update(status='pending', review='b'*64, verified_ms=None)
    hosted[2].update(status='not_selected', available=False)
    hosted[3].update(status='different_site', available=False)
    page.locator('#vp3PublishRefresh').click()
    expect(panel).to_contain_text('Needs re-verification')
    expect(panel).to_contain_text('Verification interrupted')
    expect(row(2)).to_be_disabled()
    expect(row(3)).to_be_disabled()
    all_songs.click()
    expect(selected).to_have_count(2)
    expect(switch).to_contain_text('Re-verify on VP3')
    switch.click()
    expect(page.locator('#sfAdminConfirmDescription')).to_contain_text('No audio is uploaded')
    accept.click()
    reply(0)
    reply(1)
    expect(report).to_contain_text('2 of 2 re-verified')
    assert not errors and requests[-2:]==[0,1], (errors, requests)
    layout('host-repaired')
    page.close()
    print('PASS',width,'43 rows, cancel, select all, progress, partial errors, retry, refresh, publishing disabled')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp, sync_playwright() as pw:
        site = Path(temp)
        app['seed'](site)
        with app['server'](site) as base:
            for engine,width in [('chromium',1440),('webkit',375)]:
                browser = app['launch'](pw,engine)
                try:
                    check(browser,base,width)
                finally:
                    browser.close()
