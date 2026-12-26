"""Real browser playback of the listener video library with disposable silent media."""
import json
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

messages = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
hero = messages['r']
server, Client, launch, check, calls, studio, stage = [
    hero[k] for k in ('server', 'Client', 'launch', 'check', 'calls', 'admin_api', 'stage_api')]
tiles = '#hero.stage-open .stage-library button[data-clip-id]'
replay = '#hero.stage-open .song-message.in-stage'


def costs(site):
    state = json.loads((site/'storage/runway/index.json').read_text())
    return state['reserved'], state['today'], set(state['jobs']), len(calls(site)), len(messages['briefs'](site))


def session(browser, base, *, mobile=False, account=None, reduced=False):
    size = {'width': 390, 'height': 844} if mobile else {'width': 1440, 'height': 900}
    page = browser.new_page(viewport=size, is_mobile=mobile, has_touch=mobile, service_workers='block',
                            reduced_motion='reduce' if reduced else 'no-preference')
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    errors, actions = [], []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.on('request', lambda r: actions.append(r.post_data_json['action'])
            if r.method == 'POST' and r.url.endswith('/'+stage) else None)
    # Count real transport events, including speech playing outside the DOM.
    page.add_init_script("""(()=>{
        window.musicEvents=[];
        window.Audio=new Proxy(Audio,{construct(target,args){
            const voice=new target(...args);
            voice.addEventListener('playing',()=>{window.speech=voice;});
            return voice;
        }});
        for(const type of ['play','pause','ended'])document.addEventListener(type,event=>{
            if(event.target.id==='persistentAudio')musicEvents.push(type);
        },true);
    })()""")
    if account:
        csrf = page.request.get(base+'/api/auth.php').json()['csrf']
        assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf},
                                 data={'action': 'login', 'email': account+'@example.invalid',
                                       'password': 'fixture-only-password'}).ok
    return page, actions, errors


def capture(page, name):
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+name+'.png')


def layout(page, name):
    page.wait_for_function("""()=>{
        const images=document.querySelectorAll('.stage-library button[data-clip-id] img');
        return images.length && Array.from(images).every(image=>image.complete && image.naturalWidth && !image.hidden);
    }""", timeout=4500)
    page.wait_for_function("""()=>!document.querySelector('#hero').getAnimations({subtree:true})
        .some(a=>a.playState==='running' && a.effect.getTiming().iterations!==Infinity)""")
    capture(page, name)
    assert page.evaluate("""()=>{
        const rect=q=>document.querySelector(q).getBoundingClientRect();
        const hero=rect('#hero'), card=rect('.stage-library button[data-clip-id]');
        const panel=document.querySelector('#hero .stage-film-controls:not([hidden])')?.getBoundingClientRect();
        return card.left>=hero.left && card.left-hero.left<hero.width*.2 &&
            card.top>hero.top+hero.height*.5 && card.bottom<=hero.bottom+1 &&
            card.bottom<=rect('#player').top && card.top>=rect('#hero .hero-actions').bottom-1 &&
            (!panel || panel.bottom<=card.top+1 || panel.left>=card.right) &&
            document.documentElement.scrollWidth<=innerWidth+1;
    }"""), name


def tile(page, job):
    return page.locator(tiles+'[data-clip-id="'+job['id']+'"]')


def select(page, job, mobile=False):
    button = tile(page, job)
    if mobile:
        button.tap()
    else:
        button.press('Enter')
    expect(button).to_have_attribute('aria-pressed', 'true')
    expect(page.locator(tiles+'[aria-pressed=true]')).to_have_count(1)
    page.wait_for_function("""job=>{
        const video=document.querySelector('#hero .song-message.in-stage video');
        const voice=job.audio?window.speech:video;
        return video?.src.endsWith('/api/runway-media.php?id='+job.id) && video.playsInline &&
            !video.paused && video.currentTime>0 && !voice?.muted && !voice?.paused && voice?.currentTime>0 &&
            (!job.audio || voice.src.endsWith('/api/runway-media.php?id='+job.id+'&voice=1'));
    }""", arg=job, timeout=4500)
    expect(page.locator('#hero video.runway-film')).to_have_count(1)
    assert page.locator('#persistentAudio').evaluate('el=>el.paused')


