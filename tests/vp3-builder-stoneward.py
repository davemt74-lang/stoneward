"""Exercise private Builder permissions and master resolution on an isolated Stoneward."""
import contextlib
import hashlib
import json
import os
from pathlib import Path
import runpy
import shutil
import sqlite3
import sys
import tempfile
from unittest.mock import patch
import wave

ROOT = Path(__file__).resolve().parents[1]
stream = runpy.run_path(str(ROOT/'tests/live-streaming.py'))
cli = stream['cli']


def login(page, base):
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    reply = page.request.post(base+'/api/auth.php',
                              data={'action':'login', 'email':'artist@example.invalid',
                                    'password':'fixture-only-password'},
                              headers={'X-CSRF-Token': csrf})
    assert reply.status == 200
    return reply.json()['csrf']


@contextlib.contextmanager
def serve(publishers='1', inject_change=False, seconds=2):
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)/'site'
        site.mkdir()
        stream['seed'](site)
        shutil.copyfile(ROOT/'vp3-claim.php', site/'vp3-claim.php')
        shutil.copyfile(ROOT/'vp3-player.php', site/'vp3-player.php')
        for name in ['includes', 'tools']:
            shutil.copytree(ROOT/name, site/name)
        with wave.open(str(site/'storage/media/take.wav'), 'wb') as audio:
            audio.setparams((1, 2, 48000, 0, 'NONE', 'NONE'))
            audio.writeframes(bytes(96000*seconds))
        asset = json.loads(cli(site, """
            $take=sf_media_register_existing_file('storage/media/take.wav','take.wav',1);
            sf_media_attach((int)$take['id'],'track','song-0','master_audio',
                ['public_visible'=>false,'download_allowed'=>false]);
            echo json_encode($take);
        """))
        catalog = site/'data/catalog.json'
        rows = json.loads(catalog.read_bytes())
        rows[0].update(private_master_audio='api/media.php?id='+asset['uuid'],
                       media_private_master_asset=asset['id'],
                       audio_publishing_mode='preview_master_split')
        catalog.write_text(json.dumps(rows))
        worker = ROOT.parent/'software/tools/vp3m/build-edition.mjs'
        env = {'VP3_BUILDER_STORAGE':str(Path(tmp)/'vault'),
               'VP3_BUILDER_WORKER':os.environ.get('VP3_BUILDER_WORKER', str(worker)),
               'SF_VP3_BUILDER_TEST_PUBLISHERS':publishers}
        if inject_change:
            # Change the live catalog original between worker completion and host acceptance.
            shim = site.parent/'worker.mjs'
            shim.write_text("""
                import fs from 'node:fs'
                await import(%s)
                if (process.argv[2] !== 'preflight' && fs.existsSync(new URL('./change',import.meta.url)))
                    fs.appendFileSync(new URL('./site/storage/media/take.wav',import.meta.url),'x')
            """ % json.dumps(Path(env['VP3_BUILDER_WORKER']).resolve().as_uri()))
            env['VP3_BUILDER_WORKER'] = str(shim)
        with patch.dict(os.environ, env), stream['server'](site) as base:
            yield site, base


API = 'admin/api/vp3-builder.php?op='


def action(client, op, data=None, expect=200):
    status, headers, body = client.get(API+op, {
        'Content-Type':'application/json', 'X-VP3-Builder':client.csrf
    }, 'POST' if data is not None else 'GET', json.dumps(data).encode() if data is not None else None)
    assert status == expect, (op, status, body[:200])
    assert 'no-store' in headers['Cache-Control'] and b'storage/media' not in body
    return json.loads(body)


def update(client, op, draft, expect=200, **fields):
    return action(client, op, {'id':draft['id'], 'rev':draft['rev'], **fields}, expect).get('draft')


