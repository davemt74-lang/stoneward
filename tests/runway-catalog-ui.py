"""Exercise the Video production dashboard against real local endpoints and silent Runway fixtures."""
import json
import os
import re
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

hero = runpy.run_path(str(Path(__file__).with_name('runway-hero.py')))
cli, server, Client, launch, check, calls = [hero[k] for k in ('cli', 'server', 'Client', 'launch', 'check', 'calls')]
studio = hero['admin_api']
catalog = 'admin/api/runway-catalog.php'


def prepare(site, base):
    admin = Client(base)
    admin.login('artist')
    admin.json('admin/api/ai-providers.php', {'action': 'save_provider', 'provider': 'runway',
                                            'enabled': True, 'api_key': hero['secret']})
    admin.json(studio, {**hero['settings'], 'mode': 'off', 'daily': 8})
    (site/'no-ffmpeg').touch()  # Keep the private audio stream separate for the playback check.
    job = admin.json(studio, hero['sample'])['job']
    original = hero['finish'](site, admin, job)
    assert original['audio'] and original['video']
    return admin, original


def private_render(site, admin):
    job = admin.json(studio, {'action': 'personal_draft', 'source': 'default', 'track': 'song-0', 'format': 'loop'})['job']
    job = admin.json(studio, {'action': 'personal_start', 'id': job['id'], 'confirmed': True, 'take': 0})['job']
    for _ in range(3):
        cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
            sf_runway_update(static function(&$s){foreach($s['tests'] as &$item)$item['next']=0;});""")
        job = admin.json(studio, {'action': 'personal_poll', 'id': job['id']})['job']
    assert job['state'] == 'ready' and job['line'].startswith('Artist, '), job
    return job


def verify_http(site, base, admin, private, deleted, request, expected_total):
    before = admin.json(catalog)['studio']
    calls_before = calls(site)
    revision, = [item for item in before['renders'] if item['scope'] == 'Remix']
    guest, other = Client(base), Client(base)
    other.login('listener')
    for client, code in ((guest, 401), (other, 403)):
        assert client.get(catalog)[0] == code
        assert client.get('admin/'+private['video'])[0] == code
        assert client.get(revision['video'][3:])[0] == 404
    cli(site, """sf_db()->exec("UPDATE users SET role='admin' WHERE id=2");""")
    separate = other.json(catalog)['studio']
    assert not separate['catalog'] and revision['id'] not in json.dumps(separate)
    assert other.get(revision['video'][3:])[0] == 404
    other.json(catalog, {'action': 'poll', 'id': revision['id']}, 422)
    other.json(catalog, {'action': 'save', 'id': revision['id']}, 422)
    other.json(catalog, {'action': 'rename', 'id': private['id'], 'title': 'Unrelated'}, 422)
    other.json(catalog, request, 422)
    delete = {'action': 'delete', 'id': private['id'], 'confirmed': True}
    other.json(catalog, delete, 422)
    missing = Client(base)
    missing.login('artist')
    missing.csrf = ''
    missing.json(catalog, delete, 403)
    check(True, 'catalog and remix actions require the owning admin and valid CSRF')

    for part, path, mime in (
        ('video', 'test.mp4', 'video/mp4'),
        ('audio', 'assets/audio/brief.mp3', 'audio/mpeg'),
        ('poster', 'assets/images/streaming-sunset.webp', 'image/webp'),
    ):
        url = 'admin/'+private[part]
        assert other.get(url)[0] == 404 and admin.get('admin/'+deleted[part])[0] == 404
        status, headers, chunk = admin.get(url, {'Range': 'bytes=8-19'})
        assert status == 206 and chunk == (site/path).read_bytes()[8:20]
        assert headers['Content-Type'] == mime and 'no-store' in headers['Cache-Control']
        assert admin.get(url, {'Range': 'bytes=999999999-'})[0] == 416
    assert admin.get('admin/'+private['video']+'&part=unknown')[0] == 404
    check(True, 'only the owner can seek saved video, audio and original banner, and deleted media is unavailable')

    admin.json(catalog, {**delete, 'confirmed': False}, 422)
    admin.json(catalog, {**request, 'title': 'Different edit, same confirmation'}, 422)
    attempt = {**request, 'token': 'b'*32}
    for key, value in (('confirmed', False), ('token', ''), ('title', '<b>title</b>'), ('voice', 'unavailable'),
                       ('line', 'é'*101), ('prompt', 'tiny'), ('prompt', 'x'*901)):
        admin.json(catalog, {**attempt, key: value}, 422)
    assert calls(site) == calls_before
    (site/'response').write_text('empty')
    admin.json(catalog, attempt, 422)
    assert calls(site)[len(calls_before):] == [['organization', None]]
    assert admin.json(catalog)['studio'] == before
    assert admin.json(studio)['studio']['reserved'] == expected_total
    check(True, 'invalid edits, changed retries and an insufficient balance preserve all media and reservations')


def verify(site, base, browser, admin, original):
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(9500)
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',
               lambda route: route.fulfill(json={'ok': True, 'models': []}))
    submissions = []

    def intercept(route):
        body = route.request.post_data_json if route.request.method == 'POST' else {}
        if body.get('action') == 'remix':
            submissions.append(body)
            if len(submissions) == 1:
                # The server accepted the render, but its response never reached the browser.
                response = route.fetch()
                assert response.ok and response.json()['ok']
                return route.fulfill(status=503, json={'ok': False, 'message': 'Interrupted confirmation.'})
        route.continue_()

    page.route('**/'+catalog, intercept)
    page.add_init_script("""Object.defineProperty(navigator, 'clipboard', {
        value: {writeText: async text => { window.copiedReport = text; }}});""")
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok

    def state():
        return admin.json(catalog)['studio']

    def paid():
        return [(path, body) for path, body in calls(site) if body]

    def post(action, control):
        with page.expect_response(lambda res: res.url.endswith('/'+catalog) and res.request.method == 'POST'
                                  and res.request.post_data_json['action'] == action) as response:
            control.click()
        assert response.value.ok and response.value.json()['ok'], response.value.text()[:250]
        return response.value.request.post_data_json

    dashboard, recent, library, auto, archived, active, player, editor, title, prompt, voice, line, submit = [
        page.locator('#runway'+key) for key in ('Debug', 'DebugRecent', 'DebugCatalog', 'CatalogAuto',
            'CatalogArchived', 'CatalogActive', 'CatalogPlayer', 'CatalogEditor', 'CatalogTitle',
            'CatalogPrompt', 'CatalogVoice', 'CatalogLine', 'CatalogSubmit')]
    confirm = page.locator('dialog.sf-admin-confirm')
    accept = confirm.locator('[data-accept]')

    def open_dashboard():
        page.locator('#adminProfileToggle').focus()
        page.keyboard.type('ddd')
        expect(dashboard).to_be_visible()
        expect(auto).to_be_enabled()

    def card(section, item):
        return section.locator('.rc-card[data-id="'+item['id']+'"]')

    def button(section, item, action):
        return card(section, item).locator('[data-rc="'+action+'"]')

    def fits(element, name):
        assert element.evaluate("""el=>el.getBoundingClientRect().left>=-1 &&
            el.getBoundingClientRect().right<=innerWidth+1 && el.scrollWidth<=el.clientWidth+1"""), name
        if os.getenv('SF_RUNWAY_CAPTURE'):
            page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+name+'.png')

    page.goto(base+'/admin/?view=dashboard')
    open_dashboard()
    assert len(paid()) == 2 and not state()['catalog']
    expect(card(recent, original)).to_be_visible()
    expect(auto).not_to_be_checked()
    fits(dashboard, 'production-desktop')
    button(recent, original, 'preview').click()
    expect(player).to_be_visible()
    expect(player.locator('video')).to_be_attached()
    player.get_by_role('button', name='Play with voice').click()
    expect(player.get_by_role('button', name='Mute voice')).to_be_visible()
    assert player.locator('video').evaluate('v=>!v.paused')
    page.locator('#runwayCatalogPlayerClose').click()
    expect(player).not_to_be_visible()
    expect(dashboard).to_be_visible()
    check(True, 'DDD previews a completed render with opt-in speech and dismisses the player independently')

    post('save', button(recent, original, 'save'))
    source, = state()['catalog']
    expect(card(library, source)).to_be_visible()
    button(library, source, 'rename').click()
    expect(editor).to_be_visible()
    new_title = 'Evening at the lake'
    title.fill(new_title)
    post('rename', submit)
    expect(editor).not_to_be_visible()
    expect(card(library, source)).to_contain_text(new_title)
    assert len(paid()) == 2 and admin.json(studio)['studio']['reserved'] == 26
    check(True, 'manual save and rename persist without a new generation or reservation')

    assert post('autosave', auto)['enabled'] is True
    expect(auto).to_be_checked()
    personal = private_render(site, admin)
    assert personal['loop'] and 18 <= len(personal['line'].split()) <= 22
    assert personal['cost'] == 25 + (len(personal['line']) + 49)//50
    before_remix = 26 + personal['cost']
    expected_total = before_remix + 27
    admin.json(studio, {'action': 'personal_remove', 'id': personal['id']})
    page.wait_for_load_state('networkidle')
    page.reload()
    open_dashboard()
    expect(auto).to_be_checked()
    expect(card(library, source)).to_contain_text(new_title)
    saved = state()['catalog']
    assert len(saved) == 2 and len(paid()) == 4
    private, = [item for item in saved if item['id'] != source['id']]
    assert private['line'] == personal['line'] and private['loop'] and private['format'] == 'loop'
    expect(card(library, private)).to_contain_text('5s loop')
    expect(card(library, private)).to_be_visible()
    search = page.locator('#runwayCatalogSearch')
    search.fill('at the LAKE')
    expect(card(library, source)).to_be_visible()
    expect(card(library, private)).not_to_be_visible()
    search.fill('')
    button(library, private, 'preview').click()
    expect(player).to_contain_text(personal['line'])
    player.get_by_role('button', name='Play with voice').click()
    expect(player.get_by_role('button', name='Mute voice')).to_be_visible()
    page.keyboard.press('Escape')
    expect(player).not_to_be_visible()
    expect(dashboard).to_be_visible()
    page.locator('#runwayDebugCopy').click()
    page.wait_for_function('!!window.copiedReport')
    report = page.evaluate('window.copiedReport')
    assert 'jobs' in json.loads(report)
    assert all(s not in report for s in (new_title, private['id'], private['line'], private['prompt'],
                                        personal['id'], hero['secret']))
    assert post('autosave', auto)['enabled'] is False
    expect(auto).not_to_be_checked()
    check(True, 'auto-saved video and speech survive test removal and copied diagnostics omit catalog details')

    for width in (1440, 320, 390):
        page.set_viewport_size({'width': width, 'height': 844})
        card(library, source).evaluate("el=>el.scrollIntoView({block:'center'})")
        fits(dashboard, 'catalog-'+str(width))
        assert card(library, source).evaluate("""el=>[...el.querySelectorAll('button')].every(item=>{
            const rect=item.getBoundingClientRect(); return rect.left>=-1 && rect.right<=innerWidth+1
        })""")
    check(True, 'video catalog and action buttons fit desktop, 320px and 390px screens')

    remix_title = 'Evening at the lake · alternate'
    revised_prompt = 'Keep the camera steady as soft light moves across the foreground.'
    revised_voice = 'Eleanor'
    revised_line = 'which part of the song would you choose to hear again?'
    button(library, source, 'remix').click()
    expect(editor).to_be_visible()
    expect(prompt).to_have_value(source['prompt'])
    expect(line).to_have_value(source['line'])
    expect(voice).to_have_value(source['voice'])
    title.fill(remix_title)
    prompt.fill(revised_prompt)
    voice.select_option(revised_voice)
    line.fill(revised_line)
    fits(editor, 'remix-390')
    submit.click()
    expect(confirm).to_contain_text('27')
    expect(confirm).to_contain_text(revised_line)
    page.keyboard.press('Escape')
    expect(confirm).not_to_be_visible()
    expect(editor).to_be_visible()
    expect(prompt).to_have_value(revised_prompt)
    assert not submissions and len(paid()) == 4 and len(state()['catalog']) == 2
    assert admin.json(studio)['studio']['reserved'] == before_remix
    check(True, 'canceling a remix keeps the revised form, source and credit budget untouched')

    submit.click()
    accept.click()
    expect(page.locator('#runwayCatalogError')).to_contain_text('Interrupted confirmation.')
    expect(line).to_have_value(revised_line)
    expect(voice).to_have_value(revised_voice)
    submit.click()
    body = post('remix', accept)
    assert body['id'] == source['id'] and body['confirmed'] and re.fullmatch('[0-9a-f]{32}', body['token'])
    assert submissions == [body, body]
    assert len(paid()) == 5 and admin.json(studio)['studio']['reserved'] == expected_total
    check(True, 'retrying a lost confirmation reuses the same request token, reservation and video task')
    assert (body['title'], body['prompt'], body['voice'], body['line']) == (
        remix_title, revised_prompt, revised_voice, revised_line)
    expect(editor).not_to_be_visible()
    expect(library).to_contain_text(remix_title, timeout=32000)
    items = state()['catalog']
    assert len(items) == 3 and len(paid()) == 6
    remix, = [item for item in items if item['title'] == remix_title]
    assert remix['parent'] == source['id']
    original_item, = [item for item in items if item['id'] == source['id']]
    assert original_item['title'] == new_title and original_item['prompt'] == source['prompt']
    assert original_item['voice'] == source['voice'] and original_item['line'] == source['line']
    video, speech = paid()[4:]
    assert video[0] == 'image_to_video' and video[1]['promptText'] == revised_prompt
    assert speech[0] == 'text_to_speech' and speech[1]['promptText'] == revised_line
    assert speech[1]['voice']['presetId'] == revised_voice
    assert admin.json(studio)['studio']['reserved'] == expected_total
    check(True, 'one confirmed remix creates a separate saved version with the exact prompt, voice and line')

    def change(action):
        button(library, remix, action).click()
        data = post(action, accept)
        assert data['confirmed'] and data['id'] == remix['id']
        expect(card(library, remix)).not_to_be_visible()

    change('archive')
    archived.click()
    expect(card(library, remix)).to_be_visible()
    change('restore')
    active.click()
    expect(card(library, remix)).to_be_visible()
    change('archive')
    archived.click()
    button(library, remix, 'delete').click()
    page.keyboard.press('Escape')
    expect(confirm).not_to_be_visible()
    expect(card(library, remix)).to_be_visible()
    change('delete')
    active.click()
    expect(card(library, source)).to_be_visible()
    assert {item['id'] for item in state()['catalog']} == {source['id'], private['id']}
    assert len(paid()) == 6 and admin.json(studio)['studio']['reserved'] == expected_total
    check(True, 'archive, restore, cancel and confirmed delete affect only the chosen version and preserve accounting')
    assert not errors, errors
    page.close()
    verify_http(site, base, admin, private, remix, body, expected_total)


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        hero['prepare'](site)
        with server(site) as base, sync_playwright() as playwright:
            admin, original = prepare(site, base)
            browser = launch(playwright, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(site, base, browser, admin, original)
            finally:
                browser.close()
