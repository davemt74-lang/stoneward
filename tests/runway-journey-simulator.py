"""DDD rehearsal and live audience view in an isolated HTTP site. No paid media."""
import os
from pathlib import Path
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('runway-simulator.py')))
m, Client, server, launch, check, providers, endpoint = [
    fixture[key] for key in ('m', 'Client', 'server', 'launch', 'check', 'providers', 'endpoint')]
scenes = ['Sunset ridge', 'Lantern path', 'Fireside', 'Starlight']


def verify(admin):
    def preview(**payload):
        return admin.json(endpoint, {'demo': True, **payload})['step']

    for payload in [{'chapter': 5}, {'theme': 'private'}, {'queue': 'song-0'}, {'visited': 'yes'},
                    {'mode': 'paid'}, {'history': [['demo-2']]}, {'history': [[]]*13}, {'jumped': 15},
                    {'intent': 'charge'}, {'memory': ['unknown']}, {'continuity': []}]:
        admin.json(endpoint, {'demo': True, **payload}, 422)
    offers = preview(source='discovery')['stageActions']
    assert [c['id'] for c in offers] == ['acoustic', 'electric']
    assert offers[0]['track']=='demo-2' and offers[1]['track'] in ['demo-3','demo-4']
    step = preview(theme='night')
    p = step['plan']
    assert len(step['themes']) == 6 and all(t['available'] for t in step['themes'])
    assert [s['title'] for s in p['storyboard']] == scenes
    assert all('crescent moon' in s['prompt'] for s in p['storyboard'])
    assert p['recommendation']['reason'] and p['knowledge']['story'] and p['nextMoment']['seconds'] == 48
    assert p['decision']['action'] == 'render' and p['decision']['cost'] == 27
    for params, action, cost in [({'mode': 'reuse'}, 'reuse', 2), ({'mode': 'blocked'}, 'wait', 0),
                                 ({'intent': 'story'}, 'chat', 0), ({'intent': 'song'}, 'play', 0),
                                 ({'events': ['skipped']*2}, 'wait', 0)]:
        d = preview(**params)['plan']['decision']
        assert (d['action'], d['cost']) == (action, cost)
    turns = [{'choice': 'lyrics'}, {'choice': 'image'}]
    assert preview(turns=turns[:1])['plan']['decision']['action'] == 'chat'
    draft = preview(turns=turns, queue='demo-4', chapter=3, theme='stories')
    assert 'Night Train' in draft['draft']['line'] and draft['plan']['scene']['title'] == scenes[2]
    assert not preview(turns=turns, remember=False)['memory']
    typed = preview(turns=[{'choice': 'lyrics'}, {'text': 'How was the recording made?'}])
    assert not typed['draft'] and 'single microphone' in typed['dialogue']['message']
    play = preview(turns=[{'text': 'Play song'}])
    assert play['plan']['decision']['action'] == 'play' and 'Play song' in play['dialogue']['message']
    assert len(p['warningDemo']['warnings']) == 8 and not p['insights']['shown']
    check(True, 'all four scenes, six themes, recommendation, script, five spending decisions and warning fixtures')

    api = 'admin/api/artist-knowledge.php'
    k = admin.json(api+'?id=song-0')['knowledge']
    note = {'story': 'The first take was recorded at home.', 'moments': [
        {'seconds': 1, 'label': 'Guitar enters', 'question': 'Did you hear the first chord?'},
        {'seconds': 7, 'label': 'A harmony starts', 'question': 'Who is singing now?'}]}
    fields = dict(id=k['track'], revision=k['revision'], trackRevision=k['trackRevision'], notes=note)
    saved = admin.json(api, dict(fields, action='draft'))['knowledge']
    assert not preview(demo=False, song='song-0')['plan']['knowledge']['story']
    admin.json(api, dict(fields, revision=saved['revision'], action='publish', confirmed=True))
    p = preview(demo=False, song='song-0', intent='story', jumped=7)['plan']
    assert p['knowledge']['story'] == note['story'] and p['followup'] == note['moments'][1]['question']
    check(True, 'draft notes are withheld and a second approved cue supplies its exact follow-up question')


