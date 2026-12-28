"""A branded series uses the existing render ledger. No Runway or gift service calls."""
import concurrent.futures as futures
import json
import os
from pathlib import Path
import runpy
import sqlite3
import tempfile
import time
from playwright.sync_api import expect, sync_playwright
from streaming_phase_three import login

m=runpy.run_path(str(Path(__file__).with_name('partnerships.py')))
prepare,Client,server,cli,check,launch=[m[k] for k in ('prepare','Client','server','cli','check','launch')]
api=m['api']
series=dict(appearances=3,spacingDays=2,objective='Take a coffee break with the artist',
            beats=['Bring a cup to soundcheck','Compare two songs on the porch','Thank the listener after the set'],voucherLimit=1)

def campaign_tests(site,base):
    admin=Client(base)
    admin.login('artist')
    def save(data,status=200):
        return admin.json(api,dict(action='save',partner=data),status).get('partner')
    def php(src):
        raw=cli(site,"require_once SF_ROOT.'/api/partner-insights.php';"+src)
        return json.loads(raw)
    def arg(o):
        return "json_decode('"+json.dumps(o)+"',true)"
    for change in [dict(appearances=0),dict(appearances=9),dict(spacingDays=0),dict(spacingDays=1.1),
                   dict(voucherLimit=-1),dict(voucherLimit=1000001),dict(beats=['A','A','C']),
                   dict(beats=['A','B']),dict(objective=' '),dict(untrusted='on')]:
        save(m['demo']|dict(campaign=series|change),422)
    offer=save(m['demo']|dict(campaign=series))
    assert offer['campaign']==series
    pid=offer['id']
    token=offer['revision']
    assert save(offer|dict(budget=1400))['revision']==token
    def pick(user=2,preview=False,song='song-0',**ctx):
        cb="sf_partner_preview('%s','morning',30,"%song if preview else "sf_partner_match(%d,'%s',30,"%(user,song)
        return php('echo json_encode('+cb+arg({'memory':True}|ctx)+'));')
    now=int(time.time())
    def context(step,days,skips=0):
        return {pid:dict(step=step,time=now-days*86400,skips=skips,revision=token)}
    assert not pick(memory=False)
    assert not pick(sponsorFatigue=True)
    assert not pick(campaigns=context(1,1))
    assert not pick(campaigns=context(1,3,1))
    assert not pick(campaigns=context(2,10,2))
    assert not pick(campaigns=context(3,10))
    assert not pick(preview=True,spent={pid:1371})
    assert pick(preview=True,spent={pid:1370})
    for k in range(3):
        choice=pick(preview=True,campaigns=context(k,2))
        d=choice['decision']['campaign']
        assert d==dict(step=k+1,total=3,objective=series['objective'],beat=series['beats'][k],rewardNow=k==2)
    def sql(query,*args):
        with sqlite3.connect(site/'fixture.sqlite') as db:
            r=db.execute(query,args)
            return r.fetchone()[0] if r.description else r.rowcount
    for table in ['video_partner_steps','video_vouchers','video_partner_costs','video_partner_usage']:
        assert sql('SELECT COUNT(*) FROM '+table)==0
    check(True,'story editor validation, spacing, skips, opt-out, caps and read-only rehearsal')
    audience=php("""echo json_encode(hash_hmac('sha256','partnership-listener|2',sf_ai_secret_key()));""")
    def hold(p,job,person=audience):
        return php("echo json_encode(sf_partner_budget_hold("+arg(p)+",'"+job+"',30000,false,'"+person+"'));")
    def settle(p,job,outcome,person=audience):
        rec=dict(id=job,created=now,auto=True,state='failed' if outcome=='failed' else 'ready',
                 stage='voice',spent=0 if outcome=='failed' else 30,reservation=dict(credits=30,released=30 if outcome=='failed' else 0),
                 experience=dict(audience=person,offer=p))
        return php('$job='+arg(rec)+""";
            sf_partner_budget_sync($job);sf_partner_record_usage($job,$job['state']);
            if($job['state']==='ready'){
                sf_partner_record_usage($job,'shown');sf_partner_record_usage($job,'shown');
                sf_partner_record_usage($job,'"""+outcome+"""');
            }
            echo json_encode(sf_partner_story_inventory());""")
    def grant(job):
        return php("echo json_encode(sf_partner_issue(2,'song-0','"+pid+"','"+token+"','"+job+"'));")
    def current(job):
        return php("echo json_encode(sf_partner_current(2,'song-0','"+pid+"','"+token+"','"+job+"'));")
    first=pick()
    assert not php("echo json_encode(sf_partner_reward_now("+arg(first)+"));")
    assert php("""require_once SF_ROOT.'/api/runway-hero.php';
        $p="""+arg(first)+""";
        $p['decision']['campaign']['beat']='Free shipping, voucher and coupon 10%!';
        $context=sf_runway_gift_brief(['offer'=>$p],$p);
        if(!empty($context['partnership']['campaign']['beat'])||isset($context['partnership']['reward']))throw new RuntimeException('future offer leaked');
        foreach(SF_RUNWAY_FORMATS as $format=>$spec){
            $b=$context+['min_words'=>$spec['minWords']-1,'max_words'=>$spec['maxWords']-1,'max_characters'=>$spec['maxCharacters']-6];
            for($i=1;$i<8;$i++){
                $b['partnership']['campaign']['step']=$i;
                $writer='mock';
                $line=sf_runway_gift_lines(['Desert Coffee offers you a free voucher today, want it?'],$b,'Dave',$writer);
                $errors=[];
                if($writer!=='local'||!sf_runway_takes($line,$b,'Dave',$errors)||sf_runway_commercial_claim($line[0]))
                    throw new RuntimeException("Invalid $format intro ".json_encode([$line,$errors]));
            }
        }
        echo json_encode(true);""")
    check(True,'early campaign terms stripped and premature coupon claims rejected at every voice length')
    assert hold(first,'1'*32)
    assert not hold(first,'2'*32)
    assert not grant('1'*32)
    settle(first,'1'*32,'skipped')
    assert current('1'*32)
    assert not grant('1'*32)
    assert sql('SELECT skipped FROM video_partner_steps')==1
    assert not hold(first,'3'*32)
    second=pick(campaigns=context(1,5,1))
    assert not hold(second,'4'*32)
    assert sql('UPDATE video_partner_steps SET shown_at=? WHERE chapter=1',now-5*86400)==1
    with futures.ThreadPoolExecutor(max_workers=2) as workers:
        holds=list(workers.map(lambda job: hold(second,job),['5'*32,'6'*32]))
    assert sum(holds)==1
    j='5'*32 if holds[0] else '6'*32
    settle(second,j,'completed')
    assert not grant(j)
    assert sql('UPDATE video_partner_steps SET shown_at=? WHERE chapter=2',now-5*86400)==1
    check(True,'only verified exposures advance and duplicate receipts or simultaneous holds cannot skip chapters')
    last=pick(campaigns=context(2,5,1))
    assert hold(last,'7'*32)
    assert not pick(user=1)
    assert not grant('7'*32)
    settle(last,'7'*32,'failed')
    assert pick(user=1)
    assert hold(last,'8'*32)
    assert settle(last,'8'*32,'completed')[pid]==1
    assert not grant('7'*32)
    reward=grant('8'*32)
    assert reward['reward']==offer['reward'] and reward==grant('8'*32)
    assert not pick(user=1)
    assert not hold(first,'9'*32,'c'*64)
    assert not pick(user=2)
    assert current('1'*32) and current(j) and not grant(j)
    stats=admin.json(api)['partners'][0]
    assert stats['issued']==stats['allocated']==1 and stats['spent']==90
    check(True,'finale inventory held before render, failure releases capacity, one voucher per listener and campaign limit')
    # Two distinct audiences racing to acquire the only final reward.
    single=save(m['demo']|dict(campaign=dict(voucherLimit=1),brand='One left'))
    simple=pick(user=1)
    assert simple['id']==single['id']
    with futures.ThreadPoolExecutor(max_workers=2) as workers:
        holds=list(workers.map(lambda k:hold(simple,k*32,k*64),'bc'))
    assert sum(holds)==1 and not pick(user=1)
    sql("UPDATE video_partner_steps SET deadline=1 WHERE partner_id=?",single['id'])
    assert pick(user=1)['id']==single['id']
    check(True,'concurrent last-voucher reservation, expiration and next eligible sponsor fallback')

