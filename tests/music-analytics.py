"""Disposable admin + streaming integration. Silent media and synthetic local payment records only."""
import datetime as dt
import json
import os
import runpy
import sqlite3
import tempfile
import time
import uuid
from pathlib import Path

from playwright.sync_api import sync_playwright, expect
from streaming_phase_three import login

tools = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed, cli, server, launch, check, Client = (tools[k] for k in ('seed','cli','server','launch','check','Client'))
endpoint = 'admin/api/music-analytics.php?panel='


def stamp(unix):
    return dt.datetime.fromtimestamp(int(unix), dt.timezone.utc).isoformat()


def listen(site, client, song, events, surface='streaming', release='release-0'):
    session = client.json('api/listening.php?protocol=2')
    pid = uuid.uuid4().hex
    auth = dict(protocol=2, play_id=pid, session_token=session['session_token'], privacy_epoch=session['privacy_epoch'])
    client.json('api/listening.php', dict(**auth, action='begin', track_id=song, context={'app': True},
                playback_method='main', event_id=uuid.uuid4().hex, duration_seconds=76, surface=surface, release_id=release))
    previous = 0
    for event, to, elapsed in events:
        with sqlite3.connect(site/'fixture.sqlite') as db:
            db.execute('UPDATE listening_playbacks SET last_at_ms=last_at_ms-? WHERE play_id=?', (elapsed*1000,pid))
        data = dict(**auth, action='event', event_type=event, event_id=uuid.uuid4().hex, position_seconds=to,
                    duration_seconds=76, elapsed_played_seconds=elapsed)
        if event == 'seek':
            data['seek_from_seconds'] = previous
        client.json('api/listening.php', data)
        if event == 'seek':
            check(client.json('api/listening.php',data)['replayed'], 'Seek retries keep one receipt')
        previous = to
    return pid


def party(site):
    cli(site,"require_once SF_ROOT.'/api/jukebox-core.php';sf_jukebox_schema();")
    now=int(time.time())
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("INSERT INTO jukebox_venues VALUES (5,'The Room')")
        db.execute("""INSERT INTO jukebox_sessions(id,owner_id,venue_id,title,listed,current_id,heartbeat,created)
                       VALUES ('room',5,5,'Listening <night>',0,17,?,?)""",(now,now))
        db.execute("INSERT INTO jukebox_requests VALUES (17,'room',NULL,'nonce','song-1',1,'current',?,?)",(now,now))
        db.execute("INSERT INTO jukebox_remote VALUES ('room',1,'playing',3000,?,1,2)",(now*1000,))
        for phone, status, gen in [('one','approved',2),('two','approved',1),('three','revoked',2)]:
            db.execute("INSERT INTO jukebox_phones VALUES (?,'room',?,NULL,'Private name',?,0,0)",(phone,phone,status))
            db.execute("INSERT INTO jukebox_listener_players VALUES ('room',?,?,1,17,?,?,?,5000)",
                       (phone,phone,gen,now*1000,now*1000+12000))


