"""Real end-of-song and private replay choices, with a local writer and silent test video."""
import json
import os
import re
import runpy
import subprocess
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

library = runpy.run_path(str(Path(__file__).with_name('runway-library-ui.py')))
messages, server, Client, launch, check, studio, stage, costs = [
    library[k] for k in ('messages', 'server', 'Client', 'launch', 'check', 'studio', 'stage', 'costs')]
question = 'should we go acoustic next or turn it up a little?'
choices = [
    dict(id='acoustic', label='Keep it acoustic', track='song-2', title='Line In The Water'),
    dict(id='electric', label='Play it louder', track='song-1', title='Slow Death V2'),
]
buttons = '#hero .stage-song-actions button[data-track]'


def fixture(site):
    messages['seed'](site)
    path = site/'data/catalog.json'
    songs = json.loads(path.read_text())
    songs[0]['title'] = 'Earth Girl'
    songs[1].update(title=choices[1]['title'], mood=['electric'])
    songs[2].update(title=choices[0]['title'], genre='Acoustic')
    path.write_text(json.dumps(songs))
    # Return distinct labels that cannot come from the local fallback. Only
    # opaque aliases from the actual brief can link them to the catalog.
    runtime = site/'api/agent-runtime.php'
    response = """
    $keys=[];
    foreach($brief['song_options'] as $key=>$item)$keys[$item['title']]=$key;
    return $reply(json_encode(['lines'=>['should we go acoustic next or turn it up a little?'],
        'topic'=>'invitation','motion'=>'The camera pulls back steadily through the foreground.',
        'actions'=>[[
            ['song'=>$keys['Line In The Water'],'cue'=>'acoustic','label'=>'Keep it acoustic'],
            ['song'=>$keys['Slow Death V2'],'cue'=>'electric','label'=>'Play it louder']
        ]]]));
    """
    runtime.write_text(runtime.read_text().replace("    $copy=$brief['liked_song']", response+"    $copy=$brief['liked_song']"))
    if os.getenv('SF_RUNWAY_CAPTURE'):
        subprocess.run(['ffmpeg', '-loglevel', 'error', '-loop', '1', '-i', str(site/'assets/images/streaming-sunset.webp'),
                        '-t', '5', '-vf', 'scale=1086:362', '-pix_fmt', 'yuv420p', '-threads', '2', '-c:v', 'libx264',
                        '-movflags', '+faststart', '-y', str(site/'test.mp4')], check=True)


def capture(page, name):
    if os.getenv('SF_RUNWAY_CAPTURE'):
        page.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-'+name+'.png')


def controls(page, name, replay=False):
    group = page.locator(buttons)
    expect(group).to_have_count(2)
    for index, row in enumerate(choices):
        button = group.nth(index)
        expect(button).to_have_attribute('data-track', row['track'])
        expect(button).to_contain_text(row['label'])
        expect(button).to_contain_text(row['title'])
        expect(button).to_have_accessible_name(re.compile(re.escape(row['title'])))
    frame = page.locator('#hero .song-message')
    expect(frame.locator('.runway-line')).to_contain_text(question)
    gear = frame.locator('.stage-settings')
    expect(gear).to_be_visible()
    expect(gear).to_have_accessible_name('Video settings')
    expect(gear).to_have_attribute('aria-haspopup', 'dialog')
    expect(frame.locator('.stage-settings-dialog,.stage-mute,.stage-skip').filter(visible=True)).to_have_count(0)
    page.wait_for_function("""()=>{
        const hero=document.querySelector('#hero.stage-open');
        return hero?.querySelector('.runway-film.on') && !hero.getAnimations({subtree:true})
            .some(a=>a.playState==='running' && a.effect.getTiming().iterations!==Infinity);
    }""", timeout=4000)
    capture(page, name)
    assert page.evaluate("""replay=>{
        const rect=q=>document.querySelector(q).getBoundingClientRect();
        const frame=rect('#hero'), caption=rect('.song-message .runway-line');
        const ctas=rect('.stage-song-actions'), player=rect('#player');
        const visible=[...document.querySelectorAll('.stage-song-actions button,.song-message .stage-settings,#hero .stage-toggle')];
        const targets=visible.map(el=>el.getBoundingClientRect());
        return ctas.top>=caption.bottom-1 && ctas.bottom<=frame.bottom &&
            (!replay || ctas.bottom<=rect('#hero .stage-library').top+1) &&
            rect('.song-message .stage-settings').bottom<=caption.top &&
            targets.every((r,i)=>r.width>0 && r.height>0 && r.top>=frame.top && r.bottom<=player.top &&
                r.left>=0 && r.right<=innerWidth &&
                visible[i].contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2)) &&
                targets.every((s,j)=>j===i||r.right<=s.left||s.right<=r.left||r.bottom<=s.top||s.bottom<=r.top)) &&
            document.documentElement.scrollWidth<=innerWidth+1;
    }""", arg=replay), name
    return gear


def settings(page, gear, mobile):
    if mobile:
        gear.tap()
    else:
        gear.press('Enter')
    dialog = page.locator('#hero dialog.stage-settings-dialog')
    expect(dialog).to_be_visible()
    expect(dialog).to_have_accessible_name('Video settings')
    expect(dialog.get_by_role('button', name='Mute voice', exact=True)).to_be_visible()
    expect(dialog.get_by_role('button', name='Skip video', exact=True)).to_be_visible()
    assert dialog.evaluate("""el=>{
        const r=el.getBoundingClientRect();
        return el.matches(':modal') && el.contains(document.activeElement) &&
            r.left>=0 && r.right<=innerWidth && r.top>=0 && r.bottom<=innerHeight &&
            el.scrollWidth<=el.clientWidth+1;
    }""")
    return dialog