def start_song(page):
    page.locator('#hero [data-action=toggle]').click()
    page.wait_for_function("document.querySelector('#persistentAudio').currentTime>.3")


def hold_point(page):
    return page.evaluate("""()=>{
        musicEvents.length=0;
        const song=document.querySelector('#persistentAudio');
        return [song.src,song.currentTime];
    }""")


def resumed(page, point):
    page.wait_for_function("""([src,t])=>{
        const song=document.querySelector('#persistentAudio');
        return song.src===src && !song.paused && song.currentTime>t+.3 && !document.querySelector('.song-message');
    }""", arg=point, timeout=8500)
    assert page.evaluate('musicEvents') == ['pause', 'play'], page.evaluate('musicEvents')
    assert page.locator('#persistentAudio').evaluate('el=>el.currentTime') < point[1]+3


def rehearsal(browser, base, admin, first):
    saved, = admin.json('admin/api/runway-catalog.php', {'action': 'save', 'id': first['id']})['studio']['catalog']
    page, actions, errors = session(browser, base, account='artist')
    page.goto(base+'/admin/runway-stage-test.php?id='+saved['id'])
    page.wait_for_function("""()=>!document.querySelector('#persistentAudio').paused ||
        !document.querySelector('#stageTestStart').hidden""")
    start = page.locator('#stageTestStart')
    if start.is_visible():
        start.click()
    page.wait_for_function("document.querySelector('#hero .song-message video')?.currentTime>0", timeout=9000)
    expect(page.locator(tiles)).to_have_count(0)
    page.close()
    assert not actions and not errors, (actions, errors)
    check(True, 'a private DDD rehearsal never reads or populates the listener library')


def desktop(browser, base, first):
    page, actions, errors = session(browser, base)
    page.goto(base)
    start_song(page)
    toggle = page.locator('#hero [data-action=stage]')
    toggle.click()
    expect(tile(page, first)).to_be_visible()
    assert page.locator('#hero video.runway-film').evaluate('v=>v.muted&&!v.paused')
    expect(page.locator(tiles)).to_have_count(1)
    layout(page, 'desktop')
    point = hold_point(page)
    select(page, first)
    layout(page, 'desktop-replay')
    resumed(page, point)
    expect(toggle).to_have_attribute('aria-expanded', 'true')
    expect(page.locator(tiles)).to_have_count(1)
    toggle.click()
    expect(page.locator('.stage-library')).not_to_be_visible()
    page.close()
    assert 'played' in actions and not errors, (actions, errors)
    check(True, 'public autoplay adds a lower-left thumbnail and keyboard replay resumes the same song once')


def mobile(browser, base, first, second):
    page, actions, errors = session(browser, base, mobile=True, reduced=True)
    page.goto(base)
    page.locator('.stream-backdrop img').first.wait_for()
    current = page.locator('.stream-backdrop img').first.get_attribute('src')
    page.locator('[aria-label="Next banner"]').tap()
    page.wait_for_function("src=>document.querySelector('.stream-backdrop img').getAttribute('src')!==src", arg=current)
    start_song(page)
    page.locator('#hero [data-action=stage]').tap()
    expect(tile(page, first)).to_be_visible()
    controls = page.locator('#hero .stage-film-controls')
    expect(controls.get_by_text('Play clip')).to_be_visible()
    assert page.locator('#hero video.runway-film').evaluate('v=>v.paused')
    expect(page.locator(tiles)).to_have_count(1)
    assert 'played' not in actions
    controls.get_by_text('Play clip').tap()
    expect(tile(page, second)).to_be_visible()
    expect(page.locator(tiles)).to_have_count(2)
    layout(page, 'mobile')
    page.set_viewport_size({'width': 320, 'height': 568})
    layout(page, 'narrow')
    page.set_viewport_size({'width': 390, 'height': 844})
    point = hold_point(page)
    select(page, first, True)
    select(page, second, True)
    layout(page, 'mobile-replay')
    page.locator(replay).get_by_text('Skip video').tap()
    resumed(page, point)
    assert page.evaluate('speech.paused')
    expect(page.locator(tiles)).to_have_count(2)
    page.close()
    assert not errors, errors
    check(True, 'a new guest sees only played clips, switches videos and skips without duplicate music starts')


