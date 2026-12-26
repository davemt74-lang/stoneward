"""DDD video interval and sponsorship options with isolated accounts and provider doubles."""
from pathlib import Path
import os
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

d = runpy.run_path(str(Path(__file__).with_name('runway-director-ui.py')))
server, launch, m, check = [d[k] for k in ('server', 'launch', 'm', 'check')]
studio = m['admin_api']
diagnostics = 'admin/api/runway-debug.php'
labels = {'intelligent': 'Intelligent', '1': '1 song', '2': '2 songs',
          '3': '3 songs', '4': '4 songs', '5': '5 songs'}


def exercise(base, browser, admin, width):
    page, errors = d['open_director'](base, browser, width)
    page.set_default_timeout(18000)
    page.locator('#sdClose').click()
    panel = page.locator('#runwayListenerControls')
    interval = panel.get_by_role('combobox', name='Generate video interval')
    preset = panel.get_by_role('combobox', name='Message format')
    sponsor = panel.get_by_role('switch', name='Sponsored videos only')
    terms = panel.locator('#runwayListenerSponsorHint')
    billing = panel.locator('#runwayListenerBilling')
    save = panel.locator('#runwayListenerSave')
    hint = panel.locator('#runwayListenerIntervalHint')
    note = panel.locator('#runwayListenerNote')
    confirm = page.locator('dialog.sf-admin-confirm')
    accept = confirm.locator('[data-accept]')
    enabled = panel.locator('#runwayListenerEnabled')
    read = lambda: admin.json(diagnostics)['report']['listener']
    def refresh():
        with page.expect_response(lambda r: r.url.endswith('/' + diagnostics)):
            page.locator('#runwayDebugRefresh').click()
        expect(page.locator('#runwayDebugRefresh')).to_be_enabled()

    expect(interval).to_have_value('intelligent')
    expect(enabled).to_be_checked()
    expect(sponsor).to_be_checked()
    expect(terms).to_contain_text('Skip automatic renders')
    expect(billing).to_contain_text('Runway bills your connected account')
    expect(billing).to_contain_text('campaign budget')
    assert read()['sponsoredOnly'] is True
    expect(save).to_be_disabled()
    assert interval.locator('option').all_text_contents() == list(labels.values())
    assert panel.evaluate('''el=>{
        const [format,interval]=[...el.querySelectorAll('.rl-settings select')].map(e=>e.getBoundingClientRect());
        return interval.top>=format.bottom && Math.abs(interval.left-format.left)<1 &&
            el.scrollWidth<=el.clientWidth+1 && interval.right<=innerWidth;
    }''')
    interval.focus()
    expect(interval).to_be_focused()
    interval.select_option('3')
    expect(hint).to_contain_text('3, 6, 9')
    if os.getenv('SF_DIRECTOR_CAPTURE'):
        panel.screenshot(path=f'/tmp/sf-interval-{width}.png')
    refresh()
    expect(interval).to_have_value('3')
    expect(save).to_be_enabled()
    save.click()
    expect(confirm).to_contain_text('3 songs')
    expect(confirm).to_contain_text('Runway credits')
    expect(confirm).to_contain_text('Skip automatic renders')
    page.keyboard.press('Escape')
    expect(confirm).to_be_hidden()
    expect(interval).to_be_enabled()
    assert read()['interval'] == 'intelligent'
    page.route('**/' + studio, lambda route: route.fulfill(status=503, json={
        'ok': False, 'message': 'Local save unavailable.'}), times=1)
    save.click()
    accept.click()
    expect(note).to_contain_text('Local save unavailable.')
    expect(save).to_be_enabled()
    assert read()['interval'] == 'intelligent'
    check(True, f'{width}px accessible interval below format, draft survives refresh, cancel and failed save')

    for value in ('3', '1', '2', '4', '5', 'intelligent'):
        interval.select_option(value)
        if value == 'intelligent':
            expect(hint).to_contain_text('Adapts')
        else:
            n = int(value)
            expect(hint).to_contain_text(f'{n}, {2*n}, {3*n}')
        save.click()
        expect(confirm).to_contain_text(labels[value])
        expect(interval).to_be_disabled()
        with page.expect_response(lambda r: r.url.endswith('/' + studio) and r.request.method == 'POST'
                                  and r.request.post_data_json['action'] == 'listener_settings') as result:
            accept.click()
        body = result.value.request.post_data_json
        assert result.value.ok and body['confirmed'] and body['interval'] == value
        assert 'sponsoredOnly' not in body
        expect(note).to_contain_text('Saved.')
        expect(interval).to_be_enabled()
        expect(save).to_be_disabled()
        assert read()['interval'] == value
        expect(interval).to_have_value(value)
    check(True, f'{width}px all five intervals and Intelligent persist with live credit confirmation')

    for value in ('4', 'intelligent'):
        admin.json(studio, dict(action='listener_settings', enabled=True, format=preset.input_value(),
                                confirmed=True, interval=value))
        refresh()
        expect(interval).to_have_value(value)
        expect(save).to_be_disabled()
    check(True, f'{width}px clean controls reflect another admin’s change after refresh')
    for only in (False, True):
        sponsor.click()
        refresh()
        expect(sponsor).to_be_checked(checked=only)
        copy = 'Skip automatic renders' if only else 'Allow artist-only videos from the normal budget'
        expect(terms).to_contain_text(copy)
        save.click()
        expect(confirm).to_contain_text(copy)
        expect(confirm).to_contain_text('Runway bills your connected account')
        expect(sponsor).to_be_disabled()
        with page.expect_response(lambda r: r.url.endswith('/' + studio) and r.request.method == 'POST'
                                  and r.request.post_data_json['action'] == 'listener_settings') as result:
            accept.click()
        body = result.value.request.post_data_json
        assert result.value.ok and body['confirmed'] and body['sponsoredOnly'] is only
        assert 'interval' not in body
        expect(note).to_contain_text('Saved.')
        expect(sponsor).to_be_enabled()
        expect(save).to_be_disabled()
        assert read()['sponsoredOnly'] is only
        expect(sponsor).to_be_checked(checked=only)
    check(True, f'{width}px funded-only defaults on, both billing choices survive refresh and confirmation')
    assert not errors, errors
    page.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        m['seed'](site, sponsored_only=True)
        with server(site) as base:
            admin = d['seed'](site, base)
            with sync_playwright() as pw:
                browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
                try:
                    for width in (1440, 375):
                        admin.json(studio, {'action': 'balance'})
                        before = d['providers'](site)
                        exercise(base, browser, admin, width)
                        assert before == d['providers'](site)
                finally:
                    browser.close()
            report = admin.json(diagnostics)['report']
            assert not report['jobs'] and not report['settings']['reserved']
            check(True, 'no provider calls, reservations or real renders')
