"""Playback integration with silent local audio, publication gates and synthetic text only."""
import json, os, runpy, tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
from streaming_phase_three import login

f=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,cli,server,launch,check,Client=(f[k] for k in ('seed','cli','server','launch','check','Client'))
endpoint='api/streaming-lyrics.php?track_id='
editor='admin/api/catalog.php'

def setup(site):
    seed(site)
    catalog=site/'data/catalog.json'
    tracks=json.loads(catalog.read_text())
    for i,t in enumerate(tracks):
        t.update(genre='Acoustic' if i in (0,1) else 'Rock',mood=['Quiet' if i<3 else 'Bright'])
        t.update(metadata={'words_by':'Writer','music_by':'Composer','publisher':'Label','rights_notes':'Private rights'},
                 credits=['Produced by Producer'],lyrics=f'Fixture {i}\nSecond line\n\nFinal <b>line</b>')
    tracks[0]['lyrics_translations']=[{'language':'Spanish','text':'Translated fixture\n\nFinal marker'},
        {'language':'Italian','text':'Private draft'},{'language':'Arabic','text':'مثال'}]
    tracks[3]['mood']=['Solo']
    tracks[-1]['genre']='Private genre'
    catalog.write_text(json.dumps(tracks))
    cli(site,"""foreach(['song-0','song-1','song-2'] as $id){
        sf_songbook_save(['track_id'=>$id,'language'=>'en','status'=>$id==='song-1'?'draft':'published',
        'show_credits'=>$id!=='song-2','sections'=>[['label'=>'Verse','start_line'=>1,'end_line'=>2],
        ['label'=>'Final section','start_line'=>4,'end_line'=>4]],'notes'=>'Private draft'],1);
    }""")

def publication(site,base,p):
    guest=Client(base)
    for key in ['hidden','hidden-release','private-master','missing','']:
        guest.json(endpoint+key,expected=404)
    code,headers,raw=guest.get(endpoint+'song-0')
    info=json.loads(raw)
    assert code==200 and 'no-store' in headers['Cache-Control'] and not info['translations']
    assert 'Private' not in str(info) and len(info['sections'])==2
    assert 'Produced by Producer' in info['credits'] and 'Words by Writer' in info['credits']
    assert guest.json(endpoint+'song-1')['sections']==[] and guest.json(endpoint+'song-2')['credits']==[]
    assert guest.json(endpoint+'song-4')['credits']==['Produced by Producer']
    check(True,'Catalog eligibility, Songbook publication and credit visibility are enforced independently')
    user=Client(base);user.login('listener')
    user.json(editor,{'id':'song-0','track':{'lyrics_translations':[{'language':'Test','text':'Draft','publish':True}]}},403)
    admin=Client(base);admin.login('artist')
    track=admin.json(editor)['catalog'][0]
    def save(changes):
        return admin.json(editor,{'id':'song-0','track':changes,'edit_revision':track['edit_revision']})['track']
    # Simulate a stale editor after a lyrics update. A prior approval cannot transfer to new text.
    versions=track['lyrics_translations']
    versions[0]['publish']=True
    track=save({'lyrics_translations':versions})
    assert len(guest.json(endpoint+'song-0')['translations'])==1
    track=save({'lyrics':track['lyrics'].replace('Second','Updated')})
    assert not guest.json(endpoint+'song-0')['translations']
    check(True,'Non-admin writes are refused and editing the original invalidates approval')
    login(p,base,'artist')
    p.goto(base+'/admin/?view=catalog')
    p.locator('#catalogTable [data-track-id="song-0"] td').first.click()
    box=p.locator('#publishTranslation')
    expect(box).not_to_be_checked()
    box.check()
    p.select_option('#lyricsVersion','2')
    expect(box).not_to_be_checked()
    box.check()
    p.select_option('#lyricsVersion','0')
    expect(box).to_be_checked()
    p.fill('#translatedText','Revised fixture\n\nFinal marker')
    expect(box).not_to_be_checked()
    box.check()
    submitted=p.locator('#trackForm').element_handle()
    p.click('#saveWithLyrics')
    # A transient confirmation on the discarded form is not a successful refresh.
    p.wait_for_function('form=>!form.isConnected',arg=submitted)
    expect(p.locator('#lyricsSaveError')).to_contain_text('Saved lyrics')
    info=guest.json(endpoint+'song-0')
    assert [v['language'] for v in info['translations']]==['Spanish','Arabic']
    assert 'Italian' not in str(info) and 'Private' not in str(info)
    assert 'Revised fixture' not in (site/'assets/js/catalog.js').read_text()
    html=guest.get('')[2]
    assert not any(x in html for x in [b'Revised fixture',b'Fixture 0',b'Private genre',b'Private rights'])
    check(True,'Admin approves two translations independently and drafts never enter the page or public data')
    p.close()

def shot(p,name):
    if os.environ.get('SF_RADIO_SHOTS'):
        p.screenshot(path=str(Path(os.environ['SF_RADIO_SHOTS'])/(name+'.png')))

