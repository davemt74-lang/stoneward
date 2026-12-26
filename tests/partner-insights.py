"""Offline partnership reporting integration with disposable render events."""
from pathlib import Path
import datetime as dt
import json
import os
import runpy
import sqlite3
import tempfile
import time

from playwright.sync_api import expect, sync_playwright
from streaming_phase_three import login

m=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
Client,cli,server,seed,check,launch=[m[k] for k in ('Client','cli','server','seed','check','launch')]
api='admin/api/partner-insights.php'
photo='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='

def verify(site,base):
    guest,listener,admin=Client(base),Client(base),Client(base)
    admin.login('artist')
    listener.login('listener')
    guest.json(api,expected=401)
    listener.json(api,expected=403)
    admin.json(api,{'action':'shown'},405)
    for query in ('?days=-1','?days[]=7','?partner=bad','?days=365'):
        admin.json(api+query,expected=422)
    assert not any(admin.json(api)['totals'].values())
    assert 'no-store' in admin.get(api)[1]['Cache-Control']
    check(True,'reports are admin-only, read-only, private, and work before any partnership exists')

    def save(brand):
        p=dict(brand=brand,product='Guitar strap',reward='Save 15%',photos=[photo,photo],
               logoData=photo,active=True,anySong=True,budget=1200)
        return admin.json('admin/api/partnerships.php',dict(action='save',partner=p))['partner']
    one,two=save('Cactus & Coyote'),save('Guitar Co.')
    def job(n,partner,audience='f',days=0):
        return dict(id=('%032x'%n),created=int(time.time())-86400*days,auto=True,play='fixture',
            experience=dict(offer={key:partner[key] for key in ('id','revision')},audience=audience*64))
    work=[]
    def record(j,*events):
        images=[x.split('=')[-1] for x in [one['photos'][0],one['photos'][0],one['logo'],two['photos'][1]]]
        for event in events:work.append([j,event,images])
    full=['brief','image','video','ready','shown']
    record(job(1,one),*full,*full)
    record(job(2,two),*full)
    record(job(3,one),*full)
    record(job(4,one,'d',12),*full)
    record(job(5,one,'e',40),'brief','image','failed')
    record(job(6,one,'e'),'brief','image','video','failed','failed')
    record(job(1,two),'failed')
    record(job(7,one),'invented')
    for i,change in enumerate([dict(auto=False),dict(testOwner=1),dict(simulator=True),dict(rehearsal=True),
                               dict(id='bad'),dict(experience={}),dict(experience={'offer':one,'audience':'raw'})]):
        record(job(i+8,one)|change,*full)
    cli(site,"require_once SF_ROOT.'/api/partner-insights.php';"+
        "foreach(json_decode('"+json.dumps(work)+"',true) as [$j,$e,$images])sf_partner_record_usage($j,$e,$images);")
    iso=lambda days: (dt.datetime.now(dt.timezone.utc)-dt.timedelta(days=days)).isoformat(timespec='seconds')
    code='ABCD2345ABCD2345'
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("""INSERT INTO video_vouchers
            (id,user_id,partner_id,revision,job_id,code,track_id,details,issued_at,expires,redeemed_at)
            VALUES(?,2,?,?,?,?,?,'{}',?,'',?)""",('d'*32,one['id'],one['revision'],job(4,one)['id'],code,'song-0',iso(12),iso(0)))
        assert db.execute('SELECT COUNT(*) FROM video_partner_usage').fetchone()[0]==6
        assert db.execute('SELECT COUNT(*) FROM video_partner_image_usage').fetchone()[0]==11
    report=admin.json(api)
    assert report['totals']==dict(brief=6,image=6,video=5,ready=4,shown=4,failed=2,recipients=2,issued=1,redeemed=1),report
    a,b=[report['partners'][p['id']] for p in [one,two]]
    assert a['photos']=={url.split('=')[-1]:dict(image=5,video=4,ready=3,shown=3) for url in (one['photos'][0],one['logo'])}
    assert b['photos']=={two['photos'][1].split('=')[-1]:dict(image=1,video=1,ready=1,shown=1)}
    assert a['recipients']==2 and b['recipients']==1 and a['redeemed']==1 and not b['issued']
    for secret in [code,'audience','user_id','@','f'*64,'d'*64,job(1,one)['id'],two['logo'].split('=')[-1]]:
        assert secret not in json.dumps(report),secret
    check(True,'deduplicated milestones, verified reach across campaigns, exact product photos, logos and voucher counts without identifiers')
    week=admin.json(api+'?days=7')['totals']
    month=admin.json(api+'?days=30')['totals']
    assert week['recipients']==1 and not week['issued'] and week['shown']==3 and week['failed']==1
    assert month['recipients']==2 and month['redeemed']==1 and month['shown']==4 and month['failed']==1
    check(True,'7 and 30 day ranges count render and voucher cohorts in UTC')
    assert admin.json(api+'?partner='+one['id'])['budget']['remaining']==1200
    # Use the production subledger without contacting a language or render provider.
    render_id='1234abcdfedcba98'*2
    other_id='bbcadaeeccaabbed'*2
    cli(site,"""
        require_once SF_ROOT.'/api/partnerships.php';
        $offer=['id'=>'%s','revision'=>'%s'];
        $job='%s';
        if(!sf_partner_budget_hold($offer,$job,27000)||!sf_partner_budget_hold($offer,$job,3000,true))
            throw new RuntimeException('Synthetic hold failed');
        sf_partner_budget_write(compact('offer','job'),3000,['input_tokens'=>1273,'output_tokens'=>38]);
        sf_partner_budget_sync(['experience'=>['offer'=>$offer],'reservation'=>['credits'=>27,'released'=>1],
            'id'=>$job,'state'=>'ready','spent'=>26]);
        if(!sf_partner_budget_hold($offer,'%s',26000))throw new RuntimeException('Synthetic hold failed');
    """%(one['id'],one['revision'],render_id,other_id))
    budget=admin.json(api+'?partner='+one['id'])['budget']
    assert len(budget['renders'])==2 and budget['remaining']==1146.689 and budget['held']==26,budget
    assert budget['runway']==26 and budget['input']==1273 and budget['output']==38
    assert budget['spent']==27.311 and budget['tokens']==1.311
    assert not any(key in json.dumps(budget) for key in (render_id,other_id,'user_id','audience'))
    assert admin.json(api+'?partner='+two['id'])['budget']['remaining']==1200
    check(True,'real budget ledger reports separate token, provider and pending amounts per campaign with short render references')
    return one

