"""Exercise actual admin login, CSRF checks and the reporting panel without external calls."""
import runpy
import tempfile
from pathlib import Path
from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('vp3-connect-ui.py')))
app = fixture['app']


def check(browser, base, width):
    page = browser.new_page(viewport={'width': width, 'height': 900}, service_workers='block')
    page.set_default_timeout(7000)
    errors, requests = [], []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.on('dialog', lambda d: d.accept())
    page.context.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda r: r.fulfill(json=dict(ok=True, models=[])))
    c = dict(fixture['ready'], security='standard', ttl_days=90)
    page.route('**/admin/api/vp3-music.php*', lambda route: route.fulfill(json=dict(
        ok=True, connection=c, workspace_id=9, label='Artist', expires_ms=1800000000000, enabled=True,
        stats=dict(published=1, selected=1, linked=1, starts=1, played_ms=1, last_playback_ms=0), **fixture['links'])))
    endpoint = base+'/admin/api/vp3-operations.php'
    assert page.request.get(endpoint).status in (401, 403)
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf},
                             data=dict(action='login', email='artist@example.invalid', password='fixture-only-password')).ok
    assert page.request.get(endpoint).json()['access'] == 'disabled'
    assert page.request.post(endpoint, data=dict(action='configure')).status == 403
    status = dict(ok=True, enabled=False, access='disabled', scopes=[], version=0, revision=1, pending=0, workspace=9)

    def reports(route):
        req = route.request
        if req.method == 'GET':
            requests.append('get')
        else:
            body = req.post_data_json
            requests.append(body['action'])
            assert req.headers.get('x-csrf-token') and body['expected_version'] == status['version']
            if body['action'] == 'configure':
                assert body['confirmed'] and body['vinyl_threshold'] == 12
                if status['access'] == 'disabled':
                    assert body['scopes'] == ['health', 'vinyl']
                    status.update(enabled=True, access='pending', version=1, scopes=body['scopes'])
                else:
                    assert body['scopes'] == ['health', 'store', 'vinyl']
                    status.update(requested_scopes=body['scopes'], version=2)
                status.update(vinyl_threshold=body['vinyl_threshold'])
            elif body['action'] == 'sync':
                status.update(access='active', pending=2, pending_by_scope={'vinyl': 2}, origin_ready=False, since=1,
                              incomplete=['vinyl'], last_sent=1798494913, last_manual=1798494913)
            elif body['action'] == 'disable':
                status.update(enabled=False, access='disabled', version=2)
        route.fulfill(json=status)

    page.route(endpoint, reports)
    page.goto(base+'/admin/?view=settings')
    page.locator('[data-settings-tab="vp3"]').click()
    box = page.locator('#settings-panel-vp3 details').filter(has_text='Site reports')
    expect(box).to_be_visible()
    assert not requests
    box.locator('summary').click()
    ask = box.get_by_role('button', name='Request approval')
    expect(ask).to_be_disabled()
    expect(box.locator('input[type=checkbox]')).to_have_count(5)
    for scope in ('health', 'vinyl'):
        box.locator(f'input[value="{scope}"]').check()
    threshold = box.get_by_role('spinbutton')
    threshold.fill('1000001')
    expect(ask).to_be_disabled()
    threshold.fill('12')
    ask.click()
    expect(box).to_contain_text('Waiting for the workspace owner')
    box.get_by_role('button', name='Sync now').click()
    expect(box).to_contain_text('Incomplete sources')
    expect(box).to_contain_text('vinyl 2')
    expect(box).to_contain_text('No successful automatic report')
    expect(box).to_contain_text('matching HTTPS Public Base URL')
    expect(box).to_contain_text('Last manual attempt')
    expect(threshold).to_have_value('12')
    box.locator('input[value="store"]').check()
    box.get_by_role('button', name='Save report settings').click()
    expect(box).to_contain_text('Approval pending · health, store, vinyl')
    expect(box).to_contain_text('Currently sharing · health, vinyl')
    assert page.evaluate('document.documentElement.scrollWidth <= window.innerWidth + 1')
    box.get_by_role('button', name='Stop sharing').click()
    expect(box).to_contain_text('Reporting is off')
    assert requests == ['get', 'configure', 'sync', 'configure', 'disable'] and not errors, (requests, errors)
    print('PASS', width, 'Site reports, authentication, CSRF, lazy status, consent, sync, incomplete, disable')
    page.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        root = Path(tmp)
        app['seed'](root)
        with app['server'](root) as address:
            for engine, viewport in [('chromium', 1440), ('webkit', 375)]:
                instance = app['launch'](pw, engine)
                try:
                    check(instance, address, viewport)
                finally:
                    instance.close()