def stage_request(action, **fields):
    return lambda res: (res.url.endswith('/'+stage) and res.request.method=='POST' and
                        all(res.request.post_data_json.get(k)==v for k,v in dict(action=action,**fields).items()))


def playing(page, selected, starts, count):
    expect(page.locator('#hero [data-action=stage]')).to_have_attribute('aria-expanded', 'false', timeout=13000)
    expect(page.locator('#playing')).to_contain_text(selected['title'])
    page.wait_for_function("""()=>{
        const song=document.querySelector('#persistentAudio');
        return !song.paused && song.currentTime>.7 && !document.querySelector('.song-message');
    }""", timeout=6000)
    music = page.evaluate('musicEvents')
    assert len(starts)==count and starts[-1]==selected['track'], starts
    assert music.count('play')==count and music.count('ended')==1, music


def scenario(site, base, browser, mobile):
    page, actions, errors = library['session'](browser, base, account='listener' if mobile else 'artist', mobile=mobile)
    if mobile:
        page.set_viewport_size({'width': 355, 'height': 768})
        page.emulate_media(color_scheme='light')
    name = 'mobile' if mobile else 'desktop'
    starts, answers = [], []

    def observe(req):
        if req.method != 'POST':
            return
        if req.url.endswith('/api/listening.php') and req.post_data_json['event_type']=='start':
            starts.append(req.post_data_json['track_id'])
        if req.url.endswith('/'+stage) and req.post_data_json.get('event')=='answered':
            answers.append(req.post_data_json)

    page.on('request', observe)
    page.goto(base)
    if not mobile:
        page.locator('#player [data-action=queue]').click()
        upcoming = page.locator('.queue-items [aria-current] + .song strong').text_content()
        next_song = page.evaluate("""title=>{
            const t=JSON.parse(document.getElementById('library').textContent).tracks.find(t=>t.title===title);
            return {title, track:t.id};
        }""", upcoming)
        page.keyboard.press('Escape')
    with page.expect_response(stage_request('message'), timeout=22000) as render:
        library['start_song'](page)
    job = render.value.json()['job']
    assert 'actions' not in job
    messages['finish_render'](site, job)
    before = costs(site)
    expect(page.locator('#hero .runway-line')).to_be_visible(timeout=15000)
    gear = controls(page, name+'-live')
    dialog = settings(page, gear, mobile)
    capture(page, name+'-settings')
    if mobile:
        mute = dialog.locator('.stage-mute')
        mute.tap()
        expect(mute).to_have_accessible_name('Unmute voice')
        assert page.evaluate('speech.muted && !persistentAudio.muted')
        mute.tap()
        expect(mute).to_have_accessible_name('Mute voice')
        assert page.evaluate('!speech.muted && !persistentAudio.muted')
        dialog.locator('.stage-settings-close').tap()
        expect(dialog).to_be_hidden()
        with page.expect_response(stage_request('engage', event='answered')) as answer:
            page.locator(buttons).first.tap()
        assert answer.value.json()['accepted'], answer.value.text()
        assert len(answers)==1 and answers[0]['choice']==choices[0]['id'] and answers[0]['track']==choices[0]['track']
        playing(page, choices[0], starts, 2)
        check(True, '355px listener sees and can act on the writer’s acoustic selection during playback')
    else:
        # A settings popup must never outlive playback or obstruct the grace period.
        page.wait_for_function("!document.querySelector('#hero video')", timeout=9000)
        expect(page.locator('.stage-settings-dialog,.stage-settings')).to_have_count(0)
        expect(page.locator(buttons)).to_have_count(2)
        playing(page, next_song, starts, 2)
        assert not answers, answers
        check(True, 'unanswered question remains briefly after the video and automatically continues the queue once')
    item = library['open_library'](page, mobile)[job['id']]
    assert item['actions']==choices, item
    library['select'](page, item, mobile)
    gear = controls(page, name+'-replay', True)
    if mobile:
        page.set_viewport_size({'width': 320, 'height': 640})
        controls(page, name+'-narrow', True)
        dialog = settings(page, gear, True)
        page.touchscreen.tap(4, 4)
        expect(dialog).to_be_hidden()
        page.locator(buttons).last.tap()
    else:
        dialog = settings(page, gear, False)
        page.keyboard.press('Escape')
        expect(dialog).to_be_hidden()
        expect(gear).to_be_focused()
        page.locator(buttons).first.press('Enter')
    playing(page, choices[1 if mobile else 0], starts, 3)
    expect(page.locator('.stage-settings-dialog,.stage-settings')).to_have_count(0)
    assert costs(site)==before and actions.count('prepare')==1 and actions.count('played')==2, actions
    assert len(answers)==int(mobile) and not errors, (answers, errors)
    page.close()
    check(True, name+' replay keeps both song choices and starts the chosen track once without another answer or provider request')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        fixture(site)
        with server(site) as base, sync_playwright() as pw:
            admin = Client(base)
            admin.login('artist')
            admin.json(studio, messages['settings'])
            admin.json(studio, dict(action='listener_settings', enabled=True, confirmed=True, format='short',
                                    direction={'topic':'invitation','sourcing':'new'}))
            admin.json('admin/api/runway-quality.php', dict(action='settings', mode='cinematic', interactions=True, adaptive=False))
            browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                scenario(site, base, browser, True)
                scenario(site, base, browser, False)
            finally:
                browser.close()
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)', (site/'php.log').read_text())
