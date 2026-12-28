"""Private, temporary site with real PHP routing and a loopback-only simulated VP3.
Only silent test audio is used. No live account, music or VP3 instance is required.
"""
import hashlib
import json
import re
import runpy
import tempfile
import time
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

app=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
api='https://vp3.example.com/api/music-provider-v1.php'
identity=dict(installation_id='11111111-1111-4111-8111-111111111111',site_id='22222222-2222-4222-8222-222222222222')
recording='33333333-3333-4333-8333-333333333333'
asset='44444444-4444-4444-8444-444444444444'
play='55555555-5555-4555-8555-555555555555'
session='66666666-6666-4666-8666-666666666666'
grant='mhg1.test.'+'a'*64
sha=lambda value:hashlib.sha256(value).hexdigest()

def seed(site):
    uuid=app['seed'](site)
    # This value comes from a separate silent audio file, with a distinct digest and duration.
    full=(site/'storage/media/fixture.mp3').read_bytes()
    preview=(site/'assets/audio/brief.mp3').read_bytes()
    original=(site/'data/catalog.json')
    songs=json.loads(original.read_text())
    songs[0].update(price=3,podEligible=True,private_master_audio='assets/audio/private-only.mp3')
    # Retain each original on disk. Reset last-access time to detect MIME and hash reads.
    retained=[site/'storage/media/fixture.mp3',site/'assets/audio/variable.mp3']
    for index,song in enumerate(songs[:2]):
        song['vp3_hosted']=dict(identity,workspace_id=3,site_revision=2,verified_ms=100,recording_id=recording if index==0 else session,asset_id=asset,
            source_key=sha(('stoneward-track:'+song['id']).encode()),sha256=sha(retained[index].read_bytes()))
    original.write_text(json.dumps(songs))
    from os import utime
    for f in retained:utime(f,(1000,1000))
    secret=app['cli'](site,"require_once SF_ROOT.'/api/ai.php';echo sf_ai_encrypt('vmp1_'.str_repeat('f',64));")
    con=dict(identity,workspace_id=3,site_revision=2,provider_url=api,credential_payload=secret,state='ready',recording_ids=[recording],
             origin='https://artist.example.com',selection_revision=4,
             recovery={recording:sha(('song-0:'+sha(full)).encode())})
    imports={identity['installation_id']+':'+recording:dict(site_id=identity['site_id'],track_id='song-0',hosted=True,
        audio_sha256=sha(full),asset_id=asset,local_stream=True,availability='ready')}
    state=dict(schema='stoneward_vp3_music_v1',revision=1,connection=con,imports=imports,receipts=[],pending=None)
    path=site/'storage/vp3-music/state.json'
    path.parent.mkdir(parents=True,exist_ok=True)
    path.write_text(json.dumps(state))
    # This PHP function exists only inside the disposable site. It cannot be selected over HTTP.
    with (site/'api/bootstrap.php').open('a') as f:
        f.write("""
function sf_vp3_music_runtime_context():array {
    return ['transport'=>static function($url,$method,$body,$bearer) {
        if($method!=='POST'||$body['action']!=='hosted.grant'||$body['origin']!=='https://artist.example.com'
            ||$bearer!=='vmp1_'.str_repeat('f',64))throw new RuntimeException('Unexpected grant call.');
        $reply=json_decode(file_get_contents(SF_ROOT.'/provider.json'),true);
        if(isset($reply['error']))return $reply['error'];
        if(($reply['test']??false)!==($body['site_test']??false))throw new RuntimeException('Incorrect site test classification');
        $mode=$body['mode'];
        return ['status'=>200,'body'=>$reply[$mode]];
    }];
}
""")
    provider={}
    for mode,body in [('full',full),('preview',preview)]:
        provider[mode]=dict(ok=True,protocol='vp3_music_provider_v1',installation_id=identity['installation_id'],
            site=dict(site_id=identity['site_id'],workspace_id=3,origin=con['origin'],environment='production',verified_ms=10,
                      status='active',selection_revision=4,revision=2),recording_id=recording,asset_id=asset,
            mode=mode,play_id=play,hosted_grant=grant,expires_ms=int(time.time()+120)*1000,sha256=sha(body),
            mime='audio/mpeg',byte_size=len(body))
    (site/'provider.json').write_text(json.dumps(provider))
    return uuid,path,state,retained,dict(preview=preview,full=full)

