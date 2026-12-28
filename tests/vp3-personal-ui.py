"""Exercise the real account and VP3 Connections page with a disposable installation."""
import hashlib
import os
import re
import runpy
import shutil
import sqlite3
import tempfile
import time
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

app = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))


def check(browser, base, site, width):
    mobile = width < 600
    ctx = browser.new_context(viewport=dict(width=width, height=820), is_mobile=mobile,
                              has_touch=mobile, service_workers='block')
    ctx.set_default_timeout(8000)
    errors, requests = [], []
    ctx.on('request', lambda r: requests.append(r.url))
    ctx.on('page', lambda p: p.on('pageerror', lambda e: errors.append(str(e))))
    ctx.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base + '/') else r.abort())
    app['cli'](site, "sf_ai_meta_set('site.base_url','');sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    guest = ctx.new_page()
    guest.goto(base + '/vp3-connections.php')
    expect(guest.locator('#guest')).to_be_visible()
    expect(guest.locator('#guest a')).to_have_attribute('href', '/?view=login')
    with ctx.expect_page() as signin:
        guest.locator('#guest a').click()
    expect(signin.value.locator('input[type=password]:visible')).to_be_visible()
    signin.value.close()
    guest.close()
    player = ctx.new_page()
    player.goto(base)
    player.click('#profile')
    player.fill('#auth [name=email]', 'listener@example.invalid')
    player.fill('#auth [name=password]', 'fixture-only-password')
    player.click('#auth [type=submit]')
    expect(player.locator('#auth')).to_have_count(0)
    player.click('#profile')
    link = player.get_by_role('link', name='VP3 Connections')
    expect(link).to_have_attribute('href', 'vp3-connections.php')
    app['cli'](site, "sf_ai_meta_set('site.base_url','https://artist.example');")
    with ctx.expect_page() as popup:
        link.click()
    page = popup.value
    page.bring_to_front()
    expect(page.locator('#privacy')).to_be_visible()
    expect(page.locator('#issue')).not_to_be_visible()
    # The simulated HTTPS canonical address would send the classic account
    # page's relative resources off the disposable loopback installation.
    def local_resources(route):
        response = route.fetch()
        route.fulfill(response=response, body=response.text().replace(
            '<base href="https://artist.example/">', '<base href="/">'))
    ctx.route(base + '/?view=account-privacy', local_resources)
    with ctx.expect_page() as settings:
        page.locator('#privacy a').click()
    privacy = settings.value
    expect(privacy.locator('[name=listening_history_enabled]')).to_be_checked(timeout=18000)
    privacy.locator('[name=personalization_enabled]').check()
    privacy.locator('#privacyProfileForm [type=submit]').click()
    expect(privacy.locator('#privacyProfileStatus')).to_have_text('Saved.')
    privacy.close()
    page.bring_to_front()
    response = page.goto(base + '/vp3-connections.php')
    assert 'no-store' in response.headers['cache-control'] and response.headers['referrer-policy'] == 'no-referrer'
    assert "frame-ancestors 'none'" in response.headers['content-security-policy']
    expect(page.locator('.identity strong')).to_have_text('Listener')
    ctx.add_init_script("Object.defineProperty(navigator,'clipboard',{value:{writeText:async value=>{window.testCopy=value}}});")

    def issue():
        expect(page.locator('#issue')).to_be_disabled()
        page.check('#consent')
        page.click('#issue')
        expect(page.locator('#timer')).to_contain_text('Expires in')
        assert page.evaluate('document.documentElement.scrollWidth <= window.innerWidth')
        code = page.locator('#code').inner_text()
        assert re.fullmatch(r'swlink_[a-zA-Z0-9_-]{43}', code)
        return code

    # Reload must never repeat a POST, show the same code or silently replace it.
    pending = issue()
    assert page.reload().request.method == 'GET'
    expect(page.locator('#code')).to_have_count(0)
    expect(page.locator('#pending')).to_be_visible()
    with sqlite3.connect(site/'fixture.sqlite') as db:
        assert db.execute("SELECT fingerprint FROM vp3_listener_grants WHERE kind='code'").fetchone()[0] == hashlib.sha256(pending.encode()).hexdigest()
    page.click('button[value=cancel]')
    code = issue()
    page.click('#copy')
    expect(page.locator('#copy')).to_have_text('Copied')
    assert page.evaluate('window.testCopy') == code
    exchange = app['Client'](base).json('api/stoneward-vp3.php', {'action':'exchange', 'code':code})
    assert exchange['scopes'] == ['listening.history.read']
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('#access')).to_be_visible()
    expect(page.locator('#code')).to_have_count(0)
    page.once('dialog', lambda dialog: dialog.dismiss())
    page.click('#revoke')
    expect(page.locator('#access')).to_be_visible()
    page.once('dialog', lambda dialog: dialog.accept())
    page.click('#revoke')
    expect(page.locator('#access')).to_have_count(0)
    issue()
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("UPDATE vp3_listener_grants SET issued_at=? WHERE user_id=2 AND kind='code'", (int(time.time()) - 605,))
    page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
    expect(page.locator('#code')).to_have_count(0)
    expect(page.locator('#issue')).to_be_disabled()
    # WebKit also reports local object URLs when the player reads media.
    assert all('swlink_' not in url and url.startswith((base + '/', 'blob:' + base + '/'))
               for url in requests)
    assert not errors, errors
    ctx.close()
    print('PASS', width, 'account link, login, privacy, consent, copy, pending, activation, revoke, expiry')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp, sync_playwright() as pw:
        site = Path(temp)
        app['seed'](site)
        shutil.copy2(app['ROOT']/'vp3-connections.php', site)
        os.environ.setdefault('CHROMIUM_EXECUTABLE', shutil.which('chromium') or '')
        # The local PHP fixture receives the same server parameters as a TLS host.
        for endpoint in ('stoneward-vp3-settings.php', 'stoneward-vp3.php'):
            path = site/'api'/endpoint
            path.write_text(path.read_text().replace('declare(strict_types=1);',
                "declare(strict_types=1); $_SERVER['HTTPS']='on'; $_SERVER['HTTP_HOST']='artist.example';", 1))
        with app['server'](site) as address:
            for engine in ['chromium'] + (['webkit'] if os.getenv('SF_WEBKIT') == '1' else []):
                browser = app['launch'](pw, engine)
                try:
                    for width in [1440, 375]:
                        check(browser, address, site, width)
                finally:
                    browser.close()
