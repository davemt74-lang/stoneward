"""Verify streaming authentication against disposable, same-origin PHP sessions.

Browser requests can receive HTML instead of JSON as they did on the affected
site. Only in-memory fixture accounts and the local PHP server are used.
"""
import re
import runpy
import tempfile
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

app = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
password = 'fixture-only-password'


def other_tab(page, base, action):
    """Use the same browser cookie jar without going through the player UI."""
    endpoint = base+'/api/auth.php'
    current = page.request.get(endpoint).json()
    body = {'action': action}
    if action=='login':
        body.update(email='listener@example.invalid',password=password)
    response = page.request.post(endpoint,headers={'X-CSRF-Token':current['csrf']},data=body)
    assert response.ok and response.json()['authenticated']==(action=='login')


def check(browser, base, width, case):
    page = browser.new_page(viewport=dict(width=width,height=844),is_mobile=width<600,
                            has_touch=width<600,service_workers='block')
    page.set_default_timeout(4500)
    errors, calls, diagnostic = [], [], []
    page.on('console',lambda msg:diagnostic.append(msg.text) if msg.text.startswith('Stoneward · ') else None)
    expired = case in ('expired-token','other-account')
    deny_get, deny_post = not expired, case=='html-post'
    page.on('pageerror',lambda err:errors.append(str(err)))

    def intercept(route):
        request = route.request
        if not request.url.startswith(base+'/'):
            return route.abort()
        if urlsplit(request.url).path=='/api/auth.php':
            method = request.method
            calls.append(method)
            if (method=='GET' and deny_get) or (method=='POST' and deny_post):
                return route.fulfill(status=403,content_type='text/html',headers={'cf-ray':'abcdef1234567890-LAX'},
                    body='<h1>Forbidden</h1><script>window.renderedChallenge=true</script>private-response-body')
        return route.continue_()

    def settled():
        # A second simultaneous request or a synchronous retry is observable here.
        page.evaluate('() => new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done(true))))')

    def restore():
        with page.expect_response(lambda r:urlsplit(r.url).path=='/api/auth.php' and r.request.method=='GET') as reply:
            page.evaluate("""() => {
                document.dispatchEvent(new Event('visibilitychange'));
                window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}));
            }""")
        assert reply.value.status==(403 if deny_get else 200)
        reply.value.body()
        settled()

    def sign_in(value):
        form.locator('[name=password]').fill(value)
        form.locator('[type=submit]').click()
        page.wait_for_function("!document.querySelector('#auth [type=submit]')?.disabled")
        settled()

    page.route('**/*',intercept)
    profile = page.locator('#profile')
    form = page.locator('#auth')
    history = page.locator('#rail [data-go=history]')
    try:
        if case=='refresh':
            other_tab(page,base,'login')
        assert page.goto(base+'/').ok
        expect(page.locator('#rail [data-go=songs]')).to_have_count(1)
        settled()
        assert not calls,('redundant boot read',calls)
        if case=='refresh':
            expect(profile).to_contain_text('Listener')
            expect(history).to_have_count(1)
            restore()
            assert calls==['GET'],('overlapping viewer refreshes',calls)
            expect(profile).to_contain_text('Listener')
            expect(history).to_have_count(1)
            # Cross-tab logout and login must still invalidate and restore private UI.
            deny_get=False
            other_tab(page,base,'logout')
            restore()
            expect(profile).to_have_attribute('aria-label','Sign in')
            expect(history).to_have_count(0)
            other_tab(page,base,'login')
            restore()
            expect(profile).to_contain_text('Listener')
            expect(history).to_have_count(1)
            assert calls==['GET']*3,calls
        else:
            expect(profile).to_have_attribute('aria-label','Sign in')
            profile.click()
            form.locator('[name=email]').fill('listener@example.invalid')
            if expired:
                # Expire the real PHP session without reloading the open form.
                page.context.clear_cookies()
                with page.expect_response(lambda r:urlsplit(r.url).path=='/api/auth.php' and
                                          r.request.method=='POST') as rejected:
                    sign_in(password)
                assert rejected.value.status==403 and rejected.value.json()['error']=='csrf_failed'
            else:
                sign_in(password if deny_post else 'fixture-wrong')
            alert=form.locator('[role=alert]').text_content()
            assert calls==['POST'],('unexpected retry',calls)
            if deny_post:
                assert '403' in alert and not re.search(
                    r'private-response-body|<script|unexpected token|did not match|fixture-only|example.invalid',
                    alert,re.I),('unsafe or unclear error',alert)
                assert not page.evaluate('!!window.renderedChallenge')
                deny_post=False
            elif expired:
                assert 'expired' in alert.lower(),alert
            else:
                assert 'invalid email or password' in alert.lower(),alert
            expect(form.locator('[name=email]')).to_be_editable()
            expect(form.locator('[name=password]')).to_be_editable()
            expect(form.locator('[type=submit]')).to_be_enabled()
            assert calls==['POST'],('credentials replayed',calls)
            # Only the user's explicit second submit may send another password.
            if case=='other-account':
                other_tab(page,base,'login')
                sign_in(password)
                assert calls==['POST','GET'],('submitted against another session',calls)
                expect(form.locator('[role=alert]')).to_contain_text('another tab')
            else:
                sign_in(password)
                expected=['POST','GET','POST'] if expired else ['POST','POST']
                assert calls==expected,('unexpected auth sequence',calls)
                expect(profile).to_contain_text('Listener')
                expect(history).to_have_count(1)
        if case in ('html-post','refresh'):
            verb='POST' if case=='html-post' else 'GET'
            assert len(diagnostic)==1 and re.fullmatch(
                rf'Stoneward · {verb} /api/auth\.php · HTTP 403 · [0-9T:.Z-]+ · Ray ID abcdef1234567890-LAX',
                diagnostic[0]),diagnostic
        else:
            assert not diagnostic,diagnostic
        assert not errors,errors
        print('PASS',width,case,calls,flush=True)
    finally:
        page.close()


if __name__=='__main__':
    failures=[]
    with tempfile.TemporaryDirectory() as root, sync_playwright() as pw:
        site=Path(root)
        app['seed'](site)
        with app['server'](site) as base:
            for engine,width in [('chromium',1440),('webkit',375)]:
                browser=app['launch'](pw,engine)
                try:
                    for case in ('refresh','wrong-then-correct','html-post','expired-token','other-account'):
                        try:
                            check(browser,base,width,case)
                        except AssertionError as error:
                            failures.append(f'{engine} {case} {error}')
                finally:
                    browser.close()
    assert not failures,'\n'.join(failures)
