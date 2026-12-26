"""Runway key management through the existing Admin page and API. Offline, disposable fixtures."""
import hashlib, json, os, runpy, secrets, sqlite3, tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

fixture=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,cli,server,Client,launch,check=[fixture[k] for k in ('seed','cli','server','Client','launch','check')]
endpoint='admin/api/ai-providers.php'
save={'action':'save_provider','provider':'runway','enabled':True}

def intercept(site):
    # Exercise production header construction and response handling. Only this disposable
    # installation replaces cURL functions, so no test request can leave the fixture.
    path=site/'api/runway-provider.php'
    code=path.read_text()
    start=code.index('function sf_runway_request(')
    end=code.index('\n}',start)+2
    local=code[start:end].replace('curl_', 'fixture_curl_')
    assert 'fixture_curl_exec(' in local
    path.write_text(code[:start]+local+code[end:]+r"""
function fixture_curl_init($url){
    $fixture=json_decode(file_get_contents(SF_ROOT.'/runway-response'),true);
    $path=substr($url,strlen('https://api.dev.runwayml.com/v1/'));
    return (object)(['url'=>$url]+($fixture['byPath'][$path]??[])+$fixture);
}
function fixture_curl_setopt_array($ch,$options){
    $auth=array_values(array_filter($options[CURLOPT_HTTPHEADER],fn($h)=>str_starts_with($h,'Authorization:')));
    if(count($auth)!==1||!hash_equals($ch->header,hash('sha256',$auth[0]))||
        $ch->url!=='https://api.dev.runwayml.com/v1/'.$ch->path||$options[CURLOPT_FOLLOWLOCATION]!==false||
        !in_array('X-Runway-Version: 2024-11-06',$options[CURLOPT_HTTPHEADER],true))throw new RuntimeException('Request mismatch');
    return true;
}
function fixture_curl_setopt(...$args){return true;}
function fixture_curl_getinfo($ch,$info){return $ch->code;}
function fixture_curl_errno($ch){return $ch->errno;}
function fixture_curl_exec($ch){
    file_put_contents(SF_ROOT.'/runway-http','x',FILE_APPEND);
    file_put_contents(SF_ROOT.'/runway-endpoints',$ch->path."\n",FILE_APPEND|LOCK_EX);
    return $ch->errno?false:$ch->reply;
}
""")

