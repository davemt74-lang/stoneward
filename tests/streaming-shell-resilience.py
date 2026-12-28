"""Exercise the public music shell under the observed HTML asset denials.

The disposable VP3 fixture contains only silence and test credentials. No real
recordings, listener data, host configuration or external service are used.
"""
import json
import re
import runpy
import tempfile
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

hosted = runpy.run_path(str(Path(__file__).with_name('vp3-hosted-playback.py')))
app = hosted['app']
shop_block = {
    '/assets/css/streaming.css',
    '/assets/js/pwa-shell.js',
    '/assets/js/vp3-music-player.js',
    '/assets/js/streaming-shop.js',
    '/assets/icons/stonefellow-pwa.svg',
}
player_block = {
    '/assets/js/streaming-player.js',
    '/assets/js/streaming-banners.js',
    '/assets/js/streaming-video-library.js',
    '/assets/js/streaming-stage.js',
    '/assets/js/streaming-plans.js',
}
scenarios = {
    'normal': lambda path, kind: False,
    'shop-blocked': lambda path, kind: path in shop_block,
    'player-blocked': lambda path, kind: path in player_block,
    'all-styles-and-scripts-blocked': lambda path, kind: kind in ('stylesheet', 'script') or path.endswith(('.css','.js')),
}
cover = 'api/media.php?id=M00000000000000000001'


def check(browser, base, width, member, scenario):
    mobile = width < 600
    page = browser.new_page(viewport=dict(width=width,height=844),is_mobile=mobile,has_touch=mobile,
                            color_scheme='light',service_workers='block')
    page.set_default_timeout(6000)
    errors, denied, local, source, external_assets = [], [], [], [], []
    page.on('pageerror',lambda error:errors.append(error.stack or str(error)))

    def intercept(route):
        req = route.request
        path = urlsplit(req.url).path
        if req.resource_type in ('script', 'stylesheet'):
            external_assets.append(path)
        if not req.url.startswith(base+'/'):
            return route.abort()
        if path=='/api/vp3-music-source.php':
            source.append(req.url)
            # An unavailable VP3 grant must not trigger playback of a retained copy.
            return route.fulfill(status=503,json={'ok':False,'code':'unavailable'})
        if path=='/api/media.php' and req.resource_type=='image' and cover in req.url:
            denied.append(path)
            return route.fulfill(status=403,content_type='text/html',body='<h1>Forbidden</h1>')
        if path in ('/api/media.php','/api/streaming-file.php','/api/vp3-recovery.php') or '/audio/' in path:
            local.append(req.url)
            return route.abort()
        if scenarios[scenario](path, req.resource_type):
            denied.append(path)
            # An intermediary can return HTML with a success status for a CSS URL.
            return route.fulfill(status=200 if path.endswith('.css') else 403,content_type='text/html',
                                 headers={'X-Content-Type-Options':'nosniff'},body='<h1>Browser verification</h1>')
        return route.continue_()

    page.route('**/*',intercept)
    if member:
        csrf=page.request.get(base+'/api/auth.php').json()['csrf']
        assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
            data=dict(action='login',email='listener@example.invalid',password='fixture-only-password')).ok
    tag = (width,'member' if member else 'guest',scenario)
    response = page.goto(base+'/',wait_until='load')
    assert response.status==200, (tag,response.status)
    stats = page.evaluate("""() => {
        const data=JSON.parse(document.querySelector('#library').textContent);
        const search=document.querySelector('.search svg');
        return {
            member:!!data.viewer, appearance:document.documentElement.dataset.streamMode,
            rail:document.querySelector('#rail').childElementCount, cards:document.querySelectorAll('#content [data-go]').length,
            search:search && getComputedStyle(search).width,
            largest:Math.max(0,...[...document.querySelectorAll('.mast svg,#player svg')].map(s=>s.getBoundingClientRect().width)),
            player:getComputedStyle(document.querySelector('#player')).position,
            fits:document.documentElement.scrollWidth <= innerWidth+1
        };
    }""")
    assert not errors and stats['cards'] and stats['rail'] and 0<stats['largest']<80, (tag,stats,errors,denied)
    assert not external_assets, (tag, external_assets)
    styles = page.locator('style[data-source]').evaluate_all('els=>els.map(e=>e.dataset.source)')
    scripts = page.locator('script[data-source]').evaluate_all('els=>els.map(e=>e.dataset.source)')
    assert styles == ['assets/css/'+name+'.css' for name in ['pwa-shell','streaming','streaming-listener']]
    assert len(set(scripts)) == len(scripts) == 17 and scripts[-1]=='assets/js/streaming.js'
    assert 'url(../images/' not in page.locator('style[data-source="assets/css/streaming.css"]').text_content()
    assert stats['player']=='fixed' and stats['fits'] and stats['search']=='21px', (tag,stats)
    assert stats['member']==member and stats['appearance']=='day', (tag,stats)
    assert page.evaluate("typeof window.SFStreamingShop?.create==='function' && typeof window.SFVP3Music?.create==='function'")

    def visit(view):
        if mobile:
            page.locator('.mast [data-action=menu]').click()
        page.locator(('#sheet' if mobile else '#rail')+' [data-go='+view+']').first.click()

    visit('albums')
    album=page.locator('#content [data-go=album][data-id=release-0]')
    expect(album).to_be_visible()
    expect(album).to_contain_text('Happier Than Hay')
    album.scroll_into_view_if_needed()
    expect(album.locator('.art img')).to_have_count(0)
    expect(album.locator('.art')).to_be_visible()
    assert '/api/media.php' in denied,(tag,denied)
    visit('songs')
    song=page.locator('#content [data-song=song-0]')
    expect(song).to_contain_text('Daily Delusions')
    song.locator('.row-play').click()
    expect(page.locator('#notice')).to_have_text(re.compile('unavailable|could not play',re.I))
    assert source and all('track_id=song-0' in url for url in source),(tag,source)
    assert not page.locator('#persistentAudio').get_attribute('src')
    assert not local and not errors,(tag,local,errors)
    page.close()
    print('PASS',*tag,'styled navigation, bounded icons, artwork fallback, no archived audio requests')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site=Path(tmp)
        _,_,_,retained,_=hosted['seed'](site)
        file=site/'data/releases.json'
        albums=json.loads(file.read_text())
        albums[0]['artwork']=cover
        file.write_text(json.dumps(albums))
        failures=[]
        with app['server'](site) as base:
            for name,width in [('chromium',1861),('webkit',375)]:
                browser=app['launch'](pw,name)
                try:
                    for member in (False,True):
                        for scenario in scenarios:
                            try:
                                check(browser,base,width,member,scenario)
                            except AssertionError as error:
                                failures.append(str(error))
                                for context in browser.contexts:
                                    context.close()
                finally:
                    browser.close()
        assert not failures,'\n'.join(failures)
        assert all(f.stat().st_atime==1000 for f in retained)
