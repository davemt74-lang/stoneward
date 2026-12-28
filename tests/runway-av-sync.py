"""Exercise hero and Admin A/V startup with independently delayed local picture and voice."""
from contextlib import contextmanager
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
import runpy
import subprocess
import tempfile
from threading import Event, Thread

from playwright.sync_api import sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))


@contextmanager
def media(site):
    # Hold every range of the selected stream, including WebKit's initial two-byte request.
    requested, release = Event(), Event()

    class Handler(SimpleHTTPRequestHandler):
        def __init__(self, *args, **kwargs):
            super().__init__(*args, directory=str(site), **kwargs)

        def log_message(self, *args):
            pass

        def do_GET(self):
            path = Path(self.translate_path(self.path))
            if path.suffix not in ('.mp3', '.mp4'):
                return super().do_GET()
            if self.path.endswith('?hold=1'):
                requested.set()
                release.wait(15)
            data = path.read_bytes()
            first, last = 0, len(data)-1
            partial = self.headers.get('Range', '').startswith('bytes=')
            if partial:
                start, end = self.headers['Range'][6:].split('-', 1)
                first, last = int(start or 0), min(last, int(end or last))
            self.send_response(206 if partial else 200)
            self.send_header('Accept-Ranges', 'bytes')
            self.send_header('Cache-Control', 'no-store')
            self.send_header('Content-Type', self.guess_type(str(path)))
            self.send_header('Content-Length', str(last-first+1))
            if partial:
                self.send_header('Content-Range', f'bytes {first}-{last}/{len(data)}')
            self.end_headers()
            try:
                self.wfile.write(data[first:last+1])
            except OSError:
                pass  # A canceled player may have already closed the socket.

    with ThreadingHTTPServer(('127.0.0.1', 0), Handler) as server:
        Thread(target=server.serve_forever, daemon=True).start()
        try:
            yield f'http://127.0.0.1:{server.server_port}', requested, release
        finally:
            release.set()
            server.shutdown()


def verify(browser, engine, base, requested, release, scenario):
    requested.clear()
    release.clear()
    page = browser.new_page(viewport={'width':390, 'height':844}, is_mobile=True)
    page.set_default_timeout(11000)
    errors = []
    page.on('pageerror', lambda exc: errors.append(str(exc)))
    page.goto(base+'/test.html')
    page.evaluate("""scenario=>{
        const host=document.querySelector('#frame'), panel=document.querySelector('#panel');
        const song=document.querySelector('#song');
        const job={video:'picture.mp4',audio:'line.mp3',line:'Local sample'};
        job[scenario==='slow-voice'?'audio':'video']+='?hold=1';
        if(scenario==='fallback')HTMLVideoElement.prototype.requestVideoFrameCallback=undefined;
        if(scenario==='retry'){
            const play=HTMLVideoElement.prototype.play;
            let blocks=2;
            HTMLVideoElement.prototype.play=function(){
                if(blocks-->0)return Promise.reject(new DOMException('Tap to play','NotAllowedError'));
                return play.call(this);
            };
        }
        window.events=[];
        window.Audio=new Proxy(Audio,{construct(target,args){
            const audio=window.speech=new target(...args);
            audio.addEventListener('playing',()=>{
                const video=host.querySelector('video');
                events.push({type:'voice',ready:video?.readyState,visible:!!video&&
                    video.videoWidth>0&&video.getBoundingClientRect().height>0&&
                    getComputedStyle(video).opacity>0,muted:audio.muted});
            });
            return audio;
        }});
        host.addEventListener('playing',()=>events.push({type:'picture'}),true);
        document.querySelector('#start').onclick=()=>{
            if(scenario==='admin'){
                window.clip=SFRunwayVideo.player(host,panel,job);
                clip.play(true);
            }else{
                window.clip=SFRunwayVideo.message(host,panel,job,song,
                    ()=>events.push({type:'finished'}),()=>events.push({type:'played'}));
            }
        };
    }""", scenario)
    try:
        page.locator('#start').click()
        if scenario == 'retry':
            page.locator('.stage-resume').click()
        assert requested.wait(5), f'{engine} {scenario} did not request delayed media'
        if scenario == 'slow-voice':
            page.wait_for_function("events.some(e=>e.type==='picture')")
            page.wait_for_timeout(650)
            assert page.evaluate("""() => {
                const video=document.querySelector('video');
                return video.paused && video.currentTime<.35 && video.readyState>=2 &&
                    speech.currentTime===0 && speech.readyState<2 && !events.some(e=>e.type==='voice');
            }"""), page.evaluate('events')
        else:
            page.wait_for_timeout(650)
            assert page.evaluate("""speech.paused && speech.currentTime===0 && !events.length &&
                document.querySelector('video').readyState<2"""), page.evaluate('events')
        if scenario == 'cancel':
            page.evaluate('clip.destroy()')
            release.set()
            page.wait_for_timeout(500)
            assert page.evaluate('speech.paused&&!events.length'), page.evaluate('events')
        else:
            release.set()
            page.wait_for_function("!speech.paused && !speech.muted && speech.currentTime>.15")
            if scenario == 'slow-voice':
                page.wait_for_function("speech.currentTime>.55")
                assert page.evaluate("""() => {
                    const video=document.querySelector('video');
                    return !video.paused && video.currentTime>.4 && Math.abs(video.currentTime-speech.currentTime)<.35;
                }"""), page.evaluate('events')
            trace=page.evaluate('events')
            kinds=[e['type'] for e in trace]
            assert kinds.count('voice')==1 and kinds.index('picture')<kinds.index('voice'), trace
            first=trace[kinds.index('voice')]
            assert first['ready']>=2 and first['visible'] and not first['muted'], trace
            if scenario!='admin':
                assert kinds.count('played')==1 and 'finished' not in kinds, trace
            page.evaluate('clip.destroy()')
            assert page.evaluate('speech.paused')
        assert not errors, errors
        fixture['check'](True, f'{engine} {scenario} · no voice before a visible picture or after cancellation')
    finally:
        release.set()
        page.close()


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        for name in ['assets/js/runway-video.js','assets/css/streaming.css','assets/images/streaming-sunset.webp']:
            (site/name).parent.mkdir(exist_ok=True,parents=True)
            (site/name).write_bytes((fixture['ROOT']/name).read_bytes())
        subprocess.run('ffmpeg -loglevel error -f lavfi -i testsrc2=s=640x272:r=24:d=4 -c:v libx264 -threads 2 -pix_fmt yuv420p -movflags +faststart'.split()+[str(site/'picture.mp4')],check=True)
        subprocess.run('ffmpeg -loglevel error -f lavfi -i anullsrc=r=44100:cl=mono:d=3 -b:a 64k'.split()+[str(site/'line.mp3')],check=True)
        (site/'test.html').write_text('''<!doctype html><meta name="viewport" content="width=device-width">
          <link rel="stylesheet" href="assets/css/streaming.css"><script src="assets/js/runway-video.js"></script>
          <audio id="song"></audio><button id="start">Play</button>
          <div id="hero" class="stage-open" style="height:330px;width:100%;position:relative;isolation:isolate">
          <aside id="frame" class="song-message in-stage"><div id="panel"></div></aside></div>''')
        with media(site) as server, sync_playwright() as pw:
            for engine in ('chromium','webkit'):
                browser=fixture['launch'](pw,engine)
                try:
                    for scenario in ('message','fallback','cancel','retry','admin','slow-voice'):
                        verify(browser,engine,*server,scenario)
                finally:
                    browser.close()