def checks(site,base,uuid,path,state,retained,media):
    guest=app['Client'](base); member=app['Client'](base); member.login('listener')
    sources=['api/vp3-music-source.php?track_id=song-0','api/canvas-audio.php?action=stream&track_id=song-0']
    urls=['api/media.php?id='+uuid,'api/media.php?id='+uuid+'&variant=original','api/media.php?id='+uuid+'&download=1',
        'api/streaming-file.php?file=assets/audio/variable.mp3',
        'api/canvas-audio.php?action=source&track_id=song-0','api/canvas-audio.php?action=source&track_id=song-1',
        'api/vp3-recovery.php?track_id=song-0&digest='+sha(media['full'])+'&recording='+recording]
    for client,mode in [(guest,'preview'),(member,'full')]:
        rows=client.json('api/site-data.php')['catalog']
        target=rows[0]
        assert not target['audio'] and target['vp3_hosted'] is True and target['audio_source']['recording_id']==recording
        assert target['price']==3 and target['podEligible']
        assert uuid not in json.dumps(target) and 'private-only' not in json.dumps(target)
        assert not rows[1]['audio']
        scoped=client.json('api/site-data.php?playback=hosted')['hosted']
        assert scoped[0]['id']=='song-0' and 'sha256' not in json.dumps(scoped)
        for url in urls:
            for method,headers in [('HEAD',{}),('GET',{}),('GET',{'Range':'bytes=0-1'})]:
                status,_,_=client.get(url,headers,method)
                assert status==404,(url,method,status)
        for url in sources:
            src=client.json(url)['source']
            assert src['mode']==mode and src['sha256']==sha(media[mode]) and src['hosted_grant']==grant
            assert 'recovery_sha256' not in src and 'credential' not in json.dumps(src)
        assert client.get('api/vp3-music-source.php?track_id=song-1')[0]==404
    print('PASS public catalog, guest preview, signed-in full, Canvas, media, legacy, aliases, range/HEAD and recovery')
    for invalid in [None,dict(state,connection=None),dict(state,imports={}),dict(state,connection=dict(state['connection'],recording_ids=[])),
                    dict(state,connection=dict(state['connection'],unavailable_ids=[recording]))]:
        if invalid is None:path.unlink()
        else:path.write_text(json.dumps(invalid))
        for url in sources:assert member.get(url)[0]!=200
        assert member.get(urls[0])[0]==404
        assert not guest.json('api/site-data.php')['catalog'][0]['audio']
        html=member.get('')[2]
        assert uuid.encode() not in html and b'assets/audio/variable.mp3' not in html
    path.write_text(json.dumps(state))
    original=(site/'provider.json').read_text()
    admin=app['Client'](base);admin.login('artist')
    (site/'provider.json').write_text(json.dumps(dict(json.loads(original),test=True)))
    for url in sources:
        assert admin.json(url)['source']['mode']=='full'
    assert guest.get(sources[0]+'&site_test=1')[0]==405
    for status in (401,403,429,503):
        failed=dict(status=status,content_type='text/html',body='PRIVATE',headers={'retry-after':'47','cf-ray':'1234567890abcdef'})
        (site/'provider.json').write_text(json.dumps(dict(error=failed)))
        result,headers,body=member.get(sources[0])
        assert result==status and json.loads(body)['retryable']==(status in (429,503)),(result,status)
        assert b'PRIVATE' not in body and b'1234567890abcdef' not in body and b'hosted_grant' not in body
        assert headers.get('Retry-After')==('47' if status in (429,503) else None)
    print('PASS server-only admin test and public grant status, retry deadline and diagnostic redaction')
    for key,value in [('asset_id',session),('mode','preview'),('sha256','b'*64),('expires_ms',0),('hosted_grant','bad')]:
        change=json.loads(original)
        change['full'][key]=value
        (site/'provider.json').write_text(json.dumps(change))
        assert member.get(sources[0])[0]==404,key
    (site/'provider.json').write_text(original)
    assert all(f.stat().st_atime==1000 for f in retained)
    print('PASS missing, disconnected, deselected, unavailable and mismatched grant states without reading originals')

