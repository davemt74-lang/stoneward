"""Replay saved clips between silent local songs in DDD without listener or generation activity."""
import json
import os
import runpy
import sqlite3
import tempfile
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

fixtures = runpy.run_path(str(Path(__file__).with_name('runway-catalog-ui.py')))
hero, cli, server, Client, launch, check, calls, catalog, studio = [
    fixtures[key] for key in ('hero', 'cli', 'server', 'Client', 'launch', 'check', 'calls', 'catalog', 'studio')]
stage = 'admin/runway-stage-test.php?id='


def prepare(site, base):
    admin, sample = fixtures['prepare'](site, base)
    # Make every available song longer than the test window. The three-second speech
    # fixture is still used for the clip itself.
    path = site/'data/catalog.json'
    songs = json.loads(path.read_text())
    for song in songs:
        if song['duration'] < 10:
            song.update(audio='assets/audio/fixture.mp3', duration=76)
    path.write_text(json.dumps(songs))
    cli(site, """require_once SF_ROOT.'/api/listening-playback-core.php';
        sf_listening_playback_schema();
        sf_privacy_save_profile(1,['listening_history_enabled'=>true,'personalization_enabled'=>true]);
        sf_listen_record(1,'existing-history','song-0','pause',7,76);""")
    saved, = admin.json(catalog, {'action': 'save', 'id': sample['id']})['studio']['catalog']
    private = fixtures['private_render'](site, admin)
    library = admin.json(catalog, {'action': 'save', 'id': private['id']})['studio']['catalog']
    personal, = [item for item in library if item['id'] != saved['id']]
    assert personal['loop'] and personal['line'] == private['line']
    admin.json(studio, {'action': 'personal_remove', 'id': private['id']})
    return admin, saved, personal


def access(site, base, admin, item):
    guest, other = Client(base), Client(base)
    other.login('listener')
    url = stage+item['id']
    assert guest.get(url)[0] == 401 and other.get(url)[0] == 403
    cli(site, """sf_db()->exec("UPDATE users SET role='admin' WHERE id=2");""")
    assert other.get(url)[0] == 404
    assert other.get('admin/'+item['video'])[0] == 404
    for value in ('', 'invalid', '0'*32):
        assert admin.get(stage+value)[0] == 404
    code, headers, body = admin.get(url)
    assert code == 200 and 'no-store' in headers.get('Cache-Control', '')
    assert admin.get(url, method='POST')[0] == 405
    assert b'listening-telemetry.js' not in body
    assert 'frame-ancestors \'self\'' in headers['Content-Security-Policy']
    assert all(text.encode() not in body for text in (hero['secret'], item['prompt'], 'Private song', 'Master only'))
    check(True, 'only the owning admin can test a saved clip, even with listener generation off')


def snapshot(site):
    # DDD may fetch a new organization balance. It must never start or poll a render.
    state = json.loads((site/'storage/runway/index.json').read_text())
    with sqlite3.connect(site/'fixture.sqlite') as db:
        history = [db.execute('SELECT * FROM '+table).fetchall() for table in
                   ('listening_events', 'listening_playbacks', 'listening_playback_receipts', 'listening_audience')]
    assert history[0] and state['settings']['mode'] == 'auto'
    return (history, [request for request in calls(site) if request[0] != 'organization'],
            {key: state.get(key) for key in ('reserved', 'released', 'today', 'settings', 'jobs', 'tests',
                                             'productions', 'catalog', 'visuals')})


