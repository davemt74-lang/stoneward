"""Private reward delivery, audience rules and admin UI in a disposable installation."""
from pathlib import Path
import base64
import concurrent.futures as futures
import json
import os
import runpy
import tempfile
from playwright.sync_api import sync_playwright,expect

fixture=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,Client,server,cli,check,launch=[fixture[k] for k in ('seed','Client','server','cli','check','launch')]
api='admin/api/partnerships.php'
inbox='api/streaming-vouchers.php'
png='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
demo=dict(brand='Desert Coffee',description='Coffee from the valley.',product='Sunrise blend',reward='Save 10%',
          mission='Offer a morning cup to the listener.',instructions='Show the code in store.',url='https://example.invalid/offer',
          logoData=png,photos=[png],anySong=True,active=True)


def prepare(site):
    seed(site)
    songs=site/'data/catalog.json'
    rows=json.loads(songs.read_text())
    rows[0]['genre']='Roots, Rock'
    rows[1]['genre']='Pop'
    songs.write_text(json.dumps(rows))


def backend(site,base):
    admin,user,guest=Client(base),Client(base),Client(base)
    admin.login('artist')
    user.login('listener')
    assert guest.get(inbox)[0]==401 and guest.get(api)[0]==401 and user.get(api)[0]==403
    assert admin.get(api,method='POST',data=b'{}')[0]==403
    assert not user.json(inbox)['vouchers']
    assert not admin.json(api)['partners']
    user.json(inbox+'?owner=1',None,409)
    user.json(inbox,dict(action='issue',owner=2),422)
    def php(expr):
        return json.loads(cli(site,"require_once SF_ROOT.'/api/partnerships.php';echo json_encode("+expr+");"))
    assert not php("sf_migration_table_exists('video_vouchers')")
    assert php("sf_partner_match(2,'song-0')") is None
    check(True,'no features initialized by playback, no anonymous access or browser-controlled issuance')
    def save(p,status=200):
        return admin.json(api,dict(action='save',partner=p),status).get('partner')
    for change in [dict(brand=''),dict(reward=''),dict(expires='2026-02-30'),dict(product=''),dict(dayparts=['moon']),
                   dict(budget=0),dict(budget='300'),dict(budget=0.01),dict(budget=1000000000),
                   dict(photos=[]),dict(photos=[png]*4),dict(photos=['https://example.invalid/x.png']),
                   dict(anySong=False,tracks=['unavailable']),dict(url='javascript:alert(1)'),
                   dict(logoData=png+'AA'),dict(genres=['Hidden']),dict(anySong=False,tracks=['song-0'],genres=['Pop'])]:
        save({**demo,**change},422)
    draft=save(dict(brand='Draft',reward='Two for one',active=False))
    assert draft and not draft['active']
    any_song=save(demo)
    assert php("sf_partner_match(2,'song-0')")['id']==any_song['id']
    assert php("sf_partner_match(2,'missing')") is None
    assert php("sf_partner_match(99,'song-0')") is None
    logo=any_song['logo']
    assert admin.get(logo)[0]==200 and user.get(logo)[0]==404 and guest.get(logo)[0]==401
    save({**demo,'photos':any_song['photos']},422)
    check(True,'active product, media, catalog, daypart, URL and revision controls validated')
    actual=php("sf_partner_daypart('America/Phoenix')")
    assert actual in ['morning','afternoon','evening','night']
    assert php("[sf_partner_daypart('UTC',1743508800),sf_partner_daypart('America/Phoenix',1743508800)]")==['afternoon','morning']
    cli(site,"sf_privacy_save_profile(2,['timezone'=>'America/Phoenix','personalization_enabled'=>true,'listening_history_enabled'=>true]);")
    specific=save({**demo,'anySong':False,'tracks':['song-0','song-1'],'genres':['Roots','Rock'],
                   'dayparts':[actual],'photos':[png,png,png]})
    assert php("sf_partner_match(2,'song-1')")['id']==any_song['id']
    offer=php("sf_partner_match(2,'song-0')")
    assert offer['id']==specific['id'] and offer['matchedDaypart']==actual
    other='evening' if actual!='evening' else 'morning'
    assert php("sf_partner_preview('song-0','"+other+"')")['id']==any_song['id']
    assert php("sf_partner_preview('song-0','"+actual+"')")['id']==specific['id']
    args=f"2,'song-0','{offer['id']}','{offer['revision']}'"
    assert php("sf_partner_current("+args+",'jobA','"+other+"')") is None
    assert php("sf_partner_current("+args+",'jobA','"+actual+"')")['id']==specific['id']
    assert php("sf_partner_product_uri(sf_partner_match(2,'song-0'),2)")==png
    assert php("sf_partner_logo_uri(sf_partner_match(2,'song-0'))")==png
    check(True,'song tags outrank Any song, genre/time filters intersect, DDD can rehearse with no account')
    assert offer['budget']==1000
    assert php("sf_partner_budget_hold(sf_partner_match(2,'song-0'),str_repeat('a',32),1000000)")
    assert php("sf_partner_match(2,'song-0')")['id']==any_song['id']
    assert php("sf_partner_preview('song-0','"+actual+"')")['id']==any_song['id']
    assert php("sf_partner_current("+args+",'jobA','"+actual+"')")['id']==specific['id']
    entry=next(p for p in admin.json(api)['partners'] if p['id']==offer['id'])
    assert entry['held']==1000 and entry['remaining']==0 and entry['spent']==0
    renewed=save({**specific,'budget':1400})
    assert renewed['revision']==specific['revision'] and renewed['version']!=specific['version']
    save(specific,409)
    specific=renewed
    assert php("sf_partner_match(2,'song-0')")['budget']==1400
    assert php("sf_partner_match(2,'song-0',400)")['id']==specific['id']
    assert php("sf_partner_match(2,'song-0',401)")['id']==any_song['id']
    assert php("sf_partner_preview('song-0','"+actual+"',401)")['id']==any_song['id']
    assert php("sf_partner_preview('song-0','"+actual+"')")['id']==specific['id']
    check(True,'fully held offers skip to the next eligible match, budget changes preserve render identity')
    def grant():
        return php("sf_partner_issue("+args+",'jobA','"+actual+"')")
    with futures.ThreadPoolExecutor(max_workers=3) as worker:
        copies=list(worker.map(lambda _:grant(),range(3)))
    voucher=copies[0]
    assert voucher and voucher['unread'] and all(v==voucher for v in copies)
    assert php("sf_partner_issue("+args+",'jobB')") is None
    assert php("sf_partner_match(2,'song-0')")['id']==any_song['id']
    assert not php("sf_partner_current("+args+",'jobB')")
    assert php("sf_partner_current("+args+",'jobA')")['id']==offer['id']
    assert 'mission' not in voucher and 'user_id' not in voucher and 'job_id' not in voucher
    assert user.json(inbox+'?owner=2')['vouchers']==[voucher] and not admin.json(inbox)['vouchers']
    assert user.get(voucher['photos'][0])[2]==base64.b64decode(png.split(',')[1])
    assert user.get(logo)[0]==404 and user.get(voucher['logo'])[0]==200
    admin.json(inbox,dict(action='read',id=voucher['id'],owner=1),404)
    user.json(inbox,dict(action='read',id=voucher['id'],owner=1),409)
    assert user.json(inbox,dict(action='read',id=voucher['id'],owner=2))['unread']==0
    check(True,'concurrent delivery returns the same private code, one award per listener and partnership')
    new=save({**specific,'reward':'Free cookie','photos':[png],'logoData':''})
    save(specific,409)
    assert user.get(voucher['photos'][0])[0]==200 and user.json(inbox)['vouchers'][0]['reward']==voucher['reward']
    assert user.get(new['photos'][0])[0]==404
    admin.json(api,dict(action='toggle',partner={**any_song,'active':False}))
    assert not php("sf_partner_match(2,'song-0')")
    assert grant()['id']==voucher['id']
    code=voucher['code']
    found=admin.json(api,dict(action='lookup',code=code.lower()))['voucher']
    assert found['status']=='available' and 'code' not in found and 'user_id' not in found
    claim=dict(action='redeem',code=code,id=found['id'],confirm=True)
    user.json(api,claim,403)
    admin.json(api,dict(claim,confirm=False),422)
    assert admin.json(api,claim)['voucher']['status']=='redeemed'
    admin.json(api,claim,409)
    assert user.json(inbox)['vouchers'][0]['status']=='redeemed'
    row=next(p for p in admin.json(api)['partners'] if p['id']==offer['id'])
    assert row['issued']==row['redeemed']==1
    assert row['remaining']==400 and row['held']==1000
    save({**new,'budget':1000})
    cli(site,"require_once SF_ROOT.'/api/partnerships.php';"+
        "sf_partner_budget_sync(['id'=>str_repeat('a',32),'experience'=>['offer'=>['id'=>'"+offer['id']+"']],"+
        "'reservation'=>['credits'=>1000,'released'=>0],'state'=>'ready','spent'=>1000]);")
    entry=next(p for p in admin.json(api)['partners'] if p['id']==offer['id'])
    assert entry['spent']==1000 and entry['remaining']==0 and entry['held']==0
    check(True,'editing and pausing preserve earned terms and assets, one-time redemption verified')
    return code

