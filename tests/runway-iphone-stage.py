"""Exercise blocked end-of-song media and older album questions with a real, local player."""
import hashlib
import json
import os
import re
import runpy
import subprocess
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

ui = runpy.run_path(str(Path(__file__).with_name('runway-cta-ui.py')))
library, messages, server, Client, launch, check, studio, stage, costs, buttons = [
    ui[k] for k in ('library', 'messages', 'server', 'Client', 'launch', 'check', 'studio', 'stage', 'costs', 'buttons')]
question = 'what would you play from Acoustic Demos after hearing this one?'
album = {'song-6':'Line In The Water', 'song-7':'A Second Chance'}
phone = {'width':355, 'height':768}


def fixture(site):
    messages['seed'](site)
    path = site/'data/catalog.json'
    songs = json.loads(path.read_text())
    songs[0]['title'] = 'Lowest Line Of Reason'
    songs[1]['title'] = 'Function Of Disary'
    for song in songs:
        if song['id'] in album:
            song['title'] = album[song['id']]
    songs[8]['state'] = 'private'
    path.write_text(json.dumps(songs))
    path = site/'data/releases.json'
    releases = json.loads(path.read_text())
    releases[0]['title'] = 'Acoustic Demos'
    path.write_text(json.dumps(releases))
    runtime = site/'api/agent-runtime.php'
    anchor = "    $angle=$brief['liked_song']"
    runtime.write_text(runtime.read_text().replace(anchor, "    $copy='"+question+"';\n"+anchor))
    if os.getenv('SF_RUNWAY_CAPTURE'):
        subprocess.run(['ffmpeg', '-loglevel', 'error', '-loop', '1', '-i', str(site/'assets/images/streaming-sunset.webp'),
                        '-t', '5', '-vf', 'scale=1086:362', '-pix_fmt', 'yuv420p', '-threads', '2', '-c:v', 'libx264',
                        '-movflags', '+faststart', '-y', str(site/'test.mp4')], check=True)


def replay(site, page, admin, job, starts, actions):
    # This saved video predates track links. An admin has since turned off interactions.
    admin.json('admin/api/runway-quality.php', dict(action='settings', mode='cinematic', interactions=False, adaptive=False))
    path = site/'storage/runway/index.json'
    state = json.loads(path.read_text())
    old = state['jobs'][job['id']]
    for key in ('actions', 'actionTrack', 'interactive'):
        old.pop(key, None)
    old['line'] = question
    path.write_text(json.dumps(state))
    before, baseline = costs(site), len(actions)
    item = library['open_library'](page, True)[job['id']]
    library['select'](page, item, True)
    group = page.locator(buttons)
    expect(group).to_have_count(2)
    expect(page.locator('#hero .runway-line')).to_have_text('Dave, '+question)
    for track, title in album.items():
        button = page.locator(buttons+'[data-track="'+track+'"]')
        expect(button).to_contain_text(title)
        expect(button).to_have_accessible_name(re.compile(re.escape(title)))
    page.wait_for_function("""()=>!document.querySelector('#hero').getAnimations({subtree:true})
        .some(a=>a.playState==='running' && a.effect.getTiming().iterations!==Infinity)""", timeout=3500)
    ui['capture'](page, 'album-replay')
    assert group.evaluate_all("""links=>links.every(el=>{
        const r=el.getBoundingClientRect(), rect=q=>document.querySelector(q).getBoundingClientRect();
        return r.top>=rect('.song-message .runway-line').bottom-1 && r.bottom<=rect('#hero .stage-library').top+1 &&
            r.left>=0 && r.right<=innerWidth && el.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));
    })""")
    target = next(track for track in album if track!=starts[-1])
    page.locator(buttons+'[data-track="'+target+'"]').tap()
    ui['playing'](page, dict(track=target, title=album[target]), starts, 3)
    assert not {'prepare','message','engage','conversation'}.intersection(actions[baseline:]), actions
    assert costs(site)==before
    check(True, '355px My Videos replay offers only playable Acoustic Demos songs and hands off once without another answer or render')


