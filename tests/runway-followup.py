"""Video replies, listening continuity and the optional, private Agent draft. Local providers only."""
import json
import os
import re
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright
from streaming_phase_three import login

r = runpy.run_path(str(Path(__file__).with_name('runway-responses.py')))
f = r['f']
seed, cli, server, Client, launch, check, calls, briefs, stage, studio = [
    r[k] for k in ('seed','cli','server','Client','launch','check','calls','briefs','stage','studio')]


def prepare(site, base):
    admin = Client(base)
    admin.login('artist')
    admin.json(studio, f['settings'])
    admin.json(studio,dict(action='listener_settings',enabled=True,confirmed=True,format='short',
                           direction={'topic':'question','sourcing':'new'}))
    r['settings'](admin,True)
    runtime = site/'api/agent-runtime.php'
    runtime.write_text(runtime.read_text().replace("    $angle=$brief['liked_song']", """
    if(in_array('Lyrics',$brief['response_options']??[],true))
        $copy='what caught your ear first, the lyrics or the melody?';
    $angle=$brief['liked_song']"""))
    return admin


def offline(site):
    invalid = cli(site,"""
        require_once SF_ROOT.'/api/runway-hero.php';
        foreach(SF_RUNWAY_FORMATS as $id=>$format){
            $brief=['format'=>$id,'min_words'=>$format['minWords']-1,'max_words'=>$format['maxWords']-1,
                'max_characters'=>$format['maxCharacters']-6,'direction'=>['topic'=>'auto'],
                'lyrics'=>'water sample','recent_lyrics'=>['river fixture']];
            foreach(SF_RUNWAY_RESPONSES as $choice=>[$label,$context]){
                $takes=sf_runway_answer_takes($brief+['previous_choice'=>$context],'Dave');
                if(!$takes||($choice==='lyrics'&&!str_contains($takes[0],'water')))echo "$id $choice ";
            }
            foreach([['Lyrics','Melody','Both'],['Go acoustic','Turn it up','Surprise me'],
                ['Go acoustic','More like this'],['Turn it up','More like this']] as $options){
                if(!sf_runway_answer_takes($brief+['response_options'=>$options],'Dave'))echo "$id $options[0] ";
            }
        }
    """)
    assert not invalid,invalid
    check(True,'validated reply cues in all durations, including imagery shared across songs')


def browser_flow(site,base,browser):
    context = browser.new_context(viewport={'width':320,'height':690},is_mobile=True,has_touch=True,service_workers='block')
    errors, sent = [], []
    def guard(route):
        req=route.request
        if not req.url.startswith(base+'/'):
            route.abort()
        elif req.method=='POST' and '/api/agent-chat.php' in req.url:
            sent.append(req.url)
            route.abort()
        else:
            route.continue_()
    context.route('**/*',guard)
    context.on('page',lambda p:p.on('pageerror',lambda e:errors.append(str(e))))
    page=context.new_page()
    login(page,base,'artist')
    page.goto(base)
    with page.expect_response(lambda res:res.url.endswith('/'+stage) and res.request.method=='POST' and
                              res.request.post_data_json['action']=='message',timeout=24000) as submitted:
        page.locator('#hero [data-action=toggle]').tap()
    f['finish_render'](site,submitted.value.json()['job'])
    answer=page.locator('#hero .stage-choices button',has_text='Lyrics')
    expect(answer).to_be_visible(timeout=15000)
    initial=(calls(site),briefs(site))
    title=answer.locator('small').text_content()
    assert title and title!='Daily Delusions'
    answer.tap()
    card=page.locator('.stage-reply')
    expect(card).to_be_visible(timeout=9500)
    expect(card).to_contain_text(title)
    expect(page.locator('#playing')).to_contain_text(title)
    expect(card).to_contain_text('opening line')
    page.wait_for_function("!document.getElementById('persistentAudio').paused&&!document.querySelector('.song-message')")
    assert page.evaluate("""()=>{
        const card=document.querySelector('.stage-reply').getBoundingClientRect();
        return card.left>=0&&card.right<=innerWidth&&card.bottom<document.getElementById('player').getBoundingClientRect().top;
    }""")
    if os.getenv('SF_RUNWAY_CAPTURE'):page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-followup.png')
    link=card.locator('a')
    href=link.get_attribute('href')
    assert re.fullmatch(r'\?view=agent#video-reply=[0-9a-f]{32}',href),href
    with context.expect_page() as opened:
        link.tap()
    agent=opened.value
    expect(agent.locator('#chatInput')).to_have_value(re.compile('lyrics.*'+re.escape(title)),timeout=15000)
    expect(agent.locator('#chatInput')).to_be_visible()
    assert agent.url==base+'/?view=agent'
    agent.locator('#chatInput').fill('My own question')
    assert not sent and not errors,(sent,errors)
    assert initial==(calls(site),briefs(site))
    csrf=agent.request.get(base+'/api/auth.php').json()['csrf']
    repeat=agent.request.post(base+'/'+stage,data=dict(action='agent_draft',owner=1,ticket=href.split('=')[-1]),
                              headers={'X-CSRF-Token':csrf})
    assert repeat.json()['draft'] is None
    context.close()
    check(True,'320px personal follow-up, continuing queue, single-use editable Agent draft and no additional calls')


