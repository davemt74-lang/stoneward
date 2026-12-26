"""Verify direction, previews and selective regeneration with simulated providers and an isolated account."""
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
seed, server, Client, calls, launch, check = [fixture[k] for k in ('seed', 'server', 'Client', 'calls', 'launch', 'check')]
studio, catalog = fixture['admin_api'], 'admin/api/runway-catalog.php'


def verify(site, base, browser):
    admin = Client(base)
    admin.login('artist')
    admin.json(studio, {**fixture['settings'], 'mode':'off'})
    admin.json(catalog, {'action':'autosave','enabled':True})
    page = browser.new_page(viewport={'width':1440, 'height':900}, service_workers='block')
    page.set_default_timeout(12000)
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base + '/') else route.abort())
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token':csrf}, data={
        'action':'login','email':'artist@example.invalid','password':'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=dashboard')

    def paid():
        return [(p,b) for p,b in calls(site) if b]

    def post(action, button, url=studio):
        with page.expect_response(lambda r: r.url.endswith('/'+url) and r.request.method=='POST'
                                  and r.request.post_data_json['action']==action) as req:
            button.click()
        assert req.value.ok, req.value.text()[:300]
        return req.value

    def el(key, panel='Listener'):
        return page.locator('#runway'+panel+key)

    def fits(node, tag):
        assert node.evaluate('e=>e.scrollWidth<=e.clientWidth+1'), tag
        if os.getenv('SF_RUNWAY_CAPTURE'):
            page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+tag+'.png')

    def ddd():
        page.locator('#adminProfileToggle').focus()
        page.keyboard.type('ddd')
        expect(el('Test')).to_be_enabled()

    confirm = page.locator('dialog.sf-admin-confirm')
    accept = confirm.locator('[data-accept]')
    ddd()
    direction = dict(topic='question', tone='curious', intensity='cinematic', camera='arc', sourcing='new', variety='high')
    for key,val in direction.items():
        el(key.capitalize()).select_option(val)
    assert set(el('Format').locator('option').evaluate_all('a=>a.map(o=>o.value)'))=={
        'short','long','loop','fifteen','twenty','thirty','dynamic'}
    el('Format').select_option('fifteen')
    fits(el('', 'Debug'), 'settings')
    saved = post('listener_settings', el('Save'))
    assert saved.request.post_data_json['direction']==direction and not saved.request.post_data_json['enabled']
    page.reload()
    ddd()
    for key,val in direction.items():
        expect(el(key.capitalize())).to_have_value(val)
    expect(el('Format')).to_have_value('fifteen')
    expect(el('Details')).not_to_be_checked()
    check(not paid(), 'all seven durations and six performance controls persist without enabling or billing listeners')
    el('Test').click()
    draft = post('personal_draft', el('Draft')).json()['job']
    assert draft['performance']['topic']=='question' and draft['performance']['camera']=='arc'
    expect(el('Prompt')).to_be_hidden()
    expect(el('Stages')).to_be_hidden()
    el('ShowDetails').check()
    expect(el('Stages')).to_contain_text('Footage')
    expect(el('Prompt')).to_have_text(draft['prompt'])
    expect(el('Performance')).to_contain_text('Personal question')
    for width in (1440,320,390):
        page.set_viewport_size({'width':width,'height':844})
        fits(el('Dialog'),'stages-'+str(width))
    # Choosing another take and coming back must preserve the current review revision.
    if len(draft['takes'])>1:
        for take in ['1','0']:
            with page.expect_response(lambda r: r.url.endswith('/'+studio) and r.request.method=='POST'
                                      and r.request.post_data_json['action']=='personal_take') as changed:
                el('Take').select_option(take)
            assert changed.value.ok, changed.value.text()[:300]
            expect(el('Line')).to_have_text(draft['takes'][int(take)])
    el('Edit').click()
    el('ScriptInput').fill('No account prefix')
    el('Apply').click()
    expect(el('Editor')).to_be_visible()
    line = 'Artist, the second time through this song, listen for the moment the whole story turns around. Would you give the narrator one more chance to explain or leave it right here?'
    prompt = 'The camera glides left as the clouds sweep across the horizon.'
    el('ScriptInput').fill(line)
    el('PromptInput').fill(prompt)
    edited = post('personal_edit',el('Apply')).json()['job']
    assert edited['line']==line and edited['prompt']==prompt and edited['revision']>0
    expect(el('Prompt')).to_have_text(prompt)
    el('Preview').click()
    expect(confirm).to_contain_text(str(edited['voiceCost'])+' Runway credits')
    page.keyboard.press('Escape')
    check(not paid(), 'private stages are opt-in, edits preserve the account name and cancellation spends nothing')
    el('Preview').click()
    preview = post('personal_voice', accept)
    assert preview.request.post_data_json['revision']==edited['revision']
    el('Close').click()
    expect(el('Dialog')).not_to_be_visible()
    el('Test').click()
    expect(el('Audio')).to_be_visible(timeout=20000)
    expect(el('Start')).to_be_enabled()
    expect(el('Start')).to_contain_text('50 credits')
    audio = el('Audio').get_attribute('src').removeprefix(base+'/')
    assert admin.get(audio)[0]==200 and Client(base).get(audio)[0]==404
    check([p for p,_ in paid()]==['text_to_speech'] and paid()[0][1]['promptText']==line,
          'private voice preview sends only the edited voice line and does not expose audio to another account')
    el('Start').click()
    post('personal_start',accept)
    expect(el('Frame').locator('video')).to_be_attached(timeout=20000)
    assert [p for p,_ in paid()]==['text_to_speech','image_to_video'] and paid()[1][1]['promptText']==prompt
    el('Close').click()
    expect(el('Details')).to_be_checked()
    check(True, 'confirmed video reuses the reviewed audio without a second speech charge')
    page.reload()
    ddd()
    expect(el('Details')).to_be_checked()
    source, = admin.json(catalog)['studio']['catalog']
    assert source['line']==line and source['separate']
    for mode, endpoint in [('voice','text_to_speech'),('video','image_to_video')]:
        page.locator('[data-id="'+source['id']+'"] [data-rc="remix"]').click()
        el('Regenerate','Catalog').select_option(mode)
        speech, motion = el('Line','Catalog'), el('Prompt','Catalog')
        if mode=='voice':
            expect(motion).to_be_disabled()
            speech.fill('An alternate spoken take with the original shot.')
        else:
            expect(speech).to_be_disabled()
            motion.fill('The camera turns slowly to reveal a second ridge in the sunset.')
        before = len(paid())
        reserved = admin.json(studio)['studio']['reserved']
        el('Submit','Catalog').click()
        response = post('remix',accept,catalog)
        request = response.request.post_data_json
        assert request['regenerate']==mode
        admin.json(catalog,request)
        admin.json(catalog,{**request,'regenerate':'both'},422)
        assert admin.json(studio)['studio']['reserved']==reserved+(1 if mode=='voice' else 50)
        expect(el('Active','Catalog')).to_contain_text('2' if mode=='voice' else '3',timeout=20000)
        assert len(paid())==before+1 and paid()[-1][0]==endpoint
        saved = admin.json(catalog)['studio']['catalog'][0]
        assert saved['regenerate']==mode and saved['parent']==source['id']
        field='video' if mode=='voice' else 'audio'
        assert admin.get('admin/'+saved[field])[2]==admin.get('admin/'+source[field])[2]
        check(True, mode+'-only remix bills the intended component once and retains the exact other track')
    expect(el('Recent','Debug').locator('.rd-stages,.rl-detail').first).to_be_visible()
    el('Details').uncheck()
    expect(el('Recent','Debug').locator('.rd-stages,.rl-detail').first).to_be_hidden()
    assert not errors, errors
    page.close()


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        seed(site)
        with server(site) as base, sync_playwright() as pw:
            browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
            try:
                verify(site,base,browser)
            finally:
                browser.close()
