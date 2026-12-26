"""Gift ranking, aggregate learning and campaign economics. No provider I/O."""
import json
import os
import runpy
import sqlite3
import tempfile
import time
from pathlib import Path
from playwright.sync_api import expect, sync_playwright
from streaming_phase_three import login

m = runpy.run_path(str(Path(__file__).with_name('partnerships.py')))
prepare, Client, server, cli, check, launch = [m[k] for k in ('prepare', 'Client', 'server', 'cli', 'check', 'launch')]
api = 'admin/api/partner-insights.php'

def test(site, base):
    admin = Client(base)
    admin.login('artist')
    def save(brand, product, **options):
        offer = dict(brand=brand, product=product, reward='Save 10%', anySong=True, active=True,
                     photos=[m['png']], budget=1200)
        return admin.json(m['api'], dict(action='save', partner=offer | options))['partner']

    coffee = save('Valley', 'House coffee')
    tickets = save('Sound', 'Backstage pass')
    apparel = save('Desert', 'Signed shirt')
    streak = save('Local', 'Loyalty reward')
    neutral = save('Park', 'Souvenir')
    fallback = save('Sky', 'Keyring')
    tagged = save('Specific', 'Hat', anySong=False, tracks=['song-1'])
    with sqlite3.connect(site/'fixture.sqlite') as db:
        # Simulate v1.3.383, where only the usage, product and budget tables existed.
        db.execute('DROP TABLE video_partner_performance')
    assert admin.json(api)['performance']['overview'] is None

    def php(src):
        raw=cli(site, "require_once SF_ROOT.'/api/partner-insights.php';" + src)
        try:return json.loads(raw)
        except ValueError as error:raise AssertionError(raw[:600]) from error

    def preview(day='afternoon', song='song-0', **context):
        return php("""echo json_encode(sf_partner_preview('%s','%s',30,json_decode('%s',true)));""" %
                   (song, day, json.dumps(context)))
    assert preview('morning')['id'] == coffee['id']
    assert preview('morning', song='song-1')['id'] == tagged['id']
    assert preview('morning', song='song-1', excluded=[tagged['id']])['id'] == coffee['id']
    assert preview(story='backstage')['id'] == tickets['id']
    assert preview(liked_song=True)['id'] == apparel['id']
    assert preview(finished=6)['id'] == streak['id']
    assert preview(previousBrand='Park')['id'] == neutral['id']
    assert preview(story='backstage', memory=False, seed='one') == preview(finished=6, memory=False, seed='two')
    check(True, 'specific songs, daypart, replay, story setting, loyalty, prior brand and opt-out match')
    restricted = [p['id'] for p in [coffee,tickets,apparel,streak]]
    def draws():
        return php("""$offers=[];for($n=0;$n<24;$n++)$offers[]=sf_partner_preview('song-0','afternoon',30,
            ['seed'=>'private-demo-'.$n,'excluded'=>json_decode('%s',true)])['id'];echo json_encode($offers);"""%
            json.dumps(restricted))
    picks=draws()
    assert picks==draws() and len(set(picks))==2
    with sqlite3.connect(site/'fixture.sqlite') as db:
        for table in ('video_partner_costs','video_partner_usage','video_vouchers'):
            assert not db.execute('SELECT 1 FROM '+table).fetchone()
        assert not db.execute("SELECT 1 FROM sqlite_master WHERE name='video_partner_performance'").fetchone()
    check(True,'distinct story seeds yield repeatable fresh selections, no live writes from rehearsal')
    # Two listeners. One opened two videos and completed one, the second passed.
    def job(n, listener, style='appreciation', track='song-0'):
        return dict(id='%032x'%n,created=int(time.time()),auto=True,stage='voice',play='private-play',performance=dict(topic=style),
                    experience=dict(offer=dict(id=fallback['id'],revision=fallback['revision'],
                    matchedDaypart='morning',track=track),audience=listener*64))
    jobs=[job(100,'f'),job(101,'f'),job(102,'d','storytelling','song-1'),job(103,'e')]
    php("""
        $jobs=json_decode('%s',true);
        $image='%s';
        foreach($jobs as $n=>$job){
            $offer=$job['experience']['offer'];
            if(!sf_partner_budget_hold($offer,$job['id'],30000))throw new RuntimeException('test hold');
            $failed=$n===3;
            $job['reservation']=['credits'=>30,'released'=>$failed?28:0];
            $job['state']=$failed?'failed':'ready';$job['spent']=$failed?2:30;
            sf_partner_budget_sync($job);
            foreach(['brief','image','image'] as $event)sf_partner_record_usage($job,$event,[$image]);
            if($failed){sf_partner_record_usage($job,'failed');continue;}
            foreach(['video','ready','shown','shown'] as $event)sf_partner_record_usage($job,$event);
            if($n<2){
                sf_partner_record_usage($job,'answered',[$n===0?'gift':'song']);
                sf_partner_record_usage($job,'answered',['private-answer']);
                sf_partner_record_usage($job,'completed');
            }
            sf_partner_record_usage($job,'skipped');
            if($n===0){
                if(!sf_partner_issue(2,'song-0',$offer['id'],$offer['revision'],$job['id']))throw new RuntimeException('test voucher');
                sf_db()->exec("UPDATE video_vouchers SET seen=1,redeemed_at='2026-12-27'");
            }
        }
        echo json_encode(true);
    """%(json.dumps(jobs),fallback['photos'][0].split('=')[-1]))
    data=admin.json(api+'?partner='+fallback['id']+'&days=7')
    results=data['performance']
    overview=results['overview']
    assert overview['cost']==92 and overview['attempts']==4 and overview['ready']==3
    assert overview['plays']==3 and overview['engaged']==1 and overview['responses']==2
    assert overview['finished']==2 and overview['completionRate']==66.7 and overview['skips']==1
    assert overview['conversion']==100 and overview['perEngaged']==92 and overview['perRedemption']==92
    assert overview['perCompletion']==46 and overview['perRender']==30.667
    assert results['scripts'][0]['label']=='Appreciation' and results['scripts'][0]['redeemed']==1
    assert {c['label'] for c in results['choices']}=={'Open gift','Play song'}
    assert results['songs'][0]['label']=='Daily Delusions' and results['songs'][0]['conversion']==100
    assert {g['label'] for g in results['genres']}=={'Rock','Roots','Pop'}
    assert results['times'][0]['label']=='Morning'
    asset=results['assets'][fallback['photos'][0].split('=')[-1]]
    assert asset['plays']==3 and asset['conversion']==100 and asset['attempts']==4
    assert data['forecast']['days']==85 and data['forecast']['renders']==36
    assert not any(secret in json.dumps(data) for secret in ('private-', 'user_id','audience','f'*64, jobs[0]['id']))
    assert set(draws())=={fallback['id']}
    assert any('recent placements' in reason for reason in preview(excluded=restricted)['decision']['why'])
    assert preview('morning',song='song-1')['id']==tagged['id']
    assert php("echo json_encode(sf_partner_match(2,'song-0',30));")['id']!=fallback['id']
    check(True,'upgraded director measurements deduplicate retries and decisions, charge failures and rank with engagement evidence')
    check(True,'conversion by song, genre, script, ending, image and listening time plus costs, engaged reach and forecast')
    return fallback['id']

