"""Local-only interactions, receipt validation, private context, queue handoff and hybrid playback."""
import json
import os
import re
import runpy
import subprocess
import tempfile
from pathlib import Path
from playwright.sync_api import expect, sync_playwright

f = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
seed, cli, server, Client, launch, check, calls, briefs, stage, studio = [
    f[k] for k in ('seed','cli','server','Client','launch','check','calls','briefs','api','admin_api')]
quality='admin/api/runway-quality.php'


def settings(admin, enabled):
    return admin.json(quality, dict(action='settings',mode='cinematic',avatarId='',pronunciation='',interactions=enabled))['quality']


def api(site,base):
    admin,user,other=Client(base),Client(base),Client(base)
    admin.login('artist')
    user.login('listener')
    other.login('listener')
    admin.json(studio, f['settings'])
    admin.json(studio,dict(action='listener_settings',enabled=True,confirmed=True,format='short',direction={'topic':'question'}))
    runtime=site/'api/agent-runtime.php'
    source=runtime.read_text()
    runtime.write_text(source.replace("    $angle=$brief['liked_song']", """    if(isset($brief['response_options'])&&in_array('Lyrics',$brief['response_options'],true))
        $copy='what caught your ear first, the lyrics or the melody?';
    $angle=$brief['liked_song']"""))
    def render(client):
        start,event=f['record'](site,client)
        event('progress',7.2,7.2)
        pending=client.json(stage,start)['job']
        assert pending['state']=='queued' and 'responses' not in pending, pending
        request=dict(action='message',owner=start['owner'],id=pending['id'])
        for _ in range(6):
            job=f['poll'](site,client,request)
            if job['state']=='waiting':break
        assert job['state']=='waiting' and 'responses' not in job, job
        assert not client.json(stage,dict(request,action='engage',event='shown'))['accepted']
        event('complete',14,14)
        return client.json(stage,request)['job']
    settings(admin,True)
    first=render(user)
    assert first['interactive'] and [row['id'] for row in first['responses']['choices']]==['lyrics','melody','both']
    target=dict(action='engage',owner=2,id=first['id'])
    answer=dict(target,event='answered',choice='lyrics')
    initial=calls(site)
    assert not other.json(stage,answer)['accepted']
    assert not admin.json(stage,dict(answer,owner=1))['accepted']
    assert not user.json(stage,dict(answer,choice='not supplied'))['accepted']
    assert not user.json(stage,dict(answer,track='hidden'))['accepted']
    assert not user.json(stage,dict(answer,choice=['lyrics']))['accepted']
    assert admin.json(quality)['quality']['metrics']['shown']==0
    assert user.json(stage,answer)['accepted']
    assert not user.json(stage,dict(answer,choice='both'))['accepted']
    for ev in ['shown','shown','completed','skipped','completed']:
        user.json(stage,dict(target,event=ev))
    metrics=admin.json(quality)['quality']['metrics']
    assert [metrics[k] for k in ['shown','completed','skipped','answered']]==[1,1,0,1],metrics
    assert metrics['perChoice']=={'Lyrics':1} and calls(site)==initial
    assert 'responses' not in user.json(stage,dict(target,action='message'))['job']
    assert all('responses' not in row and 'interactive' not in row for row in user.json(stage,dict(action='library',owner=2))['items'])
    check(True,'owner, live session and completed listen required, replay and duplicate answers cannot inflate totals')
    second=render(other)
    brief=briefs(site)[-1]
    assert 'Lyrics' in brief['previous_choice'] and 'response_options' not in brief
    assert not any(term in str(brief) for term in ['Dave','user_id',first['id'],'song-0'])
    choices=second['responses']['choices']
    assert all(x['track'] not in ['hidden','song-0'] for x in choices)
    assert len({x['track'] for x in choices})==len(choices)
    pick=choices[0]
    target=dict(target,id=second['id'])
    vote=dict(target,event='answered',choice=pick['id'],track=pick['track'])
    assert not other.json(stage,dict(vote,track='hidden'))['accepted']
    assert other.json(stage,vote)['accepted']
    other.json(stage,dict(target,event='skipped'))
    assert not other.json(stage,dict(answer,choice='both'))['accepted']
    dashboard=admin.json(quality)['quality']
    assert dashboard['metrics']['skipped']==1
    outcomes=dashboard['outcomes']
    assert outcomes['rows']==[dict(model='gen4_turbo',topic='question',shown=2,completed=1,skipped=1,answered=2)]
    assert [record['outcome'] for record in outcomes['history']]==['skipped','completed']
    assert all(record['answered'] and re.fullmatch('[a-f0-9]{8}',record['ref']) for record in outcomes['history'])
    assert not any(field in str(outcomes) for field in [first['id'],second['id'],'Dave','song-0',first['line']])
    check(True,'DDD reports one anonymous delivery per clip with independent reply and playback outcomes')
    render(admin)
    assert 'previous_choice' not in briefs(site)[-1]
    check(True,'a coarse answer follows only its account across logins and only valid published picks are accepted')
    settings(admin,False)
    assert not other.json(stage,vote)['accepted']
    none=render(other)
    assert not {'interactive','responses'}.intersection(none) and 'previous_choice' not in briefs(site)[-1]
    assert none['actions'] and 'dialogue' not in none
    option=none['actions'][0]
    disabled=dict(vote,id=none['id'],cta=True,choice=option['id'],track=option['track'])
    assert not other.json(stage,disabled)['accepted']
    settings(admin,True)
    assert not other.json(stage,disabled)['accepted']
    other.json('api/privacy.php',dict(action='clear_history',confirmed=True))
    assert not other.json(stage,dict(target,event='shown'))['accepted']
    reset=render(other)
    assert 'previous_choice' not in briefs(site)[-1]
    cli(site, "sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    assert not other.json(stage,dict(answer,id=reset['id']))['accepted']
    cli(site, "sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>true]);")
    check(True,'turning off replies preserves playback links only, privacy reset revokes earlier receipts and answers')
    admin.json(studio,dict(action='listener_settings',enabled=True,confirmed=True,format='short',direction={'topic':'invitation','sourcing':'new'}))
    runtime.write_text(source)


def live(site,base,browser):
    page=browser.new_page(viewport={'width':320,'height':690},is_mobile=True,has_touch=True,service_workers='block')
    errors=[]
    page.on('pageerror',lambda err:errors.append(str(err)))
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',data={'action':'login','email':'listener@example.invalid','password':'fixture-only-password'},headers={'X-CSRF-Token':csrf}).ok
    page.goto(base)
    with page.expect_response(lambda res:res.url.endswith('/'+stage) and res.request.method=='POST' and
                              res.request.post_data_json['action']=='message',timeout=20000) as submitted:
        page.locator('#hero [data-action=toggle]').tap()
    f['finish_render'](site,submitted.value.json()['job'])
    choices=page.locator('#hero .stage-choices')
    expect(choices).to_be_visible(timeout=12000)
    page.wait_for_function("document.querySelector('#hero .runway-film')?.currentTime>.4")
    assert page.evaluate("""()=>{
        const rect=s=>document.querySelector(s).getBoundingClientRect();
        const controls=rect('#hero .stage-film-controls');
        return controls.top>=rect('#hero .stage-toggle').bottom && controls.bottom<rect('#player').top &&
            controls.left>=0 && controls.right<=innerWidth;
    }""")
    if os.getenv('SF_RUNWAY_CAPTURE'):page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-choices.png')
    button=choices.locator('button').last
    title=button.get_attribute('title').split(' · ',1)[1]
    expect(button).to_contain_text(title)
    track=button.get_attribute('data-track')
    with page.expect_response(lambda res:res.url.endswith('/'+stage) and res.request.post_data_json.get('event')=='answered') as saved:
        button.tap()
    assert saved.value.json()['accepted']
    assert saved.value.request.post_data_json['track']==track
    expect(choices).to_have_count(0)
    expect(page.locator('#hero [data-action=stage]')).to_have_attribute('aria-expanded','false')
    expect(page.locator('#playing')).to_contain_text(title,timeout=8500)
    page.wait_for_function("!document.getElementById('persistentAudio').paused&&!document.querySelector('.song-message')")
    assert not errors,errors
    page.close()
    check(True,'touching a response on a 320px stage closes the video and starts the exact selected song')


def portrait(site,base,browser):
    subprocess.run(['ffmpeg','-loglevel','error','-i',str(site/'test.mp4'),'-f','lavfi','-i','anullsrc=r=44100:cl=mono',
                    '-shortest','-c:v','copy','-c:a','aac','-movflags','+faststart',str(site/'portrait.mp4')],check=True)
    page=browser.new_page(service_workers='block')
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    errors=[]
    page.on('pageerror',lambda err:errors.append(str(err)))
    page.goto(base)
    page.evaluate("""()=>{
        const frame=document.createElement('aside'),panel=document.createElement('div');
        frame.className='song-message in-stage';panel.className='stage-film-controls';
        document.getElementById('hero').append(frame);frame.append(panel);
        const music=document.getElementById('persistentAudio');
        window.finished=[];
        document.getElementById('hero').onclick=event=>{
            event.stopPropagation();
            if(window.clip)return;
            window.clip=SFRunwayVideo.message(frame,panel,{video:'portrait.mp4',kind:'avatar',leadIn:'test.mp4',audio:'',line:'Sample'},
                music,reason=>{finished.push(reason);clip.destroy();});
        };
    }""")
    page.locator('#hero').click(position={'x':12,'y':12})
    page.wait_for_function("document.querySelector('.runway-intro.on')?.currentTime>.05")
    assert page.evaluate("""()=>{
        const main=document.querySelector('.runway-avatar'),shot=document.querySelector('.runway-intro');
        return !main.paused && !main.muted && shot.muted && main===clip.driver() && getComputedStyle(main).objectPosition.startsWith('50%');
    }""")
    page.wait_for_function("!document.querySelector('.runway-intro') && clip.driver().currentTime>2.5")
    assert page.evaluate("!clip.driver().paused && !finished.length")
    page.wait_for_function('finished.length===1')
    assert page.evaluate("finished[0]==='completed' && !document.querySelector('#hero video[src]')")
    assert not errors,errors
    page.close()
    check(True,'one embedded avatar clock and one muted opening, centered crop, early cut and complete media cleanup')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site=Path(temp)
        seed(site)
        cli(site,"require_once SF_ROOT.'/api/fulfillment-core.php';sf_fulfillment_ensure_schema();")
        with server(site) as base:
            api(site,base)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:
                    live(site,base,browser)
                    portrait(site,base,browser)
                finally:browser.close()
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)', (site/'php.log').read_text())
