"""Two fictional Storyboard paths through the real admin endpoint and DDD shell."""
import json
import os
from pathlib import Path
import runpy
import sqlite3
import tempfile
from playwright.sync_api import expect, sync_playwright

d=runpy.run_path(str(Path(__file__).with_name('runway-director-ui.py')))
m,endpoint,server,Client,check,launch,offs=[d[k] for k in ('m','endpoint','server','Client','check','launch','offs')]

def snapshot(site):
    with sqlite3.connect(site/'fixture.sqlite') as db:
        receipts=db.execute('SELECT * FROM video_partner_steps').fetchall()
    return d['snapshot'](site),receipts

def prepare(base):
    admin=Client(base)
    admin.login('artist')
    admin.json(m['admin_api'],m['settings'])
    admin.json(m['admin_api'],{'action':'balance'})
    campaign=dict(appearances=3,objective='Play the record together',spacingDays=2,
        beats=['Show the cup','Offer a seat','Give the voucher'],voucherLimit=1)
    admin.json(offs['api'],dict(action='save',partner=offs['demo'] | dict(dayparts=['morning'],budget=1200,campaign=campaign)))
    return admin

def http(base,admin):
    params=dict(mode='storyboard',days=7,pair=['dawn','echo'],track='song-0',event='birthday',
                model='gen4_turbo',repeat=True,tokens=800)
    def board(**overrides):
        return admin.json(endpoint,params | overrides)['board']
    guest=Client(base)
    listener=Client(base)
    listener.login('listener')
    assert guest.get(endpoint)[0]==401 and listener.get(endpoint)[0]==403
    assert admin.get(endpoint,method='POST',data=b'{"mode":"storyboard"}')[0]==403
    for bad in [dict(days=0),dict(days=8),dict(days=91),dict(pair=['dawn','dawn']),dict(pair=['dawn','admin']),
                dict(track='unpublished'),dict(event='anything'),dict(film='yes'),dict(tokens=-2),dict(retries=3),
                dict(choices=[dict(persona='dawn',day=10,choice='song')]),dict(choices=[dict(persona='tide',day=1,choice='song')]),
                dict(choices=[dict(persona='dawn',day=1,choice='invalid')])]:
        admin.json(endpoint,params | bad,422)
    check(True,'admin only, CSRF and strict simulation bounds')
    first=board()
    assert first==board()
    assert not any(private in json.dumps(first) for private in ['job_id','user_id','@example.invalid','actor_hash','private-play','api_key','"seed"','"owner"','"audience"'])
    a,b=first['paths']
    assert a['name']=='Alex' and b['name']=='Sam' and a['days'][0]['voice']!=b['days'][0]['voice']
    for path in first['paths']:
        days=path['days']
        assert path['shows']==3 and path['gifts']==1 and path['films']==1
        assert [row['day'] for row in days if row['partner']]==[1,3,5]
        assert [row['partner']['reward'] for row in days if row['partner']]==['','','Save 10%']
        assert days[0]['moment']=='Birthday dedication'
        assert 'inbox' not in days[0]['voice'].lower() and 'inbox' in days[4]['voice'].lower()
        assert days[0]['partner']['objective']=='Play the record together' and days[0]['partner']['beat']=='Show the cup'
        assert all('open' not in [c['id'] for c in days[i]['choices']] for i in [0,2])
        assert any(c['id']=='open' for c in days[4]['choices'])
        assert all(any(c['id']=='song' for c in row['choices']) for row in days)
        assert all(row['motion'] and '@artist' in row['image'] and '@listener' in row['image'] for row in days)
        assert len(set(x['motif'] for x in days))==1 and [x['arc']['step'] for x in days[:5]]==[1,2,3,4,1]
        assert [x['film']['number'] for x in days if x['film']]==[1,2,3]
        assert sum(row['cost'] for row in days)==path['total']<=path['max']
        assert abs(path['tokens']-5.6)<.01
    check(True,'two independent paths, campaign pacing, reward only at finale, songs, three film scenes and budget projections')
    changed=board(choices=[dict(persona='dawn',day=1,choice='skip')])
    assert changed['paths'][1]==b
    assert changed['paths'][0]['days'][0]['manual']
    assert [row['day'] for row in changed['paths'][0]['days'] if row['partner']]==[1,5]
    assert changed['paths'][0]['gifts']==0
    assert board(days=1)['paths'][0]['days']==a['days'][:1]
    longer=board(days=30,daypart='night',film=False,event='off',listener=False)
    for path in longer['paths']:
        assert len(path['days'])==30 and path['shows']==0 and path['films']==0
        assert all(not row['film'] and not row['moment'] and '@listener' not in row['image'] for row in path['days'])
        assert any(x['set']['visits']>1 for x in path['days'])
    ninety=board(days=90,pair=['echo','tide'],retries=0)
    for p in ninety['paths']:
        assert len(p['days'])==90 and p['exceeds']
        assert p['gifts']==1 and p['shows']==3
        for room in set(x['place'] for x in p['days']):
            assert len(set(x['set']['detail'] for x in p['days'] if x['place']==room))==1
    check(True,'1/7/30/90 days, stable sets, optional surprises, no-film, solo artist, skips and future decisions')