def private(site, browser, base):
    page, actions, errors = session(browser, base, account='listener', mobile=True)
    page.goto(base)
    with page.expect_response(lambda r: r.url.endswith('/'+stage) and r.request.method == 'POST' and
                              r.request.post_data_json['action'] == 'message', timeout=16000) as submitted:
        start_song(page)
    job = submitted.value.json()['job']
    messages['finish_render'](site, job)
    before = costs(site)
    expect(page.locator(replay+' .runway-line')).to_contain_text('Dave,', timeout=10500)
    expect(page.locator('.stage-library')).not_to_be_visible()
    page.wait_for_function("""()=>{
        const song=document.querySelector('#persistentAudio');
        return !document.querySelector('#hero.stage-open') && !song.paused && song.currentTime>.4 &&
            !document.querySelector('#playing').textContent.includes('Daily Delusions');
    }""", timeout=9000)
    toggle = page.locator('#hero [data-action=stage]')
    toggle.tap()
    expect(tile(page, job)).to_be_visible()
    expect(tile(page, job)).to_have_accessible_name('Play video · Daily Delusions · Only you')
    expect(page.locator(tiles)).to_have_count(3)
    layout(page, 'personal')
    page.set_viewport_size({'width': 320, 'height': 568})
    more = page.get_by_role('button', name='More videos')
    previous = page.get_by_role('button', name='Previous videos')
    expect(more).to_be_visible()
    expect(previous).to_be_disabled()
    layout(page, 'overflow')
    more.tap()
    expect(more).to_be_disabled()
    previous.tap()
    expect(previous).to_be_disabled()
    page.set_viewport_size({'width': 390, 'height': 844})
    check(True, 'narrow screens scroll the thumbnail row independently in both directions')
    point = hold_point(page)
    select(page, {**job, 'audio': True}, True)
    expect(page.locator(replay+' .runway-line')).to_contain_text('Dave,')
    toggle.tap()
    resumed(page, point)
    expect(toggle).to_have_attribute('aria-expanded', 'false')
    assert actions.count('prepare') == 1 and costs(site) == before and not errors, (actions, errors)
    page.close()
    page, _, errors = session(browser, base, reduced=True)
    page.goto(base)
    page.locator('#hero [data-action=stage]').click()
    expect(page.locator(tiles)).to_have_count(2)
    expect(tile(page, job)).to_have_count(0)
    assert 'Dave,' not in page.content() and not errors, errors
    page.close()
    check(True, 'private end-of-song replay appears on reopen only for the original listener and never rerenders')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        messages['seed'](site)
        hero['stage']['publish'](site)
        with server(site) as base, sync_playwright() as pw:
            admin = Client(base)
            admin.login('artist')
            sources = admin.json(studio, {**messages['settings'], 'mode': 'library'})['studio']['sources']
            clips = []
            for key in sources:
                scene = 'acoustic' if clips else 'welcome'
                job = admin.json(studio, {**hero['sample'], 'scene': scene, 'source': key})['job']
                clips.append(hero['finish'](site, admin, job))
                (site/'no-ffmpeg').touch()
            first, second = clips
            assert not first['audio'] and second['audio']
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                before = costs(site)
                rehearsal(browser, base, admin, first)
                desktop(browser, base, first)
                mobile(browser, base, first, second)
                check(costs(site) == before, 'browsing and replaying never spend provider credits or generate media')
                admin.json(studio, messages['settings'])
                private(site, browser, base)
            finally:
                browser.close()