def browser_check(base,pw,one):
    browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
    page=browser.new_page(viewport={'width':1410,'height':1050},service_workers='block')
    page.set_default_timeout(7000)
    errors=[]
    page.on('pageerror',lambda error:errors.append(str(error)))
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    login(page,base,'artist')
    page.goto(base+'/admin/?view=partnerships')
    root=page.locator('#partnerInsights')
    expect(root.locator('[data-metric=recipients]')).to_have_text('2')
    root.locator('[data-period]').select_option('7')
    expect(root.locator('[data-metric=recipients]')).to_have_text('1')
    root.locator('[data-report="'+one['id']+'"]').click()
    expect(root.locator('.pi-photos img')).to_have_count(3)
    expect(root.locator('.pi-photos [data-metric=image]')).to_have_text(['3','0','3'])
    expect(root.locator('.pi-photos b')).to_have_text(['Photo 1','Photo 2','Logo'])
    expect(root.locator('[data-metric=remaining]')).to_have_text('1,146.689')
    root.locator('.pi-ledger summary').click()
    expect(root.locator('.pi-ledger tbody tr')).to_have_count(2)
    row=root.locator('.pi-ledger tbody tr').filter(has_text='1234abcd')
    expect(row.locator('td')).to_have_text(['ready','26','1,273','38','1.311','27.311','0'])
    for width in [1430,860,375]:
        page.set_viewport_size({'width':width,'height':915})
        assert root.evaluate('e=>e.scrollWidth<=e.clientWidth+1')
    root.locator('[data-refresh]').click()
    expect(root.locator('.pi-photos img')).to_have_count(3)
    assert not errors,errors
    browser.close()
    check(True,'admin dashboard loads, filters, opens campaign costs and refreshes at desktop and phone sizes')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        seed(site)
        with server(site) as base:
            one=verify(site,base)
            with sync_playwright() as pw:
                browser_check(base,pw,one)
