"""End-to-end hero generation with a disposable site, simulated Runway and silent test media."""
import base64, json, os, runpy, subprocess, tempfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from playwright.sync_api import expect, sync_playwright

stage=runpy.run_path(str(Path(__file__).with_name('streaming-stage.py')))
fixture=stage['fixture']
seed,cli,server,Client,launch,check=[fixture[k] for k in ('seed','cli','server','Client','launch','check')]
admin_api='admin/api/runway.php'
stage_api='api/streaming-stage.php'
settings={'action':'save','mode':'auto','daily':2,'budget':1000,'voice':'Clint','confirmed':True}
sample={'action':'start','confirmed':True,'scene':'welcome','source':'default'}
query={'action':'match','owner':2,'track':'song-0','source':'default','playing':False}
secret='key_'+'a'*128

def prepare(site, *, intercept_request=None):
    seed(site)
    catalog=site/'data/catalog.json'
    tracks=json.loads(catalog.read_text())
    tracks[0]['genre']='folk'
    tracks[1]['mood']=['electric','arbitrary private content']
    tracks[2]['genre']='Pop'
    tracks[3]['mood']='Dreamy'
    catalog.write_text(json.dumps(tracks))
    subprocess.run(['ffmpeg','-loglevel','error','-f','lavfi','-i','color=c=0x53322a:s=640x272:d=5:r=24',
        '-pix_fmt','yuv420p','-threads','2','-c:v','libx264','-movflags','+faststart',str(site/'test.mp4')],check=True)
    src=site/'api/runway-provider.php'
    code=src.read_text()
    assert 'X-Runway-Version: 2024-11-06' in code and 'https://api.dev.runwayml.com/v1/' in code
    # Intercept only in this private temporary copy. No production override or credentials.
    start=code.index('    $ch=curl_init(')
    end=code.index('\n}',start)
    simulated="""
    if($key!==('key_'.str_repeat('a',128)))throw new SfRunwayError('Invalid key.');
    file_put_contents(SF_ROOT.'/requests',json_encode([$path,$body],JSON_UNESCAPED_SLASHES)."\\n",FILE_APPEND|LOCK_EX);
    $mode=trim((string)@file_get_contents(SF_ROOT.'/response'));
    if($path==='organization'){
        if($mode==='unauthorized')throw new SfRunwayError('Runway connection failed (HTTP 401).',401);
        return ['creditBalance'=>$mode==='empty'?0:1000];
    }
    if($body!==null){
        if($mode==='timeout')throw new SfRunwayTemporary();
        return ['id'=>($path==='image_to_video'?'a':'b').substr(bin2hex(random_bytes(18)),1)];
    }
    if(!str_starts_with($path,'tasks/'))throw new RuntimeException();
    if($mode==='running')return ['status'=>'RUNNING','progress'=>.5];
    if($mode==='failed')return ['status'=>'FAILED','failure'=>'do not expose this'];
    return ['status'=>'SUCCEEDED','output'=>['https://cdn.example.invalid/signed?never-return=1']];
    """
    if not intercept_request:
        code=code[:start]+simulated+code[end:]
    anchor='function sf_runway_download(string $url,string $path,int $limit): void {'
    code=code.replace(anchor,anchor+"""
    if($url!=='https://cdn.example.invalid/signed?never-return=1')throw new RuntimeException();
    copy(SF_ROOT.($limit>3000000?'/test.mp4':'/assets/audio/brief.mp3'),$path);
    return;
    """)
    anchor='function sf_runway_mux(string $base,string $ext): bool {'
    code=code.replace(anchor,anchor+"\n    if(is_file(SF_ROOT.'/no-ffmpeg'))return false;")
    src.write_text(code)
    if intercept_request:
        intercept_request(site)

def calls(site):
    return [json.loads(x) for x in (site/'requests').read_text().splitlines()] if (site/'requests').exists() else []

def progress(site,client,job,admin=True):
    cli(site,"require_once SF_ROOT.'/api/runway-hero.php';sf_runway_update(static function(&$state){foreach($state['jobs'] as &$j)$j['next']=0;});")
    return client.json(admin_api if admin else stage_api,{'action':'poll','id':job['id'],'owner':2})['job']