def verify(site,base,browser,engine):
    errors=[]
    p=browser.new_page(service_workers='block',viewport={'width':1440,'height':900},has_touch=True,color_scheme='dark')
    p.on('pageerror',lambda error:errors.append(str(error)))
    p.set_default_timeout(8500)
    p.add_init_script("""window.actions={};window.MediaMetadata=class {constructor(fields){Object.assign(this,fields)}};
        Object.defineProperty(navigator,'mediaSession',{configurable:true,value:{
          setActionHandler(k,h){window.actions[k]=h},setPositionState(){}
        }});""")
    click=p.click
    p.goto(base)
    p.evaluate("window.a=document.querySelector('#persistentAudio')")
    click('#rail [data-go=radio]')
    expect(p.locator('#station')).to_be_visible()
    assert p.evaluate("a.paused&&!a.src")
    assert p.evaluate("""() => {
        const tracks=JSON.parse(document.querySelector('#library').textContent).tracks;
        const r=SFStreamRadio.create(tracks,()=>null);
        const round=r.station('song:song-0').mix();
        if(round[0].id!=='song-0'||round[1].id!=='song-1')return false;
        if(new Set(round.map(t=>t.id)).size!==tracks.length)return false;
        if(r.station('moods:solo').mix()[0].id!=='song-3')return false;
        if(r.station('moods:quiet').mix().length!==3)return false;
        const h=SFStreamRadio.create(tracks,()=>({played:['song-0'],favorites:['song-1']}));
        const original=Math.random;
        try{Math.random=()=>0.1;return h.station().mix()[0].id==='song-1';}finally{Math.random=original}
    }""")
    check(True,engine+' Station tuning, history ranking, tag fallback, song similarity and no autoplay')
    p.select_option('#station','genres:acoustic')
    shot(p,engine+'-radio')
    click('[data-action=play-radio]')
    p.wait_for_function('!a.paused&&a.currentTime>0')
    if 'Daily' not in p.inner_text('#playing'):click('#player [data-action=next]')
    p.wait_for_function("!a.paused&&a.currentTime>0&&a.src.includes('listen=preview')")
    click('#player [data-action=lyrics]')
    expect(p.locator('.lyric-copy')).to_contain_text('Final <b>line</b>')
    assert not p.locator('.lyric-copy b').count()
    assert 'Writer' in p.inner_text('.song-credits')
    p.select_option('#lyric-language','0')
    expect(p.locator('.lyric-copy')).to_contain_text('Final marker')
    p.select_option('#lyric-language','1')
    expect(p.locator('.lyric-copy [dir=auto]')).to_have_css('direction','rtl')
    p.select_option('#lyric-language','')
    shot(p,engine+'-words')
    p.evaluate("actions.nexttrack({})")
    expect(p.locator('.lyric-song')).to_contain_text('Earth Girl')
    expect(p.locator('.lyric-copy')).to_contain_text('haven’t been published')
    assert not p.locator('#lyric-language').count()
    p.click('#sheet [data-action=next]')
    expect(p.locator('.lyric-copy')).to_contain_text('Fixture 0')
    click('#sheet [data-action=close]')
    for width in [971,768,700,414,390,375,320]:
        p.set_viewport_size({'width':width,'height':844})
        assert p.evaluate("""() => {
            const row=[...document.querySelectorAll('#player button')].filter(b=>b.offsetWidth);
            return document.documentElement.scrollWidth<=innerWidth && row.every(b=>{
                const r=b.getBoundingClientRect(), top=document.elementFromPoint(r.x+r.width/2,r.y+r.height/2);
                return r.right<=innerWidth+1 && b.contains(top);
            });
        }"""),(engine,width)
    p.set_viewport_size({'width':390,'height':844})
    shot(p,engine+'-mobile')
    click('#player [data-action=lyrics]')
    expect(p.locator('.lyric-copy')).to_contain_text('Fixture 0')
    shot(p,engine+'-mobile-words')
    assert p.evaluate("a===document.querySelector('audio')&&!a.paused&&document.querySelector('#sheet').scrollWidth<=innerWidth")
    click('#sheet [data-action=close]')
    check(True,engine+' Original, approved languages, credits and lock-screen skip follow the same audio on desktop and mobile')
    for _ in range(6):click('#player [data-action=next]')
    click('#player [data-action=queue]')
    assert p.locator('.queue-items .song').count()<=8
    assert p.locator('.queue-items .song[aria-current] + .song').count()==1
    click('#sheet [data-action=close]')
    p.wait_for_function('!a.paused&&a.currentTime>0')
    p.evaluate("actions.seekto({seekTime:60})")
    expect(p.locator('#sheet[data-kind=auth]')).to_be_visible()
    assert p.evaluate('a.paused')
    click('#sheet [data-action=close]')
    click('[data-action=stop-radio]')
    assert p.evaluate('a.paused')
    check(True,engine+' Long-running queue stays bounded and radio honors the guest preview cutoff')
    click('.mast [data-action=menu]')
    click('#sheet [data-go=songs]')
    click('[data-song="song-3"] [data-action=more]')
    click('#sheet [data-action=song-radio]')
    expect(p.locator('.radio-caption h2')).to_contain_text('Subtle Surrender')
    p.wait_for_function("!a.paused && a.currentTime>0")
    click('.brand')
    p.wait_for_function("!document.querySelector('#playing').innerText.includes('Subtle Surrender')&&!a.paused&&a.currentTime>0")
    click('.mast [data-action=menu]')
    click('#sheet [data-go=radio]')
    expect(p.locator('[data-action=stop-radio]')).to_be_visible()
    click('.mast [data-action=menu]')
    click('#sheet [data-go=songs]')
    click('[data-song="song-0"] [data-action=more]')
    click('#sheet [data-action=lyrics]')
    expect(p.locator('.lyric-copy')).to_contain_text('Fixture 0')
    p.evaluate('actions.nexttrack({})')
    expect(p.locator('.lyric-copy')).to_contain_text('Fixture 0')
    click('#sheet [data-action=close]')
    # Choose a different song. The active song's row intentionally toggles pause.
    click('[data-song="song-0"] .row-play' if 'Daily Delusions' not in p.inner_text('#playing')
          else '[data-song="song-1"] .row-play')
    click('.mast [data-action=menu]')
    click('#sheet [data-go=radio]')
    expect(p.locator('[data-action=play-radio]')).to_be_visible()
    check(True,engine+' Single-song radio advances at natural end, survives browsing and gives way to a manual song')
    assert not errors,errors
    p.close()

