"""Read-only integration against a disposable installation and silent non-musical files."""
import contextlib, http.cookiejar, json, os, shutil, signal, socket, sqlite3, subprocess
import tempfile, time, urllib.request, urllib.error
from pathlib import Path

ROOT=Path(os.environ.get('SF_STREAM_ROOT',Path(__file__).resolve().parents[1]))
PHP=os.environ.get('SF_TEST_PHP','php')
passed=0

def check(value,label):
    global passed
    assert value,label
    passed+=1
    print('PASS',label,flush=True)

def cli(site,source):
    p=subprocess.run([PHP,'-r',"define('SF_ROOT',$argv[1]);require SF_ROOT.'/api/bootstrap.php';"+source,str(site)],capture_output=True,text=True)
    assert p.returncode==0,p.stdout+p.stderr
    return p.stdout

def seed(site):
    for name in ['api','admin','config','assets']:
        shutil.copytree(ROOT/name,site/name,dirs_exist_ok=True)
    for name in ('index.php','stonefellow-v120.php','service-worker.js','offline.html','manifest.php','version.php'):
        shutil.copy2(ROOT/name,site/name)
    for folder in ['storage/media','data','sessions','assets/audio']:
        (site/folder).mkdir(parents=True,exist_ok=True)
    db=site/'fixture.sqlite'
    (site/'config/database.php').write_text("<?php return ['driver'=>'sqlite','path'=>'"+str(db)+"'];")
    (site/'data/shows.json').write_text('[]')
    (site/'data/catalog.json').write_text('[]')
    with sqlite3.connect(db) as conn:
        conn.executescript("""
            CREATE TABLE users(id INTEGER PRIMARY KEY,email TEXT UNIQUE,display_name TEXT,password_hash TEXT,role TEXT,status TEXT,created_at TEXT,updated_at TEXT,last_login_at TEXT);
            INSERT INTO users VALUES(1,'artist@example.invalid','Artist','','admin','active','now','now',NULL);
            INSERT INTO users VALUES(2,'listener@example.invalid','Listener','','user','active','now','now',NULL);
        """)
    cli(site,"sf_site_settings_ensure_schema();sf_customer_lifecycle_ensure_schema();sf_db()->prepare('UPDATE users SET password_hash=?')->execute([password_hash('fixture-only-password',PASSWORD_DEFAULT)]);sf_site_settings_update(['homepage_template'=>'live_streaming','guest_song_previews'=>true]);")
    for file,options in [('fixture.mp3',['-b:a','128k']),('test.wav',['-c:a','pcm_s16le']),('variable.mp3',['-q:a','4']),('brief.mp3',['-t','3','-b:a','32k'])]:
        subprocess.run(['ffmpeg','-loglevel','error','-f','lavfi','-i','anullsrc=r=44100:cl=mono:d=76',*options,str(site/'assets/audio'/file)],check=True)
    asset=cli(site,"sf_media_ensure_schema();copy(SF_ROOT.'/assets/audio/fixture.mp3',SF_ROOT.'/storage/media/fixture.mp3');$asset=sf_media_register_existing_file('storage/media/fixture.mp3','fixture.mp3',1);sf_media_attach((int)$asset['id'],'track','song-0','primary_audio',['public_visible'=>true]);echo $asset['uuid'];")
    albums=[];tracks=[]
    titles=['Daily Delusions','Earth Girl','Two Hands Up','Subtle Surrender','Walking Home','Paper Wings','The Last Light','A song with a very long name to check wrapping on smaller screens','Westbound']
    names=['Happier Than Hay','The In Between','Desert Lights','Broken Compass','The Long Way Home','Dusk']
    for i,title in enumerate(titles):
        song='song-'+str(i)
        if i<len(names):
            albums.append({'id':'release-'+str(i),'title':names[i],'track_ids':[song],'state':'published','type':'album','release_date':'2026-%02d-01'%(12-i)})
        else:albums[0]['track_ids'].append(song)
        src=['api/media.php?id='+asset,'assets/audio/variable.mp3','assets/audio/test.wav','assets/audio/brief.mp3']
        tracks.append({'id':song,'title':title,'duration':3 if i==3 else 76,'state':'published','release_id':albums[i if i<len(names) else 0]['id'],'audio':src[i] if i<len(src) else 'assets/audio/fixture.mp3'})
    tracks.extend([dict(tracks[0],id='hidden',state='private',title='Private song'),
        dict(tracks[0],id='hidden-release',release_id='draft',title='Draft album song'),
        dict(tracks[0],id='private-master',audio='assets/audio/master.mp3',private_master_audio='assets/audio/master.mp3',title='Master only')])
    (site/'data/catalog.json').write_text(json.dumps(tracks))
    (site/'data/releases.json').write_text(json.dumps(albums+[{'id':'draft','title':'Unpublished','state':'draft'}]))
    return asset