def browser_tests(browser,base):
    page=browser.new_page(viewport=dict(width=1400,height=900))
    page.set_default_timeout(18000)
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',lambda r:r.fulfill(json={'ok':True,'models':[]}))
    login(page,base,'artist')
    page.goto(base+'/admin/?view=partnerships')
    loc=page.locator
    item=loc('.partner-row').filter(has_text='Desert Coffee')
    expect(item.locator('.partner-state')).to_have_text('Voucher limit reached')
    expect(item).to_contain_text('3 chapters')
    item.locator('[data-edit]').click()
    expect(loc('[name=chapter3]')).to_have_value(series['beats'][2])
    expect(loc('[name=voucherLimit]')).to_have_value('1')
    loc('[name=appearances]').select_option('1')
    expect(loc('#partnerSeries')).to_be_hidden()
    loc('[name=appearances]').select_option('4')
    expect(loc('[name=chapter3]')).to_have_value(series['beats'][2])
    loc('[name=chapter4]').fill('Celebrate the encore')
    loc('[name=voucherLimit]').fill('5')
    loc('[name=spacingDays]').fill('3')
    page.set_viewport_size(dict(width=375,height=780))
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
    loc('#partnerEditor [type=submit]').click()
    expect(item).to_contain_text('4 chapters · 3d apart')
    expect(item).to_contain_text('1 of 5 vouchers allocated')
    item.locator('[data-edit]').click()
    expect(loc('[name=chapter4]')).to_have_value('Celebrate the encore')
    page.close()
    check(True,'desktop and mobile plan editing, pacing, inventory and finale details survive a reload')

