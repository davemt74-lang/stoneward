"""Admin publishing, isolated AI transports, permission checks and real streaming UI."""
import json, os, runpy, sqlite3, tempfile, uuid
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

fixture=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,cli,server,Client,launch,check=[fixture[k] for k in ('seed','cli','server','Client','launch','check')]
config='admin/api/streaming-banners.php'
studio='admin/api/image-generation.php'

def setup(site):
    seed(site)
    catalog=site/'data/catalog.json'
    tracks=json.loads(catalog.read_text())
    tracks[0]['story']='Quiet waves on the water. Private marker 7.'
    tracks[1]['metadata']={'genre':'DESERT-rock'}
    tracks[2]['mood']=['tranquil']
    tracks[-1]['mood']=['desert']
    tracks[-2]['mood']=['water']
    tracks[-3]['mood']=['water']
    catalog.write_text(json.dumps(tracks))
    cli(site,"""require_once SF_ROOT.'/api/agent-runtime.php';require_once SF_ROOT.'/api/image-generation-core.php';
        sf_ai_save_provider('openai',['enabled'=>true,'api_key'=>'sk-fixture-no-network','model'=>'fixture-model']);
        sf_image_gen_save_settings(['enabled'=>true,'model'=>'gpt-image-1.5','daily_cap'=>4]);""")
    # Replace transports in this temporary installation only. Keep real validation, consent, ledger and asset storage.
    for name,signature,reply in [
        ('story-inference-worker-core.php','function sf_inference_transport(', """
            if(!str_contains($body['instructions'],'musical genres'))throw new RuntimeException('No music instructions');
            file_put_contents(SF_ROOT.'/calls','analysis'.PHP_EOL,FILE_APPEND);
            return ['output_text'=>json_encode(['analysis'=>['description'=>'A still ocean','visible_text'=>'Private OCR',
                'objects'=>['waves'],'colors'=>['indigo'],'style'=>'Dreamlike','scene'=>'Ocean',
                'tags'=>['calm','water','CALM'],'uncertainties'=>[]]]),'usage'=>['input_tokens'=>5,'output_tokens'=>2]];"""),
        ('image-generation-core.php','function sf_image_gen_provider_request(', """
            $hashes=array_map(static fn($image)=>hash('sha256',base64_decode(explode(',',$image['image_url'])[1])), $payload['images']??[]);
            file_put_contents(SF_ROOT.'/calls',json_encode([$endpoint,$hashes,$payload['size']]).PHP_EOL,FILE_APPEND);
            return ['data'=>[['b64_json'=>base64_encode(file_get_contents(SF_ROOT.'/assets/images/streaming-sunset.webp'))]],
                'usage'=>['input_tokens'=>7,'output_tokens'=>4]];""")]:
        path=site/'api'/name
        source=path.read_text()
        offset=source.index('{',source.index(signature))+1
        path.write_text(source[:offset]+reply+source[offset:])

def snap(page,name):
    if os.getenv('SF_BANNER_SHOTS'):
        page.evaluate("()=>Promise.all(Array.from(document.images).filter(i=>i.complete&&i.naturalWidth).map(i=>i.decode().catch(()=>{})))")
        page.screenshot(path=str(Path(os.environ['SF_BANNER_SHOTS'])/(name+'.png')))