@contextlib.contextmanager
def server(site, *, upload_limit=None):
    with socket.socket() as s:
        s.bind(('127.0.0.1',0));port=s.getsockname()[1]
    base=f'http://127.0.0.1:{port}'
    with (site/'php.log').open('w') as log:
        limits=['-d','upload_max_filesize='+upload_limit] if upload_limit else []
        proc=subprocess.Popen([PHP,*limits,'-d','session.save_path='+str(site/'sessions'),'-d','display_errors=0','-S','127.0.0.1:'+str(port),'-t',str(site)],stdout=log,stderr=log,start_new_session=True)
        try:
            for _ in range(100):
                try: urllib.request.urlopen(base+'/version.php',timeout=.5).close(); break
                except OSError: time.sleep(.05)
            yield base
        except Exception:
            print((site/'php.log').read_text()[-1600:])
            raise
        finally:
            os.killpg(proc.pid,signal.SIGTERM);proc.wait(timeout=5)

class Client:
    def __init__(self,base):
        self.base=base
        self.opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.csrf=''
    def get(self,path,headers=None,method='GET',data=None):
        req=urllib.request.Request(self.base+'/'+path,headers=headers or {},method=method,data=data)
        try: res=self.opener.open(req,timeout=10)
        except urllib.error.HTTPError as error:res=error
        with res:return res.status,res.headers,res.read()
    def json(self,path,body=None,expected=200):
        code,_,raw=self.get(path,{'Content-Type':'application/json','X-CSRF-Token':self.csrf},
            'POST' if body else 'GET',json.dumps(body).encode() if body else None)
        assert code==expected,(code,path,raw[:250])
        result=json.loads(raw);self.csrf=result.get('csrf') or self.csrf
        return result
    def login(self,name):
        self.json('api/auth.php')
        self.json('api/auth.php',{'action':'login','email':name+'@example.invalid','password':'fixture-only-password'})