def render_series(site,base):
    """Exercise the full authenticated production path with local provider doubles."""
    admin=Client(base);admin.login('artist')
    user=Client(base);user.login('listener')
    production=runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
    stage=production['api']
    admin.json(production['admin_api'],production['settings'])
    user.json(stage,dict(action='experience',owner=2,preferences=dict(enabled=True,frequency='often')))
    partner=admin.json(api,dict(action='save',partner=m['demo']|dict(campaign=series)))['partner']
    path=site/'storage/runway/index.json'
    def listen(n):
        # Elapse three days without a clock dependency or provider access.
        if n>1:
            state=json.loads(path.read_text())
            for row in state['jobs'].values():row['created']-=3*86400
            for memory in state['stories'].values():
                memory['campaigns'][partner['id']]['time']-=3*86400
            path.write_text(json.dumps(state))
            with sqlite3.connect(site/'fixture.sqlite') as db:
                db.execute('UPDATE video_partner_steps SET shown_at=shown_at-3*86400')
        start,event=production['record'](site,user)
        event('progress',7.2,7.2)
        job=user.json(stage,start)['job']
        assert job['state']=='queued',job
        brief=production['briefs'](site)[-1]['partnership']
        assert brief['campaign']['step']==n and brief['campaign']['beat']==series['beats'][n-1]
        assert ('reward' in brief)==(n==3)
        msg=dict(owner=2,action='message',id=job['id'])
        for _ in range(14):
            job=production['poll'](site,user,msg)
            if job['state']=='waiting':break
        else:raise AssertionError(job)
        event('complete',14,14)
        ready=user.json(stage,msg)['job']
        assert ready['state']=='ready',ready
        assert bool(ready.get('gift'))==(n==3),ready
        assert any(x['id']=='open' for x in ready['story']['choices'])==(n==3)
        image=dict(production['calls'](site))['text_to_image']['promptText']
        assert '@product' in image and series['beats'][n-1] not in image
        assert 'product' in [r['tag'] for r in dict(production['calls'](site))['text_to_image']['referenceImages']]
        assert ('inbox' in ready['line'].lower())==(n==3),ready['line']
        assert ('10%' in ready['line'])==(n==3),ready['line']
        user.json(stage,dict(msg,action='played'))
        gift=dict(msg,action='gift')
        if n<3:
            user.json(stage,gift,404)
            user.json(stage,dict(msg,action='story_choice',choice='open'),422)
            assert not user.json(m['inbox'])['vouchers']
        else:
            import runpy
            from pathlib import Path
            runpy.run_path(str(Path(__file__).with_name('runway-gifts.py')))['watch'](user,stage,gift,ready)
            voucher=user.json(stage,gift)['voucher']
            assert voucher['reward']=='Save 10%' and user.json(stage,gift)['voucher']==voucher
            assert user.json(m['inbox'])['vouchers']==[voucher]
        user.json(stage,dict(msg,action='engage',event='completed'))
        return ready['line']
    lines=[listen(n) for n in [1,2,3]]
    assert len(set(lines))==3
    check(True,'three authenticated listens carry approved beats and product references, reward cues and delivery only in the finale')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))['seed'](site)
        runpy.run_path(str(Path(__file__).with_name('runway-art-fixture.py')))['install'](site)
        with server(site) as base:render_series(site,base)
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        prepare(site)
        with server(site) as base:
            campaign_tests(site,base)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:browser_tests(browser,base)
                finally:browser.close()
