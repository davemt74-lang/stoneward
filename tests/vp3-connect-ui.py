"""VP3 Connect in the real Settings workspace. Simulate approvals locally on both engines."""
import json
import os
import re
import runpy
import tempfile
import time
from pathlib import Path
from urllib.parse import urlsplit
from uuid import UUID

from playwright.sync_api import expect, sync_playwright

app = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
origin, provider = 'https://artist.example.invalid', 'https://vp3.me'
links = dict(site_url=provider+'/music-sites.php?workspace=9', catalog_url=provider+'/music-library.php?workspace=9',
             analytics_url=provider+'/music-workspace.php?workspace=9#musicListening',
             earnings_url=provider+'/music-workspace.php?workspace=9#musicEarnings', ads_url=provider+'/ad-partners.php')
ready = dict(configured=True, state='ready', revision=1, site_id='c6ca7bec-4385-4034-ad72-7c62da91218b',
             installation_id='acb9fad9-ce36-4177-96de-c09588f413ba', origin=origin, environment='production',
             provider_url=provider+'/api/music-provider-v1.php', credential_saved=True, selection_revision=5,
             verification_url=origin+'/api/vp3-music-site.php', last_checked_at='2026-10-10T12:00:00Z')
off = dict(configured=False, revision=0, state='disconnected', credential_saved=False)


def check_proof(site, base):
    client = app['Client'](base)
    endpoint = 'api/vp3-music-pair.php'
    def request(status, expected=None, path=endpoint, method='GET'):
        code, headers, data = client.get(path, method=method)
        assert code == status and json.loads(data) == (expected or {'ok': False})
        assert headers.get_content_type() == 'application/json' and 'no-store' in headers['Cache-Control']
        assert int(headers['Content-Length']) == len(data)
    request(404)
    path = site / 'storage/vp3-music/state.json'
    path.parent.mkdir(exist_ok=True)
    assert not path.exists()
    proof = dict(ok=True, protocol='vp3_music_pair_v1', origin=origin, request_hash='a'*64,
                 credential_hash='b'*64, provider_url=provider+'/api/music-provider-v1.php', expires_at=int(time.time())+500)
    state = dict(schema='stoneward_vp3_music_v1', revision=0, imports=[], receipts=[], pending=None,
                 pairing=dict(revision=0, proof=proof, credential_payload='PRIVATE-DETAIL'))
    try:
        path.write_text(json.dumps(state))
        request(200, proof)
        request(405, path=endpoint+'?extra=1')
        request(405, method='POST')
        for change in (dict(pending={'import': True}), dict(revision=1)):
            path.write_text(json.dumps({**state, **change}))
            request(404)
        proof['expires_at'] = 1
        path.write_text(json.dumps(state))
        request(404)
    finally:
        path.unlink(missing_ok=True)
    print('PASS pending verification, expiry, revision, method, privacy and HTTP length')


