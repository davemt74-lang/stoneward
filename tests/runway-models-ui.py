"""Compare models, cinematic image references and matched avatars in private DDD."""
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('runway-quality-ui.py')))
hero, server, launch, check, endpoint = [fixture[k] for k in ('hero', 'server', 'launch', 'check', 'endpoint')]
catalog = fixture['fixture']
ids = ['gen4_turbo', 'seedance2_5_flash', 'seedance2_6', 'gwm1_avatars']


def verify(site, base, browser):
    admin, original = catalog['prepare'](site, base)
    result = admin.json(catalog['catalog'], {'action': 'save', 'id': original['id']})
    source, = result['studio']['catalog']
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(8500)
    errors, submissions = [], []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda r: r.fulfill(json={'ok': True, 'models': []}))

    def status():
        return admin.json(endpoint)['quality']

    item, = status()['items']
    assert item['id'] == source['id']
    prices = item['quote']
    assert [prices[k] for k in ids] == [25, 100, 160, 0]

    def intercept(route):
        if route.request.method == 'POST':
            body = route.request.post_data_json
            if body['action'] == 'compare':
                submissions.append(body)
                if len(submissions) == 1:
                    result = route.fetch()
                    assert result.ok, result.text()
                    return route.fulfill(status=503, json={'ok': False, 'message': 'Interrupted submission.'})
            if body['action'] == 'poll':
                catalog['cli'](site, """require_once SF_ROOT.'/api/runway-hero.php';
                    sf_runway_update(static function(&$state){foreach($state['productions'] as &$j)$j['next']=0;});""")
        route.continue_()

    # Shorten the polling clock on the disposable server only.
    page.add_init_script("""const schedule=window.setTimeout.bind(window);
        window.setTimeout=(fn,delay,...args)=>schedule(fn,[1300,1700,2550,5100].includes(delay)?250:delay,...args);""")
    page.route('**/'+endpoint, intercept)
    page.add_init_script("""Object.defineProperty(navigator,'clipboard',{value:{
        writeText:async text=>{window.copy=text}}});""")
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=dashboard')
    page.locator('#adminProfileToggle').focus()
    page.keyboard.type('ddd')
    confirm = page.locator('dialog.sf-admin-confirm')
    accept = confirm.locator('[data-accept]')

    def rq(key):
        return page.locator('#rq'+key)

    def model(key):
        return rq('ChoicesModels').locator('input[value="'+key+'"]')

    def fits(name):
        for width in (1440, 320, 390):
            page.set_viewport_size({'width': width, 'height': 844})
            screen = rq('Dialog') if rq('Dialog').is_visible() else page.locator('#runwayPersonal')
            assert screen.evaluate("""e=>e.scrollWidth<=e.clientWidth+1 &&
                [...e.querySelectorAll('button,input,select,video,img,audio')].every(b=>{
                    const r=b.getBoundingClientRect();return !r.width||r.left>=-1&&r.right<=innerWidth+1;
                })"""), (name, width)
            if os.getenv('SF_RUNWAY_CAPTURE'):
                page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+name+'-'+str(width)+'.png')
        page.set_viewport_size({'width': 1440, 'height': 900})

    page.locator('#runwayDebugCatalog [data-id="'+source['id']+'"] [data-rc="compare"]').click()
    expect(page.locator('#runwayPersonal')).to_be_visible()
    expect(page.locator('#runwayDebug')).to_be_hidden()
    expect(rq('Original')).to_have_value(source['id'])
    expect(rq('ModelLine')).to_have_text(source['line'])
    expect(model(ids[3])).to_be_disabled()
    model(ids[1]).check()
    expect(rq('Total')).to_contain_text('125 credits')
    fits('models')
    rq('Setup').click()
    rq('Mode').select_option('auto')
    expect(rq('Save')).to_be_disabled()
    rq('AutoScene').check()
    active = rq('ActiveModels').locator('input')
    active.first.uncheck()
    expect(rq('Save')).to_be_disabled()
    active.nth(1).check()
    active.nth(2).check()
    expect(rq('AvatarId')).to_be_hidden()
    rq('Save').click()
    expect(confirm).to_contain_text('permission')
    accept.click()
    expect(rq('Note')).to_contain_text('settings saved')
    assert status()['settings']['activeModels'] == ids[1:3]
    assert status()['settings']['pictureModel'] == ids[1]
    price = admin.json(catalog['studio'])['studio']['personalCost']
    expect(page.locator('#runwayCostSummary')).to_contain_text(str(price)+' credits')
    expect(rq('Generate')).to_contain_text('6 credits')
    fits('avatar')
    rq('Generate').click()
    expect(confirm).to_contain_text('6 credits')
    page.keyboard.press('Escape')
    expect(confirm).to_be_hidden()
    assert not submissions
    rq('ToModels').click()
    expect(rq('Original')).to_have_value(source['id'])
    for key in ids:
        model(key).check()
    expect(rq('Extras')).to_contain_text('Portrait')
    expect(rq('Total')).to_contain_text('291 credits')
    fits('batch')
    rq('Prompts').locator('summary').click()
    expect(rq('PromptText')).to_contain_text(item['scenePrompt'])
    expect(rq('PromptText')).to_contain_text(item['portraitPrompt'])
    rq('Prompts').locator('summary').click()
    rq('Run').click()
    expect(confirm).to_contain_text('291 credits')
    page.keyboard.press('Escape')
    expect(confirm).to_be_hidden()
    assert not submissions
    check(True, 'automatic scene and avatar tests show the full price and are free to cancel')
    for attempt in range(2):
        rq('Run').click()
        accept.click()
        if not attempt:
            expect(rq('ModelNote')).to_contain_text('Interrupted submission')
    expect(rq('Results').locator('progress')).to_have_count(4)
    expect(rq('Run')).to_be_disabled()
    assert submissions[0] == submissions[1] and submissions[0]['models'] == ids
    assert submissions[0]['estimate'] == 291
    expect(rq('Results').locator('button')).to_have_count(4, timeout=36000)
    expect(rq('ModelStills').locator('img')).to_have_count(3)
    expect(rq('Total')).to_contain_text('287 credits')
    fits('results')
    rq('Results').locator('button').first.click()
    results = status()['jobs']
    assert len(results) == 4
    expect(rq('TakeA')).to_have_value(results[0]['savedId'])
    expect(rq('TakeB')).to_have_value(results[1]['savedId'])
    requests = [p for p, body in hero['calls'](site) if body]
    assert requests.count('text_to_image') == 2 and requests.count('avatars') == 1
    assert requests.count('image_to_video') == 4 and requests.count('avatar_videos') == 1
    assert requests.count('text_to_speech') == 1
    rq('PlayPair').click()
    page.wait_for_function("""() => ['A','B'].every(k=>!document.querySelector('#rqShot'+k+' video').paused)""")
    check(True, 'paid retries keep one token and compare completed siblings with the same voice')
    page.locator('[data-ai-tab="runway"]').click()
    page.wait_for_function("""() => ['A','B'].every(k=>document.querySelector('#rqShot'+k+' video').paused)""")
    page.locator('[data-ai-tab="test"]').click()
    fits('playback')
    expect(rq('SetupInfo')).to_contain_text('Avatar ready')
    rq('Original').select_option('')
    draft = page.locator('#runwayPersonalDraft')
    draft.click()
    expect(page.locator('#runwayPersonalLine')).not_to_be_empty()
    model(ids[0]).uncheck()
    model(ids[3]).uncheck()
    expect(rq('Extras')).to_contain_text('One voice')
    expect(rq('Run')).to_be_enabled()
    expect(page.locator('#runwayPersonalStart')).to_be_hidden()
    fresh = status()['draft']
    assert fresh['state'] == 'draft' and fresh['quote']['voice'] > 0
    fits('fresh')
    rq('Run').click()
    expect(confirm).to_contain_text('one shared voice')
    accept.click()
    expect(rq('Results').locator('button')).to_have_count(6, timeout=36000)
    assert submissions[-1]['draft'] and submissions[-1]['id'] == fresh['id']
    assert submissions[-1]['models'] == ids[1:3]
    assert status()['draft']['state'] == 'draft'
    requests = [p for p, body in hero['calls'](site) if body]
    assert requests.count('text_to_speech') == 2
    assert requests.count('image_to_video') == 6
    check(True, 'one fresh personalized test sends a single new narration straight to both Seedance models')
    model(ids[2]).uncheck()
    rq('UseModels').click()
    expect(active.nth(2)).not_to_be_checked()
    expect(rq('Save')).to_be_enabled()
    assert status()['settings']['activeModels'] == ids[1:3]
    page.keyboard.press('Escape')
    page.locator('#runwayDebugCopy').click()
    page.wait_for_function('!!window.copy')
    report = page.evaluate('window.copy')
    assert all(s not in report for s in (source['id'], item['scenePrompt'], item['portraitPrompt'], item['line']))
    assert not errors, errors
    check(True, 'catalog comparisons reuse generated images and private prompts stay out of the DDD report')
    page.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        hero['prepare'](site)
        runpy.run_path(str(Path(__file__).with_name('runway-art-fixture.py')))['install'](site)
        with server(site) as base, sync_playwright() as playwright:
            browser = launch(playwright, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(site, base, browser)
            finally:
                browser.close()
