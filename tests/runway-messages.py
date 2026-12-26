"""Exercise half-listen reservations, private delivery, and silent reuse without paid calls."""
import base64, json, os, runpy, secrets, sqlite3, tempfile, subprocess
from pathlib import Path
from playwright.sync_api import expect, sync_playwright

r=runpy.run_path(str(Path(__file__).with_name('runway-hero.py')))
cli, server, Client, launch, check, calls=[r[k] for k in ('cli','server','Client','launch','check','calls')]
api=r['stage_api']
admin_api=r['admin_api']
settings={**r['settings'],'daily':20,'variants':2}

def seed(site, *, intercept_request=None, sponsored_only=False):
    r['prepare'](site,intercept_request=intercept_request)
    path=site/'api/agent-runtime.php'
    code=path.read_text()
    ix=code.index('\n',code.index('function sf_http_json('))+1
    code=code[:ix]+r"""
    $claude=$url==='https://api.anthropic.com/v1/messages';
    if(!$claude&&$url!=='https://api.openai.com/v1/responses')throw new RuntimeException('Unexpected provider');
    $content=$claude?$payload['messages'][0]['content']:$payload['input'][0]['content'];
    $reply=static fn($text)=>$claude?['content'=>[['type'=>'text','text'=>$text]]]:['output_text'=>$text];
    if(is_array($content)&&count($content)===2){
        $image=$claude?$content[0]['source']['data']:explode(',',$content[1]['image_url'])[1];
        $sha=hash('sha256',base64_decode($image,true));
        $request=['sha'=>$sha,'provider'=>$claude?'anthropic':'openai'];
        file_put_contents(SF_ROOT.'/visions',json_encode($request)."\n",FILE_APPEND|LOCK_EX);
        if(is_file(SF_ROOT.'/no-vision'))throw new SfProviderHttpError('sensitive fixture error',400);
        return $reply('Clouds above the horizon '.substr($sha,0,8));
    }
    $brief=json_decode($claude?$content:$content[0]['text'],true);
    file_put_contents(SF_ROOT.'/briefs',json_encode($brief)."\n",FILE_APPEND|LOCK_EX);
    $copy=$brief['liked_song']?'are you up for a spin of Daily Delusions?':'what hit you most at the end of that?';
    $angle=$brief['liked_song']?'amber':'silver';
    $detail=isset($brief['banner_description'])?'the clouds':'the background';
    return $reply(json_encode(['line'=>$copy,'motion'=>"A narrow band of $angle light crosses $detail."]));
    """+code[ix:]
    path.write_text(code)
    # An actual short recording for browser verification. The next song must still autoplay.
    subprocess.run(['ffmpeg','-loglevel','error','-f','lavfi','-i','anullsrc=r=44100:cl=mono:d=14',
                    '-b:a','128k','-y',str(site/'storage/media/fixture.mp3')],check=True)
    path=site/'data/catalog.json'
    tracks=json.loads(path.read_text())
    tracks[0]['duration']=14
    path.write_text(json.dumps(tracks))
    cli(site,"""sf_ai_save_provider('openai',['enabled'=>true,'api_key'=>'fake-llm','model'=>'gpt-4.1-mini']);
        sf_ai_save_provider('runway',['enabled'=>true,'api_key'=>'key_'.str_repeat('a',128)]);
        sf_db()->exec("UPDATE users SET display_name='Dave Evans' WHERE id=2");
        sf_privacy_save_profile(2,['timezone'=>'America/Phoenix','locale'=>'en-US','listening_history_enabled'=>true,'personalization_enabled'=>true]);""")

    if not sponsored_only:
        # These scenarios exercise the optional artist-funded path without a live sponsor.
        cli(site,"require_once SF_ROOT.'/api/runway-hero.php';sf_runway_update(static function(&$s){$s['sponsoredOnly']=false;});")

def briefs(site):
    return [json.loads(x) for x in (site/'briefs').read_text().splitlines()] if (site/'briefs').exists() else []

def visions(site):
    return [json.loads(x) for x in (site/'visions').read_text().splitlines()] if (site/'visions').exists() else []

