"""Offline Smart Video Director checks against the same local DDD/PHP app as production."""
import json
import os
from pathlib import Path
import runpy
import sqlite3
import tempfile
from playwright.sync_api import expect, sync_playwright

s = runpy.run_path(str(Path(__file__).with_name('runway-simulator.py')))
m, Client, server, launch, check, providers = [s[k] for k in ('m','Client','server','launch','check','providers')]
endpoint = 'admin/api/runway-director.php'
offs = runpy.run_path(str(Path(__file__).with_name('partnerships.py')))

def snapshot(site):
    with sqlite3.connect(site/'fixture.sqlite') as db:
        rows = {key: db.execute('SELECT * FROM '+key).fetchall() for key in (
            'video_partner_usage','video_partner_image_usage','video_partner_performance',
            'video_partner_costs','video_vouchers','video_partners')}
    return (site/'storage/runway/index.json').read_bytes(), providers(site), rows

def http(site, base, admin):
    guest=Client(base)
    listener=Client(base)
    listener.login('listener')
    assert guest.get(endpoint)[0]==401 and listener.get(endpoint)[0]==403
    assert admin.get(endpoint,method='PUT')[0]==405 and admin.get(endpoint,method='POST',data=b'{}')[0]==403
    initial=admin.json(endpoint)
    assert initial['images'] and initial['songs'] and initial['models']
    assert 'no-store' in admin.get(endpoint)[1]['Cache-Control']
    check(True,'director requires the administrator and a valid CSRF token for rehearsal')
    current=dict(persona='dawn',track='song-0',daypart='morning',duration=180,example=70,listener=True,retries=1,tokens=500)
    def preview(**overrides):
        return admin.json(endpoint,current | overrides)['preview']
    for invalid in [dict(persona='listener'),dict(daypart='unknown'),dict(track='unpublished'),dict(model='unsupported'),
                    dict(retries=3),dict(attempt=4),dict(history=[dict(track='song-0',choice='porch')]*25),
                    dict(history=[dict(track='song-0',choice='invalid')]),dict(issues=['not-an-axis']),dict(tokens=-1)]:
        admin.json(endpoint,current | invalid,422)
    first=preview()
    second=preview(persona='echo')
    assert first==preview()
    assert first['notes']['chapter']==1 and first['notes']!=second['notes']
    assert first['partner']['brand']=='Desert Coffee' and first['partner']['decision']['why']
    assert 'listener' in first['axes'] and 'product' in first['axes'] and 'inbox' in first['voice'].lower()
    assert '@listener' in first['image'] and '@product' in first['image']
    solo=preview(listener=False)
    assert 'listener' not in solo['axes'] and '@listener' not in solo['image']
    assert first['forecast']['start']==90 and first['forecast']['slack']==20
    assert first['quote']['tokens']==.5 and first['quote']['image']==2
    assert all(key not in json.dumps(first) for key in ['job_id','audience','user_id','private-play','actor_hash','api_key','owner'])
    assert preview(daypart='night')['partner'] is None
    check(True,'two fictional listeners, targeting, cost estimates, duration and solo or two-person prompts')
    assert preview(issues=['anatomy'])['grade']['result']=='retry'
    retry=preview(attempt=2,priorIssues=['anatomy'])
    assert retry['grade']['result']=='approved' and retry['image']!=first['image'] and retry['quote']['image']==4
    assert preview(attempt=2,issues=['anatomy'])['grade']['result']=='rejected'
    assert preview(retries=0,issues=['framing'])['grade']['result']=='rejected'
    check(True,'failed anatomy checks correct the still prompt, consume a simulated retry and stop at the cap')
    chosen=first['ending']['choices'][1]
    branch=preview(history=[dict(track='song-0',daypart='morning',choice=chosen['id'])])
    detour=preview(history=[dict(track='song-0',daypart='morning',choice='surprise')])
    assert branch['notes']['chapter']==2 and branch['notes']['previous_decision']==chosen['label']
    assert branch['notes']['setting']!=detour['notes']['setting']
    assert first['notes']['recurring_detail']==branch['notes']['recurring_detail']
    assert branch['partner'] is None and branch['timeline'][0]['brand']=='Desert Coffee'
    assert preview(history=[dict(track='song-0',daypart='morning',choice='open')])['notes']['prior_gift_opened']
    check(True,'the same listener follows different branches, keeps their motif and carries the first brand forward once')

def seed(site,base):
    admin=Client(base)
    admin.login('artist')
    admin.json(m['admin_api'],m['settings'])
    admin.json(m['admin_api'],{'action':'balance'})
    admin.json(offs['api'],dict(action='save',partner=offs['demo'] | dict(dayparts=['morning'],budget=1200)))
    return admin

def open_director(base,browser,width):
    page=browser.new_page(viewport=dict(width=width,height=900 if width>400 else 844),service_workers='block')
    page.set_default_timeout(8000)
    errors=[]
    page.on('pageerror',lambda exc:errors.append(str(exc)))
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',lambda r:r.fulfill(json={'ok':True,'models':[]}))
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},data={
        'action':'login','email':'artist@example.invalid','password':'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=dashboard')
    page.locator('#adminProfileToggle').focus()
    page.keyboard.type('ddd')
    page.locator('#runwayDebugDirector').click()
    expect(page.locator('#sdDialog')).to_be_visible()
    return page,errors