def account(site,base,browser,engine):
    path='api/streaming-library.php'
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>true]);")
    user=Client(base);user.login('listener')
    user.json(path,{'action':'favorite','owner':2,'favorite':True,'id':'song-0'})
    p=browser.new_page(service_workers='block',viewport={'width':1280,'height':800},color_scheme='light')
    p.set_default_timeout(12000)
    login(p,base,'listener')
    p.goto(base+'/#radio/')
    expect(p.locator('.radio-caption p')).to_contain_text('Tuned to')
    p.select_option('#station','genres:acoustic')
    p.click('[data-action=play-radio]')
    p.evaluate("window.audio=document.querySelector('audio')")
    p.wait_for_function("audio.src.includes('listen=full')&&!audio.paused&&audio.currentTime>1.25")
    p.evaluate('audio.currentTime=63')
    p.wait_for_function("audio.currentTime>64&&!audio.seeking")
    p.click('#play')
    p.wait_for_function("""async()=> {
        const book=await (await fetch('api/streaming-library.php')).json();
        return book.history.length>0 && book.resume.some(r=>r.position>=63);
    }""")
    p.select_option('#station','mix')
    expect(p.locator('.radio-caption p')).to_contain_text('Tuned to')
    p.wait_for_function('!audio.paused && audio.currentTime>0')
    p.click('#player [data-action=shuffle]')
    p.click('#player [data-action=shuffle]')
    p.click('#player [data-action=repeat]')
    expect(p.locator('#player [data-action=repeat]')).to_have_attribute('data-repeat','one')
    p.click('#player [data-action=repeat]')
    p.click('#player [data-action=queue]')
    p.locator('.queue-items [data-action=remove]').first.click()
    assert p.locator('.queue-items .song').count()==8
    p.click('#sheet [data-action=close]')
    shot(p,engine+'-signed')
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    p.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(p.locator('.radio-caption p')).to_contain_text('continuous mix')
    assert p.evaluate('!audio.paused')
    # Retuning can preserve the current song at 64s. Exercise both sides of the
    # guest cutoff deliberately, independent of which song the new mix picked.
    def logout(at):
        p.wait_for_function("!audio.paused && audio.duration>75")
        p.evaluate('t=>{audio.currentTime=t}',at)
        p.wait_for_function('t=>!audio.seeking && audio.currentTime>=t && !audio.paused',arg=at)
        p.click('#profile')
        p.click('#sheet [data-action=logout]')
        expect(p.locator('#profile')).to_have_text('Sign in')
        expect(p.locator('[data-action=play-radio]')).to_be_visible()
        assert not p.locator('#rail [data-go=history]').count()
    p.select_option('#station','genres:acoustic')
    logout(64)
    expect(p.locator('#auth')).to_be_visible()
    assert p.evaluate("audio.paused && !audio.getAttribute('src')")
    p.fill('#auth [name=email]','listener@example.invalid')
    p.fill('#auth [name=password]','fixture-only-password')
    p.click('#auth button[type=submit]')
    p.wait_for_function("audio.src.includes('listen=full')&&!audio.paused&&audio.currentTime>=59.8")
    p.select_option('#station','genres:acoustic')
    p.click('[data-action=play-radio]')
    logout(5)
    p.wait_for_function("audio.src.includes('listen=preview') && !audio.paused && audio.currentTime>=5")
    p.close()
    check(True,engine+' Full playback, resume history, queue edits, privacy opt-out and guest access before and after 60s')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site=Path(tmp)
        setup(site)
        with server(site) as base:
            for engine in (['chromium','webkit'] if os.getenv('SF_WEBKIT')=='1' else ['chromium']):
                browser=launch(pw,engine)
                try:
                    if engine=='chromium':publication(site,base,browser.new_page())
                    verify(site,base,browser,engine)
                    account(site,base,browser,engine)
                finally:browser.close()
