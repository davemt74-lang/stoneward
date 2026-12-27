"""Exercise both directions in the real Admin shell with simulated VP3 responses."""
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

app = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
provider = 'https://vp3.example.invalid'
connection = dict(configured=True, state='ready', revision=7, site_id='site', installation_id='cloud',
                  origin='https://music.example.invalid', provider_url=provider+'/api/music-provider-v1.php',
                  credential_saved=True, selection_revision=5)
songs = [dict(track_id=str(i), title=title, artist='Studio artist', release='Winter sessions', duration=186,
              genres=['Acoustic', 'Jazz'],
              metadata=dict(words_by='<img src=x>', music_by='Test author', publisher='Test publisher'),
              isrc='USAAA260000'+str(i), size=3100000, extension='mp3', revision=str(i)*64)
         for i, title in enumerate(['First song', 'Second song', 'Third song', 'Already in VP3', 'Archived in VP3'])]
songs[3]['published'] = dict(status='published', catalog_track_id=80)
songs[4]['published'] = dict(status='unavailable', catalog_track_id=81)


def check(browser, base, width):
    mobile = width < 600
    page = browser.new_page(viewport=dict(width=width, height=844), is_mobile=mobile, has_touch=mobile, service_workers='block')
    page.set_default_timeout(12000)
    errors, requests, sent = [], [], []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base + '/') else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda r: r.fulfill(json=dict(ok=True, models=[])))
    enabled = False
    configured = True
    pending = None

    def endpoint(route):
        request = route.request
        if request.method == 'GET':
            site = connection if configured else dict(revision=8, configured=False, state='disconnected')
            return route.fulfill(json=dict(ok=True, connection=site, pending=pending))
        assert request.headers.get('x-csrf-token')
        body = request.post_data_json
        requests.append(body['action'])
        if body['action'] == 'catalog':
            return route.fulfill(json=dict(ok=True, connection=connection, catalog_hash='a'*64, recording_ids=['existing'],
                                           items=[dict(recording_id='external', availability='ready', metadata=dict(title='External song'))],
                                           selection_revision=5))
        if body['action'] == 'publish_catalog':
            assert body == dict(action='publish_catalog', expected_revision=7)
            return route.fulfill(json=dict(ok=True, enabled=enabled, tracks=songs, workspace_id=9,
                                           site_url=provider+'/music-sites.php?workspace=9', catalog_url=provider+'/music-library.php',
                                           analytics_url=provider+'/music-workspace.php#musicListening',
                                           earnings_url=provider+'/music-workspace.php#musicEarnings', ads_url='https://outside.example.invalid'))
        assert body['action'] == 'publish'
        track = body['track_id']
        assert body == dict(action='publish', expected_revision=7, track_id=track, revision=track*64, confirmed=True)
        sent.append(track)
        if len(sent) == 2:
            return route.fulfill(status=503, json=dict(ok=False, retryable=True, message='Temporary error.'))
        return route.fulfill(json=dict(ok=True, published=dict(status='published', recording_id=track, catalog_track_id=100+int(track))))

    def layout(name):
        assert page.evaluate("""() => document.documentElement.scrollWidth <= innerWidth+1 &&
            [...document.querySelectorAll('.vp3-music button, .vp3-music input, .vp3-music a')]
              .filter(el => el.offsetWidth).every(el => el.getBoundingClientRect().right <= innerWidth+1)""")
        if os.getenv('SF_VP3_CAPTURE'):
            page.screenshot(path=os.environ['SF_VP3_CAPTURE']+'-'+str(width)+'-'+name+'.png')

    page.route('**/admin/api/vp3-music.php*', endpoint)
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    login = page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token':csrf},
                              data=dict(action='login',email='artist@example.invalid',password='fixture-only-password'))
    assert login.ok
    page.goto(base+'/admin/?view=catalog')
    page.locator('#catalogVP3Publish').click()
    expect(page.locator('.vp3-outbound')).to_contain_text('Enable publishing')
    expect(page.locator('[data-vp3-song]')).to_have_count(0)
    expect(page.locator('.vp3-outbound a')).to_have_attribute('href', provider+'/music-sites.php?workspace=9')
    enabled = True
    page.locator('#vp3PublishRefresh').click()
    expect(page.locator('[data-vp3-song]')).to_have_count(3)
    expect(page.locator('.vp3-outgoing-list')).to_contain_text('Published · VP3 #80')
    expect(page.locator('.vp3-outgoing-list')).to_contain_text('Unavailable')
    expect(page.locator('.vp3-outbound a[href*="outside"]')).to_have_count(0)
    expect(page.locator('.vp3-outbound a[href$="#musicEarnings"]')).to_have_count(1)
    layout('list')
    page.locator('[data-vp3-song="0"]').check()
    page.locator('#vp3PublishSearch').fill('Second')
    expect(page.locator('[data-vp3-song="0"]')).to_be_hidden()
    page.locator('[data-vp3-song="1"]').check()
    expect(page.locator('#vp3PublishCount')).to_have_text('2 selected')
    page.locator('#vp3PublishReview').click()
    expect(page.locator('.vp3-outgoing')).to_have_count(2)
    expect(page.locator('.vp3-credits').first).to_contain_text('<img src=x>')
    expect(page.locator('.vp3-credits').first).to_contain_text('Acoustic, Jazz')
    expect(page.locator('.vp3-credits img')).to_have_count(0)
    expect(page.locator('#vp3PublishConfirm')).to_be_disabled()
    page.locator('#vp3PublishRights').check()
    page.locator('#vp3PublishBack').click()
    page.locator('#vp3PublishReview').click()
    expect(page.locator('#vp3PublishRights')).not_to_be_checked()
    assert not sent
    layout('review')
    page.locator('#vp3PublishRights').check()
    page.locator('#vp3PublishConfirm').click()
    expect(page.locator('#vp3MusicStatus')).to_contain_text('Temporary error')
    expect(page.locator('#vp3PublishCount')).to_have_text('1 selected')
    expect(page.locator('.vp3-outgoing-list')).to_contain_text('Published · VP3 #100')
    page.locator('#vp3PublishReview').click()
    expect(page.locator('.vp3-outgoing')).to_have_count(1)
    page.locator('#vp3PublishRights').check()
    page.locator('#vp3PublishConfirm').click()
    expect(page.locator('#vp3PublishPane')).to_contain_text('1 of 1 confirmed')
    expect(page.locator('[data-vp3-song]')).to_have_count(1)
    layout('published')
    assert sent == ['0','1','1']
    page.locator('#vp3UsePublished').click()
    expect(page.locator('.vp3-review')).to_contain_text('3 songs')
    expect(page.locator('.vp3-review')).to_contain_text('First song, Second song')
    page.locator('#vp3CancelReview').click()
    page.locator('[data-vp3-recording="external"]').check()
    page.locator('#vp3PublishMode').click()
    page.locator('#vp3ImportMode').click()
    expect(page.locator('[data-vp3-recording="external"]')).to_be_checked()
    page.locator('#vp3BackCatalog').click()
    pending = dict(request_id='pending-import')
    page.evaluate('() => window.SFVP3MusicAdmin.openPublish()')
    expect(page.locator('#vp3Resume')).to_be_enabled()
    expect(page.locator('#vp3PublishMode')).to_be_disabled()
    expect(page.locator('#vp3PublishPane')).to_have_count(0)
    page.locator('#vp3BackCatalog').click()
    pending = None
    configured = False
    page.evaluate('() => window.SFVP3MusicAdmin.openPublish()')
    expect(page.locator('#vp3Settings')).to_be_enabled()
    expect(page.locator('#vp3ConnectForm')).to_be_hidden()
    page.locator('.vp3-manual summary').click()
    expect(page.locator('#vp3ConnectForm')).to_be_visible()
    layout('advanced')
    assert not errors and requests == ['publish_catalog','publish_catalog','publish','publish','publish','catalog'], (errors, requests)
    page.close()
    print('PASS',width,'Admin publish opt-in, review, permission, partial retry, links, import isolation, manual setup')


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