def browser_test(base, browser, width):
    page, errors=open_director(base,browser,width)
    sd=lambda key:page.locator('#sd'+key)
    view=lambda key:sd('Dialog').locator('[data-page="'+key+'"]')
    option=lambda key:sd('Choices').locator('[data-choice="'+key+'"]')
    def fits(label):
        assert sd('Dialog').evaluate('d=>d.scrollWidth<=d.clientWidth+1 && d.getBoundingClientRect().right<=innerWidth+1 && d.getBoundingClientRect().left>=-1'), label
        if os.getenv('SF_DIRECTOR_CAPTURE'):
            page.screenshot(path=f'/tmp/sf-director-{width}-{label}.png')
    expect(sd('Voice')).to_contain_text('Alex')
    expect(sd('Rehearse')).to_contain_text('0 credits')
    expect(sd('Still')).to_contain_text('@listener')
    expect(sd('Motion')).to_contain_text('artist')
    expect(sd('Partner')).to_contain_text('Desert Coffee')
    expect(sd('Partner')).to_contain_text('Fits a morning listen')
    expect(sd('Partner')).to_contain_text('1,200 credits available')
    expect(sd('Chapter')).to_contain_text('Chapter 1')
    expect(option('song')).to_be_disabled()
    expect(option('open')).to_be_disabled()
    page.wait_for_function("document.querySelector('#sdImage')?.naturalWidth>0 && document.querySelector('#sdPartner img')?.naturalWidth>0")
    fits('initial')
    first=sd('Scene').text_content(),sd('Reason').text_content()
    sd('Issues').locator('[value=anatomy]').check()
    expect(sd('Grade')).to_contain_text('Revise')
    expect(sd('Approve')).to_be_disabled()
    sd('Retry').click()
    expect(sd('Grade')).to_contain_text('Still 2')
    expect(sd('Still')).to_contain_text('Natural hands and faces')
    expect(sd('Costs').locator('strong').first).to_have_text('4')
    expect(sd('Retry')).to_be_hidden()
    expect(sd('Approve')).to_be_enabled()
    sd('Approve').click()
    expect(option('song')).to_be_enabled()
    option('open').click()
    expect(sd('Chapter')).to_contain_text('Chapter 2')
    expect(sd('Reason')).to_contain_text('Open my gift')
    expect(sd('Partner')).to_contain_text('No eligible offer')
    expect(sd('Story')).to_contain_text('Desert Coffee')
    expect(sd('Result')).to_contain_text('Mock gift opened')
    expect(option('song')).to_be_disabled()
    fits('branch')
    sd('Persona').select_option('echo')
    expect(sd('Voice')).to_contain_text('Sam')
    expect(sd('Chapter')).to_contain_text('Chapter 1')
    assert first!=(sd('Scene').text_content(),sd('Reason').text_content())
    expect(sd('Story')).not_to_contain_text('Desert Coffee')
    sd('Reject').click()
    expect(sd('Approve')).to_be_disabled()
    expect(sd('Grade')).to_contain_text('Rejected')
    sd('Retry').click()
    expect(sd('Grade')).to_contain_text('Still 2')
    sd('Approve').click()
    option('surprise').click()
    expect(sd('Chapter')).to_contain_text('Chapter 2')
    expect(sd('Story')).to_contain_text('Surprise me')
    sd('Persona').select_option('dawn')
    expect(sd('Voice')).to_contain_text('Alex')
    expect(sd('Chapter')).to_contain_text('Chapter 2')
    expect(sd('Story')).to_contain_text('Open my gift')
    expect(sd('Story')).not_to_contain_text('Surprise me')
    sd('Listener').uncheck()
    expect(sd('Still')).not_to_contain_text('@listener')
    view('Timing').click()
    for key,val in [('Duration','180'),('Example','70')]:
        sd(key).fill(val)
        sd(key).press('Tab')
    expect(sd('When')).to_contain_text('1:30')
    expect(sd('When')).to_contain_text('70s')
    expect(sd('Why')).to_contain_text('20s')
    fits('timing')
    view('Review').click()
    expect(sd('Providers')).to_contain_text('OpenAI')
    expect(sd('Gate')).not_to_be_checked()
    expect(sd('Save')).to_be_visible()
    fits('review')
    view('Rehearse').click()
    sd('Reset').click()
    expect(sd('Chapter')).to_contain_text('Chapter 1')
    expect(sd('Story')).not_to_contain_text('Open my gift')
    sd('Close').click()
    expect(sd('Dialog')).to_be_hidden()
    assert not errors,errors
    page.close()
    check(True,f'DDD at {width}px switches stories, tries failed stills, chooses endings, previews schedules and resets')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        m['seed'](site)
        with server(site) as base:
            admin=seed(site,base)
            before=snapshot(site)
            http(site,base,admin)
            assert before==snapshot(site)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:
                    for width in (1440,375):
                        # DDD checks an expired balance when the shell first opens.
                        # Prime its local double separately for each independent login.
                        admin.json(m['admin_api'],{'action':'balance'})
                        before=snapshot(site)
                        browser_test(base,browser,width)
                        assert before==snapshot(site)
                finally:browser.close()
            check(before==snapshot(site),'no provider calls, saved settings, real render history, vouchers, campaign charges or usage')