def admin_ui(browser,base,code):
    page=browser.new_page(viewport={'width':1366,'height':960})
    page.set_default_timeout(10000)
    errors=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith((base+'/','blob:'+base+'/','data:')) else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',lambda r:r.fulfill(json={'ok':True,'models':[]}))
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
        data={'action':'login','email':'artist@example.invalid','password':'fixture-only-password'}).ok
    loc=page.locator
    page.goto(base+'/admin/?view=partnerships')
    try:
        expect(loc('#partnerAdd')).to_be_visible()
        assert loc('.partner-row').count()==3
        capped=loc('.partner-row').filter(has_text='Free cookie')
        expect(capped.locator('.partner-state')).to_have_text('Budget reached')
        expect(capped.locator('.partner-numbers')).to_contain_text('0 of 1,000 credits left')
        expect(loc('.admin-canvas h1')).to_have_count(1)
        loc('#partnerLookup [name=code]').fill(code)
        loc('#partnerLookup button').click()
        expect(loc('#partnerResult')).to_contain_text('Redeemed')
        assert not loc('#partnerResult button').count()
        loc('#partnerAdd').click()
        for key,val in dict(brand='Bicycle Café',reward='Second drink free',product='Trail cold brew',budget='890',
                            mission='Hand the listener a bottle of cold brew.',instructions='Show the code at our register.').items():
            loc('#partnerEditor [name='+key+']').fill(val)
        picture=dict(name='bottle.png',mimeType='image/png',buffer=base64.b64decode(png.split(',')[1]))
        loc('#partnerLogo').set_input_files(picture)
        expect(loc('.partner-logo img')).to_be_visible()
        loc('#partnerPhotosInput').set_input_files([picture,picture])
        expect(loc('#partnerCount')).to_have_text('2 of 3')
        loc('#partnerPhotos [data-primary]').click()
        loc('[name=target][value=songs]').check()
        loc('#partnerSearch').fill('Delusions')
        expect(loc('#partnerSong option')).to_have_count(2)
        loc('#partnerSong').select_option('song-0')
        loc('#partnerGenre').select_option('Roots')
        loc('[name=daypart][value=afternoon]').check()
        loc('#partnerEditor [name=active]').check()
        expect(loc('.partner-summary')).to_have_text('1 matching song · afternoon')
        expect(loc('.partner-preview')).to_contain_text('Second drink free')
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
        expect(loc('.admin-canvas h1')).to_have_count(1)
        loc('#partnerEditor [type=submit]').click()
        item=loc('.partner-row').filter(has_text='Bicycle Café')
        expect(item).to_contain_text('890 of 890 credits left')
        expect(item).to_contain_text('Daily Delusions')
        expect(item).to_contain_text('Roots')
        expect(item).to_contain_text('Afternoon')
        item.locator('[data-toggle]').click()
        expect(item.locator('.partner-state')).to_have_text('Paused')
        page.set_viewport_size({'width':390,'height':844})
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
        item.locator('[data-edit]').click()
        expect(loc('#partnerEditor [name=budget]')).to_have_value('890')
        expect(loc('#partnerCount')).to_have_text('2 of 3')
        expect(loc('#partnerGenres')).to_contain_text('Roots')
        expect(loc('#partnerTags')).to_contain_text('Daily Delusions')
        expect(loc('[name=daypart][value=afternoon]')).to_be_checked()
        expect(loc('.partner-logo img')).to_be_visible()
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
        assert not errors,errors
        check(True,'admin desktop and mobile upload, tags, filters, budget, save, pause, lookup and edit')
    except Exception:
        print('Page errors',errors)
        print(loc('.partners').inner_text(timeout=1000)[-600:] if loc('.partners').count() else loc('body').inner_text()[-500:])
        raise

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        prepare(site)
        with server(site) as base:
            code=backend(site,base)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:admin_ui(browser,base,code)
                finally:browser.close()