def run(site,base,admin_page,public):
    admin=Client(base);admin.login('artist')
    guest=Client(base)
    user=Client(base);user.login('listener')
    initial=admin.json(config)['settings']
    assert initial['images']==[]
    save={**initial,'action':'save','confirmed':True}
    for body in [None,save]:
        user.json(config,body,403)
    assert guest.get(config)[0] in (401,403)
    bad=Client(base);bad.login('artist');bad.csrf=''
    bad.json(config,save,403)
    admin.json(config,{**save,'confirmed':False},422)
    admin.json(config,{**save,'seconds':2},422)
    check(True,'admin-only settings, CSRF, explicit publication and interval validation')
    public.goto(base)
    expect(public.locator('#hero')).to_be_visible()
    check(public.locator('.stream-backdrop,.banner-transport').count()==0,'original hero when no banner is configured')
    page=admin_page
    page.on('dialog',lambda d:d.accept())
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',data={'action':'login','email':'artist@example.invalid',
        'password':'fixture-only-password'},headers={'X-CSRF-Token':csrf}).ok
    page.goto(base+'/admin/?view=settings')
    page.click('#settings-tab-banners')
    expect(page.locator('#uploadBanner')).to_be_visible()
    folder=site/'assets/images'
    sources=[folder/('agent-atmosphere-'+s+'.webp') for s in ['ember','lunar']]
    page.set_input_files('#bannerFiles',sources)
    expect(page.locator('#bannerStatus')).to_contain_text('2 added')
    page.set_input_files('#bannerFiles',sources[0])
    expect(page.locator('#bannerStatus')).to_contain_text('already')
    expect(page.locator('#bannerStrip button')).to_have_count(2)
    rows=admin.json(config+'?library=1')['images']
    assert len(rows)==2
    by_name={r['title']:r for r in rows}
    ember=next(v for k,v in by_name.items() if 'ember' in k)
    lunar=next(v for k,v in by_name.items() if 'lunar' in k)
    def visible(asset):return guest.get('api/media.php?id='+asset['uuid'])[0]==200
    check(not visible(ember) and not visible(lunar),'multi-upload and deduplication leave files private until saved')
    page.click('[data-pick="0"]')
    page.fill('#bannerTags','desert, country')
    page.uncheck('#enableBanner')
    page.click('[data-pick="1"]')
    page.fill('#bannerTags','midnight')
    page.click('#analyzeBanner')
    expect(page.locator('#bannerStatus')).to_contain_text('Review the keywords')
    page.click('#analyzeBanner')
    expect(page.locator('#bannerStatus')).to_contain_text('Review the keywords')
    assert page.input_value('#bannerTags')=='midnight, calm, water, waves, indigo'
    assert (site/'calls').read_text().splitlines()==['analysis']
    check(True,'one analysis merges editable mood keywords and a repeated request reuses saved analysis')
    page.locator('#bannerFocus').evaluate("el=>{el.value='67';el.dispatchEvent(new Event('input'))}")
    page.click('#settings-tab-site');page.click('#settings-tab-banners')
    expect(page.locator('#bannerFocus')).to_have_value('67')
    def publish():
        page.click('#saveBanners')
        expect(page.locator('#bannerStatus')).to_contain_text('settings saved')
        expect(page.locator('#saveBanners')).to_be_disabled()
    publish()
    admin.json(config,save,409)
    check(visible(lunar) and not visible(ember),'only enabled images become public and a stale save cannot replace them')
    def shown(asset):
        public.wait_for_function("""uuid=>{const el=document.querySelector('.stream-backdrop img:last-child');
            return el&&el.naturalWidth&&el.src.includes(uuid)}""",arg=asset['uuid'])
    public.reload();shown(lunar)
    assert public.locator('.banner-transport').count()==0
    assert '67%' in public.locator('.stream-backdrop img').get_attribute('style')
    assert all(s not in public.content() for s in ['Private OCR','Private marker','midnight',ember['uuid']])
    check(True,'single banner has no slideshow controls and source text and disabled images are private')
    page.click('[data-pick="0"]');page.check('#enableBanner')
    page.fill('#bannerSeconds','5');page.click('#bannerRight');publish()
    settings=admin.json(config)['settings']
    assert [a['id'] for a in settings['images']]==[lunar['id'],ember['id']]
    for invalid in [[lunar,lunar],[{**lunar,'id':1}],[{**lunar,'uuid':ember['uuid']}]]:
        data=[{**a,'enabled':True,'keywords':[],'focus':50} for a in invalid]
        admin.json(config,{**save,'revision':settings['revision'],'images':data},422)
    page.click('#bannerPhone')
    snap(page,'admin-preview')
    page.click('#bannerWide')
    public.reload();shown(lunar)
    scores=public.evaluate("JSON.parse(document.querySelector('#library').textContent).banners.scores")
    assert scores['song-0'][0]>0 and scores['song-1'][1]>0 and scores['song-2'][0]>0
    assert not set(scores).difference({'song-0','song-1','song-2'})
    check(True,'song story, metadata genre and related mood words match only playable public songs')
    snap(public,'music')
    public.click('[aria-label="Pause banners"]')
    public.click('[aria-label="Next banner"]');shown(ember)
    public.click('[aria-label="Previous banner"]');shown(lunar)
    public.click('[aria-label="Resume banners"]');shown(ember)
    public.click('[aria-label="Pause banners"]')
    public.click('#hero [data-action="toggle"]')
    public.wait_for_function("!document.querySelector('audio').paused")
    shown(lunar)
    public.click('[data-song="song-1"] [data-action="select"]')
    shown(ember)
    public.wait_for_function("!document.querySelector('audio').paused && document.querySelector('audio').currentTime > .2")
    before=public.evaluate("document.querySelector('audio').currentTime")
    public.click('[aria-label="Next banner"]');shown(lunar)
    assert public.evaluate("document.querySelector('audio').currentTime")>=before
    check(True,'automatic and manual changes preserve playback and selecting a new track reprioritizes images')
    public.emulate_media(reduced_motion='reduce')
    public.set_viewport_size({'width':390,'height':844});public.reload();shown(lunar)
    expect(public.locator('[aria-label="Resume banners"]')).to_be_visible()
    snap(public,'phone')
    for width in (320,390,768,1024,1440):
        public.set_viewport_size({'width':width,'height':850})
        assert public.evaluate("""()=>{const r=s=>document.querySelector(s).getBoundingClientRect();
           const p=r('.banner-transport'),text=document.createRange();
           text.selectNodeContents(document.querySelector('#hero .eyebrow'));
           return document.body.scrollWidth<=innerWidth&&[text.getBoundingClientRect(),r('#hero h1'),r('.hero-actions')].every(box=>
             p.bottom<=box.top||p.left>=box.right||p.top>=box.bottom);
           }"""),width
    check(True,'reduced motion and desktop, tablet and phone layout')
    session=public.context.new_cdp_session(public)
    try:
        for w,h,top,side in [(414,896,44,0),(896,414,0,44),(390,844,59,0),(844,390,0,47)]:
            public.set_viewport_size({'width':w,'height':h})
            session.send('Emulation.setSafeAreaInsetsOverride',{'insets':{'top':top,'left':side,'right':side,'bottom':20}})
            assert public.evaluate("""([top,side])=>{
                window.scrollTo({top:0,behavior:'instant'});
                const box=s=>document.querySelector(s).getBoundingClientRect();
                const controls=Array.from(document.querySelectorAll('.banner-transport button'));
                return box('#hero').top>=top&&box('#hero .hero-text').left>=side&&controls.length===3&&controls.every(el=>{
                    const r=el.getBoundingClientRect();
                    return r.top>=box('.mast').bottom&&r.left>=side&&r.right<=innerWidth-side&&r.bottom<box('#player').top&&
                      el.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));
                });
            }""",[top,side]),(w,h,top,side)
        check(True,'banner transport clears the phone notch and remains tappable through rotation')
    finally:
        session.send('Emulation.setSafeAreaInsetsOverride',{'insets':{}})
        session.detach()
    # The streaming library owns history and privacy. Exercise both switches independently.
    csrf=public.request.get(base+'/api/auth.php').json()['csrf']
    assert public.request.post(base+'/api/auth.php',data={'action':'login','email':'listener@example.invalid',
        'password':'fixture-only-password'},headers={'X-CSRF-Token':csrf}).ok
    public.goto(base)
    public.click('[data-song="song-1"] [data-action="select"]')
    public.wait_for_function("!document.querySelector('audio').paused && document.querySelector('audio').currentTime>1.1")
    public.click('#play')
    public.wait_for_function("""async()=>{const r=await (await fetch('api/streaming-library.php')).json();
        return r.history.some(h=>h.track==='song-1');}""",polling=300)
    public.reload()
    shown(ember)
    assert user.json('api/streaming-library.php')['personalizationEnabled']
    assert admin.json('api/streaming-library.php')['history']==[]
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    with public.expect_response('**/api/streaming-library.php') as response:
        public.reload()
    result=response.value.json()
    assert result['history'] and not result['personalizationEnabled']
    expect(public.locator('text=Recently played').first).to_be_visible()
    shown(lunar)
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>false,'personalization_enabled'=>true]);")
    with public.expect_response('**/api/streaming-library.php') as response:
        public.reload()
    result=response.value.json()
    assert not result['history'] and not result['historyEnabled']
    shown(lunar)
    check(True,'recent plays influence first image only with both privacy switches on')
    # Use private sources for a single approved paid workflow. Only AI transports are replaced.
    page.click('#removeBanner');page.click('#removeBanner');publish()
    assert not visible(lunar) and not visible(ember)
    page.click('#browseBanners')
    expect(page.locator('#bannerPicker')).to_be_visible()
    page.fill('#bannerSearch','ember')
    expect(page.locator('#bannerChoices button')).to_have_count(1)
    page.click('#bannerChoices button')
    page.click('#acceptPick')
    expect(page.locator('#bannerStrip button')).to_have_count(1)
    page.click('#removeBanner')
    page.click('#createBanner')
    page.fill('#bannerPrompt','A glowing canyon and a ribbon of blue at twilight')
    page.click('#bannerRefs')
    for row in [lunar,ember]:page.click('[data-asset="'+str(row['id'])+'"]')
    snap(page,'reference-picker')
    page.click('#acceptPick')
    page.click('#generateBanner')
    expect(page.locator('#bannerStudioStatus')).to_contain_text('Confirm permission')
    assert (site/'calls').read_text().splitlines()==['analysis']
    page.check('#bannerConsent');page.click('#generateBanner')
    expect(page.locator('#bannerStudioStatus')).to_contain_text('Inspect this private preview')
    page.wait_for_function("document.querySelector('#bannerOutput img').naturalWidth")
    records=(site/'calls').read_text().splitlines()
    assert len(records)==2
    url,sent,size=json.loads(records[1])
    with sqlite3.connect(site/'fixture.sqlite') as db:
        hashes=[db.execute('SELECT sha256 FROM media_assets WHERE id=?',(v['id'],)).fetchone()[0] for v in [lunar,ember]]
        job,status,asset=db.execute('SELECT id,status,media_asset_id FROM image_generation_jobs').fetchone()
        output=db.execute('SELECT uuid FROM media_assets WHERE id=?',(asset,)).fetchone()[0]
        assert db.execute('SELECT COUNT(*) FROM image_generation_extra_references').fetchone()[0]==1
    assert url.endswith('/images/edits') and sent==hashes and size=='1536x1024' and status=='needs_review'
    check(True,'exactly one approved request with both private references, in order, to the image edit transport')
    generated={'id':asset,'enabled':True,'uuid':output,'focus':50,'keywords':[]}
    assert not visible(generated) and not visible(lunar) and not visible(ember)
    assert asset not in [r['id'] for r in admin.json(config+'?library=1')['images']]
    current=admin.json(config)['settings']
    admin.json(config,{**save,'revision':current['revision'],'images':[generated]},409)
    check(True,'unapproved generated images cannot be selected or published')
    draft={'action':'save_draft','request_key':str(uuid.uuid4()),'prompt':'Landscape reference verification',
           'reference_asset_ids':[lunar['id'],ember['id']],'reference_consent':True}
    for ids in [[ember['id'],ember['id']],[1],[2,3,4,5,6]]:
        admin.json(studio,{**draft,'reference_asset_ids':ids},422)
    admin.json(studio,{**draft,'reference_asset_ids':[ember['id'],asset]},409)
    admin.json(studio,{**draft,'reference_consent':False},422)
    user.json(studio,draft,403)
    saved=admin.json(studio,draft)['job']
    assert saved['id']==admin.json(studio,draft)['job']['id']
    admin.json(studio,{**draft,'reference_asset_ids':[lunar['id']]},409)
    admin.json(studio,{'action':'approve_prompt','id':saved['id'],'confirmed':True})
    with sqlite3.connect(site/'fixture.sqlite') as db:
        path=site/db.execute('SELECT stored_path FROM media_assets WHERE id=?',(ember['id'],)).fetchone()[0]
        data=path.read_bytes()
        path.write_bytes(data[:-1]+bytes([data[-1]^1]))
        admin.json(studio,{'action':'generate','id':saved['id'],'confirmed':True},409)
        path.write_bytes(data)
        assert db.execute('SELECT started_at FROM image_generation_jobs WHERE id=?',(saved['id'],)).fetchone()==(None,)
    assert len((site/'calls').read_text().splitlines())==2
    check(True,'consent, draft retry identity, changed second source and failed attempts before billing')
    page.click('#acceptBanner')
    expect(page.locator('#bannerStudio')).to_be_hidden()
    assert not visible(generated)
    publish()
    public.reload();shown(generated)
    check(visible(generated) and not visible(lunar) and not visible(ember),'explicit approval and save publish the result while keeping references private')
    page.click('#browseBanners')
    page.click('[data-asset="'+str(lunar['id'])+'"]')
    page.click('#acceptPick')
    page.fill('#bannerTags','desert')
    page.uncheck('#bannerMatch')
    publish()
    public.reload()
    public.wait_for_function("document.querySelector('.stream-backdrop img')?.naturalWidth")
    before=public.locator('.stream-backdrop img').last.get_attribute('src')
    public.reload()
    public.wait_for_function("document.querySelector('.stream-backdrop img')?.naturalWidth")
    assert public.locator('.stream-backdrop img').last.get_attribute('src')!=before
    assert not public.evaluate("JSON.parse(document.querySelector('#library').textContent).banners.scores")
    check(True,'rotation advances across reloads with matching disabled')
    page.set_viewport_size({'width':390,'height':844})
    page.reload()
    page.click('#settings-tab-banners')
    expect(page.locator('#bannerStrip button')).to_have_count(2)
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
    page.click('#browseBanners')
    expect(page.locator('#bannerChoices button')).to_have_count(3)
    snap(page,'mobile-admin')
    page.click('#cancelPick')
    check(True,'mobile admin can reopen saved banners and browse the library')
    assert all(s not in public.content() for s in ['canyon','Private OCR','indigo',ember['uuid']])
    public.route('**/api/media.php?id='+lunar['uuid']+'*',lambda route:route.abort())
    public.reload()
    public.wait_for_function("document.querySelector('.stream-backdrop img')?.naturalWidth")
    if public.locator('.banner-transport').is_visible():public.locator('[aria-label="Next banner"]').click()
    expect(public.locator('.banner-transport')).to_be_hidden()
    shown(generated)
    check(True,'failed image falls back to the remaining banner without controls')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as directory, sync_playwright() as pw:
        site=Path(directory);setup(site)
        with server(site) as base:
            browser=launch(pw,'chromium')
            admin=browser.new_page(viewport={'width':1440,'height':1024},service_workers='block')
            public=browser.new_page(viewport={'width':1440,'height':900},service_workers='block')
            errors=[]
            for p in (admin,public):
                p.on('pageerror',lambda e:errors.append(str(e)))
                p.set_default_timeout(10000)
            try:
                run(site,base,admin,public)
                check(not errors,'no uncaught browser errors')
            except Exception:
                print('UI errors',errors)
                print(admin.locator('#bannerStatus,#bannerStudioStatus').all_text_contents())
                print((site/'php.log').read_text()[-4500:][-1200:])
                snap(admin,'error-admin');snap(public,'error-public')
                raise
            finally:
                browser.close()
