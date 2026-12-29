"""Exercise both catalog views in the real Admin shell. Use simulated VP3 responses."""
import base64
import json
import os
import runpy
import tempfile
from pathlib import Path
from urllib.parse import urlparse

from playwright.sync_api import expect, sync_playwright

common = runpy.run_path(str(Path(__file__).with_name('vp3-music-publish-ui.py')))
app, provider, connection = (common[k] for k in ('app','provider','connection'))
image = (app['ROOT']/'assets/images/agent-atmosphere-lunar.webp').read_bytes()
album_image = (app['ROOT']/'assets/images/streaming-sunset.webp').read_bytes()
origin = 'api/vp3-music.php?action=artwork&target='
album_cover = origin + 'album&key=' + 'b'*64 + '&v=' + 'c'*64
song_image = origin + 'song&key=' + 'd'*64 + '&v=' + 'e'*64


def check(browser, base, width, site):
    mobile = width < 600
    page = browser.new_page(viewport=dict(width=width,height=844),is_mobile=mobile,has_touch=mobile,service_workers='block')
    page.set_default_timeout(9000)
    errors, writes, images = [], [], []
    page.on('pageerror',lambda error: errors.append(str(error)))
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith((base+'/','blob:'+base+'/')) else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',lambda r:r.fulfill(json=dict(ok=True,models=[])))
    page.route(provider+'/**',lambda r:r.fulfill(body=album_image,content_type='image/webp'))
    album = dict(source_key='b'*64,title='Winter sessions',release_date='2026-03-14',type='EP',genre='Acoustic',
                 description='Notes <img src=x>',artwork=album_cover)
    songs = [dict(t,track_number=2-i if i<2 else 1, album=album if i<2 else dict(album,source_key='d'*64,artwork=''),
                  artwork_source='album' if i<2 else 'none',artwork=album_cover if i<2 else '')
             for i,t in enumerate(common['songs'][:4])]
    songs[0].update(placements=[dict(id='single',title='Single',number=1),dict(id='winter',title=album['title'],number=2)],
                    mapping_block='Choose a primary release for VP3.')
    songs[2].update(album=None, track_number=0, release='', artwork='https://outside.invalid/secret.png')
    songs[3].update(differences=[['Title','Prior title <b>','Next title']],affected_tracks=['Also inherited by another song'],
                    art_action='replace',mapping_review='7'*64,can_refresh=True,hosted=True,published=dict(status='changed',catalog_track_id=80,
                    album_id=68,recording_id='existing'))
    items = [dict(recording_id='r'+str(i),album_id=7 if i!=2 else None,track_number=2-i,availability='ready',selected=i==1,
                  album_artwork=dict(url=provider+'/cover-album'),artwork=dict(url=provider+'/cover-song' if i else 'api/vp3-music.php?action=provider_artwork&key=r0'),
                  metadata=dict(title=t['title'],album=t['release'],performers=[dict(name=t['artist'])]))
             for i,t in enumerate(songs[:3])]

    def read_upload():
        file = site/'storage/preview.json'
        if not file.exists():
            return
        parts = json.loads(file.read_text())
        file.unlink()
        assert parts['expected_revision']=='7' and parts['action']=='set_artwork'
        song = songs[int(parts['track_id'])]
        assert parts['revision']==song['revision']
        if 'artwork' in parts:
            assert base64.b64decode(parts['artwork'])==image
        else:
            assert parts['use_album']=='1'
        images.append(parts['target'])
        if parts['target']=='album':
            album['artwork']=album_cover+'&new=1'
            for s in songs[:2]:
                if s['artwork_source']=='album': s.update(artwork=album['artwork'])
        elif 'use_album' in parts:
            song.update(artwork=album['artwork'],artwork_source='album')
        else:
            song.update(artwork=song_image,artwork_source='song')
        song['revision']=str(len(images)+3)*64

    def endpoint(route):
        req = route.request
        if req.method == 'GET':
            if urlparse(req.url).query.startswith(('action=artwork','action=provider_artwork')):
                return route.fulfill(body=image if 'target=song' in req.url else album_image,content_type='image/webp')
            return route.fulfill(json=dict(ok=True,connection=connection,pending=None))
        assert req.headers.get('x-csrf-token')
        content_type = req.headers['content-type']
        if content_type.startswith('multipart/'):
            return route.continue_()
        body = req.post_data_json
        action = body['action']
        if action=='catalog':
            return route.fulfill(json=dict(ok=True,connection=connection,catalog_hash='a'*64,items=items,
                                           recording_ids=['r1'],selection_revision=5))
        if action=='publish_catalog':
            read_upload()
            return route.fulfill(json=dict(ok=True,enabled=True,catalog_sync=1,tracks=songs,workspace_id=9,excluded=[]))
        if action=='set_primary':
            assert body==dict(action='set_primary',track_id='0',release_id='winter',expected_revision=7,revision=songs[0]['revision'])
            songs[0].pop('mapping_block')
            songs[0].update(primary='winter',revision='a'*64)
            return route.fulfill(json=dict(ok=True))
        assert action in ('publish','refresh_mapping')
        track = int(body['track_id'])
        expected = dict(action=action,expected_revision=7,track_id=str(track),revision=songs[track]['revision'],confirmed=True)
        if action=='refresh_mapping':
            assert track==3
            expected['mapping_review']=songs[3]['mapping_review']
        else:
            assert track in (0,1)
            if track==1:expected['full_copy_confirmed']=True
        batch=body.pop('batch')
        order=[3] if track==3 else [1,0]
        structure=dict(id=batch['id'],workspace=9,count=len(order),position=1+order.index(track))
        assert len(batch['id'])==36
        if order[0]==track:structure.update(manifest=[[str(i),songs[i]['revision']] for i in order])
        assert batch==structure and body==expected
        writes.append((action,track))
        songs[track].update(published=dict(status='published',recording_id='existing' if track==3 else 'r'+str(track),
                                           album_id=68 if track==3 else 42,catalog_track_id=80+track),
                            mapping_review='a'*64,can_refresh=True)
        return route.fulfill(json=dict(ok=True,published=songs[track]['published'],can_refresh=True,mapping_review='a'*64))

    def layout(name):
        assert page.evaluate("""() => document.documentElement.scrollWidth<=innerWidth+1 &&
          [...document.querySelectorAll('.vp3-music button,.vp3-music input,.vp3-release-info,.vp3-cover,.vp3-song-face')]
          .filter(el=>el.offsetWidth).every(el=> el.getBoundingClientRect().right <= innerWidth+1 && el.scrollWidth<=el.clientWidth+1)""")
        if os.getenv('SF_VP3_CAPTURE'):
            page.evaluate('''async () => {
                const tabs = document.querySelector('.vp3-catalog-tabs');
                if (tabs) window.scrollBy(0,tabs.getBoundingClientRect().top-94);
                const visible = el => el.getBoundingClientRect().bottom>0 && el.getBoundingClientRect().top<innerHeight;
                await Promise.all([...document.querySelectorAll('.vp3-cover img')].filter(visible).map(img=>img.decode()));
                await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
            }''')
            page.screenshot(path=os.environ['SF_VP3_CAPTURE']+'-'+str(width)+'-'+name+'.png')

    def footer_clear(selector):
        assert page.evaluate('''selector=>{
            window.scrollTo({top:document.documentElement.scrollHeight,behavior:'instant'});
            const last = [...document.querySelectorAll(selector)].pop().getBoundingClientRect();
            const overlays = [...document.querySelectorAll('#adminFloatingAgent,.admin-chat-footer')].filter(el=>el.offsetWidth);
            return overlays.length > 0 && last.top>70 && overlays.every(el=>last.bottom<el.getBoundingClientRect().top);
        }''',selector), selector

    def upload(button):
        with page.expect_file_chooser() as picker:
            button.click()
        picker.value.set_files(dict(name='preview.webp',mimeType='image/webp',buffer=image))
        expect(page.locator('.vp3-art-status')).to_contain_text('Saved')

    page.route('**/admin/api/vp3-music.php*',endpoint)
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
          data=dict(action='login',email='artist@example.invalid',password='fixture-only-password')).ok
    page.goto(base+'/admin/?view=catalog')
    page.locator('#catalogVP3Publish').click()
    tab = lambda key: page.locator('[data-catalog-tab="'+key+'"]')
    row = lambda n: page.locator('[data-vp3-song="'+str(n)+'"]')
    art = lambda n,target: page.locator('[data-art-track="'+str(n)+'"][data-art-target="'+target+'"]')
    albums = page.locator('.vp3-album')
    expect(tab('songs')).to_have_attribute('aria-selected','true')
    expect(tab('albums')).to_contain_text('2')
    expect(page.locator('.vp3-publish-summary')).to_contain_text('1 published on VP3 (1 with changes)')
    footer_clear('[data-art-target]')
    page.locator('.vp3-outgoing .vp3-cover').first.scroll_into_view_if_needed()
    expect(page.locator('.vp3-outgoing img')).to_have_count(2)
    expect(page.locator('.vp3-outgoing img[data-cover-url*="outside"]')).to_have_count(0)
    expect(row(0)).to_have_count(0)
    page.locator('[data-vp3-primary="0"]').select_option('winter')
    expect(page.locator('[data-vp3-primary="0"]')).to_have_value('winter')
    row(0).check()
    with page.expect_file_chooser() as invalid:
        art(0,'song').click()
    invalid.value.set_files(dict(name='invalid.svg', mimeType='image/svg+xml', buffer=b'<svg/>'))
    expect(page.locator('.vp3-art-status')).to_contain_text('JPEG, PNG or WebP')
    assert not images
    upload(art(0,'song'))
    expect(row(0)).to_be_checked()
    expect(page.locator('.vp3-outgoing img[data-cover-url*="target=song"]')).to_have_count(1)
    expect(page.locator('.vp3-art-pair img')).to_have_count(2)
    expect(page.locator('.vp3-art-pair img').first).to_have_js_property('naturalWidth',192)
    layout('song-art')
    art(0,'inherit').click()
    expect(art(0,'inherit')).to_have_count(0)
    expect(page.locator('.vp3-outgoing img[data-cover-url*="target=album"]')).to_have_count(2)
    tab('songs').press('ArrowRight')
    expect(tab('albums')).to_be_focused()
    expect(albums).to_have_count(2)
    expect(albums.first.locator('[data-vp3-song]').first).to_have_attribute('data-vp3-song','1')
    expect(albums.first.locator('[data-pick-album]')).to_contain_text('1/2')
    upload(art(1,'album'))
    expect(albums.first.locator('img[data-cover-url*="new=1"]')).to_have_count(3)
    expect(albums.first.locator('.vp3-release-info')).to_contain_text('2026-03-14')
    expect(albums.first.locator('img[src="x"]')).to_have_count(0)
    page.locator('#vp3PublishSearch').fill('Second song')
    expect(albums.first.locator('[data-pick-album]')).to_contain_text('Select matches')
    expect(albums.locator('[data-vp3-song]:visible')).to_have_count(1)
    albums.first.locator('[data-pick-album]').click()
    expect(page.locator('#vp3PublishCount')).to_have_text('2 selected')
    page.locator('#vp3PublishSearch').fill('')
    albums.first.locator('[data-pick-album]').click()
    expect(page.locator('#vp3PublishCount')).to_have_text('0 selected')
    albums.first.locator('[data-pick-album]').click()
    expect(page.locator('#vp3PublishCount')).to_have_text('2 selected')
    layout('album-art')
    tab('songs').click()
    row(2).check()
    page.locator('#vp3PublishReview').click()
    expect(page.locator('.vp3-art-warning')).to_contain_text('1 song without a cover')
    expect(page.locator('.vp3-outgoing')).to_have_count(3)
    page.locator('#vp3PublishBack').click()
    row(2).uncheck()
    page.locator('#vp3PublishReview').click()
    expect(page.locator('.vp3-art-warning')).to_have_count(0)
    expect(page.locator('.vp3-album .vp3-cover img')).to_have_count(3)
    page.locator('#vp3PublishRights').check()
    page.locator('#vp3PublishFullCopy').check()
    footer_clear('#vp3PublishConfirm')
    layout('art-review')
    page.locator('#vp3PublishConfirm').click()
    expect(page.locator('.vp3-transfer-result')).to_contain_text('2 of 2 confirmed')
    expect(page.locator('.vp3-outgoing').first).to_contain_text('Album #42')
    page.locator('#vp3UpdateMode').click()
    upload(art(3,'song'))
    row(3).check()
    page.locator('#vp3PublishReview').click()
    expect(page.locator('#vp3PublishPane')).to_contain_text('Audio and streaming settings stay unchanged')
    expect(page.locator('.vp3-outgoing')).to_contain_text('Prior title <b> → Next title')
    expect(page.locator('.vp3-outgoing')).to_contain_text('Also inherited by another song')
    expect(page.locator('.vp3-outgoing')).to_contain_text('Replace song image')
    expect(page.locator('#vp3PublishFullCopy')).to_have_count(0)
    page.locator('#vp3PublishRights').check()
    page.locator('#vp3PublishConfirm').click()
    expect(page.locator('.vp3-transfer-result')).to_contain_text('Update complete')
    page.locator('#vp3ImportMode').click()
    page.locator('#vp3Check').click()
    tab('albums').click()
    expect(albums).to_have_count(1)
    expect(albums.locator('[data-vp3-album]')).to_have_text('Select album')
    albums.locator('[data-vp3-album]').click()
    expect(albums.locator('[data-vp3-album]')).to_have_text('Clear album')
    expect(albums.locator('[data-vp3-recording]:checked')).to_have_count(2)
    albums.first.scroll_into_view_if_needed()
    expect(albums.locator('img[data-cover-url*="cover-album"]')).to_have_count(1)
    proxy_image = albums.locator('img[data-cover-url*="provider_artwork"]')
    albums.locator('[data-preview*="provider_artwork"]').first.scroll_into_view_if_needed()
    expect(proxy_image).to_have_count(1)
    proxy_image.scroll_into_view_if_needed()
    expect(proxy_image).to_have_js_property('naturalWidth',192)
    layout('import-album')
    footer_clear('#vp3Review')
    tab('songs').click()
    expect(page.locator('[data-vp3-recording]')).to_have_count(3)
    expect(page.locator('[data-vp3-recording]:checked')).to_have_count(2)
    assert writes==[('publish',1),('publish',0),('refresh_mapping',3)] and images==['song','song','album','song']
    assert not errors,errors
    page.close()
    print('PASS',width,'album identity and order, overrides, fallback, review, publish, hosted metadata update, import')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp, sync_playwright() as pw:
        site=Path(temp)
        app['seed'](site)
        # WebKit omits file bytes in intercepted requests. Read real PHP multipart
        # fields in a disposable site, then consume them on the inventory refresh.
        (site/'admin/api/vp3-music.php').write_text('''<?php
        if(isset($_FILES['artwork']))$_POST['artwork']=base64_encode(file_get_contents($_FILES['artwork']['tmp_name']));
        file_put_contents(dirname(__DIR__,2).'/storage/preview.json',json_encode($_POST));
        header('Content-Type: application/json');
        echo '{"ok":true}';
        ''')
        with app['server'](site) as base:
            for engine,width in [('chromium',1440),('webkit',375)]:
                browser=app['launch'](pw,engine)
                try:check(browser,base,width,site)
                finally:browser.close()
