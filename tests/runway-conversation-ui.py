"""Real player, private stage and queue handoff. Only local provider and speech fixtures."""
import os
import re
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright
from streaming_phase_three import login

suite=runpy.run_path(str(Path(__file__).with_name('runway-followup.py')))
f,seed,cli,server,launch,check,stage=[
    suite[k] for k in ('f','seed','cli','server','launch','check','stage')]


def paused_offer(site,base,browser):
    # A listener may pause the next track before opening a late video. Closing
    # alone preserves that pause. An explicit Play song must still resume it.
    (site/'late.html').write_text("""<!doctype html><audio></audio><button>Play song</button>
        <script src="assets/js/player-playback-lifecycle.js"></script>
        <script src="assets/js/vp3-music-player.js"></script>
        <script src="assets/js/streaming-player.js"></script>""")
    page=browser.new_page(service_workers='block')
    page.goto(base+'/late.html')
    page.evaluate("""()=>{
        const audio=document.querySelector('audio');
        const song={id:'test',title:'Fixture',audio:'assets/audio/brief.mp3'};
        const player=StonefellowStreamingPlayer.create({audio,catalog:[song],preview:()=>false,
            update(){},tick(){},notify(){}});
        window.starts=0;
        audio.onplaying=()=>starts++;
        player.playMessage(()=>Promise.resolve());
        document.querySelector('button').onclick=()=>player.playMessage(signal=>{
            player.messageSong(signal,true);
            return Promise.resolve();
        });
    }""")
    assert page.evaluate("document.querySelector('audio').paused&&starts===0")
    page.locator('button').click()
    page.wait_for_function("document.querySelector('audio').currentTime>.1",timeout=4500)
    assert page.evaluate('starts===1')
    page.close()
    check(True,'closing a late offer retains pause, Play song starts a previously paused player once')