def check(browser, base, width):
    mobile = width < 600
    page = browser.new_page(viewport=dict(width=width, height=844), is_mobile=mobile, has_touch=mobile, service_workers='block')
    page.set_default_timeout(12000)
    errors, actions = [], []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.context.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda r: r.fulfill(json=dict(ok=True, models=[])))
    connection, approved, enabled, pairing, approval = off, False, False, '', ''
    pending = pending_pair = None
    proof_failure = None
    denied_poll = False
    managed = reject_downgrade = False
    security, ttl_days = 'standard', 90
    # Intercept first navigation of a new tab in the context, including on WebKit.
    page.context.route('https://vp3.me/music-site-connect.php*', lambda r: r.fulfill(
        content_type='text/html', body='<title>VP3</title><h1>VP3 approval</h1>'))


    def endpoint(route):
        nonlocal connection, pairing, approval
        request = route.request
        if request.method == 'GET':
            return route.fulfill(json=dict(ok=True, connection=connection, catalog_hash='a'*64, pending=pending, last_import=None,
                                           managed_available=managed, pending_pair=pending_pair))
        assert request.method == 'POST' and request.headers.get('x-csrf-token')
        data = request.post_data_json
        action = data['action']
        actions.append(action)
        allowed = dict(action=action, expected_revision=connection['revision'])
        if action == 'pair_start':
            assert data == dict(allowed, security=security, ttl_days=ttl_days), data
            if actions.count(action) == 1:
                return route.fulfill(status=409, json=dict(ok=False, code='provider_unconfigured',
                    message='VP3 could not identify its HTTPS address. Install the VP3 Connect Cloud update.'))
            nonce = format(actions.count(action), '064x')
            pairing = ('ab%02d' % actions.count(action))*16
            approval = provider+'/music-site-connect.php?site='+urlsplit(origin).hostname+'&request='+nonce
            if not reject_downgrade:
                approval += '&v=2'
            extra = dict(dns_name='_vp3-connect.'+urlsplit(origin).hostname, dns_value='vp3-connect='+'d'*64) if security == 'dns' else {}
            return route.fulfill(json=dict(ok=True, approval_url=approval, pair_id=pairing, code=pairing[:8].upper(),
                                           expires_at=int(time.time())+600, origin=origin, security=security, ttl_days=ttl_days, **extra))
        if action in ('pair_poll', 'pair_cancel'):
            assert pairing and data == dict(allowed, pair_id=pairing)
            if action == 'pair_poll':
                if denied_poll:
                    return route.fulfill(status=403,content_type='text/html',body='PRIVATE-DETAIL')
                if proof_failure is not None:
                    return route.fulfill(json=dict(ok=True, waiting=True, phase='proof_failed',
                                                   proof_reason=proof_failure, message='PRIVATE-DETAIL'))
                if not approved:
                    return route.fulfill(json=dict(ok=True, waiting=True))
                connection = dict(ready, security=security, ttl_days=ttl_days, renewal_pending=False)
            pairing = ''
            return route.fulfill(json=dict(ok=True, waiting=False, connection=connection))
        assert connection['configured']
        if action == 'connect_health':
            return route.fulfill(json=dict(ok=True, compatible=True, schema=True, tools=True, catalog=True,
                                           events=[], access='verified', duration_ms=45, listener_setup='configured',
                                           outbound_available=True, security=connection.get('security'), ttl_days=connection.get('ttl_days'),
                                           renewal_pending=connection.get('renewal_pending'), expires_ms=int(time.time()+500)*1000))
        if action == 'disconnect':
            assert UUID(data['request_id']) and data == dict(allowed, request_id=data['request_id'])
            connection = dict(off, revision=2)
            return route.fulfill(json=dict(ok=True, connection=connection, remote_revoked=False))
        assert data == allowed and action in ('dashboard', 'publish_catalog')
        if action == 'publish_catalog':
            assert enabled
            return route.fulfill(json=dict(ok=True, enabled=True, workspace_id=9, tracks=[], **links))
        stats = dict(published=24, selected=8, linked=6, starts=872, played_ms=1890000, last_playback_ms=1798216175000)
        label = 'Studio Sessions' if enabled else 'Studio <img src=x>'
        return route.fulfill(json=dict(ok=True, connection=connection, workspace_id=9, label=label,
                                       expires_ms=int(time.time()+864000)*1000, enabled=enabled, stats=stats, **links))

    def layout(name, subject):
        assert subject.evaluate("""node => document.documentElement.scrollWidth <= innerWidth + 1 &&
           [...node.querySelectorAll('button,a')].filter(el => el.offsetWidth).every(el =>
                el.getBoundingClientRect().left >= -1 && el.getBoundingClientRect().right <= innerWidth+1)"""), name
        if os.getenv('SF_VP3_CAPTURE'):
            page.screenshot(path=os.environ['SF_VP3_CAPTURE']+'-'+str(width)+'-'+name+'.png')

    page.route('**/admin/api/vp3-music.php*', endpoint)
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    login = page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token':csrf},
                              data=dict(action='login', email='artist@example.invalid', password='fixture-only-password'))
    assert login.ok
    page.goto(base+'/admin/?view=settings')
    tab, panel = page.locator('[data-settings-tab="vp3"]'), page.locator('#settings-panel-vp3')
    tab.click()
    expect(tab).to_have_attribute('aria-selected', 'true')
    sign_in = panel.get_by_role('button', name=re.compile('Log in with VP3', re.I))
    expect(sign_in).to_be_enabled()
    expect(panel.locator('input[type="password"]')).to_have_count(0)
    mode = panel.get_by_role('combobox',name='Security', exact=True)
    ttl = panel.get_by_role('combobox',name='Access period', exact=True)
    expect(mode).to_have_value('standard')
    expect(ttl).to_have_value('90')
    expect(ttl).to_be_disabled()
    expect(mode.locator('option[value=managed]')).to_have_count(0)
    expect(panel).to_contain_text('Publishing needs separate approval')
    layout('login', panel)
    dialog = page.get_by_role('dialog')
    sign_in.click()
    expect(dialog).to_contain_text('VP3 could not identify its HTTPS address')
    expect(dialog.locator('a')).to_have_count(0)
    expect(dialog).not_to_contain_text('choose the workspace')
    layout('failure', dialog)
    # Simulate the browser denying popup permission. The safe same-request link remains usable.
    page.evaluate("window.originalOpen = window.open; window.open = () => null")
    dialog.get_by_role('button',name='Try again').click()
    expect(dialog).to_contain_text('Open VP3')
    expect(dialog).to_contain_text(pairing[:8].upper())
    expect(dialog.locator('a')).to_have_attribute('href', approval)
    expect(dialog.locator('a')).to_have_attribute('rel', re.compile('noopener'))
    layout('blocked',dialog)
    denied_poll = True
    before = actions.count('pair_poll')
    dialog.get_by_role('button',name='Check now').click()
    expect(dialog).to_contain_text('HTTP 403')
    expect(dialog).to_contain_text('Automatic checks paused')
    expect(dialog).not_to_contain_text('PRIVATE-DETAIL')
    page.evaluate("window.dispatchEvent(new Event('focus')); document.dispatchEvent(new Event('visibilitychange'))")
    page.wait_for_timeout(4200)
    assert actions.count('pair_poll') == before+1
    denied_poll = False
    dialog.get_by_role('button',name='Check now').click()
    expect(dialog).to_contain_text('Waiting for approval')
    print('PASS',width,'pairing denial stops timer and tab-focus checks until manual resume')
    page.evaluate("window.open = window.originalOpen")
    with page.expect_response(lambda response: response.url.endswith('/vp3-music.php') and
                              response.request.post_data_json.get('action') == 'pair_cancel'):
        dialog.get_by_role('button', name=re.compile('^Cancel', re.I)).click()
    expect(sign_in).to_be_enabled()
    assert 'pair_cancel' in actions and 'dashboard' not in actions

    # A v1 launch or a mismatched method cannot silently replace outbound pairing.
    reject_downgrade = True
    with page.expect_response(lambda r: r.url.endswith('/vp3-music.php') and
                              r.request.post_data_json.get('action') == 'pair_cancel'):
        sign_in.click()
    expect(dialog).to_contain_text('unexpected sign-in address')
    expect(dialog.locator('a')).to_have_count(0)
    dialog.get_by_role('button',name='Cancel').click()
    reject_downgrade = False

    # The domain owner can read the TXT value before launching approval.
    security, ttl_days = 'dns', 30
    mode.select_option(security)
    ttl.select_option(str(ttl_days))
    count = len(page.context.pages)
    sign_in.click()
    expect(dialog).to_contain_text('Verify your domain')
    expect(dialog.locator('.vpc-dns code')).to_have_text(['_vp3-connect.'+urlsplit(origin).hostname,'vp3-connect='+'d'*64])
    expect(dialog).to_contain_text('Enhanced · DNS · 30 days')
    assert len(page.context.pages) == count
    layout('dns', dialog)
    with page.expect_response(lambda r: r.url.endswith('/vp3-music.php') and
                              r.request.post_data_json.get('action') == 'pair_cancel'):
        dialog.get_by_role('button',name='Cancel').click()
    security, ttl_days = 'https', 60
    mode.select_option(security)
    ttl.select_option(str(ttl_days))
    # A failed proof must invalidate the pending credential without hiding the provider's explanation.
    previous = None
    for reason, expected, launch in [('redirect', 'verification address redirected', sign_in),
                                     ('PRIVATE-DETAIL', 'Check the public HTTPS address', dialog.get_by_role('button', name='Try again'))]:
        proof_failure = reason
        cancels = actions.count('pair_cancel')
        with page.context.expect_page() as opened:
            launch.click()
        popup = opened.value
        expect(popup.get_by_role('heading')).to_have_text('VP3 approval')
        if previous:
            assert previous != popup and popup.url == approval+'&popup=1'
            # Browsers can refuse a cross-origin close after the opener was detached.
            if not previous.is_closed():
                previous.close()
        with page.expect_response(lambda r: r.url.endswith('/vp3-music.php') and
                                  r.request.post_data_json.get('action') == 'pair_cancel'):
            dialog.get_by_role('button', name='Check now').click()
        expect(dialog).to_contain_text(expected)
        expect(dialog).to_contain_text('Review the VP3 window and close it')
        expect(dialog).not_to_contain_text('PRIVATE-DETAIL')
        expect(dialog.locator('a, .vpc-code strong')).to_have_count(0)
        assert not popup.is_closed() and not connection['configured']
        assert actions.count('pair_cancel') == cancels+1 and 'dashboard' not in actions
        layout('proof-failure', dialog)
        previous = popup
    proof_failure = None
    dialog.get_by_role('button', name='Cancel').click()
    if not popup.is_closed():
        popup.close()
    expect(sign_in).to_be_enabled()
    assert actions.count('pair_cancel') == cancels+1
    print('PASS', width, 'proof failure details, privacy, cancellation and popup lifetime')

    security, ttl_days = 'standard', 90
    mode.select_option(security)
    expect(ttl).to_have_value('90')
    expect(ttl).to_be_disabled()
    with page.context.expect_page() as opened:
        sign_in.click()
    popup = opened.value
    expect(popup.get_by_role('heading')).to_have_text('VP3 approval')
    assert popup.url == approval+'&popup=1', 'Only the official VP3 approval URL should auto-open'
    assert popup.evaluate("window.opener === null")
    expect(dialog).to_contain_text('VP3 opened in a separate window')
    expect(dialog).to_contain_text(pairing[:8].upper())
    layout('pair',dialog)
    expect(dialog).to_contain_text('Waiting for approval', timeout=7000)
    assert actions[-1] == 'pair_poll' and not connection['configured']
    approved = True
    popup.close()
    expect(dialog).to_have_count(0, timeout=9000)
    expect(panel).to_contain_text('872')
    expect(panel).to_contain_text('Studio <img src=x>')
    expect(panel.locator('img[src="x"]')).to_have_count(0)
    publish = panel.get_by_role('button', name=re.compile('Publish songs', re.I))
    expect(publish).to_be_disabled()
    enabled = True
    panel.get_by_role('button', name='Refresh').click()
    expect(publish).to_be_enabled()
    expect(panel.locator('.vpc-metrics strong')).to_have_text(['6','24','872','31'])
    expect(panel.locator('.vc-switch button')).to_have_text(['Song status','Listening'])
    expect(panel.locator('[data-vp3-campaigns]')).to_have_count(0)
    expect(panel).to_contain_text('Domain unverified')
    expect(panel).to_contain_text('Stoneward renews access')
    layout('standard', panel)
    # A blocked popup can use a normal navigation. Back must restore Settings even if
    # it originally opened from another admin view. No provider redirect is needed.
    approved = False
    page.evaluate("history.replaceState(null,'',location.pathname); window.open = () => null")
    panel.get_by_role('button', name='Reconnect').click()
    expect(dialog).to_contain_text('come back to Settings')
    pending_pair = dict(origin=origin, pair_id=pairing, code=pairing[:8].upper(), security=security, ttl_days=ttl_days, expires_at=int(time.time())+450)
    dialog.get_by_role('button', name='Use this tab').click()
    expect(page.get_by_role('heading')).to_have_text('VP3 approval')
    assert page.url == approval
    page.go_back()
    expect(panel).to_contain_text('Approve in the VP3 window')
    expect(panel.locator('a')).to_have_count(0)
    assert page.url == base+'/admin/?view=settings'
    pending_pair = None
    approved = True
    panel.get_by_role('button',name='Check approval').click()
    expect(mode).to_have_value('standard')
    security, ttl_days = 'https', 60
    managed = True
    connection = dict(connection, security=security, ttl_days=ttl_days)
    panel.get_by_role('button', name='Refresh').click()
    expect(mode).to_have_value('https')
    expect(mode.locator('option[value=standard]')).to_have_count(0)
    expect(mode.locator('option[value=managed]')).to_have_count(1)
    expect(ttl).to_have_value('60')
    expect(panel).to_contain_text('Domain verified')
    expect(panel.locator('.vc-switch button')).to_have_text(['Song status','Listening','Artist details','Editions'])
    connection = dict(connection, renewal_pending=True)
    panel.get_by_role('button', name='Refresh').click()
    expect(panel).to_contain_text('Renewal pending')
    print('PASS', width, 'Standard and Enhanced, DNS, old provider refusal, pending approval recovery and renewal state')
    expect(panel.locator('[data-vp3-health]')).to_be_visible()
    panel.locator('[data-vp3-health]').click()
    expect(dialog).to_contain_text('Files and address ready')
    expect(dialog).to_contain_text('Outbound setup')
    expect(dialog).to_contain_text('Enhanced · HTTPS')
    expect(dialog).to_contain_text('60 days')
    expect(dialog).to_contain_text('Pending')
    expect(dialog).to_contain_text('Each listener grants access separately')
    layout('health', dialog)
    dialog.get_by_role('button',name='Close').click()
    expect(panel.locator('[data-vp3-campaigns]')).to_be_visible()
    expect(panel.locator('a[href="../vp3-edition.html"]')).to_have_count(1)
    assert set(panel.locator('a:not([href="../vp3-edition.html"])').evaluate_all('links => links.map(el => el.href)')) == set(links.values())
    tab.evaluate("el => el.scrollIntoView({block:'start'})")
    layout('connected', panel)

    connection = ready
    panel.get_by_role('button', name='Refresh').click()
    expect(panel).to_contain_text('Legacy connection')
    expect(mode.locator('option[value=standard]')).to_have_count(0)
    publish.click()
    expect(page.locator('#vp3PublishMode')).to_have_attribute('aria-pressed','true')
    expect(page.locator('#vp3PublishPane')).to_contain_text('No eligible songs')
    page.evaluate('() => window.SFVP3Connect.open()')
    panel.get_by_role('button', name=re.compile('Import songs', re.I)).click()
    expect(page.locator('#vp3ImportMode')).to_have_attribute('aria-pressed','true')
    expect(page.locator('#vp3Check')).to_be_enabled()
    pending = dict(request_id='7351bdec-30da-4196-a912-671e0c78e016', state='selected', can_resume=True)
    requests = list(actions)
    page.evaluate('() => window.SFVP3Connect.open()')
    review = panel.get_by_role('button', name='Review saved import')
    expect(review).to_be_enabled()
    expect(panel.locator('[data-vpc="login"], [data-vpc="disconnect"]')).to_have_count(0)
    layout('pending', panel)
    review.click()
    expect(page.locator('#vp3Resume')).to_be_enabled()
    expect(page.locator('#vp3Discard')).to_be_enabled()
    expect(page.locator('#vp3Disconnect')).to_be_disabled()
    assert actions == requests, 'Recovering an import should work even if the provider is offline'
    pending = None
    page.evaluate('() => window.SFVP3Connect.open()')
    disconnect = panel.get_by_role('button', name=re.compile('Disconnect', re.I))
    page.once('dialog', lambda d: d.dismiss())
    disconnect.click()
    assert 'disconnect' not in actions
    page.once('dialog', lambda d: d.accept())
    disconnect.click()
    expect(sign_in).to_be_enabled()
    expect(panel).to_contain_text('Disconnected locally')
    pending = dict(request_id='7351bdec-30da-4196-a912-671e0c78e017', state='selected', can_resume=False)
    page.evaluate('() => window.SFVP3MusicAdmin.openPublish()')
    expect(page.locator('#vp3Discard')).to_be_enabled()
    expect(page.locator('#vp3Resume, #vp3ConnectForm')).to_have_count(0)
    pending = None
    page.evaluate('() => window.SFVP3Connect.open()')
    expect(sign_in).to_be_enabled()
    page.evaluate('() => window.SFVP3MusicAdmin.openPublish()')
    page.locator('#vp3Settings').click()
    expect(sign_in).to_be_enabled()
    assert not errors and actions.count('disconnect') == 1 and connection['revision'] == 2, (errors, actions)
    page.close()
    print('PASS', width, 'Settings VP3 Connect, failure retry, blocked window, cancel, direct login, automatic approval polling, dashboard, publishing, import, disconnect')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp, sync_playwright() as pw:
        site = Path(temp)
        app['seed'](site)
        with app['server'](site) as address:
            check_proof(site, address)
            for engine, viewport in [('chromium',1440), ('webkit',375)]:
                instance = app['launch'](pw,engine)
                try:
                    check(instance,address,viewport)
                finally:
                    instance.close()
