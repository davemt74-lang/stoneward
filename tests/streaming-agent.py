"""Verify the monthly package editor, server authorization and streaming/Agent round trip."""
import json
import os
from pathlib import Path
import runpy
import shutil
import sqlite3
import tempfile

from playwright.sync_api import expect, sync_playwright
from streaming_phase_three import login

f = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed, cli, server, launch, check = (f[k] for k in ('seed','cli','server','launch','check'))


def save(page):
    with page.expect_response(lambda r: '/admin/api/packages.php' in r.url and r.request.method=='POST') as result:
        page.click('#packageForm button[type=submit]')
    plan = result.value.json()['package']
    page.wait_for_selector('#newPackage')
    return int(plan['id']), json.loads(plan['membership_benefits_json'])


def exercise(page, admin, site, base, engine):
    def sql(query, *params):
        with sqlite3.connect(site/'fixture.sqlite', timeout=10) as db:
            return db.execute(query, params).fetchall()

    def chat():
        # An empty prompt gets past the entitlement check but cannot call a model.
        csrf = page.request.get(base+'/api/auth.php').json()['csrf']
        return page.request.post(base+'/api/agent-chat.php', data={}, headers={'X-CSRF-Token':csrf})

    def access():
        return page.request.get(base+'/api/streaming-library.php').json()['agentAccess']

    def dashboard(p):
        p.wait_for_url('**/?view=agent')
        p.wait_for_function('window.SFPublicAgentCanvas?.active?.()')
        p.wait_for_selector('#sfSiteBoot', state='hidden')
        expect(p.locator('#homeLink')).to_be_visible()
        assert p.locator('#homeLink').bounding_box()['height']>=44
        if not p.locator('#chatForm').is_visible():
            p.click('#chatFooterRestore')
        expect(p.locator('#chatForm')).to_be_visible()

    def shot(p, name):
        if os.getenv('SF_AGENT_SHOTS'):
            p.screenshot(path=str(Path(os.environ['SF_AGENT_SHOTS']) / (engine+'-'+name+'.png')))

    def home(p):
        p.click('#homeLink')
        p.wait_for_selector('#hero')
        expect(p.locator('#play')).to_be_visible()
        expect(p.locator('#agentOrb')).to_have_count(0)

    print('Testing', engine, flush=True)
    page.goto(base+'/?view=agent')
    page.wait_for_selector('#hero')
    expect(page.locator('.agent-link')).to_have_count(0)
    check('view=home' in page.url, 'guest stays on the free music page')
    login(page, base, 'listener')
    page.goto(base)
    page.wait_for_selector('#hero')
    expect(page.locator('.agent-link')).to_have_count(0)
    check(not access() and not sql('SELECT id FROM user_subscriptions WHERE user_id=2'), 'no enrollment from viewing the library')
    for view in ['agent', 'agent-chat', 'agent-brain']:
        response = page.request.get(base+'/?view='+view, max_redirects=0)
        assert response.status==303 and response.headers['location'].endswith('?view=plans')
    check(chat().status==403 and page.request.get(base+'/api/agent-brain.php').status==403, 'direct Agent pages, chat and brain denied without a plan')
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    for api in ('agent-voice','speech-engine','agent-song-transcribe','agent-song-analyze','agent-scene','agent-canvas-image-analysis'):
        denied = page.request.post(base+'/api/'+api+'.php', data={'action':'start'}, headers={'X-CSRF-Token':csrf})
        assert denied.status==403 and denied.json()['error']=='agent_access_required',api
    check(True, 'no access to voice, analysis or scene generation through direct requests')
    page.goto(base+'/?view=about')
    page.wait_for_selector('#sfSiteBoot', state='hidden')
    check(not page.evaluate('window.SFPublicAgentCanvas.active()') and not page.locator('#chatForm').is_visible(),
          'public pages do not mount the Agent behind the page')

    login(admin, base, 'artist')
    admin.goto(base)
    admin.click('#rail .agent-link')
    dashboard(admin)
    shot(admin, 'dashboard')
    admin.reload()
    dashboard(admin)
    home(admin)
    check(not sql('SELECT id FROM user_subscriptions WHERE user_id=1'), 'admin opens and reloads Agent without a plan and returns by logo')

    admin.goto(base+'/admin/?view=packages')
    admin.click('#newPackage')
    box = admin.locator('#packageForm [name=agent_access]')
    expect(box).not_to_be_checked()
    for name, value in [('name','Studio'),('slug','studio'),('price','5'),('trial_tokens','50')]:
        admin.fill('#packageForm [name='+name+']', value)
    expect(box).to_be_checked()
    admin.fill('[name=trial_tokens]', '0')
    expect(box).not_to_be_checked()
    admin.fill('[name=monthly_tokens]', '100')
    expect(box).to_be_checked()
    shot(admin, 'editor')
    pid, settings = save(admin)
    check('agent_access' not in settings, 'untouched choices follow trial or monthly tokens, including older packages')
    cli(site, f'sf_activate_package(2,{pid});')
    balance = sql('SELECT balance FROM user_token_balances WHERE user_id=2')
    assert access() and balance==[(100,)]
    page.goto(base+'/?view=plans')
    expect(page.get_by_text('Agent access', exact=True).first).to_be_visible()
    page.goto(base)
    page.wait_for_selector('#rail .agent-link')
    shot(page, 'sidebar')
    check(chat().status==422, 'entitled listener reaches chat validation with no provider request')
    page.set_viewport_size({'width':390,'height':844})
    page.tap('.mast [data-action=menu]')
    shot(page, 'drawer')
    page.tap('#sheet .agent-link')
    dashboard(page)
    shot(page, 'mobile')
    home(page)
    check(sql('SELECT balance FROM user_token_balances WHERE user_id=2')==balance, 'mobile drawer opens the dashboard and logo returns without charging tokens')

    card = admin.locator('[data-package-id="'+str(pid)+'"]')
    expect(card).to_contain_text('Agent access on')
    card.click()
    box.uncheck()
    admin.fill('[name=monthly_tokens]', '120')
    expect(box).not_to_be_checked()
    assert save(admin)[1]['agent_access'] is False
    admin.reload()
    expect(card).to_contain_text('Agent access off')
    card.click()
    expect(box).not_to_be_checked()
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('.agent-link')).to_have_count(0)
    check(not access() and chat().json()['error']=='agent_access_required', 'explicit off persists and overrides token balance on both UI and server')
    admin.click('[data-agent-default]')
    expect(box).to_be_checked()
    admin.fill('[name=monthly_tokens]', '0')
    expect(box).not_to_be_checked()
    box.check()
    assert save(admin)[1]['agent_access'] is True
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('#rail .agent-link')).to_have_count(1)
    check(access(), 'explicit on works for a package with no token allowance')
    page.goto(base+'/?view=agent')
    dashboard(page)
    sql("UPDATE user_subscriptions SET current_period_end='2000-01-01' WHERE user_id=2")
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    page.wait_for_selector('#hero')
    check(not access() and chat().status==403, 'expired paid access returns a foregrounded dashboard to music')
    for state, date, allowed in [('trialing','2099-01-01',True),('trialing','2000-01-01',False),
                                 ('past_due','2099-01-01',True),('past_due','2000-01-01',False),
                                 ('canceled','2099-01-01',False),('pending','2099-01-01',False),('active','2099-01-01',True)]:
        sql('UPDATE user_subscriptions SET status=?,trial_ends_at=?,grace_ends_at=?,current_period_end=? WHERE user_id=2',state,date,date,date)
        assert access()==allowed,(state,date)
    sql('UPDATE subscription_packages SET is_active=0 WHERE id=?',pid)
    check(not access(), 'billing dates, trials, grace, cancellations, pending and disabled plans enforced')
    cli(site, "sf_meta_set('site.homepage_template','agent_canvas');")
    page.goto(base)
    page.wait_for_function('window.SFPublicAgentCanvas?.active?.()')
    check(chat().status==422, 'original Agent Canvas template retains its existing access model')


with sync_playwright() as pw:
    for engine in (['chromium','webkit'] if os.getenv('SF_WEBKIT')=='1' else ['chromium']):
        with tempfile.TemporaryDirectory(prefix='stone-agent-') as temp:
            site = Path(temp)
            seed(site)
            if os.getenv('SF_TEST_WORDMARK'):
                shutil.copy(os.environ['SF_TEST_WORDMARK'], site/'assets/images/wordmark.png')
                cli(site, "sf_meta_set('site.media_logo','assets/images/wordmark.png');")
            with server(site) as base:
                browser = launch(pw,engine)
                try:
                    pages = [browser.new_page(service_workers='block',has_touch=True,viewport={'width':1440,'height':940}) for _ in range(2)]
                    errors = []
                    for p in pages:
                        p.set_default_timeout(15000)
                        p.on('pageerror', lambda err: errors.append(str(err)))
                    exercise(*pages,site,base,engine)
                    check(not errors, 'no uncaught page errors '+str(errors[:3]))
                except Exception:
                    print('Page errors', errors[:5], flush=True)
                    print([line for line in (site/'php.log').read_text().splitlines() if '[500]' in line or 'Fatal error' in line][-5:])
                    raise
                finally:
                    browser.close()
