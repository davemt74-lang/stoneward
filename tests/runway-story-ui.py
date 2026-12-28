"""Browser coverage for story endings, preference controls and early production.
The fixture's music and movies are local, and the production requests are intercepted.
"""
import os
from pathlib import Path
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

ui = runpy.run_path(str(Path(__file__).with_name('runway-library-ui.py')))
messages, session, server, Client, launch, check = [ui[k] for k in ('messages','session','server','Client','launch','check')]
storage = runpy.run_path(str(Path(__file__).with_name('streaming-listener.py')))
shot = storage['capture']


def verify(site, base, browser, mobile):
    name='mobile' if mobile else 'desktop'
    page, actions, errors = session(browser, base, account='listener', mobile=mobile)
    if mobile: page.set_viewport_size({'width':355,'height':760})
    page.set_default_timeout(8500)
    choices, grants, reports, starts = [], [], [], []
    episode=dict(id='testEpisode',personal=True,gift=True,handoff=True,sponsored=True,state='ready',title='The record shop',
                 video='test.mp4',audio='',poster='assets/images/streaming-sunset.webp',
                 line='I left a little thanks in your inbox. What should we listen to next?',
                 story=dict(title='First take · The record shop',place='The record shop',
                            question='Open your gift or choose our next scene?',
                            choices=[dict(id='open',gift=True,label='Open my gift'),
                                     dict(id='studio',label='Go to the studio'),dict(id='surprise',label='Surprise me')]),
                 actions=[dict(id='s1',label='Play a favorite',track='song-1',title='Earth Girl'),
                          dict(id='s2',label='Play it louder',track='song-2',title='Two Hands Up')])
    auto={**episode,'id':'secondEpisode','gift':False,'personal':False,
          'story':dict(title='Second take',question='Where should we go next?',
                       choices=[dict(id='stay',label='Stay here'),dict(id='surprise',label='Surprise me')])}
    checkpoints=[]
    def stage(route):
        body = route.request.post_data_json
        action=body.get('action')
        if action=='library': return route.fulfill(json=dict(ok=True,items=[episode]))
        if action=='played': return route.fulfill(json=dict(ok=True))
        if action=='gift_watch':
            assert body['step']==len(checkpoints) and body['watch']==('fixture' if checkpoints else '')
            checkpoints.append(body['elapsed'])
            return route.fulfill(json=dict(ok=True,watch='fixture',step=body['step']))
        if action=='gift':
            assert body['step']==len(checkpoints)==2 and body['watch']=='fixture'
            assert checkpoints[0]<checkpoints[1]<body['elapsed']
            grants.append(storage['issue'](site))
            return route.fulfill(json=dict(ok=True,voucher=grants[-1]))
        if action=='story_choice':
            assert set(body)=={'owner','id','choice','action'} and body['owner']==2
            choices.append(body)
            voucher=grants[0] if body['choice']=='open' else None
            return route.fulfill(json=dict(ok=True,accepted=True,voucher=voucher,reply='Next time, we will try a new scene.'))
        if action=='prepare':
            starts.append(reports[-1]['position_seconds'])
            return route.fulfill(json=dict(ok=True,job=dict(id=auto['id'],state='waiting',progress=100)))
        if action=='message': return route.fulfill(json=dict(ok=True,job=auto))
        route.continue_()
    def telemetry(route):
        body=route.request.post_data_json
        response=route.fetch()
        data=response.json()
        if body.get('action')=='begin':
            data['schedule']=dict(start=3,minimum=2.7,enabled=True)
        if body.get('event_type')=='progress':reports.append(body)
        route.fulfill(response=response,json=data)
    page.route('**/api/streaming-stage.php',stage)
    page.route('**/api/listening.php',telemetry)
    page.goto(base)
    storage['partnership'](page,base)
    page.on('dialog',lambda dialog:dialog.accept())
    page.locator('#profile').click()
    page.locator('#sheet [data-action=experience]').click()
    settings=page.locator('#sheet[data-kind=experience]')
    expect(settings.locator('input[name=enabled]')).to_be_checked()
    expect(settings.locator('input[name=review]')).not_to_be_checked()
    settings.locator('input[name=review]').check()
    settings.locator('select[name=frequency]').select_option('often')
    settings.locator('select[name=length]').select_option('short')
    settings.locator('.story-save').click()
    expect(settings.locator('[role=status]')).to_contain_text('saved')
    shot(page,name+'-story-settings')
    settings.locator('.story-reset').click()
    expect(settings.locator('[role=status]')).to_contain_text('new story')
    settings.locator('[name=enabled]').uncheck()
    settings.locator('.story-save').click()
    expect(settings.locator('.story-history')).to_have_count(0)
    settings.locator('[data-action=account]').click()
    page.locator('#sheet [data-action=experience]').click()
    expect(settings.locator('select[name=frequency]')).to_have_value('often')
    expect(settings.locator('select[name=length]')).to_have_value('short')
    expect(settings.locator('[name=enabled]')).not_to_be_checked()
    expect(settings.locator('[name=review]')).to_be_checked()
    settings.locator('[name=enabled]').check()
    settings.locator('[name=review]').uncheck()
    settings.locator('.story-save').click()
    expect(settings.locator('.story-history')).to_be_visible()
    settings.locator('[data-action=close]').click()
    check(True,name+' story memory, consent for frame review, frequency, length, reset and reload')
    ui['open_library'](page,mobile)
    page.locator(ui['tiles']).click()
    buttons=page.locator('.stage-story button')
    expect(buttons).to_have_count(3)
    first=buttons.first
    expect(first).to_be_disabled()
    expect(first).to_be_enabled()
    assert len(grants)==1 and not choices
    expect(page.locator('.stage-song-actions button[data-track]')).to_have_count(2)
    shot(page,name+'-gift-choices')
    assert page.evaluate("""()=>[...document.querySelectorAll('.stage-story button,.stage-song-actions button')].every(button=>{
        const r=button.getBoundingClientRect(),player=document.querySelector('#player').getBoundingClientRect();
        return r.left>=0&&r.right<=innerWidth&&r.top>=0&&r.bottom<=player.top&&
          button.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));
    })""")
    first.click()
    voucher=page.locator('#sheet[data-kind=voucher]')
    expect(voucher).to_contain_text('Save 10%')
    expect(voucher.locator('code')).to_have_text(grants[0]['code'])
    assert [x['choice'] for x in choices]==['open'] and len(grants)==1
    voucher.locator('[data-action=close]').click()
    check(True,name+' gift held until delivery, story and song choices visible together, exact issued code opens')
    ui['start_song'](page)
    expect(page.locator('.song-message-progress')).to_be_visible(timeout=8000)
    assert len(starts)==1 and 3<=starts[0]<7 and any(r.get('check_song_message') for r in reports),starts
    expect(page.locator('.stage-story')).to_be_visible(timeout=15500)
    page.wait_for_function("document.querySelector('#hero video')?.currentTime>0")
    page.locator('#hero video').evaluate('v=>v.playbackRate=3')
    expect(page.locator('#hero video')).to_have_count(0)
    expect(page.locator('.stage-story')).to_be_visible()
    shot(page,name+'-after-story')
    page.locator('[data-story-choice=surprise]').click()
    expect(page.locator('.stage-story')).to_contain_text('try a new scene')
    expect(buttons.first).to_be_disabled()
    assert [x['choice'] for x in choices]==['open','surprise']
    page.locator('.stage-song-actions button[data-track=song-2]').click()
    expect(page.locator('#playing')).to_contain_text('Two Hands Up')
    page.wait_for_function("!document.querySelector('#persistentAudio').paused")
    check(True,name+' early scheduled trigger, post-video chapter decision and manual song handoff')
    page.locator('#profile').click()
    page.locator('#sheet [data-action=experience]').click()
    settings.locator('select[name=frequency]').select_option('off')
    settings.locator('.story-save').click()
    expect(settings.locator('[role=status]')).to_contain_text('saved')
    settings.locator('[data-action=close]').click()
    page.wait_for_function("document.querySelector('#persistentAudio').currentTime>5")
    assert not errors and len(starts)==1,(errors,starts)
    check(True,name+' turning off automatic videos during a song suppresses the next request')
    page.close()


if __name__=='__main__':
    with sync_playwright() as pw:
        browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
        for mobile in (True,False):
            with tempfile.TemporaryDirectory() as tmp:
                site=Path(tmp)
                messages['seed'](site)
                with server(site) as base:
                    admin=Client(base)
                    admin.login('artist')
                    admin.json(messages['admin_api'],messages['settings'])
                    verify(site,base,browser,mobile)
        browser.close()
