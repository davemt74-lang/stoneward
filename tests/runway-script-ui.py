"""End-to-end Admin take selection using disposable, offline provider and media fixtures."""
import json
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

script = runpy.run_path(str(Path(__file__).with_name('runway-script.py')))
hero = script['hero']
cli, server, Client, launch, check, calls = [hero[k] for k in ('cli', 'server', 'Client', 'launch', 'check', 'calls')]
api = hero['admin_api']
takes = ['leaving feels almost hopeful here. Did the other departure feel different?',
         'one departure felt uncertain. Does this one sound more hopeful to you?',
         'listen again for the turn from hesitation to hope.']
spoken = ['River, ' + text for text in takes]
connection = 'Both songs explore leaving home, one with hope and the other with doubt.'


def verify(site, base, browser):
    admin = Client(base)
    admin.login('artist')
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(10000)
    errors, choices, starts, pending = [], [], [], []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',
               lambda route: route.fulfill(json={'ok': True, 'models': []}))

    def intercept(route):
        body = route.request.post_data_json if route.request.method == 'POST' else {}
        if body.get('action') == 'personal_take':
            choices.append(body)
            pending.append(page.evaluate("""() => ['Start','Take','Track','Source','Draft','Remove'].every(
                part=>document.getElementById('runwayPersonal'+part).disabled)"""))
            if len(choices) == 1:
                return route.fulfill(status=503, json={'ok': False, 'message': 'Simulated interruption.'})
            if len(choices) == 2:
                # Simulate markup in just the optional explanation after a real selection.
                response = route.fetch()
                payload = response.json()
                assert payload['job']['connection'] == connection
                payload['job']['connection'] = '<em>Display as text</em>'
                return route.fulfill(response=response, json=payload)
        if body.get('action') == 'personal_start':
            starts.append(body)
        route.continue_()

    page.route('**/' + api, intercept)
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=ai')
    page.locator('[data-ai-tab="test"]').click()
    panel = page.locator('#runwayPersonal')
    review = panel.locator('#runwayPersonalReview')
    link = review.locator('#runwayPersonalConnection')
    draft, take, line, status, start = [panel.locator('#runwayPersonal'+part)
                                      for part in ('Draft', 'Take', 'Line', 'Status', 'Start')]
    confirm = page.locator('dialog.sf-admin-confirm')
    accept = confirm.locator('[data-accept]')

    def selected(n):
        expect(line).to_have_text(spoken[n])
        expect(take).to_have_value(str(n))
        expect(start).to_be_enabled()

    def job():
        return admin.json(api)['studio']['personal']['job']

    script['answer'](site, openai={'motion': script['motion'], 'line': takes[0]})
    draft.click()
    expect(line).to_have_text(spoken[0])
    expect(take).not_to_be_visible()
    expect(link).not_to_be_visible()
    expect(start).to_be_enabled()
    assert not calls(site)
    check(True, 'a single script keeps the exact reviewed line and needs no selector')

    script['answer'](site, openai={'motion': script['motion'], 'lines': takes, 'connection': connection})
    draft.click()
    expect(take).to_be_visible()
    expect(take.locator('option')).to_have_count(3)
    expect(link).to_have_text(connection)
    expect(link).to_be_visible()
    expect(panel.locator('#runwayPersonalContext')).to_contain_text('Lyrics from 1 recent song')
    expect(panel.locator('#runwayPersonalContext')).to_contain_text('OpenAI')
    selected(0)
    original = job()
    assert original['takes'] == spoken and original['take'] == 0
    assert [len(text.split()) for text in spoken] == [12, 13, 10]
    assert all(50 < len(text) <= 100 for text in spoken)
    assert script['motion'] in original['prompt'] and connection not in original['prompt']
    for width in (320, 390, 1440):
        page.set_viewport_size({'width': width, 'height': 900})
        assert review.evaluate('e=>e.scrollWidth<=e.clientWidth+1 && e.getBoundingClientRect().right<=innerWidth+1')
        assert take.evaluate('e=>e.getBoundingClientRect().right<=e.parentElement.getBoundingClientRect().right+1')
        if os.getenv('SF_RUNWAY_CAPTURE'):
            review.evaluate("e=>e.scrollIntoView({block:'center',behavior:'instant'})")
            review.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+f'-takes-{width}.png')
    check(True, '10 to 13 word voice choices fit desktop, 390px and 320px viewports')

    take.select_option('1')
    expect(status).to_contain_text('Simulated interruption')
    expect(start).to_be_disabled()
    expect(take).to_have_value('0')
    expect(line).to_have_text(spoken[0])
    assert job() == original
    take.select_option('2')
    selected(2)
    expect(link).to_have_text('<em>Display as text</em>')
    expect(link.locator('em')).to_have_count(0)
    assert choices == [{'action':'personal_take', 'id':original['id'], 'take':i} for i in (1, 2)]
    assert job()['line'] == spoken[2] and len(script['calls'](site)) == 1
    assert all(pending) and not calls(site)
    check(True, 'failed changes preserve the prior review and a verified choice requires no writing or render calls')

    page.reload()
    page.locator('[data-ai-tab="test"]').click()
    selected(2)
    expect(link).to_have_text(connection)
    start.click()
    expect(confirm).to_contain_text(spoken[2])
    confirm.get_by_text('Cancel', exact=True).click()
    expect(confirm).not_to_be_visible()
    assert not starts and not calls(site)
    start.click()
    expect(confirm).to_contain_text(spoken[2])
    admin.json(api, {'action':'personal_take', 'id':original['id'], 'take':1,'revision':1})
    accept.click()
    expect(status).to_contain_text('Reload')
    expect(start).to_be_disabled()
    expect(line).to_have_text(spoken[2])
    assert starts == [{'action':'personal_start', 'confirmed':True, 'id':original['id'], 'take':2,'revision':1}]
    assert not calls(site) and not admin.json(api)['studio']['reserved']
    check(True, 'cancel is free and a different tab changing the take prevents a stale confirmation')

    page.reload()
    page.locator('[data-ai-tab="test"]').click()
    selected(1)
    replacement = admin.json(api, {'action':'personal_draft', 'source':'default', 'track':'song-0'})['job']
    assert replacement['id'] != original['id']
    take.select_option('2')
    expect(take).to_be_enabled()
    expect(start).to_be_disabled()
    expect(take).to_have_value('1')
    expect(line).to_have_text(spoken[1])
    assert job() == replacement and not calls(site)
    check(True, 'a replaced draft cannot be changed or rendered from an old review')

    page.reload()
    page.locator('[data-ai-tab="test"]').click()
    selected(0)
    take.select_option('1')
    selected(1)
    page.reload()
    page.locator('[data-ai-tab="test"]').click()
    selected(1)
    # Take B pauses after four words. Its movement must peak a second earlier than
    # take A, with every other direction unchanged. Check what the artist reviewed.
    reviewed = job()
    assert replacement['performance']['beat'] == 2.8
    assert reviewed['performance']['beat'] == 1.8 and reviewed['line'] == spoken[1]
    assert reviewed['prompt'] == replacement['prompt'].replace('about 2.8 seconds', 'about 1.8 seconds')
    expect(review.locator('#runwayPersonalPrompt')).to_have_text(reviewed['prompt'])
    assert not calls(site)
    start.click()
    expect(confirm).to_contain_text(spoken[1])
    accept.click()
    expect(panel.locator('#runwayPersonalStatus progress')).to_be_visible()
    expect(take).not_to_be_visible()
    expect(link).not_to_be_visible()
    expect(start).not_to_be_visible()
    expect(line).to_have_text(spoken[1])
    expect(panel.locator('#runwayFresh video')).to_be_attached(timeout=26000)
    expect(take).not_to_be_visible()
    expect(line).to_have_text(spoken[1])
    assert starts[-1] == {'action':'personal_start','confirmed':True,'id':replacement['id'],'take':1,'revision':1}
    assert len(starts) == 2 and all(pending)
    paid = [(path, body) for path, body in calls(site) if body]
    assert [path for path, _ in paid] == ['image_to_video', 'text_to_speech']
    assert paid[1][1]['promptText'] == spoken[1] and paid[0][1]['promptText'] == reviewed['prompt']
    script['check_shot'](paid[0][1]['promptText'])
    assert 'River' not in paid[0][1]['promptText'] and paid[0][1]['duration'] == 5
    assert admin.json(api)['studio']['reserved'] == 27
    assert len(script['calls'](site)) == 2 and not errors, errors
    page.close()
    check(True, 'confirmed selection survives reload and sends exactly the chosen narration once')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        script['seed'](site)
        catalog = site/'data/catalog.json'
        tracks = json.loads(catalog.read_text())
        tracks[0]['lyrics'] = 'A hopeful departure from home.'
        tracks[1]['lyrics'] = 'An uncertain departure from home.'
        catalog.write_text(json.dumps(tracks))
        cli(site, """sf_db()->exec("UPDATE users SET display_name='River Parker' WHERE id=1");
            foreach(['song-1','song-0'] as $id){
                sf_songbook_save(['track_id'=>$id,'language'=>'en','status'=>'published',
                    'sections'=>[['label'=>'Verse','start_line'=>1,'end_line'=>1]]],1);
                sf_listen_record(1,'fixture-play',$id,'complete',76,76);
            }""")
        with server(site) as base, sync_playwright() as pw:
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(site, base, browser)
            finally:
                browser.close()
