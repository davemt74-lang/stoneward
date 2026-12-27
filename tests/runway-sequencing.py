"""Real media timing on both stage consumers with local silent files and no external traffic."""
import os
import runpy
import subprocess
import tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright

hero = runpy.run_path(str(Path(__file__).with_name('runway-hero.py')))
check = hero['check']


def verify(site, browser, base):
    page = browser.new_page(viewport={'width': 390, 'height': 844}, is_mobile=True, service_workers='block')
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    errors = []
    page.on('pageerror', lambda exc: errors.append(str(exc)))
    page.goto(base+'/sequence.html')
    page.evaluate("""()=>{
        const owner=2, controller=new AbortController();
        const button=document.querySelector('button');
        window.Audio=new Proxy(Audio,{construct(target,args){
            const voice=new target(...args);
            window.voice=voice;
            return voice;
        }});
        const song=document.querySelector('#song');
        window.stage=SFRunwayStage.create(null,async body=>{
            observations.push(body);
            throw Error('Offline telemetry');
        },{
            owner:()=>owner,available:()=>true,audio:song,
            expand(){window.started=performance.now();},
            collapse(){window.elapsed=performance.now()-started;window.collapsed++;}
        });
        // Each actual start emits play followed by playing. Buffer recovery
        // emits another playing without a new play. Count first decoded frames
        // while still failing on a real restart of the same shot.
        const starting=new WeakSet(), openingHold=new WeakMap();
        // A slow voice may hold the first decoded picture. A resume at the
        // same position continues that shot. A seek or rewind is a new start.
        document.addEventListener('pause',({target:v})=>{
            if(v.tagName==='VIDEO'&&!v.ended&&seen.length===1&&v.currentTime<.35&&
               window.voice&&voice.currentTime===0)openingHold.set(v,v.currentTime);
        },true);
        document.addEventListener('seeking',({target:v})=>openingHold.delete(v),true);
        document.addEventListener('play',({target:v})=>{
            if(v.tagName!=='VIDEO')return;
            const heldAt=openingHold.get(v);
            openingHold.delete(v);
            if(heldAt!==undefined&&!v.seeking&&v.currentTime>=heldAt&&v.currentTime-heldAt<.1)return;
            starting.add(v);
        },true);
        document.addEventListener('playing',event=>{
            if(starting.delete(event.target))seen.push(event.target.getAttribute('src'));
        },true);
        window.job={video:'test.mp4',audio:'long.mp3',line:'A complete thought. '.repeat(23).trim(),
            loop:true,id:'personal',targetSeconds:15,seconds:5,shots:['second.mp4','third.mp4']};
        button.onclick=()=>{
            window.seen=[];window.observations=[];window.resumed=window.collapsed=0;
            stage.playSaved(job,controller.signal).then(()=>window.resumed++);
        };
    }""")
    run = page.locator('#start')
    run.click()
    page.wait_for_function('window.voice && voice.currentTime > 1 && !voice.paused')
    page.wait_for_function("seen.includes('second.mp4')", timeout=8500)
    page.wait_for_function("seen.includes('third.mp4')", timeout=8500)
    assert page.locator('#hero video').count() == 1
    page.wait_for_function("voice.currentTime>18.5", timeout=13000)
    assert page.evaluate('stage.showing() && !resumed && !collapsed && !voice.paused')
    assert len(page.locator('.runway-line').text_content()) < 90
    page.wait_for_function('resumed===1', timeout=10000)
    assert page.evaluate('!stage.showing() && voice.paused && collapsed===1 && elapsed>=20000 && elapsed<29000')
    assert page.evaluate('seen.slice(0,4)') == ['test.mp4','second.mp4','third.mp4','test.mp4']
    first = dict(owner=2,id='personal',action='played')
    assert page.evaluate('JSON.parse(JSON.stringify(observations))') == [first,{**first,'shot':0},{**first,'shot':1}]
    check(True, 'a 21s recording outlasts its 15s estimate and the old 18s cutoff, cycles three silent shots, closes and resumes once')

    page.evaluate("job.shots=['missing.mp4']")
    run.click()
    page.wait_for_function('document.querySelector("#hero video")?.loop && voice.currentTime>.5',timeout=8500)
    assert page.evaluate('seen[0]==="test.mp4"')
    assert page.evaluate('JSON.parse(JSON.stringify(observations))') == [first]
    page.locator('.song-message .stage-settings').click()
    page.locator('.song-message dialog[open]').get_by_text('Skip video').click()
    page.wait_for_function('resumed===1 && voice.paused && collapsed===1')
    check(True, 'an unavailable extra falls back to the original loop and skip releases both tracks')

    page.evaluate("job.shots=[]")
    run.click()
    page.wait_for_function('!voice.paused && voice.currentTime>.3')
    page.evaluate('voice.pause()')
    page.wait_for_function('resumed===1', timeout=13500)
    assert page.evaluate('!stage.showing() && collapsed===1 && elapsed<13500')
    check(True, 'a frozen narration releases the queue even while the silent video is moving')

    # Stop a fully buffered picture once narration has ended. Only the video should resume.
    page.evaluate("""()=>{
        job.loop=false;job.audio='assets/audio/brief.mp3';
        window.realEnds=0;
        document.addEventListener('ended',e=>{if(e.target.tagName==='VIDEO')realEnds++;},true);
    }""")
    run.click()
    page.wait_for_function("voice.ended && document.querySelector('#hero video')?.currentTime>3.2")
    page.evaluate("document.querySelector('#hero video').pause()")
    page.wait_for_function('resumed===1', timeout=7200)
    assert page.evaluate('collapsed===1 && realEnds===1 && elapsed<8200 && observations.length===1')
    check(True, 'a stalled picture recovers after speech and reaches its native end without a second play receipt')
    page.evaluate("job.loop=true;job.audio='long.mp3'")
    page.evaluate("""()=>{
        document.querySelector('#start').onclick=()=>{
            window.player=SFRunwayVideo.player(document.querySelector('#hero'),document.querySelector('#controls'),
                {...job,shots:['second.mp4']});
            player.play(true);
        };
    }""")
    run.click()
    page.wait_for_function("document.querySelector('#hero video')?.getAttribute('src')==='second.mp4' && voice.currentTime>5", timeout=9000)
    page.evaluate('player.destroy()')
    assert page.evaluate("!document.querySelector('video') && voice.paused")
    assert not errors, errors
    check(True, 'Admin preview uses the same shot sequence and cancels all media on close')
    page.close()


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        hero['prepare'](site)
        for name in ('second.mp4','third.mp4'):
            (site/name).write_bytes((site/'test.mp4').read_bytes())
        subprocess.run(['ffmpeg','-loglevel','error','-f','lavfi','-i','anullsrc=r=22050:cl=mono',
                        '-t','21','-b:a','32k',str(site/'long.mp3')],check=True)
        (site/'sequence.html').write_text('''<!doctype html><script src="assets/js/runway-video.js"></script>
            <script src="assets/js/streaming-stage.js"></script><button id="start">Test</button>
            <audio id="song"></audio><div id="hero"></div><div id="controls"></div>''')
        with hero['server'](site) as base, sync_playwright() as pw:
            browser=hero['launch'](pw, os.getenv('SF_BROWSER','chromium'))
            try:
                verify(site,browser,base)
            finally:
                browser.close()