def finish(site,client,job,admin=True):
    for _ in range(4):
        if job['state']=='ready':break
        job=progress(site,client,job,admin)
    assert job['state']=='ready',job
    return job

def verify(site,base):
    admin=Client(base);admin.login('artist')
    user=Client(base);user.login('listener')
    guest=Client(base);guest.json('api/auth.php')
    assert admin.json(admin_api)['studio']['settings']['mode']=='off'
    assert guest.get(admin_api)[0] in [401,403]
    user.json(admin_api,sample,403)
    bad=Client(base);bad.login('artist');bad.csrf='';bad.json(admin_api,sample,403)
    bad.json(stage_api,query,403)
    guest.json(stage_api,query,409)
    admin.json(admin_api,{'action':'check'},422)
    admin.json('admin/api/ai-providers.php',{'action':'save_provider','provider':'runway','enabled':True,'api_key':secret})
    for field,value in [('confirmed',False),('voice','not-a-preset'),('daily',0),('budget',-1)]:
        admin.json(admin_api,{**settings,field:value},422)
    for field,value in [('source','../config/store.php'),('scene','injected text'),('confirmed',False)]:
        admin.json(admin_api,{**sample,field:value},422)
    assert user.json(stage_api,query)['job']=={'state':'still'} and not calls(site)
    check(True,'admin role, CSRF, ownership, disabled default and source allowlist')
    assert admin.json(admin_api,{'action':'check'})['balance']==1000
    assert calls(site)==[['organization',None]]
    job=admin.json(admin_api,sample)['job']
    assert job['state']=='pending',job
    path,body=calls(site)[1]
    assert path=='image_to_video' and body['duration']==5 and body['model']=='gen4_turbo' and body['ratio']=='1584:672'
    assert base64.b64decode(body['promptImage'].split(',')[1])==(site/'assets/images/streaming-sunset.webp').read_bytes()
    assert admin.json(admin_api,sample)['job']==job
    assert admin.json(admin_api,{'action':'poll','id':job['id']})['job']==job and len(calls(site))==2
    (site/'response').write_text('running')
    job=progress(site,admin,job)
    assert job['state']=='running' and job['progress']==38
    (site/'response').write_text('')
    welcome=finish(site,admin,job)
    assert welcome['audio']=='',welcome
    media=welcome['video'][3:]
    assert guest.get(media)[0]==404 and user.get(media)[0]==404
    assert admin.get(media)[0]==200
    local=site/'storage/runway'/(welcome['id']+'.mp4')
    meta=json.loads(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration:stream=codec_type','-of','json',str(local)]))
    assert set(x['codec_type'] for x in meta['streams'])=={'video','audio'} and abs(float(meta['format']['duration'])-5)<.05
    body=next(b for path,b in calls(site) if path=='text_to_speech')
    assert body['model']=='eleven_multilingual_v2' and body['voice']=={'type':'runway-preset','presetId':'Clint'}
    assert 1<=len(body['promptText'])<=50
    check(True,'balance, original hero bytes, provider progress, polling interval, 5s MP4 with audio, private preview')
    admin.json(admin_api,{**settings,'mode':'library'})
    prev=len(calls(site))
    assert guest.json(stage_api,{**query,'owner':0})['job']=={'state':'still'}
    assert user.json(stage_api,query)['job']=={'state':'still'} and len(calls(site))==prev
    assert guest.get(media)[0]==404 and user.get(media)[0]==404
    status,h,b=admin.get(media,{'Range':'bytes=8-19'})
    assert status==206 and h['Content-Type']=='video/mp4' and b==local.read_bytes()[8:20]
    assert admin.get(media,{'Range':'bytes=999999999-'})[0]==416 and admin.get(media,method='HEAD')[2]==b''
    check(True,'studio samples are admin only and support bounded media byte ranges')
    admin.json(admin_api,settings)
    assert user.json(stage_api,query)['job']=={'state':'still'} and len(calls(site))==prev
    cli(site,"sf_listen_record(2,'sensitive-session','song-1','complete',76,76);")
    def match(extra=''):
        return cli(site,"require_once SF_ROOT.'/api/runway-hero.php';echo json_encode(sf_runway_match(2,['track'=>'song-0',"+extra+"]));")
    assert json.loads(match())[0][0]=='electric',match()
    assert json.loads(match("'view'=>['page'=>'album','id'=>'release-2']"))[0][0]=='bright'
    assert json.loads(match("'playing'=>true"))[0][0]=='acoustic'
    cli(site,"sf_personalization_set_favorite(2,'track','song-0',true);")
    assert json.loads(match())[0][0]=='acoustic'
    cli(site,"sf_personalization_set_favorite(2,'track','song-0',false);sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    assert json.loads(match())==[['acoustic','welcome'],False]
    assert user.json(stage_api,query)['job']=={'state':'still'} and len(calls(site))==prev
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>true]);")
    check(True,'history, favorites, album views and active song affect scene selection only with privacy controls')
    (site/'no-ffmpeg').touch()
    # Two concurrent PHP workers must reserve and submit one studio task.
    def race(_):
        return json.loads(cli(site,"require_once SF_ROOT.'/api/runway-hero.php';echo json_encode(sf_runway_start(['source'=>'default','scene'=>'electric','confirmed'=>true],true,1));"))
    with ThreadPoolExecutor(max_workers=2) as pool:pair=list(pool.map(race,[1,2]))
    assert pair[0]['id']==pair[1]['id'] and len(calls(site))==prev+1
    assert guest.json(stage_api,{**query,'owner':0,'track':'song-1'})['job']=={'state':'still'}
    job=user.json(stage_api,{**query,'prompt':'malicious-override','voice':'override','url':'http://localhost/'})['job']
    assert job=={'state':'still'}
    job=pair[0]
    assert 'stage light' in calls(site)[-1][1]['promptText']
    assert guest.get('api/runway-worker.php')[0]==404
    for _ in range(2):
        cli(site,"require_once SF_ROOT.'/api/runway-hero.php';sf_runway_update(static function(&$s){foreach($s['jobs'] as &$j)$j['next']=0;});")
        subprocess.run([fixture['PHP'],str(site/'api/runway-worker.php')],cwd=site,check=True,capture_output=True)
    done=admin.json(admin_api,{'action':'poll','id':job['id']})['job']
    assert done['state']=='ready' and done['id']==job['id']
    check(True,'CLI recovery completes an already-reserved render after the browser closes')
    audio=done['audio'].removeprefix('../')
    assert audio and admin.get(audio)[1]['Content-Type']=='audio/mpeg'
    assert guest.get(audio)[0]==404 and user.get(audio)[0]==404
    assert user.json(stage_api,{'owner':2,'action':'poll','id':job['id']})['job']=={'state':'still'}
    assert 'never-return' not in json.dumps(done) and 'task' not in done
    raw=(site/'storage/runway/index.json').read_text()+(site/'requests').read_text()
    for word in ['malicious-override','song-1','sensitive-session','listener@example','arbitrary private content','never-return',secret]:
        assert word not in raw,word
    prev=len(calls(site))
    assert guest.json(stage_api,{**query,'owner':0,'track':'song-1'})['job']=={'state':'still'}
    assert user.json(stage_api,{**query,'track':'song-2','playing':True})['job']=={'state':'still'}
    admin.json(admin_api,{**sample,'scene':'acoustic'},422)
    admin.json(admin_api,{**settings,'daily':10,'budget':52})
    admin.json(admin_api,{**sample,'scene':'acoustic'},422)
    assert len(calls(site))==prev
    check(True,'concurrent deduplication, aggregate credit cap, daily limit, data minimization and separate voice fallback')
    stage['publish'](site)
    assert admin.get(media)[0]==404 and guest.get(media)[0]==404 and user.json(stage_api,query)['job']['state']=='still'
    state=admin.json(admin_api,{**settings,'daily':10})['studio']
    assert len(state['sources'])==2
    key=next(iter(state['sources']))
    (site/'response').write_text('timeout')
    request={**sample,'source':key}
    failed=admin.json(admin_api,request)['job']
    assert failed['state']=='failed'
    assert admin.json(admin_api,request)['job']==failed and len(calls(site))==prev+1
    img=calls(site)[-1][1]['promptImage']
    assert base64.b64decode(img.split(',')[1])==(site/'storage/media/ember.webp').read_bytes()
    admin.json(admin_api,{'action':'remove','id':failed['id']})
    (site/'response').write_text('failed')
    job=admin.json(admin_api,request)['job']
    job=progress(site,admin,job)
    assert job['state']=='failed' and 'do not expose' not in json.dumps(job)
    admin.json(admin_api,{'action':'remove','id':job['id']})
    (site/'response').write_text('')
    check(True,'banner withdrawal, managed source, no automatic resubmit after timeout, safe failure handling and removal')
    return admin,user,guest

