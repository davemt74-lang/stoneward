"""Private collection and song-film replay with real sessions, silent media and local provider doubles."""
import os,runpy,tempfile,json
from pathlib import Path
from playwright.sync_api import expect,sync_playwright
ui=runpy.run_path(str(Path(__file__).with_name('runway-library-ui.py')))
m=ui['messages']
api=m['api']
Client,check=m['Client'],m['check']


def deliver(site,user):
    begin,report=m['record'](site,user)
    report('progress',7.2,7.2)
    job=user.json(api,begin)['job']
    assert job['state']=='queued',job
    body=dict(owner=2,id=job['id'],action='message')
    for _ in range(12):
        if m['poll'](site,user,body)['state']=='waiting':break
    else:raise AssertionError(job)
    report('complete',14,14)
    assert user.json(api,body)['job']['state']=='ready'
    played={**body,'action':'played'}
    for _ in range(2):user.json(api,played)
    return played


def verify(site,base,browser):
    admin=Client(base);admin.login('artist')
    user=Client(base);user.login('listener')
    admin.json(m['admin_api'],m['settings'])
    admin.json('admin/api/runway-music-films.php',dict(action='save',enabled=True))
    experience=dict(owner=2,action='experience')
    request=dict(owner=2,action='collection')
    def collection(**fields):return user.json(api,{**request,**fields})
    assert collection()['keepsakes']==[]
    admin.json(api,request,409)
    before=ui['costs'](site)
    page,actions,errors=ui['session'](browser,base,account='listener',mobile=True,reduced=True)
    page.set_default_timeout(12000)
    page.goto(base+'/')
    page.locator('#profile').click()
    page.locator('[data-action=experience]:visible').click()
    prefs=page.locator('#sheet[data-kind=experience]')
    expect(prefs.locator('[name=film]')).to_be_checked()
    prefs.locator('[name=frequency]').select_option('often')
    prefs.locator('[name=surprises]').check()
    prefs.locator('[name=month]').select_option('02')
    prefs.locator('[name=day]').select_option('29')
    prefs.locator('.story-save').click()
    expect(prefs.locator('[role=status]')).to_contain_text('saved')
    prefs.locator('[data-action=close]').click()
    saved=user.json(api,experience)['experience']
    assert saved['film'] and saved['birthday']=='02-29'
    assert before==ui['costs'](site)
    first=deliver(site,user)
    initial=collection()
    assert len(initial['keepsakes'])==1 and initial['keepsakes'][0]['id']==first['id'],initial
    assert len(initial['films'])==1 and not initial['films'][0]['complete'],initial
    assert not admin.json(api,{**request,'owner':1})['keepsakes']
    admin.json(api,{**request,'owner':1,'remove':first['id'],'confirmed':True},409)
    user.json(api,{**request,'remove':first['id']},422)
    assert not any(k in json.dumps(initial) for k in ['privacy_epoch','play_id','birthday','display_name','recipient','user_id','ownerKey'])
    check(True,'opt-in and optional birthday, receipt deduplication, account authorization and removal confirmation')
    before=ui['costs'](site)
    page.locator('#videos-tab').click()
    expect(page.locator('.keepsake-card')).to_have_count(1)
    expect(page.locator('.listener-film')).to_contain_text('Watch preview')
    ui['capture'](page,'keepsakes-mobile')
    page.locator('.keepsake-card').click()
    expect(page.locator('.save-print')).to_be_visible()
    assert page.locator('canvas').evaluate('c=>c.toDataURL().length>2500')
    page.once('dialog',lambda d:d.accept())
    page.locator('.remove-print').click()
    expect(page.locator('.keepsake-card')).to_have_count(0)
    user.json(api,first)
    assert not collection()['keepsakes'] and len(collection()['films'])==1
    page.locator('.listener-film').click()
    film=page.locator('#sheet[data-kind=film]')
    expect(film.locator('.film-motion')).to_have_text('Animate')
    page.wait_for_function('!document.querySelector("#persistentAudio").paused&&document.querySelector("#sheet video")?.readyState>=2')
    assert film.locator('video').evaluate('v=>v.muted&&v.paused')
    film.locator('.film-motion').click()
    page.wait_for_function('document.querySelector("#sheet video")?.paused===false')
    expect(film).to_be_hidden(timeout=10500)
    page.wait_for_function('document.querySelector("#persistentAudio").currentTime>8')
    assert ui['costs'](site)==before and not errors and 'prepare' not in actions,(errors,actions)
    check(True,'removable print, reduced motion, unlocked preview returns to song with no paid mid-song work')
    page.close()
    for _ in range(2):deliver(site,user)
    complete=collection()['films'][0]
    assert complete['complete'] and complete['count']==3
    before=ui['costs'](site)
    page,actions,errors=ui['session'](browser,base,account='listener')
    page.set_default_timeout(12000)
    page.goto(base+'/')
    page.locator('#videos-tab').click()
    expect(page.locator('.listener-film')).to_contain_text('Watch film')
    expect(page.locator('.keepsake-card')).to_have_count(2)
    ui['capture'](page,'keepsakes-desktop')
    page.locator('.listener-film').click()
    film=page.locator('#sheet[data-kind=film]')
    page.wait_for_function('document.querySelector("#sheet video")?.paused===false')
    film.locator('.film-pause').click()
    page.wait_for_function('document.querySelector("#persistentAudio").paused&&document.querySelector("#sheet video").paused')
    film.locator('[data-scene="1"]').click()
    expect(film.locator('video')).to_have_attribute('src',complete['scenes'][1]['video'])
    film.locator('.film-pause').click()
    page.wait_for_function('!document.querySelector("#persistentAudio").paused&&document.querySelector("#sheet video")?.paused===false')
    ui['capture'](page,'film-desktop')
    expect(film.locator('video')).to_have_attribute('src',complete['scenes'][2]['video'],timeout=10000)
    expect(film).to_be_hidden(timeout=10000)
    page.wait_for_function('document.querySelector("#persistentAudio").currentTime<3&&!document.querySelector("#persistentAudio").paused')
    assert ui['costs'](site)==before and not errors and 'prepare' not in actions,(errors,actions)
    page.close()
    assert user.json(api,{**experience,'reset':True})['experience']['chapters']==0
    assert not collection()['films'] and not collection()['keepsakes']
    assert len(user.json(api,dict(action='library',owner=2))['items'])==3
    check(True,'complete film, synchronized chapter jumps and pause, queue handoff, cost-free replay and private reset')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site=Path(tmp);m['seed'](site)
        with m['server'](site) as base:
            browser=m['launch'](pw,os.getenv('SF_BROWSER','chromium'))
            try:verify(site,base,browser)
            finally:browser.close()