def verify(site,base):
    guest,user,admin=[Client(base) for _ in range(3)]
    user.login('listener')
    admin.login('artist')
    report=lambda tab: admin.json(endpoint+tab)['report']
    check(guest.get(endpoint+'live')[0]==401 and user.get(endpoint+'conversions')[0]==403,'All reports require an admin')
    check(admin.get(endpoint+'live',method='POST')[0]==405 and admin.get(endpoint+'live&days=2')[0]==400,
          'Read-only access and range validation')
    check('no-store' in admin.get(endpoint+'live')[1]['Cache-Control'],'Private, uncached responses')
    check(report('retention')['totals']['plays']==0 and report('live')['listeners']==0,'Fresh install supports empty reports')
    first=listen(site,guest,'song-0',[('progress',15,15)])
    second=listen(site,guest,'song-0',[('progress',11,11)])
    third=listen(site,user,'song-1',[('progress',12,12)],'radio','release-1')
    engagement=json.loads(cli(site,"echo json_encode(sf_engagement_analytics(30));"))
    check(engagement['guest_visits']==1 and engagement['guest_repeat_starts']==1 and engagement['preview_starts']==2
          and engagement['listeners']==1 and engagement['repeat_listeners']==0 and engagement['repeat_starts']==1
          and 'visit_key' not in json.dumps(engagement),
          'Guest repeats use one anonymous visit without adding an identified listener')
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("INSERT OR IGNORE INTO user_profiles(user_id,country_code,updated_at) VALUES(2,'US','now')")
        db.execute("UPDATE user_profiles SET country_code='US' WHERE user_id=2")
    party(site)
    live=report('live')
    check(live['listeners']==2 and live['channels']=={'Streaming':1,'Radio':1} and live['places']=={'Unknown':1,'US':1},
          'One guest session plus one signed-in listener with self-declared country')
    check(live['parties']==[dict(title='Listening <night>',venue='The Room',track='Earth Girl',phones=2,remote=1)],
          'Venue playback, approved phones and current-generation remote players are distinct')
    check(all(x not in json.dumps(live) for x in ('Private name','@example',first,'visit_key','user_id')),
          'No phone names, emails, session or account IDs in the aggregates')
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("UPDATE jukebox_remote SET sampled_at_ms=sampled_at_ms-7000")
        db.execute("UPDATE listening_playbacks SET state='paused' WHERE play_id=?",(first,))
        db.execute("UPDATE listening_playbacks SET last_at_ms=last_at_ms-31000 WHERE play_id=?",(second,))
    live=report('live')
    check(live['listeners']==1 and not live['parties'],'Paused, stale and buffering players leave the live report')
    guest.json('api/auth.php',dict(action='register',entry='live_streaming',display_name='New listener',
               email='signup@example.invalid',password='local-test-password',confirm='local-test-password'),201)
    check(report('conversions')['matched']['registrations']==1,'A real same-browser signup connects once to the last guest listen')
    play=listen(site,user,'song-0',[('progress',15,15),('seek',4,15),('playing',4,15),('progress',10,21),
                                     ('seek',41,21),('playing',41,21),('skip',47,27)])
    preview=listen(site,Client(base),'song-0',[('pause',60,60)])
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("UPDATE listening_playbacks SET last_at_ms=last_at_ms-1900000 WHERE play_id IN (?,?)",(preview,first))
    r=report('retention&track=song-0')
    check(r['totals']==dict(plays=4,heard=4,replays=1,finishes=0,skips=1,exits=1,forward=1,rewinds=1,previews=1,estimated=0),
          'Heard overlap, seeks, song skips, inactive exits and preview boundaries stay distinct')
    check(r['moments']['4']['rewinds']==1 and r['moments']['10']['forward']==1 and r['moments']['47']['skips']==1
          and r['moments']['15']['exits']==1 and r['bins'][5]['reach']==1 and r['bins'][1]['replays']==1,
          'Seek distance is never credited as heard and the heatmap preserves individual seconds')
    with sqlite3.connect(site/'fixture.sqlite') as db:
        check(db.execute("SELECT SUM(listened_seconds) FROM listening_events WHERE play_id=?",(play,)).fetchone()[0]==27,
              'Canonical measured time and playback receipts are preserved')
    return admin,user,report,play,third