def browser_test(base,browser,width):
    page,errors=d['open_director'](base,browser,width)
    page.set_default_timeout(24000)
    sd=lambda key:page.locator('#sd'+key)
    expect(sd('Voice')).to_contain_text('Alex',timeout=18000)
    sd('Dialog').locator('[data-page="Storyboard"]').click()
    def fit(name):
        expect(sd('BoardResult')).not_to_have_attribute('aria-busy','true')
        assert sd('Dialog').evaluate('d=>d.scrollWidth<=d.clientWidth+1')
        assert sd('Day').evaluate('d=>d.clientWidth>48 && parseFloat(getComputedStyle(d).fontSize)>11')
        if os.getenv('SF_DIRECTOR_CAPTURE'):page.screenshot(path=f'/tmp/sf-storyboard-{width}-{name}.png')
    expect(sd('Storyboard')).to_contain_text('0 credits')
    expect(sd('Date')).to_have_text('Day 1 of 7')
    alex=sd('Paths').locator('[data-persona=dawn]')
    sam=sd('Paths').locator('[data-persona=echo]')
    expect(alex).to_contain_text('Desert Coffee')
    expect(sam).to_contain_text('Music video')
    fit('first')
    alex.locator('[data-answer=skip]').click()
    expect(alex).to_contain_text('Your decision')
    expect(sam).not_to_contain_text('Your decision')
    sd('Day').select_option('3')
    expect(alex).not_to_contain_text('Desert Coffee')
    expect(sam).to_contain_text('Desert Coffee')
    sd('NextDay').click()
    expect(sd('Date')).to_have_text('Day 4 of 7')
    sd('PrevDay').click()
    sd('BoardReset').click()
    expect(sd('Date')).to_have_text('Day 1 of 7')
    expect(alex).not_to_contain_text('Your decision')
    sd('Storyboard').locator('.sb-setup summary').click()
    sd('Event').select_option('birthday')
    expect(alex).to_contain_text('Birthday dedication')
    sd('Repeat').select_option('repeat')
    fit('film')
    sd('Day').select_option('3')
    expect(alex).to_contain_text('Final scene')
    alex.locator('details summary').click()
    expect(alex).to_contain_text('@artist')
    fit('shot')
    sd('Storyboard').locator('[data-days="90"]').click()
    expect(sd('ForecastTitle')).to_have_text('90-day forecast',timeout=15000)
    sd('Day').select_option('90')
    expect(sd('NextDay')).to_be_disabled()
    fit('last')
    sd('Storyboard').locator('[data-days="1"]').click()
    expect(sd('Date')).to_have_text('Day 1 of 1')
    sd('Pair').select_option('echo,tide')
    expect(sd('Paths')).to_contain_text('Jo')
    sd('Dialog').locator('[data-page="Rehearse"]').click()
    expect(sd('Chapter')).to_contain_text('Chapter 1')
    sd('Close').click()
    assert not errors,errors
    page.close()
    check(True,f'DDD {width}px projects two profiles, revises decisions, previews film and costs, resets without touching Rehearse')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        m['seed'](site)
        with server(site) as base:
            admin=prepare(base)
            start=snapshot(site)
            http(base,admin)
            assert start==snapshot(site)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:
                    for width in (1440,375):
                        # DDD checks an expired balance when the shell first opens.
                        # Prime its local double separately for each independent login.
                        admin.json(m['admin_api'],{'action':'balance'})
                        start=snapshot(site)
                        browser_test(base,browser,width)
                        assert start==snapshot(site)
                finally:browser.close()
            assert start==snapshot(site)
            check(True,'no writes to live media, scene state, campaign exposure, inventory, vouchers, provider calls or ledger')