def record(site,client,*,surface='streaming'):
    auth=client.json('api/listening.php?protocol=2')
    play=secrets.token_hex(16)
    def event(name,pos,elapsed,*,checkpoint=False):
        if name!='start':
            with sqlite3.connect(site/'fixture.sqlite') as db:
                db.execute('UPDATE listening_playbacks SET last_at_ms=last_at_ms-15000 WHERE play_id=?',(play,))
        return client.json('api/listening.php',dict(protocol=2,surface=surface,check_song_message=checkpoint,action='begin' if name=='start' else 'event',
            track_id='song-0',event_type=name,play_id=play,event_id=secrets.token_hex(16),session_token=auth['session_token'],
            privacy_epoch=auth['privacy_epoch'],playback_method='main',context={'app':True},
            duration_seconds=14,position_seconds=pos,elapsed_played_seconds=elapsed))
    event('start',0,0)
    return dict(owner=auth['user_id'],action='prepare',play=play,source='default',view={'page':'album','id':'release-0'}),event

def poll(site,client,request):
    cli(site,"require_once SF_ROOT.'/api/runway-hero.php';sf_runway_update(static function(&$state){foreach($state['jobs'] as &$j)$j['next']=0;});")
    return client.json(api,request)['job']

def verify(site,base):
    user=Client(base);user.login('listener')
    admin=Client(base);admin.login('artist')
    guest=Client(base);guest.json('api/auth.php')
    admin.json(admin_api,settings)
    start,event=record(site,user)
    none={'state':'still'}
    assert user.json(api,start)['job']==none
    event('seek',12,0);event('playing',12,0);event('progress',13,1)
    assert user.json(api,{**start,'position':13,'listened':13})['job']==none
    event('complete',14,2)
    assert user.json(api,start)['job']==none
    assert not calls(site) and not briefs(site)
    check(True,'a seek, short listen or forged clock cannot reserve a render')
    delivered=[]
    for i,client in enumerate([user,user,admin]):
        if i==1:cli(site,"sf_personalization_set_favorite(2,'track','song-0',true);")
        start,event=record(site,client)
        event('progress',7.2,7.2)
        before=len(calls(site))
        job=client.json(api,{**start,'prompt':'override','name':'Mallory','voice':'override'})['job']
        assert job['state']=='queued',job
        msg={'owner':start['owner'],'action':'message','id':job['id']}
        assert client.json(api,start)['job']['id']==job['id']
        assert len(briefs(site))==i+1
        assert guest.json(api,{**msg,'owner':0})['job']==none
        assert client.json(api,{**msg,'action':'poll'})['job']==none
        for _ in range(5):
            job=poll(site,client,msg)
            if job['state']=='waiting':break
        assert job['state']=='waiting' and 'video' not in job and 'line' not in job,job
        assert client.get('api/runway-media.php?id='+job['id'])[0]==404
        event('complete',14,14)
        ready=client.json(api,msg)['job']
        assert ready['state']=='ready',ready
        name='Dave' if client==user else 'Artist'
        assert ready['line'].startswith(name+', ') and len(ready['line'])<=50,ready
        private=[(path,body) for path,body in calls(site)[before:] if body]
        assert [p for p,b in private]==(['image_to_video','text_to_speech'] if i<2 else ['text_to_speech'])
        assert private[-1][1]['promptText']==ready['line']
        assert name not in str(private[:-1])
        other=admin if client==user else user
        assert other.json(api,{**msg,'owner':1 if client==user else 2})['job']==none
        for key in ['video','audio']:
            assert client.get(ready[key])[0]==200
            assert other.get(ready[key])[0]==404 and guest.get(ready[key])[0]==404
        assert client.json(api,{**r['query'],'owner':start['owner']})['job']==none
        delivered.append(ready)
    captured=briefs(site)
    assert len(visions(site))==1 and all(brief['banner_description'].startswith('Clouds above') for brief in captured)
    assert captured[0]['recently_viewed']=='this album' and captured[0]['locale']=='en-US'
    assert captured[0]['daypart']!='unspecified' and not captured[0]['liked_song'] and captured[1]['liked_song']
    assert captured[1]['replay']
    assert all(term not in str(captured) for term in ['Dave','Evans','Mallory','override','@example','session_token','user_id','song-0'])
    videos=[b for p,b in calls(site) if p=='image_to_video']
    assert 'silver light' in videos[0]['promptText'] and 'amber light' in videos[1]['promptText']
    assert videos[0]['promptImage']==videos[1]['promptImage']
    assert delivered[0]['line']!=delivered[1]['line']
    state=admin.json(admin_api)['studio']
    assert state['reserved']==53 and state['visualCount']==2 and not state['jobs'],state
    check(True,'two fresh prompts from listening context, then silent reuse with newly named private speech')
    for client,uid,expected in [(user,2,delivered[:2]),(admin,1,delivered[2:]),(guest,0,[])]:
        items=client.json(api,dict(action='library',owner=uid))['items']
        assert {item['id'] for item in items}=={job['id'] for job in expected}
    check(True,'no name in model briefs and each account sees only its own videos and captions')
    start,event=record(site,user);event('progress',7.2,7.2)
    job=user.json(api,start)['job']
    event('skip',8,8)
    assert user.json(api,{'action':'message','owner':2,'id':job['id']})['job']==none
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    assert user.get(delivered[0]['audio'])[0]==404
    start,event=record(site,user);event('progress',7.2,7.2)
    assert user.json(api,start)['job']==none
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>true]);")
    check(True,'skip and privacy changes withhold messages and revoke access')
    return admin

