"""Compare the displayed banner, image-only analysis and render on a disposable site."""
import base64
import hashlib
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
seed, cli, server, Client, launch, check, calls, briefs, visions = [
    fixture[k] for k in ('seed', 'cli', 'server', 'Client', 'launch', 'check', 'calls', 'briefs', 'visions')
]
api = fixture['admin_api']
draft = {'action': 'personal_draft', 'track': 'song-0'}


def verify(site, base, browser):
    admin = Client(base)
    admin.login('artist')
    listener = Client(base)
    listener.login('listener')
    guest = Client(base)
    default = admin.json(api)['studio']['references']['default']['url']
    assert admin.get('admin/'+default)[2] == (site/'assets/images/streaming-sunset.webp').read_bytes()
    fixture['r']['stage']['publish'](site)
    studio = admin.json(api)['studio']
    assert len(studio['references']) == 2 and studio['references'].keys() == studio['sources'].keys()
    ember, lunar = studio['sources']
    urls = {k: v['url'] for k, v in studio['references'].items()}
    files = {ember: site/'storage/media/ember.webp', lunar: site/'storage/media/lunar.webp'}
    images = {k: path.read_bytes() for k, path in files.items()}
    hashes = {k: hashlib.sha256(data).hexdigest() for k, data in images.items()}
    assert hashes[ember] != hashes[lunar] and admin.get('admin/'+default)[0] == 404
    for key, url in urls.items():
        path = 'admin/'+url
        code, headers, raw = admin.get(path)
        assert code == 200 and 'no-store' in headers['Cache-Control']
        assert headers['Content-Type'].startswith('image/webp') and raw == images[key]
        assert guest.get(path)[0] in (401, 403, 404) and listener.get(path)[0] in (403, 404)
        assert admin.get(path+'&v=stale')[0] == 404
        assert admin.get(path, method='POST')[0] == 405
    check(True, 'Admin previews use the published image bytes and reject guests, listeners and withdrawn sources')

    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(10000)
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',
               lambda route: route.fulfill(json={'ok': True, 'models': []}))
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=ai')
    page.locator('[data-ai-tab="test"]').click()
    selector = page.locator('#runwayPersonalSource')
    image = page.locator('#runwayPersonalImage')
    start = page.locator('#runwayPersonalStart')

    def preview(key):
        expect(selector).to_have_value(key)
        expect(image).to_have_attribute('src', urls[key])
        expect(page.locator('#runwayPersonalFull')).to_have_attribute('href', urls[key])
        page.wait_for_function("""() => {
            const img = document.getElementById('runwayPersonalImage');
            return img && img.complete && img.naturalWidth > 0;
        }""")
        expect(image).to_be_visible()
        assert image.evaluate("img => getComputedStyle(img).objectFit === 'contain'")

    preview(ember)
    page.set_viewport_size({'width': 390, 'height': 844})
    selector.select_option(lunar)
    preview(lunar)
    assert not calls(site) and not visions(site) and not briefs(site)
    check(True, 'changing the banner updates the uncropped preview and full-size link without calling a provider')

    def write(key):
        with page.expect_response(lambda res: res.url.endswith('/'+api) and res.request.method == 'POST') as response:
            page.locator('#runwayPersonalDraft').click()
        job = response.value.json()['job']
        description = 'Clouds above the horizon ' + hashes[key][:8]
        assert job['source'] == key and job['reference']['url'] == urls[key] and 'the clouds' in job['prompt']
        assert job['reference']['description'] == briefs(site)[-1]['banner_description'] == description
        expect(page.locator('#runwayPersonalDescription')).to_have_text(description)
        expect(page.locator('#runwayPersonalAnalysis')).to_contain_text('OpenAI')
        expect(start).to_be_enabled()
        return job

    write(lunar)
    key_field = page.locator('[data-ai-key="runway"]')
    page.locator('[data-ai-tab="runway"]').click()
    key_field.fill('unsaved-test-value')
    expect(page.locator('#runwayKeyNotice')).to_be_visible()
    expect(page.locator('#runwayCheck')).to_be_disabled()
    page.locator('[data-ai-tab="test"]').click()
    expect(page.locator('#aiKeyWarning')).to_be_visible()
    expect(start).to_be_visible()
    expect(start).to_be_disabled()
    page.locator('[data-ai-tab="runway"]').click()
    expect(key_field).to_have_value('unsaved-test-value')
    key_field.fill('')
    page.locator('[data-ai-tab="test"]').click()
    expect(page.locator('#aiKeyWarning')).to_be_hidden()
    expect(start).to_be_enabled()
    check(True, 'an unsaved key blocks both the connection check and paid confirmation')
    selector.select_option(ember)
    preview(ember)
    expect(page.locator('#runwayPersonalReview')).not_to_be_visible()
    expect(start).to_be_disabled()
    write(ember)
    selector.select_option(lunar)
    preview(lunar)
    selected = write(lunar)
    page.reload()
    page.locator('[data-ai-tab="test"]').click()
    preview(lunar)
    expect(page.locator('#runwayPersonalPrompt')).to_have_text(selected['prompt'])
    expect(page.locator('#runwayPersonalDescription')).to_have_text(selected['reference']['description'])
    assert [v['sha'] for v in visions(site)] == [hashes[lunar], hashes[ember]]
    assert len(briefs(site)) == 3 and not calls(site) and not errors
    page.close()
    check(True, 'stale prompts are hidden, distinct banners are analyzed once and a reload preserves the reviewed reference')

    start_body = {'action': 'personal_start', 'confirmed': True, 'id': selected['id']}
    files[lunar].write_bytes(images[ember])
    assert admin.get('admin/'+urls[lunar])[0] == 404
    admin.json(api, start_body, 422)
    assert not any(body for _, body in calls(site))
    files[lunar].write_bytes(images[lunar])
    admin.json(api, {**start_body, 'source': ember, 'reference': {'url': urls[ember]}})
    video, = [body for path, body in calls(site) if path == 'image_to_video']
    assert video['promptText'] == selected['prompt']
    assert base64.b64decode(video['promptImage'].split(',')[1]) == images[lunar]
    admin.json(api, {'action': 'personal_remove', 'id': selected['id']})
    check(True, 'changed files block submission and the confirmed mock render receives the exact reviewed banner')

    stale = admin.json(api, {**draft, 'source': ember})['job']
    cli(site, """require_once SF_ROOT.'/api/streaming-banners.php';
        sf_banner_save(['seconds'=>60,'match'=>false,'revision'=>sf_banner_options()['revision'],
            'confirmed'=>true,'images'=>[]]);""")
    assert admin.get('admin/'+urls[ember])[0] == 404
    assert not admin.json(api)['studio']['personal']['job']['reference']['url']
    admin.json(api, {**start_body, 'id': stale['id']}, 422)
    assert len([body for _, body in calls(site) if body]) == 1
    check(True, 'unpublishing a banner revokes the preview and blocks an old draft without another render')

    (site/'no-vision').touch()
    fallback = admin.json(api, {**draft, 'source': 'default', 'banner_description': 'untrusted'})['job']
    assert not fallback['reference']['description'] and not briefs(site)[-1].get('banner_description')
    assert 'sensitive fixture error' not in str(fallback)
    assert fallback['prompt'] and fallback['line'].startswith('Artist, ')
    (site/'no-vision').unlink()
    cli(site, """sf_ai_save_provider('openai',['enabled'=>false]);
        sf_ai_save_provider('anthropic',['enabled'=>true,'api_key'=>'fake-vision-provider']);""")
    recovered = admin.json(api, {**draft, 'source': 'default'})['job']
    assert recovered['reference']['provider'] == visions(site)[-1]['provider'] == 'anthropic'
    assert recovered['reference']['description'] == briefs(site)[-1]['banner_description']
    cli(site, """sf_ai_save_provider('anthropic',['enabled'=>false,'clear_key'=>true]);
        sf_ai_save_provider('openai',['enabled'=>true,'model'=>'gpt-4.1-mini']);""")
    check(True, 'unavailable vision leaves a usable script without invented image context and Anthropic can recover')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        root = Path(temp)
        seed(root)
        with server(root) as host, sync_playwright() as pw:
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(root, host, browser)
            finally:
                browser.close()
