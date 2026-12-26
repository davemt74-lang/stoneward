"""Real DDD music video controls with an isolated store and local providers."""
import os
from pathlib import Path
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

d = runpy.run_path(str(Path(__file__).with_name('runway-director-ui.py')))
server, launch, m, check = [d[k] for k in ('server', 'launch', 'm', 'check')]
endpoint = 'admin/api/runway-music-films.php'


def test_switch(base, browser, admin, width):
    page, errors = d['open_director'](base, browser, width)
    page.set_default_timeout(18000)
    sd = lambda key: page.locator('#sd' + key)
    view = lambda key: sd('Dialog').locator('[data-page="' + key + '"]')
    enabled = lambda: admin.json(endpoint, {'action': 'status'})['enabled']
    switch = sd('Dialog').get_by_role('switch', name='Personalized music videos')
    saves = []
    def observe(request):
        if request.url.endswith(endpoint) and request.post_data_json['action'] == 'save':
            saves.append(request.post_data_json['enabled'])
    page.on('request', observe)
    expect(sd('Voice')).to_contain_text('Alex', timeout=18000)
    view('Films').click()
    expect(switch).to_be_enabled()
    expect(switch).to_have_attribute('aria-checked', 'false')
    expect(sd('Films')).to_contain_text('on by default')
    expect(sd('Films')).to_contain_text('photos are optional')
    assert not enabled()
    assert sd('Dialog').evaluate('d=>d.scrollWidth<=d.clientWidth+1')
    if os.getenv('SF_DIRECTOR_CAPTURE'):
        page.screenshot(path=f'/tmp/sf-music-films-{width}.png')
    page.once('dialog', lambda dialog: dialog.dismiss())
    switch.click()
    assert not enabled() and not saves
    page.once('dialog', lambda dialog: dialog.accept())
    switch.press('Space')
    expect(switch).to_have_attribute('aria-checked', 'true')
    assert enabled() and saves == [True]
    check(True, f'{width}px default off, administrator confirmation, keyboard switch and live save')

    view('Storyboard').click()
    expect(sd('Date')).to_contain_text('Day 1 of 7', timeout=16000)
    sd('Storyboard').locator('.sb-setup summary').click()
    sd('BoardFilm').uncheck()
    expect(sd('Paths').locator('.sb-film')).to_have_count(0)
    assert enabled() and saves == [True]
    sd('Close').click()
    expect(sd('Dialog')).to_be_hidden()
    page.locator('#runwayDebugDirector').click()
    expect(sd('Voice')).to_be_visible()
    view('Films').click()
    expect(switch).to_have_attribute('aria-checked', 'true')
    check(True, f'{width}px live setting survives a closed director and simulated opt-out')

    page.route('**/' + endpoint, lambda route: route.fulfill(status=503, json={'ok': False}), times=1)
    switch.click()
    expect(sd('FilmStatus')).to_contain_text('Refresh')
    expect(switch).to_be_hidden()
    assert enabled()
    sd('FilmRefresh').click()
    expect(switch).to_be_enabled()
    expect(switch).to_have_attribute('aria-checked', 'true')
    switch.click()
    expect(switch).to_have_attribute('aria-checked', 'false')
    assert not enabled() and saves == [True, False, False]
    sd('Close').click()
    assert not errors, errors
    page.close()
    check(True, f'{width}px failed save shows no false success, refresh restores state and disabling persists')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        m['seed'](site)
        with server(site) as base:
            admin = d['seed'](site, base)
            with sync_playwright() as pw:
                browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
                try:
                    for width in (1440, 375):
                        admin.json(m['admin_api'], {'action': 'balance'})
                        before = d['providers'](site)
                        test_switch(base, browser, admin, width)
                        assert before == d['providers'](site)
                finally:
                    browser.close()
            check(True, 'no calls to writing, rendering or speech providers')