def finish_render(site,job):
    # Advance only this listener's simulated provider tasks on the test worker.
    # Playback time and browser delivery still use the real telemetry and HTTP endpoints.
    assert job['state']=='pending' and job['stage']=='video',job
    assert len(job['id'])==32 and job['id'].isalnum()
    assert cli(site,"$id='"+job['id']+"';"+"""
        require_once SF_ROOT.'/api/runway-hero.php';
        for($n=0;$n<4;$n++){
            sf_runway_update(static function(&$state)use($id){$state['jobs'][$id]['next']=0;});
            $view=sf_runway_step($id,false,null,true);
            if($view['state']==='ready')break;
        }
        echo $view['state'];
    """)=='ready'

def browser_test(site,base,browser,mobile,*,late=False,enable_midplay=None):
    label='late mobile' if late else 'mobile' if mobile else 'desktop'
    viewport={'width':390,'height':844} if mobile else {'width':1440,'height':900}
    page=browser.new_page(viewport=viewport,has_touch=mobile,is_mobile=mobile,service_workers='block')
    page.set_default_timeout(11000)
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    errors=[];events=[];matches=[]
    page.on('pageerror',lambda error:errors.append(str(error)))
    def observed(req):
        if req.method!='POST':return
        if req.url.endswith('/api/listening.php'):events.append(req.post_data_json['event_type'])
        if req.url.endswith('/api/streaming-stage.php'):matches.append(req.post_data_json)
    page.on('request',observed)
    # Observe real media, including the private speech element outside the DOM.
    # Never mock play(), seek the test song, or grant a gesture at the transition.
    page.add_init_script("""(()=>{
        window.sequence=[];
        window.Audio=new Proxy(Audio,{construct(target,args){
            const voice=new target(...args);
            voice.addEventListener('playing',()=>{
                if(voice.src.includes('/api/runway-media.php')){
                    window.narration=voice;
                    sequence.push('voice');
                }
            });
            return voice;
        }});
        for(const type of ['playing','ended'])document.addEventListener(type,e=>{
            if(e.target.id==='persistentAudio')sequence.push('music-'+type);
            if(e.target.matches('video.runway-film'))sequence.push('video-'+type);
        },true);
    })()""")
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',data={'action':'login','email':'listener@example.invalid','password':'fixture-only-password'},headers={'X-CSRF-Token':csrf}).ok
    page.goto(base)
    page.locator('.stream-backdrop img').first.wait_for()
    def activate(target):
        if mobile:target.tap()
        else:target.click()
    activate(page.locator('[aria-label="Pause banners"]'))
    assert page.evaluate("JSON.parse(document.querySelector('#library').textContent).songMessages") is (enable_midplay is None)
    toggle=page.locator('#hero [data-action=stage]')
    before=len(calls(site))
    with page.expect_response(lambda res:res.url.endswith('/'+api) and res.request.method=='POST' and
                              res.request.post_data_json['action']=='message',timeout=15500) as submitted:
        activate(page.locator('#hero [data-action=toggle]'))
        page.wait_for_function("document.querySelector('#persistentAudio').currentTime>3")
        assert not matches and len(calls(site))==before
        if enable_midplay:
            enable_midplay.json(admin_api,{**settings,'variants':3})
        # Halfway is at 7s. Wait from 3s through the interval check and the
        # provider reservation, still strictly before the 14s fixture ends.
        expect(page.locator('.song-message-progress')).to_be_visible(timeout=8500)
    if not late:finish_render(site,submitted.value.json()['job'])
    if enable_midplay:
        report=enable_midplay.json('admin/api/runway-debug.php')['report']['listener']
        assert report['status']=='on' and report['last']['level']=='ok' and not report['last']['beforeSettings']
        check(True,'already-open player picks up Personal messages after songs at halfway and DDD confirms the trigger')
    assert not page.locator('.song-message').count()
    assert page.evaluate("document.querySelector('#persistentAudio').currentTime>=7")
    assert len([m for m in matches if m['action']=='prepare'])==1
    expect(toggle).to_have_attribute('aria-expanded','false')
    page.wait_for_function("sequence.includes('music-ended')")
    if late:
        # The unassisted fixture needs two five-second polls. While it's finishing,
        # the next song must start on its own and may only be interrupted by a tap.
        page.wait_for_function("""()=>{
            const song=document.querySelector('#persistentAudio');
            return !song.paused && song.currentTime>.4 && !document.querySelector('#playing').textContent.includes('Daily Delusions');
        }""",timeout=5500)
        offer=page.locator('.song-offer')
        expect(offer).to_be_visible(timeout=18000)
        expect(toggle).to_have_attribute('aria-expanded','false')
        assert page.evaluate("!window.narration && !sequence.includes('video-playing') && !document.querySelector('#persistentAudio').paused")
        song=page.locator('#playing').inner_text()
        activate(offer.get_by_role('button',name='Play personal video'))
        expect(offer).to_have_count(0)
    expect(toggle).to_have_attribute('aria-expanded','true',timeout=4500)
    panel=page.locator('#hero .song-message')
    expect(panel.locator('.runway-line')).to_contain_text('Dave,')
    page.wait_for_function("""()=>{
        const video=document.querySelector('#hero .song-message video');
        return video?.playsInline && !video.paused && video.currentTime>0 &&
            window.narration && !narration.muted && narration.volume>0 && !narration.paused && narration.currentTime>0;
    }""",timeout=4000)
    assert 'complete' in events and events.count('start')==(2 if late else 1),events
    if late:
        held=page.locator('#persistentAudio').evaluate('a=>a.paused && a.currentTime')
        assert held>.4 and page.locator('#playing').inner_text()==song
    else:
        assert page.evaluate("document.querySelector('#persistentAudio').ended")
        expect(page.locator('#playing')).to_contain_text('Daily Delusions')
    page.wait_for_function("""()=>{
        const hero=document.querySelector('#hero.stage-open');
        return hero?.querySelector('.runway-film.on') && !hero.getAnimations({subtree:true}).some(a=>a.playState==='running');
    }""",timeout=3500)
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+label.replace(' ','-')+'.png')
    assert page.evaluate("""()=>{
        const box=s=>document.querySelector(s).getBoundingClientRect();
        const panel=box('#hero .stage-film-controls');
        return box('#hero .hero-actions').bottom<panel.top && panel.bottom<=box('#hero').bottom &&
            panel.left>=0 && panel.right<=innerWidth;
    }""")
    assert not errors,errors
    new_videos=[b for path,b in calls(site)[before:] if path=='image_to_video']
    assert len(new_videos)==1
    assert base64.b64decode(new_videos[0]['promptImage'].split(',')[1])==(site/'storage/media/ember.webp').read_bytes()
    if late:check(True,'late clip leaves the next song playing until explicit playback pauses it in place')
    else:check(True,label+' automatically opens the hero and plays private speech and video only after song completion')
    page.wait_for_function("""position=>{
        const song=document.querySelector('#persistentAudio');
        return !document.querySelector('#playing').textContent.includes('Daily Delusions') && !song.paused && song.currentTime>position+.5;
    }""",arg=held if late else 0)
    expect(toggle).to_have_attribute('aria-expanded','false')
    expect(page.locator('.song-message,.song-message-progress')).to_have_count(0)
    sequence=page.evaluate('sequence')
    assert sequence.index('music-ended')<sequence.index('voice')<sequence.index('video-ended'),sequence
    assert sequence.index('music-ended')<sequence.index('video-playing')<sequence.index('video-ended'),sequence
    assert sequence[sequence.index('music-ended')+1:].count('music-playing')==(2 if late else 1) and sequence[-1]=='music-playing',sequence
    assert events.count('start')==2 and events.count('complete')==1,events
    assert not errors,errors
    if late:
        assert page.locator('#playing').inner_text()==song
        assert page.locator('#persistentAudio').evaluate('a=>a.currentTime')<held+3
        check(True,'late clip collapses, then resumes the new song at the same position without a second start')
    else:check(True,label+' collapses after the five-second clip, then starts the next song exactly once')
    page.close()

