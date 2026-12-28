"""Runway diagnostics use local health data and isolated, fake provider responses."""
import json
import os
import runpy
import tempfile
import time
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

accounting = runpy.run_path(str(Path(__file__).with_name('runway-accounting.py')))
fixtures = accounting['messages']
calls, responses = accounting['requests'], accounting['responses']
seed, cli, server, Client, launch, check = [
    fixtures[k] for k in ('seed', 'cli', 'server', 'Client', 'launch', 'check')
]
studio = fixtures['admin_api']
endpoint = 'admin/api/runway-debug.php'


def listener_checks(site, admin):
    def status():
        return admin.json(endpoint)['report']['listener']

    assert status()['status'] == 'off' and status()['last'] is None
    assert status()['admin'] == {'history': True, 'personalization': True, 'firstName': True}
    admin.json(studio, {**fixtures['settings'], 'mode': 'library'})
    assert 'Saved personal videos only' in status()['reason']
    admin.json(studio, fixtures['settings'])
    assert status()['status'] == 'on'
    cli(site, """sf_db()->exec("UPDATE ai_provider_settings SET enabled=0 WHERE provider='runway'");""")
    assert 'Enable Runway ML' in status()['reason']
    cli(site, """sf_db()->exec("DELETE FROM ai_provider_settings WHERE provider='runway'");""")
    assert 'developer key' in status()['reason']
    cli(site, """sf_ai_save_provider('runway',['enabled'=>true,'api_key'=>'key_'.str_repeat('a',128)]);
        sf_privacy_save_profile(1,[]);
        sf_db()->exec("UPDATE users SET display_name='hidden@example.invalid' WHERE id=1");
        require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_trace('Listener');
        sf_runway_log('trigger','ok','Earlier listener request.');
        sf_runway_log('trigger','warning','Listener request missed the halfway check.');""")
    skipped = status()
    assert skipped['admin'] == {'history': False, 'personalization': False, 'firstName': False}
    assert 'hidden@example.invalid' not in json.dumps(skipped)
    assert skipped['last']['level'] == 'warning' and 'halfway' in skipped['last']['message']
    assert not skipped['last']['beforeSettings']
    cli(site, """sf_privacy_save_profile(1,['listening_history_enabled'=>true,'personalization_enabled'=>true]);
        sf_db()->exec("UPDATE users SET display_name='Artist' WHERE id=1");""")
    # Check the hero setting timestamp independently from the provider save time.
    path = site/'storage/runway/index.json'
    state = json.loads(path.read_text())
    path.write_text(json.dumps({**state, 'heroUpdated': skipped['last']['time'] + 1}))
    assert status()['last']['beforeSettings']
    log = site/'storage/runway/diagnostics.json'
    rows = json.loads(log.read_text())
    for row in rows:
        if row['stage'] == 'trigger':
            row['time'] -= 120
    log.write_text(json.dumps(rows))
    path.write_text(json.dumps({**state, 'heroUpdated': 0}))
    assert status()['last']['beforeSettings']
    for field, value, expected in [('today', 20, 'Daily render limit'), ('reserved', 1000, 'local credit budget'),
                                   ('reserved', 985, 'matching saved shot')]:
        path.write_text(json.dumps({**state, field: value}))
        assert expected in status()['reason']
    path.write_text(json.dumps(state))
    admin.json(studio, {**fixtures['settings'], 'mode': 'off'})
    assert not calls(site)
    check(True, 'listener diagnostics distinguish automatic mode, Admin eligibility, budget and older halfway requests')


