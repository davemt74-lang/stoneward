"""Exercise live DDD playback reporting with local fixtures and no remote providers."""
import json
import os
from pathlib import Path
import re
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

actions = runpy.run_path(str(Path(__file__).with_name('runway-stage-actions.py')))
f, cli, Client, stage, studio, check = [actions[k] for k in ('f','cli','Client','stage','studio','check')]
endpoint = 'admin/api/runway-debug.php'


def verify(site, base):
    admin, user, second = Client(base), Client(base), Client(base)
    admin.login('artist')
    user.login('listener')
    second.login('listener')
    admin.json(studio, f['settings'])
    actions['fixtures']['settings'](admin, True)
    job = actions['render'](site, user)
    index = site/'storage/runway/index.json'
    before = json.loads(index.read_text())
    calls = f['calls'](site)

    def report():
        jobs = admin.json(endpoint)['report']['jobs']
        assert len(jobs)==1 and jobs[0]['scope']=='Listener' and jobs[0]['stages'], jobs
        return jobs[0]['playback']

    def request(event, trace, client=user, **kwargs):
        body = dict(action='engage', owner=2, id=job['id'], event=event, trace=trace, **kwargs)
        return client.json(stage, body)['accepted']

    blocked = dict(open=0, blocked=45, waiting=86)
    assert not request('playback', blocked, second)
    assert not request('playback', dict(open=0, frame=30, next=40))
    assert not request('playback', dict(open=True, waiting=10))
    assert report()==dict(steps=[],nextPlay=False)
    dangerous = dict(blocked, details='Dave', url='https://invalid.invalid/key_secret',
                     frame=-1, tap=700000, voice=[120], secondChoice=35, completed=100, next=150)
    assert request('playback', dangerous)
    timeline = report()
    assert [row['event'] for row in timeline['steps']]==['open','blocked','waiting'], timeline
    data = json.loads(index.read_text())
    assert data.get('engagement')==before.get('engagement')
    assert data.get('responseReceipts')==before.get('responseReceipts')
    assert all(field not in json.dumps(data['playbackDiagnostics'])
               for field in ('Dave','invalid.invalid','key_secret',job['id'],job['line']))
    check(True, 'blocked startups require the original session, record only safe timestamps and never count as views')

    playing = dict(blocked, tap=210, frame=301, recovered=301, voice=334)
    assert request('completed', dict(playing,completed=5450))
    assert request('shown', dict(open=0,frame=100))
    assert request('answered', dict(playing,choice=6023), cta=True, choice='voice', track='song-2')
    timeline = report()
    assert not timeline['nextPlay']
    assert {row['event']:row['ms'] for row in timeline['steps']}==dict(playing,completed=5450,secondChoice=6023)
    f['record'](site,user)
    assert report()==dict(timeline,nextPlay=True)
    assert calls==f['calls'](site)
    check(True, 'late snapshots preserve first observations, song choices are verified and a subsequent play needs a listening receipt')

    result = json.loads(cli(site, """
        require_once SF_ROOT.'/api/runway-hero.php';
        $state=[];
        for($i=1;$i<=50;$i++){
            $job=['id'=>(string)$i,'auto'=>true,'play'=>true,'created'=>time()];
            sf_runway_playback_record($state,$job,['open'=>0,'failed'=>54],'playback',null);
        }
        echo json_encode([count($state['playbackDiagnostics']),array_map('sf_runway_playback_example',
            ['completed','blocked','recovered','skipped','choice','failed'])]);
    """))
    assert result[0]==32
    for example, event in zip(result[1], ('completed','blocked','recovered','skipped','firstChoice','failed')):
        assert event in [step['event'] for step in example]
        assert example==sorted(example,key=lambda x:x['ms'])
    assert calls==f['calls'](site) and report()==dict(timeline,nextPlay=True)
    check(True, 'retention is bounded and the six simulator examples leave live reporting untouched')


def dashboard(base, browser):
    page = browser.new_page(viewport={'width':355,'height':768}, service_workers='block')
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*', lambda route: route.fulfill(json={'ok':True,'models':[]}))
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},data={
        'action':'login','email':'artist@example.invalid','password':'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=ai')
    page.locator('[data-ai-tab="runway"]').click()
    page.locator('#runwayStudio [data-runway-debug]').click()
    box=page.locator('#runwayDebugPlayback')
    expect(box).to_contain_text('Second song button selected')
    expect(box).to_contain_text('A subsequent song start was confirmed')
    expect(box).to_contain_text('Narration playing')
    details = box.locator('.rd-stages')
    expect(details).to_be_hidden()
    page.locator('#runwayDebug [data-runway-details]').first.check()
    expect(details).to_be_visible()
    expect(details).to_contain_text('Video · Ready')
    expect(box).not_to_contain_text('Dave')
    select=page.locator('#runwayDebugPlaybackRender')
    selected=select.select_option(index=1)
    page.locator('#runwayDebugRefresh').click()
    expect(select).to_have_value(selected[0])
    assert box.evaluate('x=>x.scrollWidth<=x.clientWidth+1')
    assert not errors, errors
    page.close()
    check(True, 'DDD displays generation and playback details on narrow screens and retains the selected anonymous render')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site=Path(temp)
        actions['prepare'](site)
        with actions['server'](site) as base, sync_playwright() as pw:
            verify(site,base)
            browser=f['launch'](pw,os.getenv('SF_BROWSER','chromium'))
            try:
                dashboard(base,browser)
            finally:
                browser.close()
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)',(site/'php.log').read_text())