def compare(site,report):
    path=site/'data/releases.json'
    albums=json.loads(path.read_text())
    start=(int(time.time())//86400-110)*86400
    albums[0]['release_date']=stamp(start)[:10]
    albums[1].update(type='single',release_date=stamp(time.time())[:10])
    albums[1]['track_ids'].append('song-0')
    albums[2]['release_date']=''
    path.write_text(json.dumps(albums))
    with sqlite3.connect(site/'fixture.sqlite') as db:
        for day in (-1,0,6,7,29,30,89,90):
            db.execute("""INSERT INTO listening_events(session_key,track_id,event_type,created_at)
                          VALUES ('old','song-0','start',?)""",(stamp(start+day*86400),))
    r=report('releases')
    a={row['id']:row for row in r['albums']}
    check([a['release-0']['windows'][str(d)]['starts'] for d in (7,30,90)]==[2,4,6],
          'UTC release windows use inclusive starts and exclusive ends, independent of report range')
    w=a['release-1']['windows']['7']
    check(w['days']==1 and not w['complete'] and w['starts']==1 and w['seconds']==12 and 'release-2' not in a,
          'Partial single, shared track, measured time and undated release handling')


def commerce(site,report,play,third):
    now=int(time.time())
    cli(site,"sf_billing_ensure_schema();")
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute('UPDATE listening_events SET created_at=? WHERE play_id=?',(stamp(now-75),third))
        db.execute('UPDATE listening_events SET created_at=? WHERE play_id=?',(stamp(now-55),play))
        for key,sub,age,live in [('one','paid',30,True),('two','paid',10,True),('three','test',10,False),
                                 ('four','unknown',10,None),('old','legacy',100*86400,True),('new','legacy',30,True),
                                 ('cycle','renewal',10,True)]:
            db.execute("""INSERT INTO billing_invoices(user_id,provider,provider_invoice_id,provider_subscription_id,
                          amount_paid_cents,currency,status,created_at,paid_at) VALUES (2,'stripe',?,?,400,'USD','paid',?,?)""",
                       (key,sub,stamp(now-age),stamp(now-age)))
            for first in (True,False):
                db.execute("""INSERT INTO billing_audit_log(user_id,provider,action,reference_id,details_json,created_at)
                       VALUES(2,'stripe','invoice_paid',?,?,?)""",
                       (key,json.dumps(dict(new_invoice=first,livemode=live,billing_reason='subscription_cycle' if key=='cycle' else 'subscription_create')),stamp(now-age)))
    orders=site/'storage/orders'
    orders.mkdir(exist_ok=True)
    def write(key,kind='paid',age=5,refund=0,uid=2,live=True):
        row=dict(id='SF-'+key,status=kind,user_id=uid,created_at=stamp(now-age),quote=dict(total_cents=1000,currency='USD'),
                 payment=dict(status=kind,provider='stripe',checkout_session_id='cs_live_'+key,payment_intent='pi_'+key,
                 livemode=live,amount_cents=1000,refunded_cents=refund,currency='USD',paid_at=stamp(now)),
                 timeline=[dict(type='payment_confirmed')])
        (orders/(key+'.json')).write_text(json.dumps(row))
    write('GOOD','partially_refunded',refund=200)
    write('REVERSED','refunded',refund=1000)
    write('TEST',live=False)
    write('UNLINKED',uid=0)
    write('EARLIER',age=65)
    write('BEFORE',age=85)
    r=report('conversions')
    check(r['totals']==dict(registrations=1,subscriptions=1,purchases=4) and
          r['matched']==dict(registrations=1,subscriptions=1,purchases=2) and r['quality']['excludedInvoices']==3,
          'Verified first payments only, no alias, renewals, test payments or full refunds')
    check(r['amounts']=={'USD':2200} and {s['id']:s['amounts']['USD'] for s in r['rows']}=={'song-0':1200,'song-1':1000},
          'Latest qualifying song before checkout wins once and order refunds reduce matched payments')


def dashboard(pw,site,base,engine):
    browser=launch(pw,engine)
    p=browser.new_page(service_workers='block',has_touch=True,viewport={'width':1440,'height':940})
    errors=[]
    p.on('pageerror',lambda e:errors.append(str(e)))
    p.set_default_timeout(8000)
    login(p,base,'artist')
    panel=p.locator('#musicAnalytics')
    def shot(name):
        if os.getenv('SF_ANALYTICS_IMAGES') and engine=='chromium':
            panel.screenshot(path=str(Path(os.environ['SF_ANALYTICS_IMAGES'])/(name+'.png')))
    def fits():
        return panel.evaluate('el=>el.scrollWidth<=el.clientWidth+1 && el.getBoundingClientRect().right<=innerWidth+1')
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("UPDATE listening_playbacks SET last_at_ms=? WHERE state='playing'",(int(time.time()*1000),))
        db.execute("UPDATE jukebox_sessions SET heartbeat=?",(int(time.time()),))
        db.execute("UPDATE jukebox_remote SET sampled_at_ms=?",(int(time.time()*1000),))
    p.goto(base+'/admin/?view=analytics')
    expect(panel.locator('.ma-stats')).to_be_visible()
    expect(p.locator('.analytics-primary-stats')).to_be_visible()
    shot('live')
    check(fits() and '<night>' in panel.inner_text() and not panel.locator('night').count(),engine+' legacy analytics and escaped party labels')
    panel.locator('[data-panel=retention]').click()
    expect(panel.locator('[data-chart]')).to_be_visible()
    panel.locator('[data-control=metric]').select_option('skips')
    expect(panel.locator('.ma-times')).to_contain_text('0:47')
    panel.locator('.ma-scrub').focus()
    p.keyboard.press('Home')
    expect(panel.locator('[data-range]')).to_contain_text('0:00')
    panel.locator('[data-bin="2"]').click()
    expect(panel.locator('.ma-times')).to_contain_text('0:10')
    shot('retention')
    panel.locator('[data-step="1"]').click()
    expect(panel.locator('.ma-times')).to_contain_text('0:15')
    expected=p.request.get(base+'/admin/api/music-analytics.php?panel=retention&track=song-1').json()['report']['totals']['plays']
    panel.locator('[data-control=track]').select_option('song-1')
    expect(panel.locator('.ma-stats strong').first).to_have_text(str(expected))
    p.locator('#analyticsDays').select_option('7')
    expect(panel.locator('[data-stamp]')).to_have_text('Last 7 days')
    expect(panel.locator('[data-control=track]')).to_have_value('song-1')
    check(fits(),engine+' retention segment actions and date range persist')
    panel.locator('[data-panel=releases]').click()
    panel.locator('[data-span="90"]').click()
    expect(panel.locator('tbody tr').first).to_contain_text('Happier Than Hay')
    shot('releases')
    panel.locator('[data-control=type]').select_option('single')
    panel.locator('[data-control=compare]').select_option('seconds')
    expect(panel.locator('tbody tr')).to_have_count(1)
    panel.locator('[data-panel=conversions]').click()
    expect(panel.locator('tbody tr')).to_have_count(2)
    shot('conversions')
    check(fits(),engine+' all four reports and release filters')
    p.set_viewport_size({'width':390,'height':844})
    for tab in ['conversions','releases','live','retention']:
        panel.locator('[data-panel='+tab+']').tap()
        expect(panel.locator('[data-stamp]')).not_to_have_text('')
        check(fits() and 'unavailable' not in panel.inner_text().lower(),engine+' 390px '+tab)
        shot(tab+'-phone')
    # A real guest player runs alongside the Admin report. No audio leaves this site.
    player=browser.new_page(service_workers='block',viewport={'width':390,'height':844},has_touch=True)
    player.set_default_timeout(10000)
    captured=[]
    player.on('request',lambda r:captured.append(r.post_data_json) if r.url.endswith('/api/listening.php') and r.method=='POST' else None)
    player.goto(base)
    player.tap('#play')
    player.wait_for_function('document.querySelector("audio").currentTime>1.4')
    with player.expect_response(lambda r:r.url.endswith('/api/listening.php') and r.request.method=='POST' and r.request.post_data_json.get('event_type')=='seek') as jump:
        player.evaluate('document.querySelector("audio").currentTime=32')
    assert jump.value.ok
    start=next(x for x in captured if x['action']=='begin')
    seek=next(x for x in captured if x['event_type']=='seek')
    check(start['surface']=='streaming' and start['release_id'] and 0<seek['seek_from_seconds']<5 and int(seek['position_seconds'])==32,
          engine+' actual player sends release and seek endpoints')
    if engine=='chromium':
        panel.locator('[data-panel=live]').click()
        expect(panel.locator('.ma-stats')).to_be_visible()
        with p.expect_response(lambda r:'music-analytics.php?panel=live' in r.url,timeout=14000):
            player.click('#play')
        expect(panel.locator('.ma-stats')).to_be_visible()
        panel.locator('[data-panel=retention]').click()
        expect(panel.locator('[data-control=track]')).to_be_visible()
        check(True,'Live refresh works alongside player activity')
    player.close()
    check(not errors,engine+' no page errors '+str(errors))
    browser.close()


def privacy(root,report,play):
    cli(root,'sf_personalization_clear_history(2);')
    check(report('conversions')['matched']==dict(registrations=1,subscriptions=0,purchases=0),
          'History withdrawal removes account attribution while keeping unrelated registrations')
    cli(root,'sf_personalization_clear_history(3);')
    check(not report('conversions')['rows'],'Clearing new account history unlinks its signup')
    with sqlite3.connect(root/'fixture.sqlite') as db:
        check(not db.execute("SELECT COUNT(*) FROM listening_jumps WHERE play_id=?",(play,)).fetchone()[0]
              and db.execute("SELECT COUNT(*) FROM listening_jumps").fetchone()[0]>0,
              'Deleting play history removes only that account’s jump details')


if __name__=='__main__':
    with tempfile.TemporaryDirectory(prefix='sf-music-') as tmp:
        root=Path(tmp)
        seed(root)
        with server(root) as base_url:
            admin,user,report,play,third=verify(root,base_url)
            compare(root,report)
            commerce(root,report,play,third)
            with sync_playwright() as pw:
                for engine in (['chromium','webkit'] if os.getenv('SF_WEBKIT')=='1' else ['chromium']):
                    dashboard(pw,root,base_url,engine)
            privacy(root,report,play)
