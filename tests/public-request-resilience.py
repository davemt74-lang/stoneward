"""Cold-load and denial checks with a disposable PHP site and local-only Chromium."""
from collections import Counter
from datetime import datetime, timezone
from email.utils import format_datetime
from pathlib import Path
import runpy
import shutil
import tempfile
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))


def check(value, message):
    assert value, message
    print('PASS', message, flush=True)


def client(browser, base, role='', deny='', state=None, width=1440):
    context = browser.new_context(service_workers='block', viewport={'width': width, 'height': 900})
    if role:
        auth = base + '/api/auth.php'
        csrf = context.request.get(auth).json()['csrf']
        result = context.request.post(auth, headers={'X-CSRF-Token': csrf}, data={
            'action': 'login', 'email': role + '@example.invalid', 'password': 'fixture-only-password'})
        assert result.ok and result.json()['authenticated']
    page = context.new_page()
    counts = Counter()
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.set_default_timeout(8000)

    def route(request):
        url = request.request.url
        if not url.startswith(base + '/'):
            return request.abort()
        path = urlsplit(url).path
        counts[path] += 1
        if state and 'action=state' in url:
            counts['state'] += 1
            return state(request, counts['state'])
        if deny and path.endswith('/' + deny):
            return request.fulfill(status=403, content_type='text/html', body='<h1>Denied</h1>',
                                   headers={'X-Content-Type-Options': 'nosniff'})
        if 'agent-scene.php?models=1' in url:
            return request.fulfill(json={'ok': True, 'models': [{'provider': 'openai', 'model': 'fixture'}]})
        return request.continue_()

    page.route('**/*', route)
    return page, counts, errors


def load(page, base, view):
    page.goto(base + '/?view=' + view)
    page.wait_for_function("!document.body.classList.contains('sf-site-booting')")


def generated_catalog(browser, base, site):
    # A fresh deploy has no generated catalog. Existing sites keep their own.
    script = site / 'assets/js/catalog.js'
    previous = script.read_bytes() if script.exists() else None
    try:
        for present in (False, True):
            if present:
                script.write_text('window.STONEFELLOW_CATALOG=[];window.fixtureCatalogLoaded=true;')
            else:
                script.unlink(missing_ok=True)
            page, counts, errors = client(browser, base)
            load(page, base, 'about')
            expect(page.locator('#dynamicCanvas')).to_contain_text('About')
            check(not errors and counts['/assets/js/catalog.js'] == int(present)
                  and page.evaluate('window.fixtureCatalogLoaded===true') == present,
                  'Generated catalog requested only when available, present=' + str(present))
            page.context.close()
    finally:
        if previous is None:
            script.unlink(missing_ok=True)
        else:
            script.write_bytes(previous)


def alternate_layout(browser, base):
    for width, denied in [(1440, ''), (375, 'player-playback-lifecycle.js'), (1440, 'turntable-builder.css')]:
        page, counts, errors = client(browser, base, deny=denied, width=width)
        load(page, base, 'about')
        expect(page.locator('#dynamicCanvas')).to_contain_text('About')
        page.wait_for_timeout(1200)
        if denied:
            assert any(path.endswith('/' + denied) for path in counts)
        if denied.endswith('.js'):
            expect(page.locator('#sfFeatureIssue')).to_contain_text('music player')
        assert not page.locator('#stonefellowAssetMismatch').count()
        assert not errors, errors
        check(counts['/'] == counts['/api/site-data.php'] == 1 and not counts['/api/plans.php']
              and not counts['/api/health.php'] and not counts['/assets/js/canvas-scene-tester.js'],
              f"About at {width}px, blocked {denied or 'nothing'}, {sum(counts.values())} requests, one render")
        page.context.close()
    for view in ('store', 'photos', 'canvas-gallery', 'account', 'about'):
        page, counts, errors = client(browser, base, role='listener')
        load(page, base, view)
        for _ in range(2):
            page.locator('#menuButton').click()
            expect(page.locator('#menuCodingModelField')).to_be_hidden()
            page.locator('#menuButton').click()
        assert not errors, errors
        if view != 'account':
            assert not counts['/api/speech-engine.php']
        check(counts['/api/site-data.php'] == counts['/api/auth.php'] == 1 and not counts['/api/agent-scene.php'],
              f'{view} listener makes no model requests after opening the menu twice')
        page.context.close()
    for view, endpoint in [('cart', 'health.php'), ('register', 'plans.php')]:
        page, counts, errors = client(browser, base)
        load(page, base, view)
        check(counts['/api/' + endpoint] == 1 and not errors, f'{view} loads {endpoint} once, on demand')
        page.context.close()
    for deny in ('', 'agent-scene.php'):
        page, counts, errors = client(browser, base, role='artist', deny=deny)
        load(page, base, 'agent')
        page.locator('#menuButton').click()
        check(not counts['/api/agent-scene.php'], 'Eligible account waits for the coding model picker')
        page.locator('#menuCodingModel').click()
        if deny:
            expect(page.locator('#menuCodingModelStatus')).to_contain_text('unavailable')
        else:
            expect(page.locator('#menuCodingModelOptions')).to_contain_text('fixture')
        for _ in range(2):
            page.locator('#menuCodingModel').click()
            page.locator('#menuCodingModel').click()
        assert not errors, errors
        check(counts['/api/agent-scene.php'] == 1, 'Picker retains ' + ('permission denial' if deny else 'valid models'))
        page.context.close()