def protected_routes(site, client):
    for prefix in [b'VP3M', b'VP3P', b'VP3B', b'VP3L']:
        payload = prefix+bytes(120)
        for route, name in [('upload','song.mp3'), ('artwork','picture.jpg'), ('knowledge-upload','report.txt')]:
            data = (b'--boundary\r\nContent-Disposition: form-data; name="file"; filename="'+name.encode()+
                    b'"\r\nContent-Type: text/plain\r\n\r\n'+payload+b'\r\n--boundary--\r\n')
            status, _, body = client.get('admin/api/'+route+'.php',
                {'Content-Type':'multipart/form-data; boundary=boundary','X-CSRF-Token':client.csrf},'POST',data)
            assert status == 422 and b'Protected editions' in body, (status, body[:100])
        with sqlite3.connect(site/'fixture.sqlite') as con:
            key = con.execute("SELECT uuid FROM media_assets WHERE stored_path='storage/media/fixture.mp3'").fetchone()[0]
        file = site/'storage/media/fixture.mp3'
        original = file.read_bytes()
        file.write_bytes(payload)
        assert client.get('api/media.php?id='+key, {'Range':'bytes=0-3'})[0] == 404
        assert cli(site, """
            require_once SF_ROOT.'/api/kunaki-media-transfer.php';
            try{sf_media_detect_type(SF_ROOT.'/storage/media/fixture.mp3','test.txt');exit(2);}
            catch(InvalidArgumentException){}
            try{sf_kunaki_media_descriptor('api/media.php?id=%s','audio');exit(3);}
            catch(RuntimeException){}
        """ % key) == ''
        file.write_bytes(original)
    print('PASS protected signatures on artwork, scan, knowledge, media, range and vinyl routes')


def check_folder(site,admin):
    for n in (1,2):
        with wave.open(str(site/f'storage/media/source{n}.wav'), 'wb') as audio:
            audio.setparams((1, 2, 48000, 0, 'NONE', 'NONE'))
            audio.writeframes(bytes(48000*n))
    first, second = json.loads(cli(site, """
        echo json_encode([sf_media_register_existing_file('storage/media/source1.wav','source1.wav',1),
            sf_media_register_existing_file('storage/media/source2.wav','source2.wav',1)]);
    """))
    available = action(admin,'library')['items']
    assert len(available)==3
    folder = site/'storage/agent-song-drafts/1'
    folder.mkdir(parents=True,exist_ok=True)
    record = {'id':'sd_'+'a'*32, 'owner_id':1, 'title':'Recording group', 'status':'draft',
              'asset_id':first['id'], 'asset_sha256':first['sha256'],
              'imported_asset_ids':[first['id'], second['id']],
              'template_metadata':{'source':{
                  'batch_id':'upload1', 'private_master_sha256':first['sha256'],
                  'source_files':[{'sha256':a['sha256'],'size':a['size_bytes']} for a in (first,second)]}}}
    path = folder/(record['id']+'.json')
    path.write_text(json.dumps(record))
    items = action(admin,'library')['items']
    assert len(items)==2
    choice = next(item for item in items if item['title']=='Recording group')
    draft = action(admin,'create',{'request':'d'*32,'kind':'single','title':'Private'})['draft']
    draft = update(admin,'import',draft,ref=choice['id'],name='Selected take')
    source = draft['tracks'][0]['source']
    assert draft['files'][source]['digest']==first['sha256']
    record['template_metadata']['source']['batch_id']='upload2'
    path.write_text(json.dumps(record))
    update(admin,'prepare',draft,409,source=source)
    record['template_metadata']['source']['batch_id']='upload1'
    path.write_text(json.dumps(record))
    (site/'storage/media/source2.wav').unlink()
    update(admin,'prepare',draft,409,source=source)
    print('PASS private library reuse, selected take identity, changed folder and missing source')