def browser_check(browser,base,width,media,member):
    mode='full' if member else 'preview'
    body=media[mode]; digest=sha(body)
    page=browser.new_page(viewport=dict(width=width,height=844),is_mobile=width<600,has_touch=width<600,service_workers='block')
    page.set_default_timeout(8000)
    errors=[];visits=[];begins=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    def route(r):
        url=r.request.url
        if url.startswith(base+'/'):
            if any(part in url for part in ['/media.php?id=', '/streaming-file.php?', '/vp3-recovery.php','/audio/']):
                visits.append(url)
            return r.continue_()
        cors={'Access-Control-Allow-Origin':base,'Access-Control-Allow-Headers':'Content-Type, Authorization, Range',
              'Access-Control-Allow-Methods':'POST, OPTIONS, GET','Access-Control-Expose-Headers':'Content-Range, ETag'}
        if not url.startswith('https://vp3.example.com/api/'):return r.abort()
        if r.request.method=='OPTIONS':return r.fulfill(status=204,headers=cors)
        if url.startswith(api):
            b=r.request.post_data_json
            if b['action']=='playback.begin':begins.append(b)
            ticket='https://vp3.example.com/api/music-provider-media-v1.php?ticket=mpd1.test'
            reply=dict(ok=True,protocol='vp3_music_provider_v1',session_id=session,play_id=play,
                site_id=identity['site_id'],recording_id=recording,mode=mode,asset_id=asset,
                identity=dict(provider_id=identity['installation_id']),accepted_seq=b.get('seq',0),accepted_played_ms=0,
                media=dict(url=ticket,ticket_expires_ms=int(time.time()+300)*1000,byte_size=len(body),mime='audio/mpeg',etag='"sha256-'+digest+'"'))
            return r.fulfill(json=reply,headers=cors)
        assert urlsplit(url).path=='/api/music-provider-media-v1.php'
        cors.update({'Accept-Ranges':'bytes','ETag':'"sha256-'+digest+'"','Content-Type':'audio/mpeg'})
        interval=re.match(r'bytes=(\d+)-(\d*)$',r.request.headers.get('range',''))
        if interval:
            start=int(interval[1]);end=min(len(body)-1,int(interval[2] or len(body)-1))
            cors['Content-Range']=f'bytes {start}-{end}/{len(body)}'
            return r.fulfill(status=206,body=body[start:end+1],headers=cors)
        return r.fulfill(body=body,headers=cors)
    page.context.route('**/*',route)
    if member:
        csrf=page.request.get(base+'/api/auth.php').json()['csrf']
        assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
            data=dict(action='login',email='listener@example.invalid',password='fixture-only-password')).ok
    page.goto(base+'/?view=music')
    page.click('[data-song=song-0] .row-play')
    page.wait_for_function('document.querySelector("#persistentAudio").currentTime>0')
    audio=page.locator('#persistentAudio')
    assert (audio.get_attribute('src') or '').startswith('https://vp3.example.com/api/music-provider-media-v1.php')
    assert len(begins)==1 and begins[0]['hosted_grant']==grant and begins[0]['play_id']==play
    assert not visits and not errors,(visits,errors)
    page.close()
    print('PASS',width,mode,'actual browser playback through VP3 ticket only')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        uuid,path,state,retained,media=seed(site)
        with app['server'](site) as base:
            checks(site,base,uuid,path,state,retained,media)
            with sync_playwright() as pw:
                for name,width in [('chromium',1440),('webkit',375)]:
                    browser=app['launch'](pw,name)
                    try:
                        for member in [False,True]:browser_check(browser,base,width,media,member)
                    finally:browser.close()
            assert all(f.stat().st_atime==1000 for f in retained)
