"""Drive the real custom voice upload, preview, activation and removal with silent in-browser fixtures."""
import json
import os
import re
import runpy
import subprocess
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

voices = runpy.run_path(str(Path(__file__).with_name('runway-voices.py')))
Client, seed, server, check, intercept, endpoint, key, remote = [
    voices[k] for k in ('Client', 'seed', 'server', 'check', 'intercept', 'endpoint', 'key', 'remote')]
launch = voices['fixture']['launch']
name = voices['name']
preview = 'https://preview.example.invalid/fixture.mp3'


def prepare(site):
    seed(site)
    intercept(site)
    (site/'short.wav').write_bytes(voices['recording'](3))
    subprocess.run(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i',
                    'anullsrc=r=44100:cl=mono:d=12', '-b:a', '96k', str(site/'sample.mp3')], check=True)


def verify(site, base, browser):
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(10000)
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    # WebKit also routes blob: loads through a catch-all pattern. Keep local recording previews available.
    page.route(re.compile(r'^https?://'), lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    page.route(preview, lambda route: route.fulfill(path=site/'sample.mp3', content_type='audio/mpeg'))
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',
               lambda route: route.fulfill(json={'ok': True, 'models': []}))
    page.add_init_script("""Object.defineProperty(navigator, 'clipboard', {
        value: {writeText: async text => { window.copiedReport = text; }}});""")
    admin = Client(base)
    admin.login('artist')
    admin.json(voices['provider'], {'action': 'save_provider', 'provider': 'runway', 'enabled': True, 'api_key': key})
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok

    def respond(status, **extra):
        body = dict(id=remote, status=status, **extra)
        (site/'reply').write_text(json.dumps(dict(http=200, errno=0, raw=json.dumps(body))))

    def calls():
        return [json.loads(s) for s in (site/'calls').read_text().splitlines()] if (site/'calls').exists() else []

    def click_post(button):
        with page.expect_response(lambda r: r.url.endswith('/'+endpoint) and r.request.method == 'POST') as pending:
            button.click()
        result = pending.value.json()
        assert pending.value.ok and result['ok'], result.get('message')
        return result

    def fits(element, title):
        expect(element).to_be_visible()
        assert element.evaluate("""el=>el.getBoundingClientRect().left>=-1 &&
            el.getBoundingClientRect().right<=innerWidth+1 && el.scrollWidth<=el.clientWidth+1"""), title
        if os.getenv('SF_RUNWAY_CAPTURE'):
            page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+title+'.png')

    dashboard, modal, selector, use, mine, clone, title, upload, audio, consent, submit, cancel = [
        page.locator('#'+s) for s in ('runwayDebug', 'runwayCloneVoice', 'rvVoice', 'rvUse', 'rvMy',
            'rvClone', 'rvName', 'rvFile', 'rvAudio', 'rvConsent', 'rvCreate', 'rvCancel')]
    confirm = page.locator('dialog.sf-admin-confirm')
    accept = confirm.locator('[data-accept]')
    dismiss = confirm.locator('button[data-cancel]:not(.sf-admin-confirm-x)')

    def open_dashboard():
        page.locator('#adminProfileToggle').focus()
        page.keyboard.type('ddd')
        expect(dashboard).to_be_visible()
        expect(selector).to_be_enabled()

    respond('PROCESSING')
    page.goto(base+'/admin/?view=dashboard')
    open_dashboard()
    expect(selector).to_have_value('Clint')
    assert set(selector.locator('option').all_text_contents()) >= {'Clint', 'Maya'}
    clone.click()
    expect(modal).to_be_visible()
    title.fill(name)
    upload.set_input_files(site/'short.wav')
    expect(page.locator('#rvError')).to_contain_text('10 seconds')
    consent.check()
    expect(submit).to_be_disabled()
    upload.set_input_files(site/'sample.mp3')
    expect(audio).to_be_visible()
    expect(page.locator('#rvLength')).to_contain_text('Local preview')
    expect(consent).not_to_be_checked()
    expect(submit).to_be_disabled()
    fits(modal, 'voice-upload-desktop')
    cancel.click()
    expect(modal).not_to_be_visible()
    assert not calls()
    check(True, 'DDD opens the voice selector, previews a local recording and cancels without sending audio')

    page.set_viewport_size({'width': 390, 'height': 844})
    clone.click()
    expect(modal).to_be_visible()
    expect(consent).not_to_be_checked()
    assert upload.evaluate('el=>!el.files.length')
    title.fill(name)
    upload.set_input_files(site/'sample.mp3')
    consent.check()
    expect(submit).to_be_enabled()
    fits(modal, 'voice-upload-mobile')
    data = click_post(submit)
    value = data['voices'][0]['value']
    assert re.fullmatch('custom:[a-f0-9]{32}', value)
    expect(modal).not_to_be_visible()
    expect(mine).to_contain_text(name)
    expect(mine).to_contain_text(re.compile('processing', re.I))
    assert not selector.locator('option[value="'+value+'"]:enabled').count()
    assert calls() == [['POST', 'voices', 'data:audio/mpeg;base64']]
    check(True, 'Only confirmed recordings are sent, and an in-progress clone is unavailable for narration')

    respond('READY', previewUrl=preview)
    expect(selector.locator('option[value="'+value+'"]')).to_be_attached(timeout=15500)
    expect(mine).to_contain_text(re.compile('ready', re.I))
    assert calls()[-1] == ['GET', 'voices/'+remote]
    expect(mine.locator('audio')).to_have_attribute('src',preview)
    fits(dashboard, 'voice-ready-mobile')
    selector.select_option(value)
    use.click()
    expect(confirm).to_be_visible()
    dismiss.click()
    expect(confirm).not_to_be_visible()
    assert admin.json(endpoint)['selected'] == 'Clint'
    selector.select_option(value)
    use.click()
    assert click_post(accept)['selected'] == value
    assert admin.json(endpoint)['selected'] == value
    check(True, 'The ready preview arrives automatically and changing to the clone requires confirmation')

    page.locator('#runwayDebugClose').click()
    expect(dashboard).not_to_be_visible()
    page.reload()
    open_dashboard()
    expect(selector).to_have_value(value)
    remove = mine.get_by_role('button', name=re.compile('remove', re.I))
    expect(remove).to_be_disabled()
    assert click_post(mine.get_by_role('button', name='Refresh'))['selected'] == value
    page.locator('#runwayDebugCopy').click()
    page.wait_for_function('!!window.copiedReport')
    report = page.evaluate('window.copiedReport')
    assert all(secret not in report for secret in (key, remote, name, value, preview, 'data:audio'))
    assert remote not in page.content() and key not in page.content()
    selector.select_option('Clint')
    assert click_post(use)['selected'] == 'Clint'
    remove.click()
    expect(confirm).to_be_visible()
    dismiss.click()
    assert admin.json(endpoint)['voices'][0]['value'] == value
    remove.click()
    assert not click_post(accept)['voices']
    expect(mine).not_to_contain_text(name)
    expect(selector.locator('option[value="'+value+'"]')).to_have_count(0)
    assert len([call for call in calls() if call[0]=='POST']) == 1
    assert [call for call in calls() if call[0]=='DELETE'] == [['DELETE', 'voices/'+remote]]
    assert not errors, errors
    check(True, 'The selected voice persists, reports omit voice details and removal requires confirmation')
    page.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as folder:
        site = Path(folder)
        prepare(site)
        with server(site, upload_limit='8M') as base, sync_playwright() as pw:
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(site, base, browser)
            finally:
                browser.close()