def media_controls(base,browser):
    page=browser.new_page(service_workers='block')
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    page.goto(base)
    page.evaluate("""() => {
        const frame=document.createElement('aside'),panel=document.createElement('div');
        frame.className='song-message';panel.className='stage-film-controls';
        document.body.append(frame);frame.append(panel);
        const music=document.getElementById('persistentAudio');
        const play=HTMLMediaElement.prototype.play;
        let block=true;
        HTMLMediaElement.prototype.play=function(){
            if(this.tagName==='AUDIO'&&this!==music){
                window.voice=this;
                if(block){block=false;return Promise.reject(new DOMException('Test autoplay policy','NotAllowedError'));}
            }
            return play.call(this);
        };
        window.finished=0;
        window.mount=()=>{
            window.clip=SFRunwayVideo.message(frame,panel,{video:'test.mp4',audio:'assets/audio/brief.mp3',line:'Sample'},
                music,()=>{window.finished++;window.clip.destroy();frame.querySelectorAll('video').forEach(v=>v.remove());});
        };
        mount();
    }""")
    try:
        panel=page.locator('.song-message')
        expect(panel.get_by_text('Play with voice')).to_be_visible()
        assert page.evaluate('voice.paused && voice.muted')
        panel.get_by_text('Play with voice').click()
        page.wait_for_function('!voice.muted && !voice.paused && voice.currentTime>0')
        panel.get_by_text('Mute voice').click()
        assert page.evaluate('voice.muted')
        panel.get_by_text('Skip video').click()
        assert page.evaluate('finished===1 && voice.paused')
        check(True,'a blocked voice gets an explicit play control and skip stops both media elements')
        page.evaluate("document.getElementById('persistentAudio').muted=true; mount()")
        expect(panel.get_by_text('Unmute voice')).to_be_visible()
        assert page.evaluate('voice.muted')
        panel.get_by_text('Unmute voice').click()
        assert page.evaluate("!voice.muted && document.getElementById('persistentAudio').muted")
        panel.get_by_text('Mute voice').click()
        assert page.evaluate('voice.muted')
        panel.get_by_text('Skip video').click()
        check(True,'the voice respects mute and its controls preserve the music volume')
    finally:page.close()

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site=Path(temp)
        seed(site)
        with server(site) as base:
            admin=verify(site,base)
            r['stage']['publish'](site)
            admin.json(admin_api,{**settings,'variants':3})
            with sync_playwright() as pw:
                engine=os.getenv('SF_BROWSER','chromium')
                # Use the browser's normal autoplay policy. Only the listener starts the first song.
                browser=pw.chromium.launch(headless=True,executable_path=os.getenv('CHROMIUM_EXECUTABLE') or None) if engine=='chromium' else launch(pw,engine)
                try:
                    media_controls(base,browser)
                    browser_test(site,base,browser,True)
                    admin.json(admin_api,{**settings,'mode':'off','variants':3})
                    browser_test(site,base,browser,False,enable_midplay=admin)
                    browser_test(site,base,browser,True,late=True)
                finally:browser.close()
