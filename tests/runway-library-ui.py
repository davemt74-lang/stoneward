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
    renders = set(state['jobs']) | set(state.get('listenerArchive', {}))
    return state['reserved'], state['today'], renders, len(calls(site)), len(messages['briefs'](site))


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


def select(page, job, mobile=False, *, from_grid=False):
    button = saved_tile(page, job) if from_grid else tile(page, job)
    if mobile:
        button.tap()
    else:
        button.press('Enter')
    expect(button).to_have_attribute('aria-pressed', 'true')
    expect(page.locator(tiles+'[aria-pressed=true]')).to_have_count(1)
    page.wait_for_function("""job=>{
        const video=document.querySelector('#hero .song-message.in-stage video');
        const voice=job.audio?window.speech:video;
        return video?.src===new URL(job.video,document.baseURI).href && video.playsInline &&
            !video.paused && video.currentTime>0 && !voice?.muted && !voice?.paused && voice?.currentTime>0 &&
            (!job.audio || voice.src===new URL(job.audio,document.baseURI).href);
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


def rehearsal(browser, base, saved):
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


def open_library(page, mobile=False):
    toggle = page.locator('#hero [data-action=stage]')
    with page.expect_response(lambda r: r.url.endswith('/'+stage) and r.request.method == 'POST' and
                              r.request.post_data_json.get('action') == 'library') as response:
        toggle.tap() if mobile else toggle.click()
    result = response.value.json()
    assert response.value.ok and result['ok'], result
    items = result['items']
    assert all(item['personal'] for item in items)
    expect(page.locator(tiles)).to_have_count(len(items))
    if items:
        expect(page.locator('#hero').get_by_role('region', name='My videos')).to_be_visible()
    else:
        expect(page.locator('.stage-library-empty')).to_be_visible()
    return {item['id']: item for item in items}


def guest(browser, base):
    page, actions, errors = session(browser, base)
    page.goto(base)
    toggle = page.locator('#hero [data-action=stage]')
    toggle.click()
    expect(toggle).to_have_attribute('aria-expanded', 'true')
    page.wait_for_function("!document.querySelector('#hero').getAnimations({subtree:true}).some(a=>a.playState==='running')")
    expect(page.locator('.stage-library,.stage-library-empty,#hero video')).to_have_count(0)
    page.close()
    assert not actions and not errors, (actions, errors)
    check(True, 'guests can expand the stage without a library, a sample or a private request')


def desktop(browser, base, saved, private, test):
    page, actions, errors = session(browser, base, account='artist')
    page.goto(base)
    start_song(page)
    toggle = page.locator('#hero [data-action=stage]')
    items = open_library(page)
    assert set(items) == {saved['id'], private['id'], test['id']}
    assert items[private['id']]['line'].startswith('Artist, ')
    assert not items[saved['id']]['audio']
    expect(page.locator('#hero video')).to_have_count(0)
    layout(page, 'desktop')
    point = hold_point(page)
    select(page, items[saved['id']])
    layout(page, 'desktop-replay')
    resumed(page, point)
    expect(toggle).to_have_attribute('aria-expanded', 'true')
    expect(page.locator(tiles)).to_have_count(3)
    toggle.click()
    expect(page.locator('.stage-library')).not_to_be_visible()
    page.close()
    assert set(actions) == {'library','played'} and actions.count('played') == 1 and not errors, (actions, errors)
    check(True, 'own catalog copies and a personal test appear without a first play, keyboard replay resumes once')


def mobile(browser, base, saved, private, test):
    page, actions, errors = session(browser, base, account='artist', mobile=True, reduced=True)
    page.goto(base)
    start_song(page)
    items = open_library(page, True)
    assert set(items) == {saved['id'], private['id'], test['id']}
    expect(page.locator('#hero video')).to_have_count(0)
    layout(page, 'mobile')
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
    check(True, 'narrow screens scroll the private thumbnail row independently in both directions')
    point = hold_point(page)
    select(page, items[saved['id']], True)
    select(page, items[private['id']], True)
    layout(page, 'mobile-replay')
    clip = page.locator(replay)
    expect(clip.locator('.stage-skip')).to_be_hidden()
    clip.get_by_role('button', name='Video settings').tap()
    clip.get_by_role('dialog', name='Video settings').get_by_role('button', name='Skip video').tap()
    resumed(page, point)
    expect(page.locator('.stage-settings-dialog,.stage-settings')).to_have_count(0)
    assert page.evaluate('speech.paused')
    expect(page.locator(tiles)).to_have_count(3)
    page.close()
    assert set(actions) == {'library','played'} and actions.count('played') == 2 and not errors, (actions, errors)
    check(True, 'switching from embedded audio to separate speech and skipping avoids duplicate music starts')


def saved_tile(page, job):
    return page.locator('#videos-panel [data-clip-id="'+job['id']+'"]')


def clip_settings(page, job, source):
    gear = page.locator(source+' [data-clip-settings="'+job['id']+'"]')
    expect(gear).to_have_accessible_name('Video settings · '+job['title'])
    gear.tap()
    dialog = page.locator('dialog[data-kind=clip-settings]')
    expect(dialog).to_be_visible()
    expect(dialog).to_contain_text(job['title'])
    return dialog


def bookmark(page, job, saved):
    dialog = clip_settings(page, job, '#hero' if saved else '#videos-panel')
    button = dialog.locator('[data-save-clip="'+job['id']+'"]')
    expect(button).to_have_accessible_name('Save video' if saved else 'Unsave video')
    expect(button).to_have_attribute('aria-pressed', 'false' if saved else 'true')
    if saved:
        capture(page, 'save-dialog')
    with page.expect_response(lambda r: r.url.endswith('/'+stage) and r.request.method == 'POST' and
                              r.request.post_data_json.get('action') == 'save_video') as response:
        button.tap()
    assert response.value.request.post_data_json == dict(action='save_video', owner=2, id=job['id'], saved=saved)
    assert response.value.ok and response.value.json()['items'][0].get('saved', False) is saved
    expect(dialog).not_to_be_visible()
    expect(tile(page, job)).to_be_visible()
    tag = tile(page, job).locator('.video-saved')
    if saved:
        expect(tag).to_have_text('SAVED')
        expect(tag).to_be_visible()
    else:
        expect(tag).to_have_count(0)
        expect(saved_tile(page, job)).to_have_count(0)
        expect(page.locator('#videos-panel .saved-videos [role=status]')).to_be_visible()


def saved_replay(page, job, actions):
    bookmark(page, job, True)
    page.reload()
    assert open_library(page, True)[job['id']]['saved'] is True
    expect(tile(page, job).locator('.video-saved')).to_be_visible()
    toggle = page.locator('#hero [data-action=stage]')
    toggle.tap()
    expect(toggle).to_have_attribute('aria-expanded', 'false')
    page.get_by_role('tab', name='My Videos').tap()
    button = saved_tile(page, job)
    expect(button).to_have_accessible_name('Play video · '+job['title']+' · Only you · Saved')
    expect(button.locator('.video-saved')).to_be_visible()
    expect(page.locator('#videos-panel .my-collection h3').first).to_be_visible()
    expect(toggle).to_have_attribute('aria-expanded', 'false')
    capture(page, 'saved-page')
    select(page, job, True, from_grid=True)
    expect(toggle).to_have_attribute('aria-expanded', 'true')
    expect(tile(page, job)).to_have_attribute('aria-pressed', 'true')
    check(True, 'a stage save survives reload and My Videos opens the stage for picture and voice replay')
    bookmark(page, job, False)
    bookmark(page, job, True)
    expect(button).to_be_visible()
    assert actions.count('save_video') == 3
    check(True, 'unsaving removes only the saved card and saving on stage restores it')


def archive(page, job, actions):
    dialog = clip_settings(page, job, '#videos-panel')
    remove = dialog.locator('[data-delete-clip="'+job['id']+'"]')
    expect(remove).to_have_accessible_name('Delete video · '+job['title'])
    dialogs = []

    def respond(dialog):
        dialogs.append(dialog.message)
        if len(dialogs) == 1:
            dialog.dismiss()
        else:
            dialog.accept()

    page.on('dialog', respond)
    remove.tap()
    expect(dialog).to_be_visible()
    expect(saved_tile(page, job)).to_be_visible()
    expect(tile(page, job)).to_be_visible()
    assert len(dialogs) == 1 and 'archiv' in dialogs[0].lower() and 'delete' not in actions, (dialogs, actions)
    with page.expect_response(lambda r: r.url.endswith('/'+stage) and r.request.method == 'POST' and
                              r.request.post_data_json.get('action') == 'delete') as response:
        remove.tap()
    request = response.value.request.post_data_json
    assert len(dialogs) == 2 and request['confirmed'] is True and request['id'] == job['id']
    assert response.value.ok and response.value.json()['items'] == []
    expect(dialog).not_to_be_visible()
    expect(saved_tile(page, job)).to_have_count(0)
    expect(page.locator('#hero .stage-library-empty')).to_be_visible()
    expect(page.locator(tiles)).to_have_count(0)
    page.reload()
    assert not open_library(page, True)
    assert actions.count('delete') == 1
    check(True, 'cancel preserves the clip and confirmed deletion removes it after reload')


def listener(site, browser, base):
    page, actions, errors = session(browser, base, account='listener', mobile=True)
    page.goto(base)
    assert not open_library(page, True)
    toggle = page.locator('#hero [data-action=stage]')
    toggle.tap()
    with page.expect_response(lambda r: r.url.endswith('/'+stage) and r.request.method == 'POST' and
                              r.request.post_data_json['action'] == 'message', timeout=16000) as submitted:
        start_song(page)
    render = submitted.value.json()['job']
    messages['finish_render'](site, render)
    before = costs(site)
    expect(page.locator(replay+' .runway-line')).to_contain_text('Dave,', timeout=10500)
    expect(page.locator('.stage-library')).not_to_be_visible()
    # A caption can appear before decoding. Check real picture and sound,
    # the complete five-second shot and choice hold, then the next audio start.
    page.wait_for_function("""()=>{
        const frame=document.querySelector('#hero.stage-open .song-message.in-stage video');
        return frame && !frame.paused && frame.currentTime>0 && window.speech &&
            !speech.paused && speech.currentTime>0 && !speech.muted;
    }""", timeout=4500)
    page.wait_for_function("""()=>{
        const frame=document.querySelector('#hero.stage-open .song-message.in-stage video');
        return frame && frame.currentTime>=4 && document.querySelector('#persistentAudio').paused;
    }""", timeout=6000)
    expect(page.locator('#hero.stage-open .stage-song-actions')).to_be_visible()
    expect(toggle).to_have_attribute('aria-expanded','false',timeout=4500)
    page.wait_for_function("""()=>{
        const song=document.querySelector('#persistentAudio');
        return !song.paused && song.currentTime>.4 &&
            !document.querySelector('#playing').textContent.includes('Daily Delusions');
    }""", timeout=3000)
    items = open_library(page, True)
    assert list(items) == [render['id']]
    job = items[render['id']]
    expect(tile(page, job)).to_have_accessible_name('Play video · Daily Delusions · Only you')
    layout(page, 'personal')
    point = hold_point(page)
    select(page, job, True)
    expect(page.locator(replay+' .runway-line')).to_contain_text('Dave,')
    option=job['story']['choices'][0]
    choice=page.locator(replay+f' button[data-story-choice="{option["id"]}"]')
    expect(choice).to_have_text(option['label'])
    with page.expect_response(lambda r: r.url.endswith('/'+stage) and r.request.method=='POST' and
                              r.request.post_data_json['action']=='story_choice') as answer:
        choice.tap()
    assert answer.value.ok and answer.value.json()['accepted'],answer.value.text()
    expect(choice).to_have_attribute('aria-pressed','true')
    expect(page.locator(replay+' .stage-song-actions')).to_be_visible()
    toggle.tap()
    resumed(page, point)
    expect(toggle).to_have_attribute('aria-expanded', 'false')
    assert actions.count('prepare') == 1 and actions.count('played') == 2 and costs(site) == before and not errors, (actions, errors)
    page.close()
    check(True, 'personal song-ending message appears on reopen and plays in the same hero without regenerating')

    other, _, other_errors = session(browser, base, account='artist')
    other.goto(base)
    assert job['id'] not in open_library(other)
    assert 'Dave,' not in other.content() and not other_errors, other_errors
    other.close()
    page, actions, errors = session(browser, base, account='listener', mobile=True)
    page.goto(base)
    updated=open_library(page, True)
    assert list(updated)==[job['id']] and 'story' not in updated[job['id']]
    select(page, job, True)
    expect(page.locator(replay+' .stage-story')).to_have_count(0)
    check(True,'a story choice in the library persists across sessions and retires the answered prompt')
    saved_replay(page, job, actions)
    archive(page, job, actions)
    assert costs(site) == before and not errors, errors
    page.close()
    check(True, 'account replay works in a new session and stays out of another account’s stage')
    return job


def admin_archive(browser, base, job):
    page, actions, errors = session(browser, base, account='artist')
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',
               lambda route: route.fulfill(json={'ok': True, 'models': []}))
    page.goto(base+'/admin/?view=dashboard')
    page.locator('#adminProfileToggle').focus()
    page.keyboard.type('ddd')
    expect(page.locator('#runwayDebug')).to_be_visible()
    archived = page.locator('#runwayCatalogArchived')
    expect(archived).to_contain_text('Archived · 1')
    archived.click()
    card = page.locator('#runwayDebugCatalog .rc-card')
    expect(card).to_have_count(1)
    expect(card).to_contain_text(job['title'])
    expect(card.locator('[data-rc]:not([data-rc=preview])')).to_have_count(0)
    card.locator('[data-rc=preview]').click()
    player = page.locator('#runwayCatalogPlayer')
    expect(player).to_be_visible()
    player.get_by_role('button', name='Play with voice').click()
    page.wait_for_function("""()=>{
        const video=document.querySelector('#runwayCatalogPlayer video');
        return video && !video.paused && video.currentTime>0 && window.speech && !speech.paused && speech.currentTime>0;
    }""")
    capture(page, 'archive')
    page.close()
    assert not actions and not errors, (actions, errors)
    check(True, 'DDD Archived retains a read-only, playable video and voice after listener deletion')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        messages['seed'](site)
        with server(site) as base, sync_playwright() as pw:
            admin = Client(base)
            admin.login('artist')
            admin.json(studio, {**messages['settings'], 'mode': 'off'})
            sample = hero['finish'](site, admin, admin.json(studio, hero['sample'])['job'])
            fixtures = runpy.run_path(str(Path(__file__).with_name('runway-catalog-ui.py')))
            catalog = fixtures['catalog']
            saved, = admin.json(catalog, {'action': 'save', 'id': sample['id']})['studio']['catalog']
            old = fixtures['private_render'](site, admin)
            entries = admin.json(catalog, {'action': 'save', 'id': old['id']})['studio']['catalog']
            private, = [entry for entry in entries if entry['id'] != saved['id']]
            admin.json(studio, {'action': 'personal_remove', 'id': old['id']})
            test = fixtures['private_render'](site, admin)
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                before = costs(site)
                rehearsal(browser, base, saved)
                desktop(browser, base, saved, private, test)
                mobile(browser, base, saved, private, test)
                check(costs(site) == before, 'browsing and replaying never spend provider credits or generate media')
                admin.json(studio, messages['settings'])
                guest(browser, base)
                job = listener(site, browser, base)
                admin_archive(browser, base, job)
            finally:
                browser.close()
