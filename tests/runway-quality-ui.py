"""Private quality studio, scene approvals and avatar test via a local fake Runway."""
import os
import re
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('runway-catalog-ui.py')))
hero, server, launch, check = [fixture[k] for k in ('hero', 'server', 'launch', 'check')]
endpoint = 'admin/api/runway-quality.php'
avatar = '018c03a8-58da-4b88-b144-123456789abc'


def verify(site, base, browser):
    admin, original = fixture['prepare'](site, base)
    result = admin.json(fixture['catalog'], {'action': 'save', 'id': original['id']})
    source, = result['studio']['catalog']
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(7000)
    errors, submissions = [], []
    page.on('pageerror', lambda error: errors.append(str(error)))
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda r: r.fulfill(json={'ok': True, 'models': []}))

    def interrupt(route):
        if route.request.method == 'POST':
            body = route.request.post_data_json
            if body['action'] == 'avatar':
                submissions.append(body)
                if len(submissions) == 1:
                    result = route.fetch()
                    assert result.ok, result.text()
                    return route.fulfill(status=503, json={'ok': False, 'message': 'Interrupted submission.'})
        route.continue_()

    page.route('**/'+endpoint, interrupt)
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

    def view(key):
        page.locator('[data-rq="'+key+'"]').click()
        expect(rq(key)).to_be_visible()

    def status():
        return admin.json(endpoint)['quality']

    def paid():
        return [path for path, body in hero['calls'](site) if body]

    def fits(name):
        for width in (1440, 320, 390):
            page.set_viewport_size({'width': width, 'height': 844})
            assert rq('Dialog').evaluate("""e=>e.scrollWidth<=e.clientWidth+1 &&
                [...e.querySelectorAll('button,input,select,video,audio')].every(b=>{
                    const r=b.getBoundingClientRect();return !r.width||r.left>=-1&&r.right<=innerWidth+1;
                })"""), (name, width)
            if name == 'avatar':
                assert rq('Form').bounding_box()['width'] >= (width-75 if width <= 390 else 400)
            if os.getenv('SF_RUNWAY_CAPTURE'):
                page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+name+'-'+str(width)+'.png')
        page.set_viewport_size({'width': 1440, 'height': 900})

    page.locator('#runwayDebugCatalog [data-rc="review"]').click()
    expect(rq('A')).to_have_value(source['id'])
    expect(rq('Swap')).to_be_hidden()
    expect(rq('Share')).not_to_be_checked()
    rq('Share').check()
    rq('Approve').click()
    expect(rq('Note')).to_contain_text('label')
    rq('Label').fill('Mountain at sunrise')
    rq('Approve').click()
    expect(confirm).to_contain_text('silent')
    page.keyboard.press('Escape')
    expect(confirm).to_be_hidden()
    assert not status()['items'][0]['shared']
    rq('Approve').click()
    accept.click()
    expect(rq('Verdict')).to_have_text('approved')
    view('Scenes')
    expect(rq('Library')).to_contain_text('Mountain at sunrise')
    fits('scenes')
    rq('Library').get_by_role('button', name='Revoke').click()
    expect(rq('Count')).to_contain_text('0')
    assert not status()['items'][0]['shared']
    check(True, 'silent-scene sharing requires a named take and consent, and can be revoked independently')

    view('Audience')
    expect(rq('Stats')).to_contain_text('Credits per reply')
    fixture['cli'](site, """require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_update(static function(&$s){$s['engagement']=['shown'=>10,'completed'=>6,
        'skipped'=>4,'answered'=>2,'perChoice'=>['lyrics'=>2]];
        $s['qualityCredits']=15;$s['qualitySavings']=52;
        foreach(['question','appreciation','connection','invitation','recommendation','reflection'] as $n=>$topic){
            $clip=['id'=>str_repeat((string)$n,32),'play'=>'anonymous','auto'=>true,
                'model'=>$n?'gen4_turbo':'seedance2_5_flash','performance'=>['topic'=>$topic]];
            sf_runway_outcome($s,$clip,'shown');
            sf_runway_outcome($s,$clip,$n?'skipped':'completed');
            if(!$n)sf_runway_outcome($s,$clip,'answered');
        }});""")
    rq('Refresh').click()
    expect(rq('Stats')).to_contain_text('60%')
    expect(rq('Stats')).to_contain_text('7.5')
    expect(rq('Choices')).to_contain_text('Lyrics')
    expect(rq('Outcomes').locator('tr')).to_have_count(5)
    rq('MoreRows').click()
    expect(rq('Outcomes').locator('tr')).to_have_count(6)
    rq('HistoryTitle').click()
    expect(rq('Receipts').locator('li')).to_have_count(6)
    rq('Breakdown').select_option('seedance2_5_flash')
    expect(rq('Outcomes')).to_contain_text('100%')
    expect(rq('Receipts').locator('li')).to_have_count(1)
    expect(rq('Receipts')).to_contain_text('Replied')
    fits('audience')
    check(True, 'model and topic results filter the anonymous completion and reply history')
    check(True, 'audience shows completion, replies and estimated cost per reply without exposing accounts')

    view('Avatar')
    expect(rq('Source')).to_have_value(source['id'])
    expect(rq('Generate')).to_be_disabled()
    rq('Name').fill('Ar-tist')
    rq('Manual').locator('summary').click()
    rq('AvatarId').fill(avatar)
    rq('Mode').select_option('hybrid')
    rq('Interactions').uncheck()
    rq('Save').click()
    expect(confirm).to_contain_text('permission')
    accept.click()
    expect(rq('Note')).to_contain_text('settings saved')
    assert status()['settings'] == {'avatarId': avatar, 'mode': 'hybrid', 'pronunciation': 'Ar-tist',
                                     'interactions': False, 'videoReplies': False, 'adaptive': True, 'autoScene': False, 'pictureModel': 'gen4_turbo',
                                     'activeModels': ['gen4_turbo']}
    assert admin.json(fixture['studio'])['studio']['settings']['mode'] == 'off'
    expect(rq('Generate')).to_be_enabled()
    expect(rq('Audio')).to_have_attribute('src', re.compile('part=audio'))
    fits('avatar')
    rq('Generate').click()
    expect(confirm).to_contain_text('2 credits')
    page.keyboard.press('Escape')
    expect(confirm).to_be_hidden()
    assert not submissions and len(paid()) == 2
    check(True, 'settings do not enable automatic renders and canceling a test uses no credits')

    for attempt in range(2):
        rq('Generate').click()
        accept.click()
        if not attempt:
            expect(rq('Note')).to_contain_text('Interrupted submission')
    expect(rq('Jobs')).to_contain_text('Compare with source', timeout=28000)
    assert len(submissions) == 2 and submissions[0] == submissions[1]
    assert re.fullmatch('[a-f0-9]{32}', submissions[0]['token'])
    assert paid() == ['image_to_video', 'text_to_speech', 'avatar_videos']
    saved, = [i for i in status()['items'] if i['kind'] == 'avatar']
    check(True, 'retry after interrupted confirmation reuses the original token, voice and single avatar render')

    rq('Jobs').get_by_role('button', name='Compare with source').click()
    expect(rq('A')).to_have_value(saved['id'])
    expect(rq('B')).to_have_value(source['id'])
    expect(rq('Approve')).to_be_disabled()
    expect(rq('Share')).to_be_hidden()
    rq('Play').click()
    page.wait_for_function("""() => ['A','B'].every(k=>!document.querySelector('#rqFrame'+k+' video').paused)""")
    rq('Phone').click()
    assert rq('FrameA').evaluate('e=>e.offsetHeight>e.offsetWidth')
    fits('review')
    rq('Desktop').click()
    assert rq('FrameA').evaluate('e=>e.offsetHeight<e.offsetWidth')
    rq('Face').select_option('pass')
    rq('Sync').select_option('fail')
    expect(rq('Approve')).to_be_disabled()
    rq('Reject').click()
    expect(rq('Verdict')).to_have_text('rejected')
    rq('Sync').select_option('pass')
    rq('Approve').click()
    expect(rq('Verdict')).to_have_text('approved')
    assert not status()['items'][0]['shared']
    rq('Swap').click()
    expect(rq('A')).to_have_value(source['id'])
    rq('Remix').click()
    expect(rq('Dialog')).to_be_hidden()
    expect(page.locator('#runwayCatalogRegenerate')).to_have_value('video')
    idea = page.locator('#runwayCatalogIdea')
    prompt = page.locator('#runwayCatalogPrompt')
    apply = page.locator('#runwayCatalogApply')
    expect(idea.locator('option')).to_have_count(9)
    expect(apply).to_be_disabled()
    initial = prompt.input_value()
    applied = set()
    for index in range(1, 9):
        idea.select_option(index=index)
        expect(prompt).to_have_value(initial)
        apply.click()
        text = prompt.input_value()
        assert 'exact reference frame' in text and 'facial features' in text and len(text) < 900
        applied.add(text)
        page.locator('#runwayCatalogUndo').click()
        expect(prompt).to_have_value(initial)
    assert len(applied) == 8
    apply.click()
    direction = prompt.input_value()+' Hold the gaze.'
    prompt.fill(direction)
    page.locator('#runwayCatalogRegenerate').select_option('voice')
    expect(idea).to_be_hidden()
    expect(prompt).to_have_value(initial)
    page.locator('#runwayCatalogRegenerate').select_option('video')
    expect(prompt).to_have_value(direction)
    page.set_viewport_size({'width': 320, 'height': 800})
    assert page.locator('#runwayCatalogEditor').evaluate('e=>e.clientWidth+1>=e.scrollWidth')
    page.keyboard.press('Escape')
    assert len(paid()) == 3
    check(True, 'eight identity-preserving scene ideas are editable, reversible and free to try before confirming')
    check(True, 'A/B playback, mobile framing, avatar ratings and scene-only regeneration keep the source intact')

    rq('Start').click()
    expect(rq('AvatarId')).to_have_value(avatar)
    page.keyboard.press('Escape')
    expect(rq('Dialog')).to_be_hidden()
    expect(page.locator('#runwayDebug')).to_be_visible()
    assert not rq('AvatarId').input_value() and not rq('Dialog').locator('video').count()
    page.locator('#runwayDebugCopy').click()
    page.wait_for_function('!!window.copy')
    report = page.evaluate('window.copy')
    assert all(s not in report for s in (avatar, source['id'], saved['id'], 'Ar-tist', 'Mountain at sunrise'))
    assert not errors, errors
    check(True, 'closing the studio clears private selections and copied DDD output excludes avatar and catalog data')
    page.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        hero['prepare'](site)
        with server(site) as base, sync_playwright() as playwright:
            browser = launch(playwright, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(site, base, browser)
            finally:
                browser.close()