def rehearse(base, browser):
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    errors = []
    page.on('pageerror', lambda exc: errors.append(str(exc)))
    page.set_default_timeout(7000)
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda r: r.fulfill(json={'ok': True, 'models': []}))
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok
    pending = []
    page.route('**/admin/api/runway-debug.php',lambda route: pending.append(route),times=1)
    page.goto(base+'/admin/?view=dashboard')
    page.locator('#adminProfileToggle').focus()
    page.keyboard.type('ddd')
    # A press can start before the first activity report paints. The studio
    # controls must stay under the pointer when the report arrives.
    button = page.locator('#rqSimulator')
    expect(button).to_be_visible()
    first = button.bounding_box()
    x, y = first['x'] + first['width']/2, first['y'] + first['height']/2
    page.mouse.move(x,y)
    page.mouse.down()
    pending[0].continue_()
    expect(page.locator('#runwayDebugCopy')).to_be_enabled()
    last = button.bounding_box()
    assert last['x']<=x<=last['x']+last['width'] and last['y']<=y<=last['y']+last['height'],(first,last)
    page.mouse.up()
    check(True, 'a press during the first DDD refresh still opens the simulator')

    def rs(key):
        return page.locator('#rs'+key)

    def pane(name):
        page.locator('[data-rs-pane="'+name+'"]').click()

    def fits():
        assert rs('Dialog').evaluate('(el)=>el.scrollWidth<=el.clientWidth+1')

    expect(rs('Body')).to_be_visible()
    rs('Examples').click()
    expect(rs('Demo')).to_be_visible()
    rs('Source').select_option('discovery')
    picks = rs('SongButtons').locator('button')
    expect(picks.first).to_contain_text('Go acoustic')
    expect(picks.last).to_contain_text('Turn it up')
    target = picks.last.locator('small').text_content()
    picks.last.click()
    expect(rs('Finish')).to_be_visible()
    expect(rs('Track')).to_have_text(target)
    expect(rs('Memory')).to_contain_text('electric')
    check(True,'the simulated video offers two real targets and the chosen track starts in rehearsal')
    rs('Reset').click()
    expect(rs('Body')).to_be_visible()
    rs('Examples').click()
    expect(rs('Demo')).to_be_visible()
    rs('Theme').select_option('night')
    expect(rs('Description')).to_contain_text('quietly')
    cards = rs('Board').locator('button')
    expect(cards).to_have_count(4)
    current = rs('Board').locator('[aria-current=step]')
    expect(current).to_contain_text(scenes[0])
    cards.nth(1).click()
    expect(rs('Frame')).to_contain_text('crescent moon')
    expect(rs('Frame')).to_contain_text('Lantern path')
    for mode, caption in [('reuse', 'Reuse footage'), ('blocked', 'Hold video'), ('normal', 'New video')]:
        rs('ModePick').select_option(mode)
        expect(rs('Decision')).to_have_text(caption)
    rs('StoryButton').click()
    expect(rs('Story')).to_contain_text('postcard')
    expect(rs('Decision')).to_have_text('Agent reply')
    rs('Accept').click()
    expect(rs('Accept')).to_have_text('Keep original')
    expect(rs('Track')).to_have_text(rs('Pick').inner_text())
    rs('Jump').click()
    expect(rs('Decision')).to_have_text('Play song')
    expect(rs('Finish')).to_be_visible()
    rs('Finish').click()
    expect(rs('Transcript')).to_contain_text('Listening follow-up')
    expect(current).to_contain_text(scenes[1])
    rs('Text').fill('It caught my ear')
    rs('Send').click()
    expect(rs('Transcript')).to_contain_text('It caught my ear')
    for title in scenes[2:]+scenes[:1]:
        rs('Play').click()
        rs('Finish').click()
        expect(rs('Play')).to_be_visible()
        expect(current).to_contain_text(title)
    check(True, 'rehearsal uses artist notes, a chosen song, jump and follow-up, then loops the four scenes')

    page.set_viewport_size({'width': 320, 'height': 844})
    pane('Profile')
    rs('Preference').select_option('lyrics')
    rs('Add').click()
    expect(rs('Signals')).to_contain_text('Lyrics')
    rs('Visit').click()
    expect(rs('VisitInfo')).to_contain_text('Resumed')
    expect(rs('Signals')).to_contain_text('Lyrics')
    rs('Signals').get_by_role('button', name='Forget Lyrics').click()
    expect(rs('Signals')).to_contain_text('No preferences')
    rs('Remember').select_option('no')
    expect(rs('Change')).to_be_hidden()
    rs('Continuity').select_option('no')
    expect(rs('Board')).to_be_hidden()
    fits()
    pane('Results')
    expect(rs('Report')).to_contain_text('1 of 4 offers')
    expect(rs('Report')).to_contain_text('1 jump')
    rs('Warnings').click()
    expect(rs('Report').locator('.rs-notices > div')).to_have_count(8)
    expect(rs('Report')).to_contain_text('Costly engagement')
    rs('Report').locator('select').select_option('camera')
    expect(rs('Report').locator('.rs-rank')).to_contain_text('wide')
    fits()
    rs('Close').click()
    expect(rs('Report')).to_be_empty()
    page.locator('#rqInsights').click()
    expect(page.locator('#rqIntelligence')).to_contain_text('0 of 0 impressions')
    expect(page.locator('#rqIntelligence')).not_to_contain_text('Costly engagement')
    assert not errors, errors
    check(True, 'mobile return, forget and opt-out, warning examples, comparisons and separate live engagement panel')
    page.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        m['seed'](site)
        with server(site) as base:
            admin = Client(base)
            admin.login('artist')
            admin.json(m['admin_api'], m['settings'])
            admin.json(m['admin_api'], {'action': 'balance'})
            index = site/'storage/runway/index.json'
            before = providers(site), index.read_bytes()
            verify(admin)
            with sync_playwright() as pw:
                browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
                try:
                    rehearse(base, browser)
                finally:
                    browser.close()
            check(before == (providers(site), index.read_bytes()), 'zero provider calls or live render history changes')
