"""Exercise the real listener UI, catalog and queue with local, intercepted providers."""
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import sync_playwright, expect

ui = runpy.run_path(str(Path(__file__).with_name('runway-conversation-ui.py')))
f, suite, seed, cli, server, launch, check, stage, login = [
    ui[name] for name in ('f','suite','seed','cli','server','launch','check','stage','login')]


def capture(p, suffix):
    prefix = os.getenv('SF_RUNWAY_CAPTURE')
    if prefix:
        p.screenshot(path=prefix+'-'+suffix+'.png')


def listener(base, browser, mobile=False,account="listener"):
    page = browser.new_page(viewport={'width':320, 'height':690} if mobile else {'width':1280, 'height':820},
                            is_mobile=mobile, has_touch=mobile, service_workers='block')
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    errors=[]
    page.on('pageerror',lambda error:errors.append(str(error)))
    page.set_default_timeout(10000)
    login(page,base,account)
    page.goto(base)
    return page, errors


def actions(action, **fields):
    return lambda response: (response.url.endswith('/'+stage) and response.request.method=='POST'
        and all(response.request.post_data_json.get(key)==value for key,value in dict(action=action,**fields).items()))


def sessions(site,base,browser):
    page, errors=listener(base,browser)
    initial=f['calls'](site)
    page.locator('#rail [data-go=sessions]').click()
    expect(page.locator('.session-themes article')).to_have_count(6)
    expect(page.locator('[data-theme=demos]')).to_be_disabled()
    capture(page,'session-list')
    page.locator('[data-action=preferences]').click()
    memory=page.locator('#listening-preferences [name=memory]')
    expect(memory).not_to_be_checked()
    memory.check()
    group=page.locator('select[name=preference]').filter(has=page.locator('option[value=lyrics]'))
    group.select_option('lyrics')
    capture(page,'session-taste')
    with page.expect_response(actions('journey',op='save')) as save:
        page.locator('#listening-preferences [type=submit]').click()
    profile=save.value.json()['journey']
    assert profile['preferences']==['lyrics'] and profile['memory']
    assert initial==f['calls'](site)
    check(True,'signed-in listener can select an explicit preference and opt into learning without a render')
    with page.expect_response(actions('journey',op='start')) as start:
        page.locator('[data-theme=acoustic]').click()
    data=start.value.json()['journey']
    assert data['active']['id']=='acoustic' and len(data['tracks'])>1
    page.wait_for_function("!document.querySelector('audio').paused&&document.querySelector('audio').currentTime>.2")
    page.locator('#play').click()
    assert page.evaluate("document.querySelector('audio').paused")
    page.goto(base+'/#sessions')
    page.reload()
    expect(page.locator('.session-active')).to_contain_text('The Acoustic Session')
    assert page.evaluate("document.querySelector('audio').paused")
    page.set_viewport_size({'width':320,'height':690})
    capture(page,'session-resume')
    assert page.evaluate('document.body.scrollWidth<=innerWidth')
    page.locator('[data-session=resume]').click()
    page.wait_for_function("!document.querySelector('audio').paused&&document.querySelector('audio').currentTime>.2")
    page.locator('#play').click()
    page.locator('.mast [data-action=menu]').click()
    page.locator('#sheet [data-go=sessions]').click()
    page.locator('[data-session=stop]').click()
    expect(page.locator('.session-active')).to_have_count(0)
    page.locator('#profile').click()
    page.locator('#sheet [data-action=preferences]').click()
    expect(group).to_have_value('lyrics')
    expect(memory).to_be_checked()
    page.once('dialog',lambda dialog:dialog.accept())
    with page.expect_response(actions('journey',op='clear')) as cleared:
        page.locator('.session-forget').click()
    after=cleared.value.json()['journey']
    assert not any(after[k] for k in ('memory','active','learning','preferences'))
    assert not errors, errors
    page.close()
    assert initial==f['calls'](site)
    check(True,'session starts only after selection, survives reload, can resume or stop on mobile, and a reset forgets preferences')


def publish(admin):
    endpoint='admin/api/artist-knowledge.php'
    for n in (0,1):
        id='song-'+str(n)
        info=admin.json(endpoint+'?id='+id)['knowledge']
        admin.json(endpoint,dict(action='publish',id=id,revision=info['revision'],
            trackRevision=info['trackRevision'],confirmed=True,
            notes=dict(story='This recording began with a sketch of the night sky.',
                production='A spare acoustic take.',moments=[dict(seconds=7,label='The guitar changes',question='What changes here?')])))