def check_builder_shell(page,base):
    # A private page must retain the signed-in shell while using its own CSP
    # and data requests. It must never boot the dashboard behind Builder.
    assert page.locator('#adminApp .admin-topbar #viewTitle').inner_text() == 'VP3 Builder'
    assert page.locator('#adminCanvas, #adminChatPopup').count() == 0
    assert not page.evaluate("performance.getEntriesByType('resource').some(x => x.name.includes('api/state.php'))")
    assert page.locator('#adminNav [aria-current="page"]').inner_text() == 'VP3 Builder'
    assert page.locator('#adminNav [data-nav-category="music"]').evaluate('(el) => el.open')
    for selector in ['#sidebar', '.admin-topbar']:
        assert page.locator(selector).evaluate('(el) => getComputedStyle(el).backgroundColor') == 'rgb(255, 255, 255)'
    assert page.locator('#vp3-builder').bounding_box()['x'] >= page.locator('#sidebar').bounding_box()['width']
    page.locator('#adminProfileToggle').click()
    page.locator('#adminProfileDropdown').wait_for()
    page.keyboard.press('Escape')
    assert page.locator('#adminProfileToggle').get_attribute('aria-expanded') == 'false'
    for width in [1024,761,320,375]:
        page.set_viewport_size({'width':width,'height':812})
        assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'),width
    page.locator('#sidebarToggle').click()
    assert page.locator('#sidebarToggle').get_attribute('aria-expanded') == 'true'
    assert page.locator('.workspace').evaluate('(el) => el.inert')
    page.keyboard.press('Escape')
    assert page.evaluate('document.activeElement.id') == 'sidebarToggle'
    assert page.locator('#sidebar').evaluate('(el) => el.inert')
    page.locator('#sidebarToggle').click()
    page.locator('#adminNav [data-view="catalog"]').click()
    page.wait_for_url(base+'/admin/?view=catalog')
    page.locator('#catalogTable').wait_for()
    print('PASS private Builder white Admin shell, profile menu, mobile drawer and navigation')


def check_navigation(site,base):
    from playwright.sync_api import sync_playwright
    with sync_playwright() as pw:
        browser=stream['launch'](pw,'chromium')
        try:
            page=browser.new_page(viewport={'width':1380,'height':840},service_workers='block')
            page.set_default_timeout(12000)
            login(page,base)
            for view,selector in [('catalog','#catalogTable [data-track-id="song-0"] td'),
                                  ('releases','[data-release-id="release-0"]')]:
                page.goto(base+'/admin/?view='+view)
                assert page.locator('[data-nav-category="music"] a[href="vp3-builder.php"]').count()==1
                page.locator(selector).first.click()
                page.locator('.breadcrumbs a[href="vp3-builder.php?release=release-0"]').click()
                assert page.locator('body').get_attribute('data-config')
                page.locator('#choices input:checked').wait_for()
                assert 'vp3-builder.php?release=release-0' in page.url
            page.locator('#library #close').click()
            check_builder_shell(page,base)
        finally:
            browser.close()
    print('PASS browser navigation from Admin Catalog and Releases')