def verify(site, base):
    admin, listener, guest = [Client(base) for _ in range(3)]
    admin.login('artist')
    listener.login('listener')
    guest.json(endpoint, None, 401)
    listener.json(endpoint, None, 403)
    admin.json(endpoint, {'action': 'check'}, 405)
    code, headers, raw = admin.get(endpoint)
    assert code == 200 and 'no-store' in headers['Cache-Control']
    data = json.loads(raw)
    assert data['csrf'] and not data['report']['jobs'] and not calls(site)
    checks = data['report']['checks']
    assert checks['curl'] and checks['enabled'] and checks['configured'] and checks['banners'] == 1
    check(True, 'diagnostics are read-only, authenticated, uncached and make no provider request')
    listener_checks(site, admin)

    admin.json('admin/api/ai-providers.php', {'action': 'save_provider', 'provider': 'runway',
                                            'enabled': True, 'api_key': 'invalid-secret-never-copy'}, 422)
    after = admin.json(endpoint)['report']
    assert 'invalid-secret-never-copy' not in json.dumps(after)
    assert after['events'][0]['stage'] == 'settings' and after['events'][0]['level'] == 'error'
    assert after['checks']['configured'] and after['checks']['enabled'] and not calls(site)
    check(True, 'invalid developer key paste is diagnosed without exposing it or replacing the saved key')

    cli(site, """sf_db()->exec("UPDATE users SET display_name='Harbor April' WHERE id=1");
        sf_listen_record(1,'hidden-history-session','song-0','pause',7,14);""")
    draft = admin.json(studio, {'action': 'personal_draft', 'source': 'default', 'track': 'song-0'})['job']
    assert draft['state'] == 'draft' and draft['line'].startswith('Harbor, ') and not calls(site)
    responses(site, failure='organization', code=401)
    admin.json(studio, {'action': 'personal_start', 'confirmed': True, 'id': draft['id']}, 422)
    assert calls(site) == ['organization']
    report = admin.json(endpoint)['report']
    assert report['time'] and not report['settings']['today'] and not report['settings']['reserved']
    assert len(report['jobs']) == 1 and report['jobs'][0]['state'] == 'draft'
    assert report['jobs'][0]['scope'] == 'Test' and report['jobs'][0]['stage'] == 'review'
    assert any(e['http'] == 401 and e['level'] == 'error' for e in report['events'])
    assert admin.json(studio)['studio']['personal']['job']['id'] == draft['id']
    check(True, 'HTTP 401 shows in diagnostics and leaves the test draft intact without a credit reservation')

    cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_log('studio','warning','https://private.example.invalid/session?token=example');
        sf_runway_log('voice','warning','Fixture audio is delayed.');
        sf_runway_log('storage','ok','Fixture cache available.');
        sf_db()->exec("UPDATE users SET role='admin' WHERE id=2");""")
    assert not listener.json(endpoint)['report']['jobs']
    forbidden = [draft['id'], draft['line'], draft['prompt'], draft['title'], 'Harbor', 'hidden-history-session',
                 'song-0', 'artist@example.invalid', 'private.example.invalid', 'fake-llm',
                 accounting['private'], fixtures['r']['secret'], 'key_hint', 'secret_payload', 'user_id', 'data:image/']
    if draft.get('reference', {}).get('description'):
        forbidden.append(draft['reference']['description'])
    local_log = (site/'storage/runway/diagnostics.json').read_text()
    response = json.dumps(admin.json(endpoint)['report'])
    assert all(item not in local_log and item not in response for item in forbidden)
    check(True, 'reports omit private text, reference material, secrets, identities and another admin’s test job')
    return forbidden


def legacy_budget(site):
    # One older rejected sample remains, one rejected test was deleted and one video is ready.
    path = site/'storage/runway/index.json'
    state = json.loads(path.read_text())
    for field in ('legacyUnlinked', 'legacyToday', 'legacyDate', 'released', 'balance'):
        state.pop(field, None)
    state.update(reserved=78, today=2)
    state['settings']['daily'] = 10
    draft = next(iter(state['tests'].values()))
    base = dict(source='default', sha=draft['sha'], voice='Clint', auto=False, audio='', next=0,
                prompt='Fixture prompt', line='Fixture line')
    sample, ready = 'b' * 32, 'c' * 32
    state['jobs'] = {
        sample: dict(base, id=sample, scene='welcome', created=int(time.time()) - 86400,
                     stage='video', state='failed', progress=0, message='Runway rejected the API key or its permissions.'),
        ready: dict(base, id=ready, scene='reflective', created=int(time.time()),
                    stage='voice', state='ready', progress=100)
    }
    path.write_text(json.dumps(state))
    (path.parent/(ready+'.mp4')).write_bytes((site/'test.mp4').read_bytes())


def browser_test(site, base, browser, forbidden):
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(9000)
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',
               lambda route: route.fulfill(json={'ok': True, 'models': []}))
    page.add_init_script("""Object.defineProperty(navigator, 'clipboard', {
        value: {writeText: async text => { window.copiedReport = text; }}});""")
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=ai')
    page.locator('[data-ai-tab="runway"]').click()
    modal = page.locator('#runwayDebug')
    opener = page.locator('#runwayStudio [data-runway-debug]')
    opener.wait_for()
    field = page.locator('[data-ai-key="runway"]')
    balance = page.locator('#runwayDebugHealth .rd-metric').first
    budget = page.locator('#runwayDebugHealth .rd-metric').nth(1)
    review = page.locator('#runwayDebugReview')
    connection = page.locator('#runwayDebugConnection')
    popup = page.locator('#runwayDebugConnectionDialog')
    popup_close = page.locator('#runwayDebugConnectionClose')
    force = page.locator('#runwayDebugCheck')
    field.focus()
    page.keyboard.type('DdD')
    expect(modal).not_to_be_visible()
    field.fill('')
    focus = page.locator('#runwayCheck')
    expect(focus).to_be_enabled()
    focus.focus()
    expect(focus).to_be_focused()
    with page.expect_response(lambda res: res.url.endswith('/'+studio) and res.request.method == 'POST') as automatic:
        page.keyboard.type('DdD')
    assert automatic.value.request.post_data_json == {'action': 'balance'}
    expect(modal).to_be_visible()
    expect(page.locator('#runwayDebugTitle')).to_contain_text('Video production')
    listener = page.locator('#runwayDebugListener')
    expect(listener).to_contain_text('Admin previews only')
    expect(listener).to_contain_text('Personal messages after songs')
    expect(listener).to_contain_text('Before settings changed')
    expect(listener).to_contain_text('Listener request missed the halfway check.')
    expect(popup).not_to_be_visible()
    expect(force).not_to_be_visible()
    expect(balance).to_contain_text('Unavailable')
    expect(budget).to_contain_text('948 credits left')
    expect(budget).to_contain_text('26 credits released')
    expect(review).to_be_visible()
    events = page.locator('#runwayDebugEvents')
    expect(events).not_to_contain_text('HTTP 401')
    expect(modal).to_contain_text('Fixture cache available.')
    expect(page.locator('#runwayDebugJobs')).to_contain_text('draft')
    assert all(text not in modal.inner_text() for text in forbidden)
    check(True, 'DDD opens Video production outside inputs and separates connection history from video activity')

    page.locator('#runwayDebugFilter').select_option('issues')
    expect(events).not_to_contain_text('Fixture cache available.')
    expect(events).to_contain_text('Fixture audio is delayed.')
    page.locator('#runwayDebugFilter').select_option('error')
    expect(events).not_to_contain_text('Fixture audio is delayed.')
    page.locator('#runwayDebugFilter').select_option('all')
    expect(events).to_contain_text('Fixture cache available.')
    live = page.locator('#runwayDebugLive')
    first = live.get_attribute('aria-pressed')
    assert first in ('true', 'false')
    live.click()
    expect(live).to_have_attribute('aria-pressed', 'false' if first == 'true' else 'true')
    with page.expect_response(lambda response: response.url.endswith('/'+endpoint)) as refresh:
        page.locator('#runwayDebugRefresh').click()
    assert refresh.value.ok
    page.locator('#runwayDebugCopy').click()
    page.wait_for_function('!!window.copiedReport')
    copied = page.evaluate('window.copiedReport')
    payload = json.loads(copied)
    assert 'events' in payload and 'jobs' in payload and 'csrf' not in copied
    assert any(event['http'] == 401 for event in payload['events'])
    assert all(text not in copied for text in forbidden)
    assert payload['balance']['credits'] is None and payload['settings']['legacyUnlinked'] == 26
    assert calls(site) == ['organization'] * 2
    check(True, 'opening DDD requests a stale balance once, then local refreshes do not retry a rejected key')

    connection.click()
    expect(popup).to_be_visible()
    expect(popup.locator('#runwayDebugCheck')).to_be_visible()
    expect(popup.locator('#runwayDebugLast')).to_contain_text('401')
    expect(popup).to_contain_text('PHP cURL')
    assert all(text not in popup.inner_text() for text in forbidden)
    responses(site, balance=974.25)
    force.click()
    expect(balance).to_contain_text('974.25 credits')
    expect(balance).to_contain_text('Checked')
    expect(budget).to_contain_text('948 credits left')
    expect(page.locator('#runwayDebugLast')).not_to_contain_text('HTTP 401')
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-connection.png')
    page.keyboard.press('Escape')
    expect(popup).not_to_be_visible()
    expect(modal).to_be_visible()
    expect(connection).to_be_focused()
    check(True, 'connection details use a separate popup and Escape returns focus to the production dashboard')
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-desktop.png')
    assert calls(site) == ['organization'] * 3
    check(True, 'fractional Runway balance and check time are distinct from local reservations and old failures')
    page.keyboard.press('Escape')
    expect(modal).not_to_be_visible()
    expect(focus).to_be_focused()
    check(True, 'filters, local refresh, live toggle and safe JSON copy work without provider charges')

    page.set_viewport_size({'width': 390, 'height': 844})
    opener.click()
    expect(modal).to_be_visible()
    expect(balance).to_contain_text('974.25 credits')
    expect(events).not_to_contain_text('HTTP 401')
    assert modal.evaluate("""el=>el.getBoundingClientRect().left>=-1 &&
        el.getBoundingClientRect().right<=innerWidth+1 && el.scrollWidth<=el.clientWidth+1""")
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-phone.png')
    review.click()
    confirm = page.locator('dialog.sf-admin-confirm')
    expect(confirm).to_contain_text('cannot refund Runway credits')
    page.keyboard.press('Escape')
    expect(confirm).not_to_be_visible()
    expect(modal).to_be_visible()
    expect(page.locator('#runwayReserved')).to_have_text('52')
    review.click()
    with page.expect_response(lambda res: res.url.endswith('/'+studio) and res.request.method == 'POST') as release:
        confirm.locator('[data-accept]').click()
    assert release.value.request.post_data_json == {'action': 'release_legacy', 'expected': 26, 'confirmed': True}
    expect(review).not_to_be_visible()
    expect(budget).to_contain_text('974 credits left')
    expect(budget).to_contain_text('52 credits released')
    expect(balance).to_contain_text('974.25 credits')
    expect(page.locator('#runwayReserved')).to_have_text('26')
    expect(page.locator('#runwayToday')).to_have_text('1')
    assert calls(site) == ['organization'] * 3
    check(True, 'one verified legacy correction updates DDD and Studio without contacting Runway or losing a draft')
    connection.click()
    expect(popup).to_be_visible()
    expect(popup).to_contain_text('HTTP 401')
    assert popup.evaluate("""el=>el.getBoundingClientRect().left>=-1 &&
        el.getBoundingClientRect().right<=innerWidth+1 && el.scrollWidth<=el.clientWidth+1""")
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-connection-phone.png')
    responses(site, failure='organization', code=503)
    force.click()
    expect(balance).to_contain_text('Last known')
    expect(balance).to_contain_text('974.25 credits')
    cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_update(static function(&$state){$state['settings']['mode']='auto';});""")
    responses(site, balance=0)
    with page.expect_response(lambda res: res.url.endswith('/'+studio) and res.request.method == 'POST') as check_result:
        force.click()
    assert check_result.value.request.post_data_json == {'action': 'check'}
    assert check_result.value.json()['balance'] == 0
    expect(balance.locator('strong')).to_have_text('0 credits')
    expect(listener).to_contain_text('less than one API credit')
    expect(balance).to_contain_text('Checked')
    expect(budget).to_contain_text('974 credits left')
    assert calls(site) == ['organization'] * 5
    popup_close.click()
    expect(popup).not_to_be_visible()
    expect(modal).to_be_visible()
    expect(connection).to_be_focused()
    page.evaluate('window.copiedReport=null')
    page.locator('#runwayDebugCopy').click()
    page.wait_for_function('!!window.copiedReport')
    copied = page.evaluate('window.copiedReport')
    payload = json.loads(copied)
    assert payload['balance']['credits'] == 0 and payload['balance']['checkedAt'] and not payload['balance']['stale']
    assert payload['settings']['reserved'] == 26 and payload['settings']['released'] == 52
    assert all(text not in copied for text in forbidden)
    check(True, 'unknown, stale and zero balances are distinct and the copied report contains no provider payloads')
    page.locator('#runwayDebugClose').click()
    expect(modal).not_to_be_visible()
    expect(opener).to_be_focused()
    page.goto(base+'/admin/?view=dashboard')
    toggle = page.locator('#adminProfileToggle')
    toggle.click()
    page.locator('#adminProfileDropdown [data-runway-debug]').click()
    expect(modal).to_be_visible()
    expect(balance.locator('strong')).to_have_text('0 credits')
    expect(listener).to_contain_text('less than one API credit')
    expect(page.locator('#adminProfileDropdown')).to_be_hidden()
    page.locator('#runwayDebugClose').click()
    expect(toggle).to_be_focused()
    assert calls(site) == ['organization'] * 5
    check(True, 'mobile diagnostics button, explicit balance check, dismissal and focus restoration')

    # Use the existing draft, accepting the video but rejecting only speech. No real provider calls.
    page.wait_for_load_state('networkidle')
    page.goto(base+'/admin/?view=ai')
    page.locator('[data-ai-tab="test"]').click()
    responses(site, balance=974.25, failure='text_to_speech', code=403)
    page.locator('#runwayPersonalStart').click()
    confirm.locator('[data-accept]').click()
    expect(page.locator('#runwayReserved')).to_have_text('52')
    responses(site, balance=949.25, failure='text_to_speech', code=403)
    page.locator('[data-ai-tab="runway"]').click()
    opener.click()
    expect(balance).to_contain_text('949.25 credits')
    expect(page.locator('#runwayReserved')).to_have_text('51', timeout=14000)
    expect(page.locator('#runwayDebugJobs')).to_contain_text('25 credits reserved · 1 credit released', timeout=14000)
    expect(budget).to_contain_text('949 credits left')
    expect(balance).to_contain_text('Checked')
    assert calls(site)[5:] == ['organization', 'image_to_video', 'organization',
                               accounting['poll'], 'text_to_speech', 'organization'], calls(site)
    check(True, 'a live video and rejected voice update both budgets, with one balance refresh per changed stage')
    listener_controls(site, base, page)
    assert not errors, errors
    page.close()


