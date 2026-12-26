"""Verify a two-song interval in the real player with silent media and isolated provider doubles."""
import json
import os
from pathlib import Path
import runpy
import shutil
import tempfile

from playwright.sync_api import expect, sync_playwright

ui = runpy.run_path(str(Path(__file__).with_name('runway-library-ui.py')))
m = ui['messages']


def fixture(site):
    # Begin with the site default. Only the administrator request below permits artist-funded videos.
    m['seed'](site, sponsored_only=True)
    # Keep the real queue order. Give every possible next track its own short, silent file.
    path = site/'data/catalog.json'
    songs = json.loads(path.read_text())
    for song in songs:
        if song['id'].startswith('song-') and song['id'] != 'song-0':
            song['audio'] = 'assets/audio/' + song['id'] + '.mp3'
            song['duration'] = 14
            shutil.copyfile(site/'storage/media/fixture.mp3', site/song['audio'])
    path.write_text(json.dumps(songs))


def verify(site, base, browser):
    admin = ui['Client'](base)
    admin.login('artist')
    admin.json(m['admin_api'], m['settings'])
    admin.json(m['admin_api'], dict(action='listener_settings', enabled=True, confirmed=True,
                                    interval='2', format='short', sponsoredOnly=False))
    baseline = ui['costs'](site)
    page, actions, errors = ui['session'](browser, base, account='listener', mobile=True)
    page.set_default_timeout(22000)
    events, tracks = [], {}

    def observe(request):
        if request.method == 'POST' and request.url.endswith('/api/listening.php'):
            data = request.post_data_json
            if data.get('action') == 'begin':
                tracks[data['play_id']] = data['track_id']
            if data.get('event_type') in ('start', 'complete', 'seek', 'skip'):
                events.append((data['event_type'], tracks.get(data['play_id'])))

    page.on('request', observe)
    # A progress flash on the first song would be gone by the next track.
    page.add_init_script("""(()=>{
        window.meters=[];
        new MutationObserver(changes=>{
            for(const c of changes)for(const n of c.addedNodes)
                if(n.matches?.('.song-message-progress'))meters.push(musicEvents.filter(t=>t==='ended').length);
        }).observe(document,{childList:true,subtree:true});
    })()""")
    page.goto(base)
    with page.expect_response(lambda r: r.url.endswith('/'+m['api']) and r.request.method == 'POST' and
                              r.request.post_data_json['action'] == 'message', timeout=42000) as submitted:
        ui['start_song'](page)
        page.wait_for_function("musicEvents.includes('ended') && musicEvents.filter(t=>t==='play').length===2")
        page.wait_for_function("!document.querySelector('#persistentAudio').paused && document.querySelector('#persistentAudio').currentTime>.5")
        assert events[:2] == [('start', 'song-0'), ('complete', 'song-0')], events
        assert 'prepare' not in actions and 'message' not in actions and not page.evaluate('meters'), actions
        assert ui['costs'](site) == baseline
        ui['check'](True, 'first song completes without a progress flash, reservation or provider request')
        expect(page.locator('.song-message-progress')).to_be_visible(timeout=17000)
    assert page.evaluate('meters') == [1] and actions.count('prepare') == 1, actions
    assert len(events) == 3 and events[-1][0] == 'start' and events[-1][1] != 'song-0', events
    assert page.locator('#persistentAudio').evaluate('a=>!a.paused && a.currentTime>=7 && !a.ended')
    expect(page.locator('#hero .song-message')).to_have_count(0)
    # Only advance local video and speech jobs. The player clock and completion receipts are real.
    m['finish_render'](site, submitted.value.json()['job'])
    expect(page.locator('#hero.stage-open .runway-line')).to_contain_text('Dave,', timeout=19000)
    page.wait_for_function("""()=>{
        const video=document.querySelector('#hero .song-message video');
        return video?.currentTime>0 && !video.paused && window.speech && speech.currentTime>0 && !speech.paused;
    }""")
    assert events[3:] == [('complete', events[2][1])], events
    assert page.locator('#persistentAudio').evaluate('a=>a.ended')
    assert [path for path, body in m['calls'](site) if body] == ['image_to_video', 'text_to_speech']
    ui['check'](True, 'only the second song prepares a message and the stage plays video and speech after completion')
    page.wait_for_function("musicEvents.filter(t=>t==='play').length===3 && document.querySelector('#persistentAudio').currentTime>.5")
    expect(page.locator('#hero [data-action=stage]')).to_have_attribute('aria-expanded', 'false')
    assert actions.count('played') == 1 and actions.count('prepare') == 1 and not errors, (actions, errors)
    assert len(events) == 5 and events[-1][0] == 'start', events
    ui['check'](True, 'one playback receipt, stage closes and the queue continues exactly once')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site = Path(tmp)
        fixture(site)
        with ui['server'](site) as base:
            browser = ui['launch'](pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(site, base, browser)
            finally:
                browser.close()
