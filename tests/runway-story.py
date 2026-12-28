"""Real authenticated private paths, accepted playback and predictive starts. All providers are local doubles."""
from pathlib import Path
import json, sqlite3, tempfile, runpy, secrets
m=runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
server,Client,api,cli,check=[m[k] for k in ('server','Client','api','cli','check')]

def run(site,base):
    admin=Client(base);admin.login('artist')
    user=Client(base);user.login('listener')
    admin.json(m['admin_api'],m['settings'])
    def php(body):
        return cli(site,"require_once SF_ROOT.'/api/runway-hero.php';"+body)
    def memory(**changes):
        return user.json(api,dict(owner=2,action='experience',**changes))['experience']
    def state():
        return json.loads((site/'storage/runway/index.json').read_text())
    assert memory()['chapters']==0
    admin.json(api,dict(owner=2,action='experience'),409)
    user.json(api,dict(owner=2,action='experience',preferences=dict(enabled='yes')),422)
    assert memory(preferences=dict(enabled=True,frequency='often'))['enabled']
    def listen():
        start,event=m['record'](site,user)
        event('progress',7.2,7.2)
        job=user.json(api,start)['job']
        assert job['state']=='queued',job
        msg=dict(owner=2,action='message',id=job['id'])
        for _ in range(10):
            if m['poll'](site,user,msg)['state']=='waiting':break
        else:raise AssertionError('unfinished')
        event('complete',14,14)
        ready=user.json(api,msg)['job']
        assert ready['state']=='ready'
        return ready
    first=listen()
    assert not memory()['recent']
    assert not admin.json(api,dict(owner=1,action='experience'))['experience']['recent']
    initial=first['story']
    assert len(initial['choices'])==3 and first['actions']
    safe=m['briefs'](site)[0]['chapterNotes']
    assert not any(key in json.dumps(safe) for key in ['Dave','owner','seed',first['id']])
    check(True,'the writer receives a bounded chapter direction and no private path, account name or owner key')
    played=dict(owner=2,id=first['id'],action='played')
    for _ in range(2):user.json(api,played)
    assert memory()['chapters']==1
    choice=initial['choices'][0]
    request=dict(played,action='story_choice',choice=choice['id'])
    admin.json(api,dict(request,owner=1),409)
    user.json(api,dict(request,choice='open'),422)
    assert user.json(api,request)['accepted']
    assert not user.json(api,request)['accepted']
    assert memory()['recent'][0]['choice']==choice['label']
    user.json(api,dict(played,action='engage',event='completed'))
    second=listen()
    notes=m['briefs'](site)[-1]['chapterNotes']
    assert notes['previous_decision']==choice['label'] and notes['previous_setting']==initial['place']
    assert notes['recurring_detail']==safe['recurring_detail'] and notes['chapter']==2
    assert state()['jobs'][second['id']]['story']['place']==choice['id']
    user.json(api,dict(played,id=second['id']))
    user.json(api,played)
    assert memory()['chapters']==2 and memory()['recent'][0]['place']==second['story']['place']
    assert not user.json(api,request)['accepted']
    check(True,'a real choice steers the next recording, duplicate receipts and stale replays never advance the path')
    assert len(state()['productionTimes'])==2
    assert all(x['onTime'] and x['elapsed'] for x in state()['productionTimes'].values())
    assert memory(reset=True)['chapters']==0
    assert all('story' not in j for j in user.json(api,dict(owner=2,action='library'))['items'])
    user.json(api,played)
    assert memory()['chapters']==0
    memory(preferences=dict(frequency='off',enabled=False,review=False))
    start,event=m['record'](site,user)
    event('progress',7.2,7.2)
    old=len(m['calls'](site))
    assert user.json(api,start)['job']=={'state':'still'} and len(m['calls'](site))==old
    check(True,'reset cannot resurrect old chapters, and the listener switch stops new paid work')
    memory(preferences=dict(enabled=True,frequency='often'))
    php("""sf_runway_update(static function(&$s){
        $s['productionTimes']=[];$s['direction']['sourcing']='new';
        foreach([47,50,70] as $i=>$n)$s['productionTimes']['test'.$i]=['at'=>time(),'seconds'=>$n,'model'=>'gen4_turbo'];
    });""")
    data=site/'data/catalog.json'
    catalog=json.loads(data.read_text());catalog[0]['duration']=120;data.write_text(json.dumps(catalog))
    auth=user.json('api/listening.php?protocol=2')
    def begin():
        pid=secrets.token_hex(16)
        def record(kind,position,listened):
            if kind!='start':
                with sqlite3.connect(site/'fixture.sqlite') as db:
                    db.execute('UPDATE listening_playbacks SET last_at_ms=last_at_ms-121000 WHERE play_id=?',(pid,))
            return user.json('api/listening.php',dict(protocol=2,action='begin' if kind=='start' else 'event',event_type=kind,
                track_id='song-0',play_id=pid,event_id=secrets.token_hex(16),session_token=auth['session_token'],privacy_epoch=auth['privacy_epoch'],
                playback_method='main',context={'app':True},duration_seconds=120,position_seconds=position,elapsed_played_seconds=listened))
        receipt=record('start',0,0)
        assert receipt['schedule']==dict(start=30,minimum=27,enabled=True),receipt
        return dict(owner=2,action='prepare',play=pid,source='default'),record
    begin1,e=begin()
    e('seek',50,0);e('playing',50,0);e('progress',53,3)
    assert user.json(api,begin1)['job']=={'state':'still'}
    begin2,e=begin()
    e('progress',29,29)
    assert user.json(api,begin2)['job']=={'state':'still'}
    e('progress',30,30)
    job=user.json(api,begin2)['job']
    assert job['state']=='queued',job
    e('complete',120,120)
    for _ in range(10):
        ready=m['poll'](site,user,dict(owner=2,action='message',id=job['id']))
        if ready['state']=='ready':break
    assert ready['state']=='ready'
    row=list(state()['productionTimes'].values())[-1]
    assert row['estimate']==70 and row['onTime'] is False and row['remaining']==90,row
    check(True,'three timed renders start a two-minute track at 0:30, a seek fails, a late completion is measured')
    forecasts=json.loads(php("""$s=sf_runway_read();echo json_encode(array_map(fn($d)=>sf_director_forecast($s,$d,'gen4_turbo',70),[14,120,180,240,300]));"""))
    assert [x['start'] for x in forecasts]==[7,30,90,150,210]
    check(True,'halfway floor and the four requested timing examples are reproducible')
    evidence=json.loads(php("""$issued=[];foreach(['a','b'] as $owner){
        $memory=[];
        for($i=1;$i<=8;$i++){
            $s=sf_story_compose($owner,$memory,[],['lyrics'],'identical');
            $issued[$owner][]=[$s['notes']['setting'],$s['motif'],$s['options']];
            $memory['chapters']=$i;$memory['motif']=$s['motif'];$memory['path']=$s['seed'];
            $memory['history'][]=['id'=>'old','light'=>$s['light'],'place'=>$s['place']];
        }
    }echo json_encode($issued);"""))
    assert evidence['a']!=evidence['b']
    assert all(len({r[0] for r in route})>2 and len({r[1] for r in route})==1 for route in evidence.values())
    check(True,'identical listening cues still produce different multi-chapter routes with stable recurring details')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp);m['seed'](site)
        with server(site) as base:run(site,base)
