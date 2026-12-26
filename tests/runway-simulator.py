"""Admin-only, stateless interaction simulator under real HTTP and browser controls."""
import json
import os
from pathlib import Path
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

m = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
Client, server, launch, check = [m[key] for key in ('Client', 'server', 'launch', 'check')]
endpoint = 'admin/api/runway-simulator.php'


def providers(site):
    return [m[k](site) for k in ('calls', 'briefs', 'visions')]


def http(site, base, admin):
    before = providers(site)
    guest, other = Client(base), Client(base)
    other.login('listener')
    assert guest.get(endpoint)[0] == 401 and other.get(endpoint)[0] == 403
    assert admin.get(endpoint, method='PUT')[0] == 405
    assert admin.get(endpoint, method='POST', data=b'{}')[0] == 403
    start = admin.json(endpoint)['step']
    assert set(x['id'] for x in start['songs']) == {'song-'+str(i) for i in range(9)}
    assert [x['id'] for x in start['dialogue']['choices']] == ['lyrics', 'melody', 'both', 'play']
    assert not start['videoReplies'] and start['adaptive']
    check(True, 'private, CSRF-protected simulation uses the published catalog and saved settings')
    for body in [{'turns': [{'choice': 'image'}]}, {'source': 'other'}, {'song': 'hidden'},
                 {'turns': [{'text': 'too long'*40}]}, {'turns': [{'text': 'hello'}]*9},
                 {'turns': [{'text': 'hello', 'choice': 'lyrics'}]}, {'turns': [{'choice': 'play'}]},
                 {'turns': [{'text': '<script>unsafe</script>'}]}, {'memory': ['arbitrary']},
                 {'online': True}, {'action': 'start'}, {'events': ['render']}]:
        admin.json(endpoint, body, 422)
    turns = [{'choice': 'lyrics'}, {'choice': 'image'}]
    step = admin.json(endpoint, {'turns': turns})['step']
    assert step['memory'] == ['lyrics', 'image'] and step['dialogue']['ready']
    assert 'Earth Girl' in step['draft']['line']
    assert step['dialogue']['choices'][-1]['id'] == 'play'
    again = admin.json(endpoint, {'turns': turns + [{'text': 'I like the chorus'}]})['step']
    assert not again['dialogue']['ready'] and again['draft'] == step['draft']
    assert 'chorus' in again['memory'] and 'I like the chorus' not in json.dumps(again)
    same = admin.json(endpoint, {'turns': [{'text': 'lyrics'}, {'text': 'an image'}], 'memory': step['memory']})['step']
    assert not same['draft']
    check(True, 'new cues produce one transition script, repeats do not, unsafe inputs fail closed')
    index = site/'storage/runway/index.json'
    original = index.read_bytes()
    state = json.loads(original)
    state['catalog'] = {key*32: {'id': key*32, 'owner': uid, 'archived': hidden, 'title': title,
                                 'line': 'Artist, do you prefer lyrics or melody?'}
                        for key, uid, hidden, title in [('a', 1, False, 'My take'), ('b', 2, False, 'Private'),
                                                       ('c', 1, True, 'Archived')]}
    index.write_text(json.dumps(state))
    try:
        sources = admin.json(endpoint)['step']['sources']
        assert [x['title'] for x in sources if len(x['id']) == 32] == ['Saved · My take']
        assert admin.json(endpoint, {'source': 'a'*32})['step']['opening'].startswith('do you')
        for key in ('b', 'c'):
            admin.json(endpoint, {'source': key*32}, 422)
    finally:
        index.write_bytes(original)
    check(before == providers(site), 'only active scripts owned by this admin are available, no provider calls')
    catalog = site/'data/catalog.json'
    original = catalog.read_bytes()
    try:
        catalog.write_text('[]')
        sample = admin.json(endpoint, {'turns': turns})['step']
        assert sample['song'] == 'demo-1' and sample['next'] == 'demo-2' and sample['draft']
        assert 'Undefined array key' not in (site/'php.log').read_text()
    finally:
        catalog.write_bytes(original)
    check(before == providers(site), 'empty catalog has playable rehearsal scenarios without any provider')