def check_builder():
    with serve(inject_change=True) as (site,base):
        admin = stream['Client'](base)
        action(admin,'list',expect=401)
        assert b'id="vp3-builder"' not in admin.get('admin/vp3-builder.php')[2]
        admin.login('listener')
        action(admin,'list',expect=403)
        assert b'id="vp3-builder"' not in admin.get('admin/vp3-builder.php')[2]
        admin.login('artist')
        assert b'VP3 Builder' in admin.get('admin/')[2]
        status,headers,page=admin.get('admin/vp3-builder.php?release=release-0')
        assert status==200 and b'Happier Than Hay' in page and b'id="vp3-builder"' in page
        assert b'id="adminProfileToggle"' in page and b'id="adminNav"' in page
        assert b'Sales disabled' in page and b'id="adminCanvas"' not in page
        assert 'no-store' in headers['Cache-Control']
        assert "script-src 'self'" in headers['Content-Security-Policy'] and 'unsafe-inline' not in headers['Content-Security-Policy']
        assert admin.get(API+'create', {}, 'POST', b'{}')[0] == 403
        assert action(admin,'list')['publish']
        protected_routes(site,admin)
        items = action(admin,'library')['items']
        assert len(items)==1 and items[0]['release']=='release-0'
        ref = items[0]['id']
        original = site/'storage/media/take.wav'
        initial = original.read_bytes()
        catalog = site/'data/catalog.json'
        unchanged = catalog.read_bytes()
        rows = json.loads(unchanged)
        legacy = json.loads(unchanged)
        for key in ('audio_publishing_mode','media_private_master_asset','private_master_audio'):
            del legacy[0][key]
        legacy[0]['metadata']={'source':{'master_sha256':hashlib.sha256(initial).hexdigest()}}
        catalog.write_text(json.dumps(legacy))
        assert action(admin,'library')['items']==items
        legacy[0]['metadata']['source']['master_sha256']='0'*64
        catalog.write_text(json.dumps(legacy))
        assert not action(admin,'library')['items']
        for mode in ['preview_only','vp3_stream_only']:
            rows[0]['audio_publishing_mode']=mode
            catalog.write_text(json.dumps(rows))
            assert not action(admin,'library')['items']
        catalog.write_bytes(unchanged)
        with sqlite3.connect(site/'fixture.sqlite') as con:
            con.execute("UPDATE media_assets SET created_by=2 WHERE stored_path='storage/media/take.wav'")
        assert not action(admin,'library')['items']
        with sqlite3.connect(site/'fixture.sqlite') as con:
            con.execute("UPDATE media_assets SET created_by=1 WHERE stored_path='storage/media/take.wav'")
        print('PASS admin and publisher gates, linked stream, preview-only and owner isolation')
        request = {'request':'a'*32, 'kind':'single', 'title':'Test', 'release':'release-0'}
        draft = action(admin,'create',request)['draft']
        assert action(admin,'create',request)['draft']==draft
        update(admin,'import',draft,409,ref='../../config/store.php')
        project_dir = site/'storage/stem-projects'
        project_dir.mkdir()
        key = hashlib.sha256(b'song-0').hexdigest()
        rpp = project_dir/(key+'.rpp')
        rpp.write_text('private test project')
        project_path = project_dir/(key+'.json')
        project = {'format':'stonefellow.stem-rpp.v1','revision':1,'track_id':'song-0',
                   'source_sha256':hashlib.sha256(rpp.read_bytes()).hexdigest(),
                   'tracks':[{'guid':str(n),'role':'Other','fx':[{}]} for n in range(17)],
                   'routing':{'buses':[{'id':'hidden','muted':True}]}, 'master_fx':[{}]}
        project_path.write_text(json.dumps(project))
        draft = update(admin,'import',draft,ref=ref,name='Offline test')
        source = draft['tracks'][0]['source']
        assert len(draft['sources'][source]['parts'])==19
        edit = json.loads(json.dumps(draft))
        edit['sources'][source]['parts'].pop(17)
        update(admin,'save',draft,422,edit=edit)
        project['tracks'][-1]['mute']=True
        project_path.write_text(json.dumps(project))
        update(admin,'prepare',draft,409,source=source)
        del project['tracks'][-1]['mute']
        project_path.write_text(json.dumps(project))
        rpp.write_text('different')
        update(admin,'prepare',draft,409,source=source)
        rpp.write_text('private test project')
        print('PASS 17 lanes, master effects, hidden return, omitted part, routing and project revision')
        with sqlite3.connect(site/'fixture.sqlite') as con:
            con.execute("UPDATE users SET role='admin' WHERE id=2")
        other = stream['Client'](base)
        other.login('listener')
        assert not action(other,'list')['drafts'] and not action(other,'list')['publish']
        assert not action(other,'library')['items']
        action(other,'open&id='+draft['id'],expect=404)
        with sqlite3.connect(site/'fixture.sqlite') as con:
            con.execute("UPDATE users SET role='user' WHERE id=2")
        action(other,'list',expect=403)
        print('PASS same-site administrator draft isolation and privilege revocation')
        previous = draft
        draft = update(admin,'save',draft,edit={**draft,'notes':'First write'})
        update(admin,'save',previous,409,edit={**previous,'notes':'Conflicting edit'})
        fork = action(admin,'create',{'request':'b'*32,'from':previous['id'],
                                      'edit':{**previous,'notes':'My copy'}})['draft']
        assert fork['id']!=draft['id'] and fork['notes']=='My copy' and not fork['editions']
        assert action(admin,'open&id='+draft['id'])['draft']['notes']=='First write'
        print('PASS stale editor conflict and private recovery copy')
        flag = site.parent/'change'
        flag.touch()
        update(admin,'prepare',draft,409,source=source)
        assert original.read_bytes()==initial+b'x'
        original.write_bytes(initial)
        flag.unlink()
        draft = update(admin,'prepare',draft,source=source)
        approved = {source:draft['files'][source]['preview']['digest']}
        update(admin,'build',draft,409,rights=True,approved={source:'f'*64})
        update(admin,'build',draft,422,rights=False,approved=approved)
        flag.touch()
        update(admin,'build',draft,409,rights=True,approved=approved)
        assert original.read_bytes()==initial+b'x'
        original.write_bytes(initial)
        flag.unlink()
        assert not list((site.parent/'vault').glob('*/editions/*'))
        print('PASS worker races during preparation and packaging, rights and digest requirements')
        draft = update(admin,'build',draft,rights=True,approved=approved)
        first = draft['candidate']
        draft = update(admin,'save',draft,edit={**draft,'notes':'Revised liner notes'})
        assert draft['candidate'] is None
        update(admin,'freeze',draft,409,digest=first['digest'],confirm=True)
        draft = update(admin,'build',draft,rights=True,approved=approved)
        second = draft['candidate']
        assert second['edition']!=first['edition']
        url = API+'file&id='+draft['id']+'&edition='+second['edition']+'&name=media.vp3'
        assert admin.get(url)[0]==404
        freeze = {'digest':second['digest'],'confirm':True}
        rows = json.loads(unchanged)
        rows[0]['credits']='Edited credit'
        catalog.write_text(json.dumps(rows))
        update(admin,'freeze',draft,409,**freeze)
        catalog.write_bytes(unchanged)
        sealed = next((site.parent/'vault').glob('*/editions/*/media.vp3'))
        before = sealed.read_bytes()
        sealed.write_bytes(before+b'x')
        update(admin,'freeze',draft,409,**freeze)
        sealed.write_bytes(before)
        frozen = update(admin,'freeze',draft,**freeze)
        assert update(admin,'freeze',draft,**freeze)==frozen and len(frozen['editions'])==1
        print('PASS changed credit and metadata, candidate invalidation, damaged export, repair and retry')
        catalog.write_text('[]')
        original.unlink()
        status, headers, body = admin.get(url)
        assert status==200 and body==before and hashlib.sha256(body).hexdigest()==second['digest']
        assert admin.get(url,{'Range':'bytes=0-3'})[2]==b'VP3M'
        assert admin.get(url,{'Range':'bytes=999999999-'})[0]==416
        sealed.write_bytes(before+b'x')
        assert admin.get(url)[0]==409
        sealed.write_bytes(before)
        assert admin.get(url)[2]==before
        print('PASS immutable retrieval after delisting, original removal, interruptions and restoration')

    with serve('') as (site,base):
        user=stream['Client'](base)
        user.login('artist')
        assert not action(user,'list')['publish']
        draft=action(user,'create',{'request':'c'*32})['draft']
        update(user,'build',draft,403)
        update(user,'freeze',draft,403)
        print('PASS deny test signing and freeze by default')
        if '--browser' in sys.argv:
            check_navigation(site,base)
        check_folder(site,user)


if __name__=='__main__':
    check_builder()