def diagnostics(site,admin,key):
    endpoint='admin/api/runway.php'
    private='private-provider-detail-'+key
    records=site/'storage/runway/diagnostics.json'
    def response(code,reply=None,errno=0,path='organization'):
        (site/'runway-response').write_text(json.dumps(dict(
            code=code,path=path,reply=reply or json.dumps({'error':private}),errno=errno,
            header=hashlib.sha256(('Authorization: Bearer '+key).encode()).hexdigest())))
    def last_log(stage,status,http):
        row=json.loads(records.read_text())[0]
        assert row['stage']==stage and row['level']==status and row['http']==(http or None),row
        assert isinstance(row['ms'],int) and row['ms']>=0
    response(200,'{"creditBalance":1000}')
    assert admin.json(endpoint,{'action':'check'})['balance']==1000
    last_log('connection','ok',200)
    # Recover a previously saved quoted key without changing the stored credential.
    update="sf_db()->prepare('UPDATE ai_provider_settings SET secret_payload=? WHERE provider=?')->execute([%s,'runway']);"
    cli(site,update%("sf_ai_encrypt('\""+key+"\"')"))
    assert admin.json(endpoint,{'action':'check'})['balance']==1000
    for code,reply,errno,expected in [
        (401,None,0,'saved key'),(403,None,0,'permissions'),(403,'<html>'+private+'</html>',0,'gateway'),
        (402,None,0,'credit balance'),(429,None,0,'rate limit'),(503,None,0,'temporarily unavailable'),
        (200,'<html>'+private+'</html>',0,'credit balance'),(200,'{}',0,'credit balance'),
        (0,None,6,'DNS'),(0,None,28,'timed out'),(0,None,60,'TLS')]:
        response(code,reply,errno)
        result=admin.json(endpoint,{'action':'check'},422)
        assert expected in result['message'] and 'balance check' in result['message']
        assert not code or 'HTTP '+str(code) in result['message']
        assert private not in str(result) and key not in str(result)
        last_log('connection','error',code)
    for path,stage in [('image_to_video','video'),('text_to_speech','voice'),('tasks/'+'a'*36,'poll')]:
        response(401,path=path)
        result=cli(site,"require_once SF_ROOT.'/api/runway-provider.php';try{sf_runway_request('"+path+
                   "');}catch(SfRunwayError $e){echo $e->getMessage();}")
        assert 'HTTP 401' in result and key not in result and private not in result and path not in result
        last_log(stage,'error',401)
        response(200,path=path)
        result=cli(site,"require_once SF_ROOT.'/api/runway-provider.php';try{sf_runway_request('"+path+
                   "');}catch(SfRunwayTemporary $e){echo $e->getMessage();}")
        assert ('task status' if stage=='poll' else 'task ID') in result
        last_log(stage,'warning' if stage=='poll' else 'error',200)
    count=(site/'runway-http').stat().st_size
    for credential,message in [("sf_ai_encrypt('key_incomplete')",'invalid format'),("'broken-storage'",'Unable to read')]:
        cli(site,update%credential)
        result=admin.json(endpoint,{'action':'check'},422)
        assert message in result['message'] and 'key_incomplete' not in str(result)
    assert (site/'runway-http').stat().st_size==count
    log=records.read_text()
    assert private not in log and key not in log and 'key_incomplete' not in log and 'a'*36 not in log
    admin.json('admin/api/ai-providers.php',{**save,'api_key':key})
    check(True,'one normalized Bearer key, no credential or provider echo, safe connection, render and gateway diagnostics')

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
    keys=['key_'+secrets.token_hex(64) for _ in range(2)]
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
        page.locator('[data-ai-tab="runway"]').click()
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
            expect(page.locator('[data-ai-tab="runway"]')).to_have_attribute('aria-selected','true')
            expect(field).to_be_visible()
            expect(field).to_have_value('')
            expect(card.locator('.badge')).to_have_text('NOT CONFIGURED' if remove else '••••'+keys[index][-4:])
            assert not any(k in page.content() for k in keys)
            verify(index,active)
        field.fill('Authorization: Bearer '+keys[0]);enabled.check();submit(0,True)
        page.reload()
        page.locator('[data-ai-tab="runway"]').click()
        expect(field).to_have_value('');expect(enabled).to_be_checked()
        expect(card.locator('.badge')).to_have_text('••••'+keys[0][-4:])
        check(True,'desktop save, reload, encryption and masked responses')
        for pasted in ('\ufeff\u00a0'+keys[0]+'\u200b ', "export RUNWAYML_API_SECRET='"+keys[0]+"'",
                       'RUNWAY_API_KEY="'+keys[0]+'"', 'Bearer '+keys[0]):
            admin.json(endpoint,{**save,'api_key':pasted})
            verify(0,True)
        for invalid in (keys[0][:-1], keys[0]+'a', '••••'+keys[0][-4:], keys[0]+'\n'+keys[1],
                        keys[0]+'\r\nX-Injected: bad', keys[0][:20]+'\u200b'+keys[0][20:], 'sk-'+keys[0]):
            rejected=admin.json(endpoint,{**save,'api_key':invalid},422)
            assert invalid not in str(rejected)
            verify(0,True)
        check(True,'paste cleanup and malformed replacement preserve the prior key and routing')
        diagnostics(site,admin,keys[0])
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
        site=Path(tmp);seed(site);intercept(site)
        cli(site,"sf_ai_save_provider('elevenlabs',['api_key'=>'fixture-only-voice','enabled'=>true,'voice_id'=>'unchanged']);")
        with server(site) as base:test(site,base,pw)