# Observe the browser's native playing/ended events, including detached voice audio.
# Only the first music play on the mobile run is denied, to exercise the gesture fallback.
probe = """(()=>{
    if(!location.pathname.endsWith('/admin/runway-stage-test.php'))return;
    window.run={events:[],starts:[],blocked:false};
    const play=HTMLMediaElement.prototype.play;
    HTMLMediaElement.prototype.play=function(){
        if(this.id==='persistentAudio' && BLOCK && !run.blocked){
            run.blocked=true;
            return Promise.reject(new DOMException('Gesture required','NotAllowedError'));
        }
        if(this.tagName==='AUDIO' && this.id!=='persistentAudio')window.voice=this;
        return play.call(this);
    };
    for(const type of ['play','playing','ended'])document.addEventListener(type,e=>{
        const media=e.target;
        if(media.id==='persistentAudio'){
            run.events.push('song-'+type);
            // WebKit dispatches another 'playing' after the seek to the ending.
            if(type==='play')run.starts.push(media.src);
            if(type==='playing')run.inStage=!!document.querySelector('#hero.stage-open');
        }else if(media.tagName==='VIDEO')run.events.push('video-'+type);
    },true);
})()"""


def verify(base, browser, item, mobile):
    size = {'width': 390, 'height': 844} if mobile else {'width': 1440, 'height': 900}
    label = 'mobile' if mobile else 'desktop'
    page = browser.new_page(viewport=size, is_mobile=mobile, has_touch=mobile, service_workers='block')
    page.set_default_timeout(10000)
    page.add_init_script(probe.replace('BLOCK', 'true' if mobile else 'false'))
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda route: route.fulfill(json={'ok': True, 'models': []}))
    errors, requests = [], []
    page.on('pageerror', lambda err: errors.append(str(err)))
    page.on('request', lambda req: requests.append(urlsplit(req.url).path))
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=dashboard')
    page.locator('#adminProfileToggle').focus()
    page.keyboard.type('ddd')
    dashboard = page.locator('#runwayDebug')
    button = page.locator('#runwayDebugCatalog [data-id="'+item['id']+'"] [data-rc="stage-test"]')
    dialog = page.locator('#runwayCatalogStage')
    iframe = page.locator('iframe#runwayCatalogStageFrame')
    url = base+'/'+stage+item['id']
    expect(dashboard).to_be_visible()
    expect(page.locator('#runwayDebugCatalog [data-rc="stage-test"]')).to_have_count(2)
    expect(button).to_be_enabled()
    expect(page.locator('#runwayCatalogStageHint')).to_contain_text('No Runway credits')
    expect(button).to_have_accessible_name('Test song ending')

    def activate(control):
        if mobile:
            control.tap()
        else:
            control.click()

    def open_stage():
        activate(button)
        expect(dialog).to_be_visible()
        expect(iframe).to_have_count(1)
        frame = iframe.element_handle().content_frame()
        frame.wait_for_url(url)
        return frame

    def closed():
        expect(dialog).not_to_be_visible()
        expect(iframe).to_have_count(0)
        expect(dashboard).to_be_visible()
        expect(button).to_be_focused()

    def capture(name):
        assert dialog.evaluate('el=>el.scrollWidth<=el.clientWidth+1')
        assert frame.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
        if os.getenv('SF_RUNWAY_CAPTURE'):
            page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+label+'-'+name+'.png')

    frame = open_stage()
    music = frame.locator('#persistentAudio')
    start = frame.locator('#stageTestStart')
    assert frame.evaluate("""()=>{
        const data=JSON.parse(document.querySelector('#library').textContent);
        return !data.viewer && !data.songMessages && !data.heroVideo && !data.csrf && !window.SFListeningTelemetry;
    }""")
    if mobile:
        frame.wait_for_function('run.blocked')
        expect(start).to_be_visible()
        assert music.evaluate('el=>el.paused') and not frame.evaluate('run.events')
        capture('blocked')
        activate(start)
    frame.wait_for_function("""()=>{
        const song=document.querySelector('#persistentAudio');
        return !song.paused && song.currentTime>0 && song.duration-song.currentTime<6;
    }""")
    assert not frame.locator('#hero.stage-open,.song-message').count()
    capture('song')
    panel = frame.locator('#hero.stage-open.with-message .song-message')
    expect(panel.locator('.runway-line')).to_have_text(item['line'], timeout=8500)
    frame.wait_for_function("""()=>{
        const v=document.querySelector('#hero .runway-film');
        return v?.playsInline && !v.paused && v.currentTime>0 && window.voice &&
            !voice.muted && !voice.paused && voice.currentTime>0;
    }""")
    assert music.evaluate('el=>el.ended')
    assert frame.evaluate('voice.src') == base+'/admin/'+item['audio']
    assert panel.locator('video').evaluate('el=>el.src') == base+'/admin/'+item['video']
    assert panel.locator('video').evaluate('el=>el.loop') == item['loop']
    frame.wait_for_function("""()=>!document.querySelector('#hero').getAnimations({subtree:true})
        .some(a=>a.playState==='running' && a.effect.getTiming().iterations!==Infinity)""")
    capture('expanded')
    events = frame.evaluate('run.events')
    assert events.count('song-play') == 1 and events.index('song-ended') < events.index('video-playing'), events
    check(True, label+' uses the real song ending and expands the correct saved clip with private narration')
    gear = panel.get_by_role('button', name='Video settings')
    activate(gear)
    settings = panel.get_by_role('dialog', name='Video settings')
    expect(settings).to_be_visible()
    if mobile:
        activate(settings.get_by_role('button', name='Skip video'))
    else:
        # Escape in the nested modal must not exit the rehearsal iframe.
        page.keyboard.press('Escape')
        expect(settings).to_be_hidden()
        expect(gear).to_be_focused()
        expect(dialog).to_be_visible()
    frame.wait_for_function("run.starts.length===2 && run.events.at(-1)==='song-playing'")
    expect(frame.locator('#hero.stage-open,.song-message')).to_have_count(0)
    assert frame.evaluate('!run.inStage && voice.paused')
    assert music.evaluate('el=>!el.paused')
    events = frame.evaluate('run.events')
    if mobile:
        assert 'video-ended' not in events, events
    else:
        assert events.index('video-ended') < len(events)-1 and events[-1] == 'song-playing', events
        frame.wait_for_function("document.querySelector('#persistentAudio').paused", timeout=8500)
    starts = frame.evaluate('run.starts')
    assert len(starts) == 2 and starts[0] != starts[1], starts
    capture('next')
    if not mobile:
        expect(start).to_have_text('Replay test')
        activate(start)
        frame.wait_for_function("run.starts.length===3 && run.events.at(-1)==='song-playing'")
        assert frame.evaluate('run.starts[2]===run.starts[0]')
        check(True, 'Replay test restarts the original music queue')
    activate(frame.locator('#stageTestClose'))
    closed()
    check(True, 'mobile handles autoplay denial and Skip without a second advance' if mobile else
          'desktop collapses after natural video playback and stops after sampling the next song')

    if not mobile:
        frame = open_stage()
        frame.wait_for_function("run.events.includes('song-playing')")
        activate(frame.locator('#stageTestClose'))
        closed()
        # A failed iframe load must leave a parent close control available.
        page.route(url, lambda route: route.fulfill(status=404, content_type='text/html', body='Unavailable'))
        open_stage()
        activate(page.locator('#runwayCatalogStageClose'))
        closed()
        check(True, 'closing mid-song and closing an unavailable test both remove the iframe and restore focus')
    page.close()
    assert not errors, errors
    assert not {'/api/listening.php', '/api/streaming-stage.php'}.intersection(requests), requests


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        hero['prepare'](site)
        with server(site) as base, sync_playwright() as pw:
            admin, sample, personal = prepare(site, base)
            access(site, base, admin, personal)
            admin.json(studio, {'action': 'listener_settings', 'enabled': True, 'confirmed': True, 'format': 'short'})
            before = snapshot(site)
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(base, browser, sample, False)
                verify(base, browser, personal, True)
            finally:
                browser.close()
            assert before == snapshot(site)
            check(True, 'no listening history, playback receipts, provider tasks, credits or catalog items change')
            for action in ('archive', 'delete'):
                admin.json(catalog, {'action': action, 'id': personal['id'], 'confirmed': True})
                assert admin.get(stage+personal['id'])[0] == 404
            check(True, 'archiving or deleting a video prevents a new test from its old URL')