def scenario(site,base,browser,mobile):
    page=browser.new_page(viewport={'width':320,'height':690} if mobile else {'width':1370,'height':810},
                          is_mobile=mobile,has_touch=mobile,service_workers='block')
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    errors,events,posts=[],[],[]
    page.on('pageerror',lambda error:errors.append(str(error)))
    def observe(req):
        if req.method!='POST':return
        if req.url.endswith('/api/listening.php'):events.append(req.post_data_json['event_type'])
        if req.url.endswith('/'+stage):posts.append(req.post_data_json)
    page.on('request',observe)
    # No microphone or network speech service. The transcript must remain editable.
    page.add_init_script("""(()=>{
        window.micStarts=0;
        window.SpeechRecognition=class {
            start(){
                micStarts++;
                queueMicrotask(()=>this.onresult({results:[[{transcript:'the echo'}]]}));
            }
            abort(){}
        };
    })()""")
    login(page,base,'listener' if mobile else 'artist')
    page.goto(base)
    def matches(action,exclude=''):
        return lambda res:res.url.endswith('/'+stage) and res.request.method=='POST' and (
            res.request.post_data_json.get('action')==action and res.request.post_data_json.get('id')!=exclude)
    with page.expect_response(matches('message'),timeout=20000) as submitted:
        page.locator('#hero [data-action=toggle]').click()
    first=submitted.value.json()['job']
    f['finish_render'](site,first)
    primary=page.locator('#hero .stage-film-controls')
    play=page.get_by_role('button',name='Play song',exact=True)
    expect(primary.locator('.stage-reply-open')).to_be_visible(timeout=13000)
    expect(play).to_be_visible()
    if mobile:
        page.wait_for_function("document.querySelector('.runway-film')?.currentTime>.3")
    else:
        # The unattended queue must still offer a short grace period for a reply.
        page.wait_for_function("!document.querySelector('#hero video')")
    if mobile:
        primary.locator('.stage-reply-open').click()
    else:
        # A quick answer can become the first chat turn without asking twice.
        primary.locator('.stage-choices').get_by_text('Melody',exact=True).click()
        with page.expect_response(matches('conversation')) as answer:
            primary.locator('.stage-reply-open').click()
    chat=page.locator('#hero .stage-chat')
    expect(chat).to_be_visible()
    expect(play).to_be_visible()
    assert page.evaluate("""()=>{
        const r=document.querySelector('.stage-chat').getBoundingClientRect();
        return r.top>=document.querySelector('.mast').getBoundingClientRect().bottom&&r.left>=0&&r.right<=innerWidth&&r.bottom<document.getElementById('player').getBoundingClientRect().top
            &&document.getElementById('persistentAudio').ended&&!micStarts;
    }""")
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+('-chat-mobile' if mobile else '-chat')+'.png')
    if mobile:
        favorite=chat.locator('[data-action=like]')
        expect(favorite).to_have_attribute('data-id','song-0')
        pressed=favorite.get_attribute('aria-pressed')
        favorite.click()
        expect(favorite).to_have_attribute('aria-pressed','false' if pressed=='true' else 'true')
        chat.locator('[data-action=add]').click()
        expect(page.locator('#playlist')).to_be_visible()
        page.locator('#sheet [data-action=close]').click()
        expect(chat).to_be_visible()
        with page.expect_response(matches('conversation')) as answer:
            chat.locator('.stage-chat-picks').get_by_text('Melody',exact=True).click()
    turn=answer.value.json()['dialogue']
    assert turn['turn']==1 and not turn['ready'] and turn['videoReplies'],turn
    if not mobile:assert turn['writer']=='openai',turn
    expect(chat.locator('.stage-chat-log')).to_contain_text(turn['message'])
    expect(play).to_be_visible()
    draft=chat.get_by_role('textbox')
    chat.get_by_role('button',name='Dictate reply').click()
    expect(draft).to_have_value('the echo')
    assert len([p for p in posts if p['action']=='conversation'])==1
    draft.fill('The chorus')
    with page.expect_response(matches('message',first['id']),timeout=15000) as pending:
        with page.expect_response(matches('conversation')) as answer:
            chat.get_by_role('button',name='Send').click()
        result=answer.value.json()
        assert result['dialogue']['ready'] and result['job']['bridge'],result
        expect(chat.locator('progress')).to_be_visible()
    second=pending.value.json()['job']
    if second['state']=='queued':
        second=page.wait_for_event('response',predicate=matches('message',first['id']),timeout=6000).json()['job']
    assert second['id']==result['job']['id'] and second['id']!=first['id']
    turns=[p for p in posts if p['action']=='conversation']
    assert [p['turn'] for p in turns]==[0,1] and turns[1]['text']=='The chorus'
    assert turns[0]['next']==turns[1]['next'] and turns[1]['next']!='song-0'
    expect(play).to_be_visible()
    if mobile:
        play.click()
        page.wait_for_function("!document.getElementById('persistentAudio').paused&&!document.querySelector('.song-message')")
    f['finish_render'](site,second)
    with page.expect_response(matches('message',first['id']),timeout=11000) as delivered:
        pass
    assert delivered.value.json()['job']['state']=='ready'
    if mobile:
        page.wait_for_timeout(2900)
        assert not page.locator('.stage-chat,.song-message,.song-offer').count()
    else:
        page.wait_for_function("document.querySelector('#hero .runway-film')?.currentTime>.2",timeout=8000)
        expect(play).to_be_visible()
        assert page.evaluate("document.getElementById('persistentAudio').ended")
        assert not page.locator('.stage-chat,.stage-reply-open').count()
        page.wait_for_function("!document.getElementById('persistentAudio').paused&&!document.querySelector('.song-message')",timeout=10000)
    expect(page.locator('#hero [data-action=stage]')).to_have_attribute('aria-expanded','false')
    assert page.evaluate("""id=>{
        const tracks=JSON.parse(document.querySelector('#library').textContent).tracks;
        return document.getElementById('playing').textContent.includes(tracks.find(t=>t.id===id).title);
    }""",turns[1]['next'])
    page.wait_for_function("document.getElementById('persistentAudio').currentTime>.65")
    if events.count('start')<2:
        page.wait_for_event('request',predicate=lambda req:req.method=='POST' and
            req.url.endswith('/api/listening.php') and req.post_data_json['event_type']=='start',timeout=5000)
    assert events.count('start')==2 and events.count('complete')==1,events
    played={p['id'] for p in posts if p['action']=='played'}
    assert (second['id'] in played)==(not mobile),played
    assert not errors,errors
    page.close()
    check(True,'mobile mic review, favorite, playlist, Play song during render and no late takeover' if mobile else
          'desktop grace period, two turns, automatic video reply, collapse and a single start of the named next track')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site=Path(temp)
        seed(site)
        cli(site,"require_once SF_ROOT.'/api/fulfillment-core.php';sf_fulfillment_ensure_schema();")
        with server(site) as base:
            admin=suite['prepare'](site,base)
            runtime=site/'api/agent-runtime.php'
            runtime.write_text(runtime.read_text().replace("    $copy=$brief['liked_song']","""
    if(isset($brief['listening_cues']))return $reply(json_encode(['reflection'=>'Listen for the shape of that melody.']));
    $copy=$brief['liked_song']"""))
            admin.json(suite['r']['quality'],dict(action='settings',mode='cinematic',avatarId='',pronunciation='',
                       interactions=True,videoReplies=True,confirmVideoReplies=True,adaptive=False))
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:
                    paused_offer(site,base,browser)
                    scenario(site,base,browser,True)
                    scenario(site,base,browser,False)
                finally:browser.close()
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)', (site/'php.log').read_text())