def access(site,base,admin):
    second,user=Client(base),Client(base)
    second.login('artist')
    user.login('listener')
    def reply(client):
        start,event=f['record'](site,client)
        event('progress',7.2,7.2)
        job=client.json(stage,start)['job']
        query=dict(action='message',owner=start['owner'],id=job['id'])
        for _ in range(6):
            if f['poll'](site,client,query)['state']=='waiting':break
        event('complete',14,14)
        job=client.json(stage,query)['job']
        pick=job['responses']['choices'][0]
        vote=dict(query,action='engage',event='answered',choice=pick['id'],track=pick.get('track'))
        answer=client.json(stage,vote)
        assert answer['accepted'] and answer['reply']['track']==(pick.get('track') or 'song-0')
        assert 'reply' not in client.json(stage,vote)
        return answer['reply']
    assert 'ticket' not in reply(user)
    target=reply(admin)
    req=dict(action='agent_draft',ticket=target['ticket'],owner=1)
    assert not second.json(stage,req)['draft']
    assert not user.json(stage,dict(req,owner=2))['draft']
    assert not admin.json(stage,dict(req,ticket=['invalid']))['draft']
    r['settings'](admin,False)
    assert not admin.json(stage,req)['draft']
    r['settings'](admin,True)
    draft=admin.json(stage,req)['draft']
    assert 'Daily Delusions' in draft and 'Artist' not in draft and 'song-' not in draft
    assert not admin.json(stage,req)['draft']
    expired=dict(req,ticket=reply(admin)['ticket'])
    cli(site,"""require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_update(static function(&$s){foreach($s['responseReceipts'] as &$r)if(isset($r['draft']))$r['draft']['until']=time()-1;});""")
    assert not admin.json(stage,expired)['draft']
    revoked=dict(req,ticket=reply(admin)['ticket'])
    admin.json('api/privacy.php',dict(action='clear_history',confirmed=True))
    assert not admin.json(stage,revoked)['draft']
    results=json.loads(cli(site,"require_once SF_ROOT.'/api/runway-hero.php';echo json_encode(sf_runway_outcomes(sf_runway_read()));"))
    assert sum(item['shown'] for item in results['rows'])==sum(item['answered'] for item in results['rows'])==5,results
    assert not any(s in str(results) for s in ['Daily Delusions','song-0',target['ticket'],'Artist','Dave'])
    check(True,'no drafts without Agent access, session ownership, valid receipt and retained listening consent')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site=Path(temp)
        seed(site)
        cli(site,"require_once SF_ROOT.'/api/fulfillment-core.php';sf_fulfillment_ensure_schema();")
        offline(site)
        with server(site) as base:
            admin=prepare(site,base)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:browser_flow(site,base,browser)
                finally:browser.close()
            access(site,base,admin)
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)', (site/'php.log').read_text())