def browser_test(site, base, admin, browser):
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(7000)
    errors = []
    page.on('pageerror', lambda exc: errors.append(str(exc)))
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda r: r.fulfill(json={'ok': True, 'models': []}))
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=dashboard')
    page.locator('#adminProfileToggle').focus()
    page.keyboard.type('ddd')

    def rs(key):
        return page.locator('#rs'+key)

    def choice(key):
        return rs('Choices').locator('[data-choice="'+key+'"]')

    def fits(capture, width):
        page.set_viewport_size({'width': width, 'height': 900 if width > 400 else 844})
        assert rs('Dialog').evaluate('(d)=>d.scrollWidth<=d.clientWidth+1&&d.getBoundingClientRect().right<=innerWidth')
        if os.getenv('SF_SIM_CAPTURE'):
            page.screenshot(path='/tmp/simulator-'+capture+'.png')

    index = site/'storage/runway/index.json'
    before = index.read_bytes(), providers(site)
    page.locator('#rqSimulator').click()
    expect(rs('Body')).to_be_visible()
    expect(rs('Track')).to_have_text('Earth Girl')
    expect(rs('Cost')).to_contain_text('27 credits')
    expect(rs('Play')).to_be_enabled()
    fits('start', 1440)
    rs('Actions').locator('[data-action="favorite"]').click()
    expect(rs('Feedback')).to_contain_text('No changes saved')
    choice('lyrics').click()
    expect(choice('image')).to_be_visible()
    expect(rs('Play')).to_be_enabled()
    choice('image').click()
    expect(rs('Draft')).to_contain_text('Earth Girl')
    expect(rs('Play')).to_be_enabled()
    rs('Details').locator('summary').click()
    expect(rs('Prompt')).to_contain_text('Lyrics, An image')
    expect(rs('Motion')).not_to_be_empty()
    fits('draft', 1440)
    fits('narrow', 320)
    fits('mobile', 390)
    page.wait_for_function('() => {const t = document.querySelector("#rsTranscript"); return t.scrollHeight - t.scrollTop <= t.clientHeight + 1;}')
    rs('Play').click()
    expect(rs('Transcript')).to_contain_text('Stage closed')
    rs('Finish').click()
    expect(rs('Play')).to_be_visible()
    expect(rs('Track')).to_have_text('Two Hands Up')
    expect(rs('Memory')).to_contain_text('lyrics')
    check(True, 'Play song always available, contextual actions simulated, prompt inspection and song handoff fit mobile')
    rs('Reset').click()
    expect(rs('Memory')).to_contain_text('No preferences')
    for text, signal in [('I love the melody', 'melody'), ('The chorus', 'chorus')]:
        rs('Text').fill(text)
        rs('Text').press('Enter')
        expect(rs('Memory')).to_contain_text(signal)
    expect(rs('Details')).to_be_visible()
    expect(rs('Transcript')).to_contain_text('I love the melody')
    rs('Reset').click()
    expect(rs('Transcript')).not_to_contain_text('I love the melody')
    rs('Skip').click()
    rs('Finish').click()
    expect(rs('Forecast')).to_contain_text('2 songs')
    rs('Skip').click()
    expect(rs('Cadence')).to_contain_text('Wait 2 songs')
    rs('Finish').click()
    expect(rs('Cadence')).to_contain_text('Wait one song')
    rs('Finish').click()
    expect(rs('Cadence')).to_contain_text('No cooldown')
    rs('Finish').click()
    expect(rs('Play')).to_be_visible()
    rs('Source').select_option('discovery')
    expect(choice('acoustic')).to_be_visible()
    rs('Song').select_option('song-6')
    expect(rs('Track')).to_contain_text('long name')
    fits('long', 320)
    page.keyboard.press('Escape')
    expect(rs('Dialog')).to_be_hidden()
    expect(rs('Transcript')).to_be_empty()
    assert not errors, errors
    check(before == (index.read_bytes(), providers(site)), 'text, spacing, reset and close leave provider calls and live index unchanged')

    page.set_viewport_size({'width': 1440, 'height': 900})
    page.locator('#rqStart').click()
    video = page.locator('#rqVideoReplies')
    adaptive = page.locator('#rqAdaptive')
    expect(adaptive).to_be_checked()
    expect(video).not_to_be_checked()
    video.check()
    adaptive.uncheck()
    page.locator('#rqSave').click()
    confirm = page.locator('dialog.sf-admin-confirm')
    expect(confirm).to_contain_text('additional paid video')
    confirm.locator('[data-accept]').click()
    expect(page.locator('#rqNote')).to_contain_text('settings saved')
    settings = admin.json('admin/api/runway-quality.php')['quality']['settings']
    assert settings['videoReplies'] and not settings['adaptive']
    page.locator('#rqInteractions').uncheck()
    expect(video).to_be_disabled()
    expect(video).not_to_be_checked()
    assert not errors, errors
    check(before[1] == providers(site), 'separate live video opt-in requires consent, adaptive spacing can be disabled')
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
            http(site, base, admin)
            with sync_playwright() as pw:
                browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
                try:
                    browser_test(site, base, admin, browser)
                finally:
                    browser.close()