def ui(base,partner):
    with sync_playwright() as pw:
        browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
        page=browser.new_page(viewport=dict(width=1420,height=940),service_workers='block')
        errors=[]
        page.on('pageerror',lambda error:errors.append(str(error)))
        page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
        login(page,base,'artist')
        page.goto(base+'/admin/?view=partnerships')
        root=page.locator('#partnerInsights')
        root.locator('[data-partner-filter]').select_option(partner)
        expect(root.locator('[data-stat=conversion]')).to_have_text('100%')
        expect(root.locator('.pi-forecast')).to_contain_text('85 more days')
        expect(root.locator('.pi-photos')).to_contain_text('1 of 1 vouchers used')
        for width in [1420,860,375]:
            page.set_viewport_size(dict(width=width,height=920))
            for key,label in dict(scripts='Appreciation',choices='Open gift',songs='Daily Delusions',
                                  genres='Rock',times='Morning').items():
                root.locator('[data-group]').select_option(key)
                expect(root.locator('[data-results]')).to_contain_text(label)
                assert root.evaluate('e=>e.scrollWidth<=e.clientWidth+1')
        assert not errors,errors
        browser.close()
        check(True,'admin campaign ranking and forecasts fit wide, tablet and phone widths')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        prepare(site)
        with server(site) as base:
            ui(base,test(site,base))