def scenario(site, base, browser, admin, mobile):
    page, actions, errors = library['session'](browser, base, account='listener' if mobile else 'artist', mobile=mobile)
    if mobile:
        page.set_viewport_size(phone)
        page.emulate_media(color_scheme='light')
    starts = []
    page.on('request', lambda r: starts.append(r.post_data_json['track_id']) if r.method=='POST' and
            r.url.endswith('/api/listening.php') and r.post_data_json['event_type']=='start' else None)
    # Simulate browser policy only for the stage. A genuine click/tap must unlock real media playback.
    page.add_init_script("""(()=>{
        const play=HTMLMediaElement.prototype.play;
        window.denied=[];window.filmEnds=0;
        let allow=false;
        document.addEventListener('click',e=>{if(e.isTrusted&&e.target.closest('.stage-resume'))allow=true},true);
        document.addEventListener('ended',e=>{if(e.target.classList.contains('runway-film'))filmEnds++},true);
        HTMLMediaElement.prototype.play=function(){
            if(!allow && this.src.includes('/api/runway-media.php') && (this.tagName==='AUDIO'||%s)){
                denied.push(this.tagName);
                return Promise.reject(new DOMException('Fixture autoplay rejection','%s'));
            }
            return play.call(this);
        };
    })()""" % ('true' if mobile else 'false', 'NotAllowedError' if mobile else 'AbortError'))
    page.goto(base)
    page.locator('#player [data-action=queue]').click()
    upcoming = page.locator('.queue-items [aria-current] + .song strong').text_content()
    next_song = page.evaluate("""title=>{
        const t=JSON.parse(document.getElementById('library').textContent).tracks.find(t=>t.title===title);
        return {title,track:t.id};
    }""", upcoming)
    page.keyboard.press('Escape')
    with page.expect_response(ui['stage_request']('message'), timeout=22000) as render:
        library['start_song'](page)
    job = render.value.json()['job']
    messages['finish_render'](site, job)
    resume = page.locator('#hero.stage-open .stage-mute.stage-resume')
    expect(resume).to_be_visible(timeout=15000)
    expect(resume).to_have_text('Play video' if mobile else 'Play with voice')
    expect(page.locator('#hero .stage-settings')).to_be_visible()
    expect(page.locator('#hero .stage-skip')).to_be_hidden()
    expect(page.locator('#hero dialog[open]')).to_have_count(0)
    expect(page.locator(buttons)).to_have_count(2)
    expect(page.locator('#hero .runway-line')).to_contain_text(question)
    if mobile:
        expect(page.locator('#hero .runway-line')).to_have_text('Dave, '+question)
        page.wait_for_function("""()=>!document.querySelector('#hero').getAnimations({subtree:true})
            .some(a=>a.playState==='running' && a.effect.getTiming().iterations!==Infinity)""", timeout=3500)
        # A rejected picture must never attempt narration, even on automatic retry.
        assert set(page.evaluate('denied'))=={'VIDEO'}
        assert 'played' not in actions
        ui['capture'](page, 'tap-to-play')
        resume.tap()
    else:
        assert page.evaluate('denied')==['AUDIO']
        page.wait_for_function("document.querySelector('#hero .runway-film')?.currentTime>.1", timeout=3000)
        resume.click()
    page.wait_for_function("""()=>{
        const v=document.querySelector('#hero .runway-film');
        return v?.currentTime>.05&&!v.paused&&window.speech&&!speech.muted&&!speech.paused&&speech.currentTime>.05;
    }""", timeout=4500)
    expect(resume).to_have_count(0)
    expect(page.locator('#hero .stage-mute')).to_be_hidden()
    assert starts==['song-0'] and page.evaluate("musicEvents.filter(t=>t==='play').length") == 1, starts
    ui['playing'](page, next_song, starts, 2)
    assert page.evaluate('filmEnds')==1 and actions.count('played')==1, actions
    check(True, ('blocked video and speech' if mobile else 'interrupted voice')+
          ' leave the actions accessible and allow a tap to resume before a single queue advance')
    def playback():
        ref = hashlib.sha256(('runway-debug:'+job['id']).encode()).hexdigest()[:8]
        jobs = admin.json('admin/api/runway-debug.php')['report']['jobs']
        return next(row['playback'] for row in jobs if row['ref']==ref)

    timeline = playback()
    events = {step['event'] for step in timeline['steps']}
    assert {'open','frame','tap','voice','completed'} <= events and timeline['nextPlay'], timeline
    if mobile:
        assert {'blocked','waiting','recovered'} <= events, timeline
        replay(site, page, admin, job, starts, actions)
        assert playback()==timeline
    else:
        assert 'voiceError' in events, timeline
    check(True, 'DDD reports live recovery, picture, voice and subsequent listening without recording library replays')
    assert not errors, errors
    page.close()


