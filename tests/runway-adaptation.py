"""Run the six DDD rehearsals with an isolated account, a blocked network and local provider spies."""
from pathlib import Path
import json
import os
import runpy
import tempfile
from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('runway-simulator.py')))
m, Client, server, launch, check, providers, endpoint = [
    fixture[k] for k in ('m', 'Client', 'server', 'launch', 'check', 'providers', 'endpoint')]


def decisions(site, admin):
    rules = json.loads(m['cli'](site, """
    require_once SF_ROOT.'/api/runway-hero.php';
    $play=['user_id'=>9,'epoch'=>1,'play_id'=>'current'];
    $key=sf_runway_memory_key($play);
    $now=time();
    $a=sf_runway_pace_event([],'skip1',7,false,$now-10);
    $b=sf_runway_pace_event($a,'skip2',9,false,$now);
    $s=['journeys'=>[$key=>['memory'=>true,'time'=>$now,'pace'=>$b]]];
    $disabled=['quality'=>['adaptive'=>false]]+$s;
    $later=['play_id'=>'later']+$play;
    $other=['user_id'=>42]+$play;
    $reset=['epoch'=>2]+$play;
    $unsettled=sf_runway_insights(array_fill(0,10,['opening'=>'Callback','outcome'=>'shown']));
    $low=sf_runway_insights(array_fill(0,4,['opening'=>'Callback','outcome'=>'completed']));
    $skips=sf_runway_insights(array_fill(0,5,['opening'=>'Callback','outcome'=>'skipped']));
    echo json_encode([sf_runway_pace_reason($a,$now),sf_runway_pace_reason($b,$now+901),
        sf_runway_spacing($disabled,$play),sf_runway_spacing($s,$other),sf_runway_spacing($s,$reset),
        sf_runway_spacing($s,$play),sf_runway_spacing($s,$play),sf_runway_spacing($s,$later),
        $unsettled['groups'][0]['score'],$low['groups'][0]['score'],$skips['groups'][0]['score']]);
    """))
    assert rules[:5] == ['']*5 and all(rules[5:7]) and rules[7:10] == ['', None, None] and rules[-1] < 0, rules
    check(True, 'one private break, duplicate midpoint, expiry, opt-out, new epoch and minimum audience evidence')
    for lab in [{'pace':'all'}, {'playback':[]}, {'audience':'live'}, {'take':13}, {'pay':True}, 'true']:
        admin.json(endpoint, {'lab':lab}, 422)

    def step(lab=None, **more):
        return admin.json(endpoint, {'demo':True, 'lab':lab or {}, **more})['step']

    marks=step()['plan']['lab']['marks']
    entry=['demo-1','completed',0,'','question',True,False,False,61,25,1,False,False,marks]
    groups=step(history=[entry])['plan']['insights']['groups']
    assert {'camera','opening','tone','gesture','recommendation'}<=set(g['type'] for g in groups)
    admin.json(endpoint, {'demo':True,'history':[[*entry[:-1],dict(marks,opening='unrecognized')]]},422)
    for pace in ['rapid','abandoned']:
        p=step({'pace':pace})['plan']
        assert p['decision']['action']=='wait' and p['decision']['cost']==0
        assert step({'pace':pace}, remember=False)['plan']['decision']['action']=='render'
    for key, expected in [('detail','Listening detail'),('choice','Listener choice')]:
        p=step({'audience':key})['plan']['lab']
        assert p['takes'][0]['opening']==expected, p['takes']
        assert p['stats']['shown']==16 and {'gesture','voice','opening','question','recommendation'} <= set(g['type'] for g in p['stats']['groups'])
        takes=step({'audience':key,'take':2})['plan']['lab']['takes']
        for field in ('variant','camera','opening'):
            assert len(set(t[field] for t in takes)) == 3, takes
    for trace,event in [('choice','firstChoice'),('blocked','stalled'),('recovered','recovered'),
                        ('completed','completed'),('skipped','skipped'),('failed','videoError')]:
        rows=step({'playback':trace})['plan']['lab']['trace']
        assert event in [r['event'] for r in rows] and rows[-1]['event']=='next'
    check(True,'six traces, audience tie-breaking, freshness and timing scenarios')


def browser_check(base, browser, width):
    page=browser.new_page(viewport={'width':width,'height':852})
    errors=[]
    page.on('pageerror',lambda error:errors.append(str(error)))
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',lambda route: route.fulfill(json={'ok':True,'models':[]}))
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},data={
        'action':'login','email':'artist@example.invalid','password':'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=dashboard')
    page.locator('#adminProfileToggle').focus()
    page.keyboard.type('ddd')
    page.locator('#rqSimulator').click()
    rs=lambda key:page.locator('#rs'+key)
    rs('Examples').click()
    expect(rs('Demo')).to_be_visible()
    page.locator('[data-rs-pane="Lab"]').click()
    rs('Pair').click()
    expect(rs('Chain')).to_contain_text('2 of 2')
    expect(rs('Carry')).to_contain_text('picture')
    expect(rs('Bridge')).to_contain_text('New video')
    rs('Audience').select_option('choice')
    expect(rs('Takes')).to_contain_text('Listener choice')
    rs('Another').click()
    expect(rs('Takes')).to_contain_text('Take 2')
    rs('Metric').select_option('voice')
    expect(rs('Evidence')).to_contain_text('Voice A')
    rs('Playback').select_option('recovered')
    expect(rs('Trace').locator('li')).to_have_count(9)
    assert rs('Dialog').evaluate('(el)=>el.scrollWidth<=el.clientWidth+1')
    rs('Play').click()
    expect(rs('Finish')).to_be_visible()
    rs('Finish').click()
    expect(rs('Transcript')).to_contain_text('picture')
    expect(rs('Recall')).to_contain_text('Recalled')
    rs('Pace').select_option('rapid')
    expect(rs('Timing')).to_contain_text('Two quick song')
    rs('Play').click()
    rs('Finish').click()
    expect(rs('Transcript')).to_contain_text('music-only')
    expect(rs('Pace')).to_have_value('normal')
    rs('Reset').click()
    expect(rs('Source')).to_have_value('question')
    assert not errors, errors
    page.close()
    check(True,'DDD rehearses memory, two turns, audience, takes, recovery and a one-song break at '+str(width)+' px')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        m['seed'](site)
        with server(site) as base:
            admin=Client(base)
            admin.login('artist')
            admin.json(m['admin_api'],m['settings'])
            admin.json(m['admin_api'],{'action':'balance'})
            index=site/'storage/runway/index.json'
            before=providers(site),index.read_bytes()
            decisions(site,admin)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:
                    for width in (390,1366):
                        browser_check(base,browser,width)
                finally:
                    browser.close()
            check(before==(providers(site),index.read_bytes()),'zero provider calls or production index writes')
