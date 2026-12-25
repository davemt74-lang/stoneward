"""Runway key management through the existing Admin page and API. Offline, disposable fixtures."""
import json, os, runpy, secrets, sqlite3, tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

fixture=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,cli,server,Client,launch,check=[fixture[k] for k in ('seed','cli','server','Client','launch','check')]
endpoint='admin/api/ai-providers.php'
save={'action':'save_provider','provider':'runway','enabled':True}

def test(site,base,pw):
    admin=Client(base);admin.login('artist')
    listener=Client(base);listener.login('listener')
    original=admin.json(endpoint)
    empty=original['providers']['runway']
    check(empty['kind']=='video' and not empty['enabled'] and not empty['key_configured'],'starts disabled with no key')
    assert Client(base).get(endpoint)[0] in (401,403)
    listener.json(endpoint,None,403)
    listener.json(endpoint,save,403)
    bad=Client(base);bad.login('artist');bad.csrf='';bad.json(endpoint,save,403)
    for invalid in ('','short','key with spaces','a-newline\ninside',[],{'key':'invalid'}):
        admin.json(endpoint,{**save,'api_key':invalid},422)
    admin.json(endpoint,{**save,'api_key':'test-secret','clear_key':True},422)
    for option in ['preferred_llm','voice_provider','decision_provider']:
        admin.json(endpoint,{'action':'save_routing',option:'runway'},422)
    admin.json(endpoint+'?coding_catalog=runway',None,422)
    check(True,'authenticated admin, CSRF, key validation and routing boundaries')
    keys=['test-'+secrets.token_hex(22) for _ in range(2)]
    def verify(index,enabled):
        state=admin.json(endpoint)
        r=state['providers']['runway']
        assert r['enabled']==enabled and r['key_configured']==(index is not None)
        assert r['key_hint']==('' if index is None else '••••'+keys[index][-4:])
        assert not any(k in json.dumps(state) for k in keys)
        assert 'api_key' not in r and 'secret_payload' not in r
        assert state['routing']==original['routing']
        for provider,prior in original['providers'].items():
            if provider!='runway':assert state['providers'][provider]==prior
        with sqlite3.connect(site/'fixture.sqlite') as conn:
            payload=conn.execute("SELECT secret_payload FROM ai_provider_settings WHERE provider='runway'").fetchone()[0]
        assert not any(k in payload for k in keys)
        if index is None:assert payload==''
        else:assert payload.startswith(('v1:sodium:','v1:gcm:'))
        assert cli(site,"echo sf_ai_provider_secret('runway');")==('' if index is None else keys[index])
    errors=[];calls=[]
    browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
    try:
        page=browser.new_page(viewport={'width':1440,'height':940},service_workers='block')
        page.set_default_timeout(8000)
        page.on('pageerror',lambda e:errors.append(str(e)))
        page.on('request',lambda r:calls.append(r.url) if r.url.startswith(('https://','http://')) and not r.url.startswith(base+'/') else None)
        page.on('dialog',lambda d:d.accept() if d.type=='confirm' else d.dismiss())
        csrf=page.request.get(base+'/api/auth.php').json()['csrf']
        assert page.request.post(base+'/api/auth.php',data={'action':'login','email':'artist@example.invalid',
            'password':'fixture-only-password'},headers={'X-CSRF-Token':csrf}).ok
        page.goto(base+'/admin/?view=ai')
        card=page.locator('[data-provider-card=runway]')
        field=card.get_by_label('Runway ML API key')
        enabled=card.locator('[data-ai-enabled=runway]')
        expect(field).to_be_visible()
        assert field.get_attribute('type')=='password' and not card.locator('[data-ai-model]').count()
        assert page.locator('[data-ai-model]').count()==4
        assert not page.locator('#aiRoutingForm option[value=runway]').count()
        def submit(index,active,remove=False):
            with page.expect_response(lambda r:r.url.endswith(endpoint) and r.request.method=='POST') as rp:
                card.locator('[data-ai-clear]' if remove else '[data-ai-save]').click()
            assert rp.value.ok and not any(k in rp.value.text() for k in keys)
            expect(field).to_have_value('')
            expect(card.locator('.badge')).to_have_text('NOT CONFIGURED' if remove else '••••'+keys[index][-4:])
            assert not any(k in page.content() for k in keys)
            verify(index,active)
        field.fill(keys[0]);enabled.check();submit(0,True)
        page.reload()
        expect(field).to_have_value('');expect(enabled).to_be_checked()
        expect(card.locator('.badge')).to_have_text('••••'+keys[0][-4:])
        check(True,'desktop save, reload, encryption and masked responses')
        enabled.uncheck();submit(0,False)
        check(True,'disabling with a blank field preserves the existing key')
        for w in (1440,390,320):
            page.set_viewport_size({'width':w,'height':844})
            card.scroll_into_view_if_needed()
            for control in (field,enabled,card.locator('[data-ai-save]'),card.locator('[data-ai-clear]')):
                control.click(trial=True)
            assert card.evaluate("""el=>Array.from(el.querySelectorAll('input,button')).every(n=>{
                const box=n.getBoundingClientRect();return box.x>=0&&box.right<=innerWidth+1
            })"""),w
            if os.getenv('SF_RUNWAY_SHOTS'):
                card.screenshot(path=os.getenv('SF_RUNWAY_SHOTS')+'/runway-'+str(w)+'.png',animations='disabled')
        field.fill(keys[1]);enabled.check();submit(1,True)
        check(True,'key replacement and controls at desktop and mobile widths')
        submit(None,False,True)
        expect(enabled).not_to_be_checked()
        assert not calls and not errors,(calls,errors)
        check(True,'removal clears secret and hint, no Runway requests or routing changes')
    finally:browser.close()

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site=Path(tmp);seed(site)
        cli(site,"sf_ai_save_provider('elevenlabs',['api_key'=>'fixture-only-voice','enabled'=>true,'voice_id'=>'unchanged']);")
        with server(site) as base:test(site,base,pw)