def discoveries(site,base,browser,mobile):
    page,errors=listener(base,browser,mobile,'listener' if mobile else 'artist')
    with page.expect_response(actions('message'),timeout=22000) as submitted:
        page.locator('#hero [data-action=toggle]').click()
    first=submitted.value.json()['job']
    f['finish_render'](site,first)
    reply=page.locator('#hero .stage-reply-open')
    expect(reply).to_be_visible(timeout=15000)
    reply.click()
    chat=page.locator('#hero .stage-chat')
    play=chat.get_by_role('button',name='Play song',exact=True)
    expect(play).to_be_visible()
    if mobile:capture(page,'start-chat')
    with page.expect_response(actions('journey_event',event='story')) as story:
        chat.get_by_role('button',name='Behind the song').click()
    assert story.value.json()['accepted']
    expect(page.locator('.session-story')).to_contain_text('sketch of the night sky')
    expect(page.locator('.session-story [data-moment]')).to_contain_text('The guitar changes')
    if mobile:capture(page,'story')
    page.locator('#sheet [data-action=close]').click()
    with page.expect_response(actions('conversation')) as answer:
        chat.locator('.stage-chat-picks').get_by_text('Lyrics',exact=True).click()
    journey=answer.value.json()['dialogue']['journey']
    rec=journey['recommendation']
    assert rec and rec['id']!='song-0' and journey['discovery'],journey
    details=chat.locator('.stage-recommend')
    expect(details).to_contain_text(rec['title'])
    details.locator('summary').click()
    expect(details).to_contain_text('The guitar changes')
    expect(play).to_be_visible()
    assert page.evaluate('document.body.scrollWidth<=innerWidth')
    capture(page,'recommendation'+('-mobile' if mobile else ''))
    if mobile:
        with page.expect_response(actions('journey_event',event='accept',track=rec['id'])) as accept:
            details.get_by_text('Play next',exact=True).click()
        assert accept.value.json()['accepted']
        expect(chat.locator('.stage-chat-head strong')).to_contain_text(rec['title'])
        assert page.evaluate('document.getElementById("persistentAudio").ended')
        details.locator('summary').click()
        with page.expect_response(actions('journey_event',event='jump',track=rec['id'],seconds=7)) as hit:
            details.get_by_text('Jump to 0:07',exact=True).click()
        title=rec['title']
    else:
        with page.expect_response(actions('journey_event',event='dismiss')) as dismissed:
            details.get_by_text('Not now',exact=True).click()
        assert dismissed.value.json()['accepted']
        expect(details).to_be_hidden()
        expect(play).to_be_visible()
        chat.get_by_role('button',name='Behind the song').click()
        with page.expect_response(actions('journey_event',event='jump',track='song-0',seconds=7)) as hit:
            page.locator('.session-story [data-moment]').click()
        title='Daily Delusions'
    assert hit.value.json()['accepted']
    page.wait_for_function('!document.getElementById("persistentAudio").paused&&document.getElementById("persistentAudio").currentTime>=7&&!document.querySelector(".song-message")')
    expect(page.locator('#playing')).to_contain_text(title)
    expect(page.locator('#hero [data-action=stage]')).to_have_attribute('aria-expanded','false')
    question=page.locator('.stage-discovery')
    expect(question).to_have_count(0)
    if mobile:
        page.wait_for_function('document.getElementById("persistentAudio").currentTime>=8')
        page.locator('#play').click()
        page.wait_for_timeout(1500)
        expect(question).to_have_count(0)
        page.locator('#play').click()
        expect(question).to_contain_text('What changes here?',timeout=8500)
        assert page.evaluate('document.getElementById("persistentAudio").currentTime>=12&&!document.getElementById("persistentAudio").paused')
        capture(page,'question-mobile')
        question.get_by_role('button',name='Dismiss question').click()
        expect(question).to_have_count(0)
        assert page.evaluate('!document.getElementById("persistentAudio").paused')
        check(True,'artist question appears after listening to the cue, dismissing it never interrupts the song')
    else:
        page.locator('#player [data-action=next]').click()
        page.wait_for_function('document.getElementById("persistentAudio").currentTime>5.1&&document.getElementById("persistentAudio").currentTime<7')
        expect(question).to_have_count(0)
        check(True,'skipping the marked recording cancels its question')
    assert not errors,errors
    page.close()
    check(True,'mobile queue and jump to an approved mark on the new recording' if mobile else
               'desktop dismiss, story and replay the just finished recording at the artist’s mark')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site=Path(temp)
        seed(site)
        cli(site,"require_once SF_ROOT.'/api/fulfillment-core.php';sf_fulfillment_ensure_schema();")
        with server(site) as base:
            admin=suite['prepare'](site,base)
            publish(admin)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:
                    sessions(site,base,browser)
                    discoveries(site,base,browser,True)
                    discoveries(site,base,browser,False)
                finally:browser.close()