def verify_http(site,base,asset):
    guest=Client(base);user=Client(base);admin=Client(base)
    status,_,html=guest.get('')
    check(status==200 and b'streaming.js' in html and b'chat-footer' not in html and b'agentOrb' not in html,'opt-in music-only shell')
    check(not any(term in html for term in [b'Private song',b'Draft album song',b'Master only',b'private_master_audio']),'only public songs and releases')
    user.login('listener');admin.login('artist')
    def settings(template,limit):
        return admin.json('admin/api/settings.php',{'action':'save_site','homepage_template':template,'guest_song_previews':limit})['site']
    fresh=Client(base)
    fresh.json('api/auth.php')
    signup=fresh.json('api/auth.php',{'action':'register','entry':'live_streaming','display_name':'New listener','email':'new@example.invalid','password':'test-account-123','confirm':'test-account-123'},201)
    check(signup['authenticated'] and signup['verification_status']=='logged','free signup without a configured paid plan')
    cli(site,"sf_db()->exec('UPDATE subscription_packages SET is_public=0');")
    no_plans=Client(base)
    no_plans.json('api/auth.php')
    signup=no_plans.json('api/auth.php',{'action':'register','entry':'live_streaming','display_name':'Free listener','email':'free@example.invalid','password':'test-account-123','confirm':'test-account-123'},201)
    check(signup['authenticated'] and signup['entitlement'] is None,'free signup works when no public package exists')
    cli(site,"sf_db()->exec('UPDATE subscription_packages SET is_public=1');")
    check(admin.json('admin/api/settings.php')['site']['guest_song_previews'],'admin settings read')
    check(user.get('admin/api/settings.php')[0]==403,'only administrators may access preview settings')
    src='api/media.php?id='+asset
    full=(site/'assets/audio/fixture.mp3').read_bytes()
    code,h,clip=guest.get(src)
    check(code==200 and len(clip)<len(full) and 'no-store' in h['Cache-Control'],'guest receives bounded private response')
    check(no_plans.get(src)[2]==full,'no package needed for full listening')
    check(fresh.get(src)[2]==full,'new listener can stream full songs without paying')
    check(user.get(src)[2]==full and admin.get(src)[2]==full,'free account and admin receive full recording')
    check('no-store' in user.get(src)[1]['Cache-Control'],'full response cannot be reused as a guest')
    for path,file in [(src,'fixture.mp3'),('api/streaming-file.php?file=assets/audio/variable.mp3','variable.mp3'),('api/streaming-file.php?file=assets/audio/test.wav','test.wav'),('api/canvas-audio.php?action=source&track_id=song-0','fixture.mp3')]:
        code,h,body=guest.get(path)
        assert code==200,(code,path,body[:120])
        target=site/('check-'+file);target.write_bytes(body)
        seconds=float(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',str(target)]))
        check(59.94<seconds<=60.001,path.split('?')[0]+' first 60 seconds '+str(seconds))
        for header,chunk in [('bytes=0-1',body[:2]),('bytes=-203',body[-203:]),('bytes=74-601',body[74:602]),('bytes=17-',body[17:])]:
            code,h,got=guest.get(path,{'Range':header})
            assert code==206 and h['Content-Range'].endswith('/'+str(len(body))) and got==chunk
        check(guest.get(path,{'Range':'bytes='+str(len(body))+'-'})[0]==416,'ranges stop at the excerpt boundary')
        code,h,empty=guest.get(path,method='HEAD')
        check(int(h['Content-Length'])==len(body) and not empty,'HEAD describes only the excerpt')
        check(user.get(path)[2]==(site/'assets/audio'/file).read_bytes(),'signed-in original bytes preserved')
    check(guest.get('api/streaming-file.php?file=assets/audio/../master.mp3')[0]==404,'private or unlisted paths fail closed')
    check(guest.get('api/vp3-music-source.php?track_id=song-0')[0]==403,'no unrestricted provider source for preview guests')
    check(not settings('live_streaming',False)['guest_song_previews'] and guest.get(src)[2]==full,'admin can disable previews')
    for template in ['classic','agent_canvas']:
        check(settings(template,True)['homepage_template']==template and b'streaming.js' not in guest.get('')[2] and guest.get(src)[2]==full,'preserves '+template+' with no preview limit')
    settings('live_streaming',True)
    check(guest.get(src)[2]==clip,'guest policy can be enabled again')


def launch(pw,engine):
    options={'headless':True}
    if engine=='chromium':
        options['args']=['--no-sandbox','--autoplay-policy=no-user-gesture-required']
        executable=os.environ.get('CHROMIUM_EXECUTABLE','')
        if executable and Path(executable).is_file():options['executable_path']=executable
    return getattr(pw,engine).launch(**options)

def verify_header(page):
    # Exercise the actual CSS env() values, including rotation without a reload.
    session=page.context.new_cdp_session(page)
    initial=page.viewport_size
    try:
        for width,height,top,side in [(414,896,44,0),(896,414,0,44),(390,844,59,0),(390,844,0,0)]:
            page.set_viewport_size({'width':width,'height':height})
            session.send('Emulation.setSafeAreaInsetsOverride',{'insets':{'top':top,'left':side,'right':side}})
            page.evaluate('window.scrollTo(0,0)')
            ok=page.evaluate("""([top,side])=>{
                const box=s=>document.querySelector(s).getBoundingClientRect();
                const header=box('.mast');
                const controls=[...document.querySelectorAll('.mast button, .mast input')]
                    .map(el=>el.getBoundingClientRect()).filter(r=>r.width);
                return controls.length>=3 && controls.every(r=>r.top>=top && r.bottom<=header.bottom &&
                    r.left>=side && r.right<=innerWidth-side) &&
                    header.height===top+(innerWidth<=700?54:57) && box('#hero').top===header.bottom &&
                    parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop)>=header.bottom;
            }""",[top,side])
            check(ok,f'header and featured song clear the safe area at {width}px, top {top}px, sides {side}px')
    finally:
        session.send('Emulation.setSafeAreaInsetsOverride',{'insets':{}})
        session.detach()
        page.set_viewport_size(initial)

def browser_flow(pw,site,base,engine,width,height):
    tag=engine+' '+str(width)+'px'
    browser=launch(pw,engine)
    try:
        page=browser.new_page(viewport={'width':width,'height':height},is_mobile=width<700,has_touch=width<700,service_workers='block')
        page.set_default_timeout(6500)
        errors=[];requests=[]
        page.on('pageerror',lambda e:errors.append(str(e)))
        page.on('request',lambda req:requests.append(req.url))
        page.add_init_script('''window.actions={};
        Object.defineProperty(navigator,'mediaSession',{configurable:true,value:{
            setActionHandler(k,h){window.actions[k]=h},setPositionState(v){window.lastPosition=v}
        }});''')
        page.goto(base)
        if engine=='chromium' and width<700:verify_header(page)
        click=page.click
        js=page.evaluate
        wait=page.wait_for_function
        click('#play')
        wait('()=>{const a=document.querySelector("audio");return !a.paused && a.currentTime>.1}')
        js('window.a=document.querySelector("audio")')
        check(js('a.duration>59.9 && a.duration<=60 && document.querySelectorAll("audio").length===1'),tag+' plays a real bounded MP3')
        check(js('document.documentElement.scrollWidth<=innerWidth'),tag+' no page overflow')
        js('window.scrollTo(0,document.body.scrollHeight)')
        check(js('Math.abs(document.querySelector("#player").getBoundingClientRect().bottom-innerHeight)<2'),tag+' pinned at bottom after scrolling')
        click('#hero [data-action=add]')
        page.fill('#playlist input[name=title]','Desert Drives')
        click('#playlist .pick label:nth-child(2)')
        click('#playlist button[type=submit]')
        click('#content .list-tile')
        check(page.locator('.song').count()==2 and js('a===document.querySelector("audio")&&!a.paused'),tag+' create playlist without disturbing playback')
        click('#content [data-action=edit]')
        page.fill('#playlist input[name=title]','Late Nights')
        click('#playlist button[type=submit]')
        check('Late Nights' in page.locator('h1').inner_text(),tag+' edit playlist')
        click('.brand')
        click('.strip [data-go=album]')
        check(page.locator('.song').count()==4,tag+' album view and release track order')
        click('.song:nth-child(3) [data-action=more]')
        click('#sheet [data-action=add]')
        page.select_option('#playlist select',index=1)
        click('#playlist [type=submit]')
        if width<700:click('[data-action=search]')
        page.fill('#find','earth girl')
        check(page.locator('.song').count()==1 and 'Earth Girl' in page.locator('.song').inner_text(),tag+' search')
        click('.song [data-action=like]')
        click('.song [data-action=more]')
        click('#sheet [data-action=enqueue]')
        click('#player [data-action=queue]')
        check(page.locator('.queue-items .song').count()==10,tag+' queue append')
        click('.queue-items .song:last-child [data-action=remove]')
        click('#sheet [data-action=shuffle]')
        click('#sheet [data-action=repeat]')
        click('#sheet [data-action=repeat]')
        check(page.locator('.queue-items .song').count()==9 and 'Repeat one' in page.locator('#sheet').inner_text(),tag+' queue remove, shuffle and repeat')
        click('#sheet [data-action=close]')
        if width<700:click('[data-action=search]')
        click('.brand')
        check('3 songs' in page.locator('#content .list-tile').text_content() and js('!a.paused'),tag+' add to existing playlist while song plays')
        js("actions.pause({})")
        check(js('a.paused'),'system pause shares the footer player')
        js("actions.play({})")
        wait('!a.paused')
        js("actions.seekto({seekTime:59.3})")
        wait('document.querySelector("#sheet").open && !!document.querySelector("#auth")')
        page.wait_for_timeout(300)
        check(js('a.paused && a.currentTime>=59.8 && a.currentTime<=60') and '1:00' in page.locator('#sheet').inner_text(),tag+' limit stops repeat and prompts to continue')
        page.fill('#auth [name=email]','listener@example.invalid')
        page.fill('#auth [name=password]','fixture-only-password')
        click('#auth button[type=submit]')
        wait('a.duration>75 && !a.paused && a.currentTime>=59.8')
        check(js('a.currentTime<65 && a===document.querySelector("audio")'),tag+' signed-in full stream resumes at 60 without restarting')
        check('Late Nights' not in page.locator('body').inner_text(),tag+' guest lists isolated from account')
        click('#profile')
        click('[data-action=logout]')
        wait('!!document.querySelector("#auth")')
        check(js('a.paused && !a.getAttribute("src")'),tag+' logout discards full source')
        click('#sheet [data-action=close]')
        page.reload()
        check('Late Nights' in page.locator('#content').inner_text(),tag+' reload restores guest list')
        click('.strip [data-go=album]')
        click('[data-action=all]')
        wait('!document.querySelector("audio").paused')
        js('actions.nexttrack({})')
        wait('document.querySelector("#playing").innerText.includes("Last Light")')
        js('actions.previoustrack({})')
        wait('document.querySelector("#playing").innerText.includes("Daily Delusions")')
        click('#playing [data-action=expand]')
        check(page.locator('#sheet h2').inner_text()=='Currently Listening',tag+' album transport and expanded player')
        click('#sheet [data-action=close]')
        click('#play')
        check(not errors,(tag+' browser errors '+str(errors)) if errors else tag+' no browser errors')
        check(not any('/api/agent-' in url or '/api/plans.php' in url for url in requests),tag+' no AI or billing dependencies')
        admin=Client(base);admin.login('artist')
        def limit(on):
            admin.json('admin/api/settings.php',{'action':'save_site','homepage_template':'live_streaming','guest_song_previews':on})
        limit(False)
        page.goto(base);click('#play')
        wait('document.querySelector("audio").duration>75')
        js('window.a=document.querySelector("audio");a.currentTime=70')
        wait('a.currentTime>70.2 && !a.paused')
        check(not page.locator('#sheet').is_visible(),tag+' guests play beyond one minute with preview disabled')
        limit(True)
    finally:
        browser.close()

def verify_admin(pw,base):
    browser=launch(pw,'chromium')
    try:
        page=browser.new_page(viewport={'width':1376,'height':940},service_workers='block')
        page.set_default_timeout(10000)
        csrf=page.request.get(base+'/api/auth.php').json()['csrf']
        result=page.request.post(base+'/api/auth.php',data={'action':'login','email':'artist@example.invalid','password':'fixture-only-password'},headers={'X-CSRF-Token':csrf})
        check(result.status==200,'administrator session')
        page.goto(base+'/admin/?view=settings')
        template=page.locator('select[name=homepage_template]')
        limit=page.locator('input[name=guest_song_previews]')
        for key,on in [('classic',False),('live_streaming',False),('live_streaming',True)]:
            template.select_option(key)
            limit.set_checked(on)
            page.click('#siteSettingsForm [type=submit]')
            page.wait_for_function('document.querySelector("#siteSettingsStatus").textContent.includes("settings saved")')
            if key=='live_streaming':
                status=page.locator('#siteSettingsStatus').text_content()
                check('Live Streaming is active' in status and ('60 seconds' if on else 'full songs') in status,'admin confirmation reflects actual preview policy')
            page.reload()
            check(template.input_value()==key and limit.is_checked()==on,'persisted template and preview switch')
            check((b'streaming.js' in Client(base).get('')[2])==(key=='live_streaming'),'public homepage follows the selection')
    finally:
        browser.close()

def verify_artist_signup(pw,site,base,engine):
    cli(site,"""require_once SF_ROOT.'/api/canvas-playlists-core.php';
        $actor=['id'=>1,'role'=>'admin'];
        sf_playlist_create(2,'Another listener private','','private','user',['song-0']);
        sf_playlist_create(2,'Not approved yet','','public','user',['song-0']);
        $public=sf_playlist_create(1,'Artist picks','','public','user',['song-1','song-0']);
        foreach(sf_canvas_playlists_admin_inventory($actor) as $p)if($p['title']==='Artist picks')sf_canvas_playlists_moderate($actor,$p['playlist_id'],'publish',$p['revision_hash']);""")
    b=launch(pw,engine)
    try:
        p=b.new_page(viewport={'width':390,'height':844},is_mobile=True,has_touch=True,service_workers='block')
        p.set_default_timeout(10000)
        errors=[];p.on('pageerror',lambda e: errors.append(str(e)))
        p.goto(base);html=p.content()
        check('Artist picks' in html and 'Another listener private' not in html and 'Not approved yet' not in html,'approved artist playlists only')
        p.click('#content .list-tile')
        check(p.locator('.song strong').all_text_contents()==['Earth Girl','Daily Delusions'],'artist order preserved')
        p.click('[data-action=all]')
        p.wait_for_function('document.querySelector("audio").currentTime>0.15')
        p.evaluate("window.a=document.querySelector('audio')")
        p.click('#playing [data-action=expand]')
        p.click('#sheet [data-action=add]')
        p.fill('[name=title]','Keep this playlist')
        p.evaluate('a.currentTime=59.15')
        p.wait_for_function('a.paused && document.querySelector("#position").textContent==="1:00"')
        check(p.input_value('[name=title]')=='Keep this playlist','preview cutoff does not clear unsaved playlist')
        p.tap('#playlist button[type=submit]')
        p.wait_for_selector('#auth')
        check('Keep this playlist' in p.locator('#content').inner_text() or p.evaluate("Object.values(localStorage).some(x=>x.includes('Keep this playlist'))"),'first tap saves the draft before sign-in')
        p.click('#sheet [data-action=register]')
        p.fill('[name=email]','newlistener@example.invalid')
        p.fill('[name=display_name]','Free guest')
        p.fill('[name=password]','viewer-only-234')
        p.fill('[name=confirm]','viewer-only-234')
        p.click('#auth [type=submit]')
        p.wait_for_function('a.duration>75 && a.currentTime>=60 && !a.paused')
        check(p.evaluate('a.currentTime<64'),'signup from cutoff resumes same song in '+engine)
        p.click('#play')
        p.goto(base+'/?view=release&id=release-0')
        check(p.locator('h1').inner_text()=='Happier Than Hay','release deep link')
        p.goto(base+'/?view=music')
        p.click('[data-song=song-3] .row-play')
        p.wait_for_function('document.querySelector("audio").currentTime>0')
        p.wait_for_function('document.querySelector("#playing").innerText.includes("Walking Home") && document.querySelector("audio").currentTime>0')
        check(p.evaluate('!document.querySelector("audio").paused'),'short song advances naturally to next song')
        check(not errors,'no browser exceptions')
        (site/'data/catalog.json').write_text('[]')
        p.goto(base)
        check('No songs' in p.locator('#content').inner_text() and p.locator('#play').is_disabled(),'empty catalog safe')
    finally:
        b.close()

if __name__=='__main__':
    from admin_song_intake import verify_intake
    from streaming_phase_three import verify_phase_three
    from playwright.sync_api import sync_playwright
    with tempfile.TemporaryDirectory(prefix='stoneward-stream-') as tmp:
        site=Path(tmp)
        asset=seed(site)
        with server(site) as base:
            verify_http(site,base,asset)
            with sync_playwright() as pw:
                verify_intake(pw,seed,server,launch,Client)
                verify_phase_three(pw,seed,server,launch,Client,cli)
                verify_admin(pw,base)
                browser_flow(pw,site,base,'chromium',1440,920)
                browser_flow(pw,site,base,'chromium',390,844)
                if os.environ.get('SF_WEBKIT')=='1':
                    verify_phase_three(pw,seed,server,launch,Client,cli,engine='webkit')
                    browser_flow(pw,site,base,'webkit',414,896)
                verify_artist_signup(pw,site,base,'webkit' if os.environ.get('SF_WEBKIT')=='1' else 'chromium')
    print('Live Streaming integration:',passed,'checks passed')
