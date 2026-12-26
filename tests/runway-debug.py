"""Runway diagnostics use local health data and isolated, fake provider responses."""
import json
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

fixtures = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
seed, cli, server, Client, launch, check, calls = [
    fixtures[k] for k in ('seed', 'cli', 'server', 'Client', 'launch', 'check', 'calls')
]
studio = fixtures['admin_api']
endpoint = 'admin/api/runway-debug.php'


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
    (site/'response').write_text('unauthorized')
    admin.json(studio, {'action': 'personal_start', 'confirmed': True, 'id': draft['id']}, 422)
    assert calls(site) == [['organization', None]]
    report = admin.json(endpoint)['report']
    assert report['time'] and not report['settings']['today'] and not report['settings']['reserved']
    assert len(report['jobs']) == 1 and report['jobs'][0]['state'] == 'draft'
    assert report['jobs'][0]['scope'] == 'Test' and report['jobs'][0]['stage'] == 'review'
    assert any(e['http'] == 401 and e['level'] == 'error' for e in report['events'])
    assert admin.json(studio)['studio']['personal']['job']['id'] == draft['id']
    check(True, 'HTTP 401 shows in diagnostics and leaves the test draft intact without a credit reservation')

    cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_log('studio','warning','https://private.example.invalid/session?token=example');
        sf_runway_log('storage','ok','Fixture cache available.');
        sf_db()->exec("UPDATE users SET role='admin' WHERE id=2");""")
    assert not listener.json(endpoint)['report']['jobs']
    forbidden = [draft['id'], draft['line'], draft['prompt'], draft['title'], 'Harbor', 'hidden-history-session',
                 'song-0', 'artist@example.invalid', 'private.example.invalid', 'fake-llm',
                 fixtures['r']['secret'], 'key_hint', 'secret_payload', 'user_id', 'data:image/']
    if draft.get('reference', {}).get('description'):
        forbidden.append(draft['reference']['description'])
    local_log = (site/'storage/runway/diagnostics.json').read_text()
    response = json.dumps(admin.json(endpoint)['report'])
    assert all(item not in local_log and item not in response for item in forbidden)
    check(True, 'reports omit private text, reference material, secrets, identities and another admin’s test job')
    return forbidden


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
    modal = page.locator('#runwayDebug')
    opener = page.locator('#runwayStudio [data-runway-debug]')
    opener.wait_for()
    field = page.locator('[data-ai-key="runway"]')
    field.focus()
    page.keyboard.type('DdD')
    expect(modal).not_to_be_visible()
    field.fill('')
    focus = page.locator('#runwayCheck')
    focus.focus()
    page.keyboard.type('DdD')
    expect(modal).to_be_visible()
    expect(modal).to_contain_text('401')
    expect(modal).to_contain_text('Fixture cache available.')
    expect(page.locator('#runwayDebugJobs')).to_contain_text('draft')
    assert all(text not in modal.inner_text() for text in forbidden)
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-desktop.png')
    check(True, 'DDD opens outside inputs and shows the provider failure without revealing private context')

    page.locator('#runwayDebugFilter').select_option('error')
    expect(modal).not_to_contain_text('Fixture cache available.')
    expect(modal).to_contain_text('401')
    page.locator('#runwayDebugFilter').select_option('all')
    expect(modal).to_contain_text('Fixture cache available.')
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
    assert all(text not in copied for text in forbidden)
    assert calls(site) == [['organization', None]]
    page.keyboard.press('Escape')
    expect(modal).not_to_be_visible()
    expect(focus).to_be_focused()
    check(True, 'filters, local refresh, live toggle and safe JSON copy work without provider charges')

    page.set_viewport_size({'width': 390, 'height': 844})
    opener.click()
    expect(modal).to_be_visible()
    expect(modal).to_contain_text('401')
    assert modal.evaluate("""el=>el.getBoundingClientRect().left>=-1 &&
        el.getBoundingClientRect().right<=innerWidth+1 && el.scrollWidth<=el.clientWidth+1""")
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-phone.png')
    (site/'response').write_text('')
    with page.expect_response(lambda res: res.url.endswith('/'+studio) and res.request.method == 'POST') as check_result:
        page.locator('#runwayDebugCheck').click()
    assert check_result.value.request.post_data_json == {'action': 'check'}
    assert check_result.value.json()['balance'] == 1000
    assert calls(site) == [['organization', None], ['organization', None]]
    page.locator('#runwayDebugClose').click()
    expect(modal).not_to_be_visible()
    expect(opener).to_be_focused()
    page.goto(base+'/admin/?view=dashboard')
    toggle = page.locator('#adminProfileToggle')
    toggle.click()
    page.locator('#adminProfileDropdown [data-runway-debug]').click()
    expect(modal).to_be_visible()
    expect(page.locator('#adminProfileDropdown')).to_be_hidden()
    page.locator('#runwayDebugClose').click()
    expect(toggle).to_be_focused()
    assert calls(site) == [['organization', None], ['organization', None]]
    assert not errors, errors
    page.close()
    check(True, 'mobile diagnostics button, explicit balance check, dismissal and focus restoration')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        seed(site)
        with server(site) as base, sync_playwright() as pw:
            forbidden = verify(site, base)
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                browser_test(site, base, browser, forbidden)
            finally:
                browser.close()
