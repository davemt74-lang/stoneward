"""Paid work is gated by a per-listener cadence, the campaign and the site budget."""
from pathlib import Path
import json, runpy, tempfile
load=lambda name:runpy.run_path(str(Path(__file__).with_name(name+'.py')))
m=load('runway-messages')
p=load('partnerships')
art=load('runway-art-fixture')
api,Client,check=[m[k] for k in ('api','Client','check')]
def test(site,base):
    admin=Client(base);admin.login('artist')
    user=Client(base);user.login('listener')
    admin.json(m['admin_api'],m['settings'])
    def state():return json.loads((site/'storage/runway/index.json').read_text())
    def report():return admin.json('admin/api/runway-debug.php')['report']['listener']
    def configure(expected=200,**options):
        admin.json(m['admin_api'],dict(action='listener_settings',enabled=True,format='short',confirmed=True,**options),expected)
    def begin(due,listener=user,surface='streaming'):
        request,event=m['record'](site,listener,surface=surface)
        receipt=event('progress',7.2,7.2,checkpoint=True)
        assert receipt['video'].get('intervalDue',True)==due,(receipt,state().get('videoCounts'))
        return request,event
    def complete(event):
        event('complete',14,14)
    def partner(payload):
        return admin.json(p['api'],dict(action='save',partner=payload))['partner']
    def no_charge():
        s=state()
        assert not s['jobs'] and not s['reserved'] and not s['today']
        assert not m['calls'](site) and not m['briefs'](site) and not m['visions'](site)
    def held(request):
        assert user.json(api,request)['job']=={'state':'still'}
        no_charge()
    initial=report()
    assert initial['interval']=='intelligent' and initial['sponsoredOnly']
    for bad in ['0',2,False,'2 songs','6',None]:configure(422,interval=bad)
    for bad in [None,'false',0,1]:configure(422,sponsoredOnly=bad)
    first,event=begin(True);held(first);complete(event)
    check(True,'default sponsored-only skips unmatched opportunities before any provider or reservation')
    configure(interval='2')
    request,event=begin(False);held(request)
    event('skip',8,8)
    request,event=begin(False);event('seek',13,0+7.2);event('complete',14,8.2)
    request,event=begin(False,surface='film');complete(event)
    request,event=begin(False);complete(event)
    configure()
    assert report()['interval']=='2' and report()['sponsoredOnly']
    request,event=begin(False,admin);complete(event)
    request,event=begin(True);held(request);complete(event)
    check(True,'skipped, sought and film-replay songs do not advance the cadence, accounts stay independent')
    for n in [1,3,4,5]:
        configure(interval=str(n))
        for i in range(n*2):
            due=(i+1)%n==0
            req,event=begin(due)
            if not i or due:held(req)
            complete(event)
        check(True,f'{n}-song cadence repeats after a complete cycle and cannot be forced by a prepare request')
    offer=partner(dict(p['demo'],budget=1))
    configure(interval='2')
    for due in (False,True):
        req,event=begin(due);held(req);complete(event)
    check(True,'unfunded partner cannot enter a script or turn into an artist-funded expense')
    offer=partner(dict(offer,budget=400))
    admin.json('admin/api/runway-music-films.php',dict(action='save',enabled=True))
    req,event=begin(False);held(req);complete(event)
    req,event=begin(True)
    row=user.json(api,req)['job']
    assert row['state']=='queued',row
    stored=state()['jobs'][row['id']]
    assert stored['musicFilm'] and stored['experience']['offer']['id']==offer['id']
    msg=dict(action='message',owner=2,id=row['id'])
    for _ in range(12):
        job=m['poll'](site,user,msg)
        if job['state']=='waiting':break
    else:raise AssertionError((job,state()['jobs'][row['id']].get('message')))
    complete(event)
    ready=user.json(api,msg)['job']
    assert ready['state']=='ready' and ready['gift'] and ready['actions']
    for _ in range(2):user.json(api,dict(msg,action='played'))
    assert user.json(api,dict(action='collection',owner=2))['films'][0]['count']==1
    assert len(state()['jobs'])==1 and [path for path,body in m['calls'](site) if body]==['text_to_image','image_to_video','text_to_speech']
    costs=json.loads(m['cli'](site,"require_once SF_ROOT.'/api/partnerships.php';echo json_encode(sf_partner_budget_report('"+offer['id']+"',400));"))
    assert costs['runway']==state()['reserved']>0 and not costs['held'] and len(costs['renders'])==1
    check(True,'song 2 uses a single campaign-funded image, video and voice for the offer and private film')
    configure(sponsoredOnly=False)
    req,event=begin(False);complete(event)
    req,event=begin(True)
    other=user.json(api,req)['job']
    assert other['state']=='queued' and not state()['jobs'][other['id']].get('experience',{}).get('offer')
    configure(sponsoredOnly=True)
    before=len(m['calls'](site))
    m['poll'](site,user,dict(msg,id=other['id']))
    assert len(m['calls'](site))==before and state()['jobs'][other['id']]['state']=='failed'
    check(True,'explicit fallback permits artist-only work, reverting stops an unsubmitted artist-only clip')
    configure(interval='intelligent')
    assert not state().get('videoCounts') and report()['interval']=='intelligent'

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp);m['seed'](site,sponsored_only=True);art['install'](site)
        with m['server'](site) as base:test(site,base)
