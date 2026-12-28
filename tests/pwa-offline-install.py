"""Exercise the real service worker against an isolated loopback origin in Chromium."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import os
from pathlib import Path
import re
import shutil
from threading import Thread

from playwright.sync_api import expect, sync_playwright


ROOT = Path(os.environ.get('SF_STREAM_ROOT', Path(__file__).resolve().parents[1]))
SCOPE = '/music/'
OFFLINE = (ROOT / 'offline.html').read_bytes()
DRAFT = re.search(r'src="(assets/js/canvas-edit-drafts\.js\?v=[^"]+)"', OFFLINE.decode()).group(1)
SHELL = ['offline.html', DRAFT]
CSS = 'assets/css/site.css?v=fixture'
DENIED = 'assets/css/site.css?v=denied'
CHALLENGES = ['assets/css/site.css?v=challenge', 'assets/js/app.js?v=challenge']
PRIVATE = 'assets/css/site.css?v=private'
AUTH = 'api/auth.php'
MEDIA = 'api/media.php?id=fixture'


STAMPED = [CSS + '&h=' + ch*16 for ch in ('a','b')]

class Fixture(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        path = self.path.removeprefix(SCOPE)
        self.server.requests.append(path)
        status, cache = 200, 'public, max-age=60'
        if path == 'index.php':
            mime, body = 'text/html', b'<!doctype html><link rel="icon" href="data:,"><title>Fixture</title>'
            cache = 'no-store'
        elif path == 'service-worker.js':
            mime, body = 'text/javascript', (ROOT / path).read_bytes()
            cache = 'no-store'
        elif path == DENIED or (self.server.failure == 'denied' and path in SHELL):
            status, mime, body = 403, 'text/html', b'<title>Denied</title>'
        elif path in CHALLENGES or (self.server.failure == 'challenge' and path in SHELL):
            mime, body = 'text/html', b'<title>Verify your browser</title>'
        elif path == 'offline.html':
            mime, body = 'text/html', OFFLINE
        elif path == DRAFT:
            mime, body = 'text/javascript', (ROOT / 'assets/js/canvas-edit-drafts.js').read_bytes()
        elif path in (CSS, PRIVATE) or path in STAMPED:
            mime, body = 'text/css', b'body { --fixture-loaded: yes; }'
            if path == PRIVATE:
                cache = 'no-store'
        elif path == AUTH:
            mime, body = 'application/json', b'{}'
        elif path == MEDIA:
            mime, body = 'application/octet-stream', b'fixture'
        else:
            status, mime, body = 404, 'text/plain', b'Unknown route'
        self.send_response(status)
        self.send_header('Content-Type', mime)
        self.send_header('Cache-Control', cache)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)


def cached(page):
    return page.evaluate("""async () => {
        const entries = [];
        for (const name of await caches.keys()) {
            const cache = await caches.open(name);
            for (const req of await cache.keys()) {
                const res = await cache.match(req);
                if (!res.ok) throw Error('Cached error for ' + req.url);
                entries.push(req.url.slice(new URL('./', location.href).href.length));
            }
        }
        return entries.sort();
    }""")


def exercise(browser, failure=None):
    context = browser.new_context()
    page = context.new_page()
    page.set_default_timeout(6000)
    with ThreadingHTTPServer(('127.0.0.1', 0), Fixture) as server:
        server.failure, server.requests = failure, []
        thread = Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            page.goto(f'http://127.0.0.1:{server.server_port}{SCOPE}index.php')
            page.evaluate("navigator.serviceWorker.register('service-worker.js').then(() => true)")
            page.wait_for_function("navigator.serviceWorker.controller?.state === 'activated'")
            attempts = [path for path in server.requests if path not in ('index.php', 'service-worker.js', '/favicon.ico')]
            assert sorted(attempts) == sorted(SHELL), attempts
            expected = [] if failure else SHELL
            assert cached(page) == sorted(expected), cached(page)

            # Use a real stylesheet link. An install failure must not prevent runtime caching.
            page.add_style_tag(url=CSS)
            assert page.evaluate("getComputedStyle(document.body).getPropertyValue('--fixture-loaded').trim()") == 'yes'
            statuses = page.evaluate("""paths => Promise.all(paths.map(async path =>
                (await fetch(path)).status))""", [DENIED, PRIVATE, AUTH, MEDIA, *CHALLENGES])
            assert statuses == [403, 200, 200, 200, 200, 200], statuses
            assert cached(page) == sorted(expected + [CSS]), cached(page)
            # The worker respects the HTTP cache for stamped assets, including
            # fresh tabs. A new content stamp must fetch the new bytes.
            for url in STAMPED:
                for _ in range(2):
                    tab = context.new_page()
                    tab.goto(page.url)
                    tab.add_style_tag(url=url)
                    tab.close()
                assert server.requests.count(url) == 1, server.requests.count(url)
            # A previous worker may have stored 200 HTML challenges as static files.
            page.evaluate("""async paths => {
                const cache = await caches.open((await caches.keys())[0]);
                for (const path of paths) await cache.put(path, await fetch(path));
            }""", CHALLENGES)
            page.evaluate("""() => {
                const prefix = 'stonefellow.editDraft:' + new URL('./', location.href).pathname + ':';
                const key = prefix + 'fixture:1:tab';
                sessionStorage.setItem(prefix + 'active', key);
                localStorage.setItem(key, JSON.stringify({text: '/edit Draft fixture'}));
            }""")
        finally:
            # Disconnect the origin itself so even worker-initiated requests fail.
            server.shutdown()
            thread.join()
    assert page.evaluate("async url => (await fetch(url)).status", CSS) == 200
    for path in [CSS + '2', *CHALLENGES]:
        assert page.evaluate("async url => (await fetch(url)).status", path) == 504
    response = page.reload()
    if failure:
        assert response.status == 503
        print(f'PASS {failure} install still activates, no cached errors, runtime CSS and offline fallback')
    else:
        assert response.status == 200
        field = page.locator('#pendingEdit')
        expect(field).to_have_value('/edit Draft fixture')
        field.fill('/edit Saved offline')
        page.reload()
        expect(field).to_have_value('/edit Saved offline')
        print('PASS two install requests, offline draft recovery and edits, exact CSS cache, no private/API/media cache')
    context.close()


if __name__ == '__main__':
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv('CHROMIUM_BIN') or shutil.which('chromium'))
        try:
            exercise(browser, failure='denied')
            exercise(browser, failure='challenge')
            exercise(browser)
        finally:
            browser.close()