def browser_test(site,base,admin,browser):
    errors=[];other=[]
    page=browser.new_page(viewport={'width':1440,'height':900},service_workers='block')
    page.set_default_timeout(12000)
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.on('request',lambda r:other.append(r.url) if r.url.startswith('http') and not r.url.startswith(base+'/') else None)
    def login(page,name):
        csrf=page.request.get(base+'/api/auth.php').json()['csrf']
        assert page.request.post(base+'/api/auth.php',data={'action':'login','email':name+'@example.invalid',
                'password':'fixture-only-password'},headers={'X-CSRF-Token':csrf}).ok
    login(page,'artist')
    page.goto(base+'/admin/?view=ai')
    page.locator('[data-ai-tab="runway"]').click()
    studio=page.locator('#runwayStudio')
    studio.wait_for()
    page.locator('#runwayCheck').click()
    expect(page.locator('#runwayNote')).to_contain_text('1,000 API credits')
    for width in [1440,390,320,1440]:
        page.set_viewport_size({'width':width,'height':900})
        studio.scroll_into_view_if_needed()
        assert studio.evaluate('e=>Array.from(e.querySelectorAll("input,select,button")).every(item=>item.getBoundingClientRect().right<=innerWidth+1)'),width
    if os.getenv('SF_RUNWAY_CAPTURE'):studio.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-admin.png')
    page.locator('#runwaySettings [name=mode]').select_option('library')
    page.locator('#runwaySettings button').click()
    expect(page.locator('#runwayNote')).to_have_text('Hero settings saved.')
    assert admin.json(admin_api)['studio']['settings']['mode']=='library'
    (site/'no-ffmpeg').unlink()
    page.locator('[data-ai-tab="samples"]').click()
    expect(page.locator('#runwaySettings')).to_be_hidden()
    page.locator('#runwayCreate').click()
    page.locator('.sf-admin-confirm-accept').click()
    expect(studio.locator('.runway-create progress')).to_be_visible()
    expect(studio.locator('.runway-create video')).to_be_attached(timeout=22000)
    if os.getenv('SF_RUNWAY_CAPTURE'):studio.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-preview.png')
    assert 'never-return' not in page.content() and secret not in page.content()
    check(True,'Admin connection, responsive settings, confirmed preview, real-time poll, saved library')
    page.close()
    page=browser.new_page(viewport={'width':1440,'height':900},service_workers='block')
    page.set_default_timeout(13000)
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.on('request',lambda r:other.append(r.url) if r.url.startswith('http') and not r.url.startswith(base+'/') else None)
    login(page,'listener')
    page.goto(base)
    page.locator('.stream-backdrop img').first.wait_for()
    requests=[]
    page.on('request',lambda req:requests.append(req.post_data_json['action'])
            if req.method=='POST' and req.url.endswith('/'+stage_api) else None)
    page.click('[aria-label="Pause banners"]')
    page.click('#hero [data-action=toggle]')
    page.wait_for_function("document.querySelector('#persistentAudio').currentTime>.2")
    page.evaluate("""() => {
        window.original=document.querySelector('#persistentAudio');
        window.before=original.currentTime;window.interrupted=false;
        for(const name of ['pause','seeking','loadstart','emptied']) original.addEventListener(name,()=>window.interrupted=true);
    }""")
    count=len(calls(site))
    page.mouse.move(740,220)
    page.mouse.wheel(0,90)
    toggle=page.locator('#hero [data-action=stage]')
    expect(toggle).to_have_attribute('aria-expanded','true')
    expect(page.locator('.stage-library-empty')).to_be_visible()
    expect(page.locator('#hero video,.stage-library')).to_have_count(0)
    if os.getenv('SF_RUNWAY_CAPTURE'):page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-hero.png')
    assert page.evaluate('original===document.querySelector("audio")&&!interrupted&&original.currentTime>before')
    assert requests==['library'] and len(calls(site))==count
    for width in [971,1024,1280,1440]:
        page.set_viewport_size({'width':width,'height':840})
        assert page.evaluate("""() => {
            const rect=q=>document.querySelector(q).getBoundingClientRect();
            const controls=rect('.stage-library-empty'), action=rect('#hero .hero-actions'), transport=rect('.banner-transport');
            return action.bottom<=controls.top && (controls.right<=transport.left||controls.bottom<=transport.top)
                && controls.bottom<=rect('#hero').bottom;
        }"""),width
    # WebKit's locator auto-scroll can return to y=0 and collapse the scroll-open
    # stage before the click. Click the visible control at its on-screen position.
    page.wait_for_function("!document.querySelector('#hero').getAnimations({subtree:true}).some(a=>a.playState==='running')")
    expect(toggle).to_have_attribute('aria-expanded','true')
    bounds=toggle.bounding_box()
    page.mouse.click(bounds['x']+bounds['width']/2,bounds['y']+bounds['height']/2)
    expect(toggle).to_have_attribute('aria-expanded','false')
    page.wait_for_function("!document.querySelector('#hero').getAnimations({subtree:true}).some(a=>a.playState==='running')")
    expect(page.locator('#hero video')).to_have_count(0)
    check(True,'scroll expansion with an empty account never plays the studio sample or interrupts music')
    admin.json(admin_api,{**settings,'daily':10})
    (site/'no-ffmpeg').touch()
    page.click('[aria-label="Next banner"]')
    page.wait_for_function("!document.querySelector('#hero').getAnimations({subtree:true}).some(a=>a.playState==='running') && document.querySelectorAll('.stream-backdrop img').length===1")
    toggle.click()
    expect(toggle).to_have_attribute('aria-expanded','true')
    expect(page.locator('.stage-library-empty')).to_be_visible()
    assert len(calls(site))==count
    assert not page.locator('#hero video').count()
    key=list(admin.json(admin_api)['studio']['sources'])[1]
    clip=finish(site,admin,admin.json(admin_api,{**sample,'source':key})['job'])
    assert clip['audio']
    toggle.click()
    toggle.click()
    expect(page.locator('.stage-library-empty')).to_be_visible()
    body=next(b for path,b in calls(site)[count:] if path=='image_to_video')
    assert base64.b64decode(body['promptImage'].split(',')[1])==(site/'storage/media/lunar.webp').read_bytes()
    assert not page.locator('#hero video,.stage-library').count()
    assert page.evaluate('original.currentTime>before && !interrupted')
    assert len([1 for path,b in calls(site)[count:] if b])==2
    toggle.click()
    page.emulate_media(reduced_motion='reduce')
    page.wait_for_function("matchMedia('(prefers-reduced-motion: reduce)').matches && document.querySelector('#hero [data-action=stage]').getAttribute('aria-expanded')==='false'")
    toggle.click()
    expect(page.locator('.stage-library-empty')).to_be_visible()
    page.set_viewport_size({'width':390,'height':844})
    expect(toggle).to_have_attribute('aria-expanded','false')
    count=len(calls(site))
    toggle.click()
    expect(page.locator('.stage-library-empty')).to_be_visible()
    for width,height in [(320,568),(390,844),(414,896),(768,1024)]:
        page.set_viewport_size({'width':width,'height':height})
        assert page.evaluate("""() => {
            const box=q=>document.querySelector(q).getBoundingClientRect();
            const panel=box('.stage-library-empty');
            return box('#hero .hero-actions').bottom<=panel.top && panel.bottom<box('#player').top &&
                panel.left>=0 && panel.right<=innerWidth;
        }"""),width
    assert not page.locator('#hero video,.stage-library').count()
    toggle.click()
    expect(page.locator('.stage-library-empty')).not_to_be_visible()
    assert len(calls(site))==count and page.evaluate('!interrupted && original.currentTime>before')
    assert set(requests)=={'library'},requests
    check(True,'different banners and reduced motion keep studio video and narration out of the private stage')
    assert not errors and not other,(errors,other)
    check(True,'manual mobile stage opening spends no credits and contacts no external services')
    page.close()

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site=Path(temp)
        prepare(site)
        with server(site) as base:
            admin,user,guest=verify(site,base)

            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:browser_test(site,base,admin,browser)
                finally:browser.close()