def listener_controls(site, base, page):
    admin = Client(base)
    admin.login('artist')
    saved = admin.json(studio)['studio']['personal']['job']
    admin.json(studio, {'action': 'personal_remove', 'id': saved['id']})
    baseline = admin.json(studio, {**fixtures['settings'], 'mode': 'off'})['studio']['settings']
    responses(site, balance=900)
    page.goto(base+'/admin/?view=dashboard')
    page.locator('#adminProfileToggle').focus()
    page.keyboard.type('ddd')
    preset = page.locator('#runwayListenerFormat')
    enabled = page.locator('#runwayListenerEnabled')
    save = page.locator('#runwayListenerSave')
    terms = page.locator('#runwayListenerTerms')
    popup = page.locator('#runwayListenerDialog')
    confirm = page.locator('dialog.sf-admin-confirm')
    accept = confirm.locator('[data-accept]')

    def action(name):
        return page.expect_response(lambda res: res.url.endswith('/'+studio) and res.request.method == 'POST'
                                    and res.request.post_data_json.get('action') == name)

    expect(preset).to_have_value('short')
    expect(enabled).not_to_be_checked()
    expect(terms).to_contain_text('27 credits')
    preset.select_option('long')
    expect(terms).to_contain_text('53 credits')
    with page.expect_response(lambda res: res.url.endswith('/'+endpoint)):
        page.locator('#runwayDebugRefresh').click()
    expect(preset).to_have_value('long')
    expect(save).to_be_enabled()
    expect(enabled).not_to_be_checked()
    prior = calls(site).count('image_to_video')
    page.locator('#runwayListenerTest').click()
    expect(popup).to_be_visible()
    expect(page.locator('#runwayListenerImage')).to_be_visible()
    expect(page.locator('#runwayListenerFormatInfo')).to_contain_text('10 sec · 18–22 words')
    with action('personal_draft') as response:
        page.locator('#runwayListenerDraft').click()
    assert response.value.request.post_data_json == {
        'action': 'personal_draft', 'track': 'song-0', 'source': 'default', 'format': 'long'}
    job = response.value.json()['job']
    assert job['format'] == 'long' and job['seconds'] == 10 and job['line'].startswith('Harbor, '), job
    expect(page.locator('#runwayListenerMeta')).to_contain_text('10s · '+str(len(job['line'].split()))+' words')
    expect(page.locator('#runwayListenerLine')).to_have_text(job['line'])
    expect(page.locator('#runwayListenerPrompt')).to_have_text(job['prompt'])
    assert popup.evaluate("el=>el.scrollWidth<=el.clientWidth+1")
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-draft-phone.png')
    start = page.locator('#runwayListenerStart')
    start.click()
    expect(confirm).to_contain_text(str(job['cost'])+' credits')
    page.keyboard.press('Escape')
    expect(confirm).not_to_be_visible()
    expect(popup).to_be_visible()
    assert admin.json(studio)['studio']['settings'] == baseline
    assert calls(site).count('image_to_video') == prior
    check(True, 'DDD keeps unsaved format on refresh and drafts a private test without enabling listeners or rendering')

    page.set_viewport_size({'width': 1440, 'height': 900})
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-draft-desktop.png')
    start.click()
    with action('personal_start') as submitted:
        accept.click()
    assert submitted.value.request.post_data_json == {
        'action': 'personal_start', 'id': job['id'], 'take': job['take'], 'confirmed': True}
    expect(page.locator('#runwayListenerStatus progress')).to_be_visible()
    expect(page.locator('#runwayListenerFrame video')).to_be_attached(timeout=20000)
    assert calls(site).count('image_to_video') == prior+1
    assert admin.json(studio)['studio']['settings'] == baseline
    page.locator('#runwayListenerClose').click()
    expect(popup).not_to_be_visible()
    expect(preset).to_have_value('long')
    expect(page.locator('#runwayDebugJobs')).to_contain_text('10s · '+str(len(job['line'].split()))+' words')
    page.locator('#runwayDebugCopy').click()
    page.wait_for_function('!!window.copiedReport')
    copied = page.evaluate('window.copiedReport')
    assert all(value not in copied for value in (job['line'], job['prompt'], job['title'], job['id'], 'Harbor'))
    check(True, 'DDD renders the reviewed private draft once, shows progress and a player, and keeps reports anonymous')

    enabled.check()
    save.click()
    expect(confirm).to_contain_text('53 Runway credits')
    page.keyboard.press('Escape')
    expect(confirm).not_to_be_visible()
    assert admin.json(studio)['studio']['settings'] == baseline
    for name, cost in [('long', 53), ('loop', 28)]:
        preset.select_option(name)
        save.click()
        expect(confirm).to_contain_text(str(cost)+' Runway credits')
        with action('listener_settings') as updated:
            accept.click()
        assert updated.value.request.post_data_json == {
            'action': 'listener_settings', 'enabled': True, 'format': name, 'confirmed': True}
        expect(save).to_be_disabled()
        expect(enabled).to_be_checked()
        assert updated.value.json()['studio']['settings'] == {**baseline, 'mode': 'auto', 'format': name}
    enabled.uncheck()
    with action('listener_settings') as updated:
        save.click()
    expect(confirm).not_to_be_visible()
    expect(enabled).not_to_be_checked()
    assert updated.value.json()['studio']['settings'] == {**baseline, 'mode': 'off', 'format': 'loop'}
    expect(page.locator('#runwayDebugListenerInfo')).to_contain_text('Admin previews only')
    check(True, 'DDD confirms automatic generation and format changes, disables directly, and preserves voice and limits')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        seed(site, intercept_request=accounting['keys']['intercept'])
        with server(site) as base, sync_playwright() as pw:
            forbidden = verify(site, base)
            legacy_budget(site)
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                browser_test(site, base, browser, forbidden)
            finally:
                browser.close()