def portrait(site, base, browser):
    subprocess.run(['ffmpeg','-loglevel','error','-i',str(site/'test.mp4'),'-f','lavfi','-i','anullsrc=r=44100:cl=mono',
                    '-shortest','-c:v','copy','-c:a','aac','-movflags','+faststart','-y',str(site/'portrait.mp4')], check=True)
    page, _, errors = library['session'](browser, base, mobile=True)
    page.set_viewport_size(phone)
    page.goto(base)
    page.evaluate("""()=>{
        const frame=document.createElement('aside'), panel=document.createElement('div');
        frame.className='song-message in-stage'; panel.className='stage-film-controls';
        document.getElementById('hero').append(frame); frame.append(panel);
        const play=HTMLMediaElement.prototype.play;
        window.finished=[];
        window.begin=error=>{
            window.attempts=[];
            HTMLMediaElement.prototype.play=function(){
                if(this.tagName==='VIDEO' && (error!=='NotAllowedError'||!this.muted)){
                    attempts.push(this.muted);
                    return Promise.reject(new DOMException('Fixture portrait interruption',error));
                }
                return play.call(this);
            };
            window.clip=SFRunwayVideo.message(frame,panel,{video:'portrait.mp4',kind:'avatar',audio:'',line:'Sample'},
                document.getElementById('persistentAudio'),reason=>{finished.push(reason);clip.destroy();frame.querySelector('video').remove()});
        };
        panel.addEventListener('click',e=>{if(e.isTrusted)HTMLMediaElement.prototype.play=play},true);
    }""")
    for error in ('NotAllowedError', 'AbortError', 'NotSupportedError'):
        page.evaluate('error=>begin(error)', error)
        resume = page.locator('#hero .stage-resume')
        expect(resume).to_have_text('Play with voice' if error=='NotAllowedError' else 'Play video')
        if error=='NotAllowedError':
            page.wait_for_function('clip.driver().currentTime>.05 && clip.driver().muted', timeout=3500)
        assert page.evaluate('attempts')==([False,True] if error=='AbortError' else [False])
        resume.tap()
        page.wait_for_function('clip.driver().currentTime>.05 && !clip.driver().paused && !clip.driver().muted', timeout=3500)
        page.locator('#hero .stage-skip').tap()
    assert page.evaluate('finished')==['skipped']*3 and not errors, errors
    page.close()
    check(True, 'embedded portraits retry muted when allowed and stay available for a tap after startup errors')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        fixture(site)
        with server(site) as base, sync_playwright() as pw:
            admin = Client(base)
            admin.login('artist')
            admin.json(studio, messages['settings'])
            admin.json(studio, dict(action='listener_settings', enabled=True, confirmed=True, format='short',
                                    direction={'topic':'invitation','sourcing':'new'}))
            admin.json('admin/api/runway-quality.php', dict(action='settings', mode='cinematic', interactions=True, adaptive=False))
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                scenario(site, base, browser, admin, False)
                scenario(site, base, browser, admin, True)
                portrait(site, base, browser)
            finally:
                browser.close()
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)', (site/'php.log').read_text())