def jukebox(browser, base):
    url = base + '/jukebox.php?id=' + 'a' * 32
    for filename in ('jukebox.js', 'jukebox-listener.js', 'jukebox-clock.js'):
        page, counts, errors = client(browser, base, deny=filename)
        page.goto(url)
        expect(page.locator('#jukebox-load-error a')).to_be_visible()
        check(not errors and not counts['/api/jukebox.php'], filename + ' missing shows Reconnect without polling')
        page.context.close()

    for mode in ('html', 'json', 'seconds', 'date', 'network'):
        def fault(route, count):
            if mode == 'network':
                return route.abort()
            if mode == 'json':
                return route.fulfill(status=403, json={'ok': False, 'message': 'Denied'})
            if mode == 'html' or count > 1:
                return route.fulfill(status=403, content_type='text/html', body='Denied')
            when = datetime(2026, 1, 1, 0, 2, 1, tzinfo=timezone.utc)
            return route.fulfill(status=429, content_type='text/html', body='Busy',
                                 headers={'Retry-After': '120' if mode == 'seconds' else format_datetime(when, usegmt=True)})

        page, counts, errors = client(browser, base, state=fault)
        page.clock.install(time=datetime(2026, 1, 1, tzinfo=timezone.utc))
        page.clock.pause_at(datetime(2026, 1, 1, 0, 0, 1, tzinfo=timezone.utc))
        page.goto(url)
        page.wait_for_timeout(200)
        assert counts['state'] == 1
        if mode == 'network':
            # A healthy listener normally polls every 1500 ms. Consecutive
            # failures should instead space retries by 3000, then 6000 ms.
            for delta, expected in [(2999, 1), (1, 2), (5999, 2), (1, 3)]:
                page.clock.run_for(delta)
                page.wait_for_timeout(100)
                assert counts['state'] == expected, (mode, counts)
        else:
            page.clock.run_for(119999)
            page.evaluate("document.dispatchEvent(new Event('visibilitychange')); dispatchEvent(new Event('online'))")
            page.wait_for_timeout(120)
            assert counts['state'] == 1, (mode, counts)
            page.clock.run_for(1)
            page.wait_for_timeout(150)
            assert counts['state'] == (2 if mode in ('seconds', 'date') else 1), (mode, counts)
        check(not errors, 'Jukebox retry window for ' + mode)
        page.context.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as playwright:
        site = Path(tmp)
        fixture['seed'](site)
        fixture['cli'](site, "require_once SF_ROOT.'/api/fulfillment-core.php';sf_fulfillment_ensure_schema();")
        shutil.copy2(fixture['ROOT'] / 'jukebox.php', site)
        browser = fixture['launch'](playwright, 'chromium')
        with fixture['server'](site) as base:
            generated_catalog(browser, base, site)
            alternate_layout(browser, base)
            jukebox(browser, base)
        browser.close()
