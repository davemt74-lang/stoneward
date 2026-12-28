"""A listener unlocks a film over normal plays. No paid provider or external media."""
from pathlib import Path
import json, tempfile, runpy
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
    def state():return json.loads((site/'storage/runway/index.json').read_text())
    def collection():return user.json(api,dict(owner=2,action='collection'))
    cuts=json.loads(php("""echo json_encode(sf_film_cuts([
        ['at_ms'=>200,'end_ms'=>14500],['at_ms'=>16200,'end_ms'=>17400],
        ['at_ms'=>18600,'end_ms'=>31600],['at_ms'=>32400,'end_ms'=>36500]],50));"""))
    assert cuts==[0,.324,.648,1],cuts
    check(True,'published phrase changes align scene cuts near thirds without replacing the original recording')
    control='admin/api/runway-music-films.php'
    def switch(enabled):
        assert admin.json(control,dict(action='save',enabled=enabled))['enabled'] is enabled
        assert admin.json(control,dict(action='status'))['enabled'] is enabled
    assert memory()['film'] and not memory()['filmsEnabled'] and not collection()['films']
    assert collection()['filmAvailable'] and not collection()['filmsEnabled']
    switch(True)
    assert memory()['filmsEnabled'] and collection()['filmsEnabled']
    check(True,'listeners start on while production starts off until explicitly enabled in DDD')
    admin.json(api,dict(owner=2,action='collection'),409)
    for bad in ['02-31','01-00','2002-01-01','@',False]:
        user.json(api,dict(owner=2,action='experience',preferences=dict(birthday=bad)),422)
    date=php("""echo (new DateTimeImmutable('now',new DateTimeZone('America/Phoenix')))->format('m-d');""").strip()
    assert memory(preferences=dict(enabled=True,frequency='often',birthday=date))['film']
    check(True,'music films default on across unrelated edits, full dates are refused and only a month and day can be saved')
    data=site/'data/catalog.json'
    catalog=json.loads(data.read_text());catalog[0]['lyrics']='Rain on the rail\nThe moon above me\nWater down below';data.write_text(json.dumps(catalog))
    php("""sf_songbook_save(['track_id'=>'song-0','language'=>'en','status'=>'published',
        'sections'=>[['label'=>'Verse','start_line'=>1,'end_line'=>3]],'annotations'=>[]],1);""")
    def listen():
        start,event=m['record'](site,user)
        event('progress',7.2,7.2)
        job=user.json(api,start)['job']
        assert job['state']=='queued',job
        msg=dict(owner=2,action='message',id=job['id'])
        for _ in range(12):
            result=m['poll'](site,user,msg)
            if result['state']=='waiting':break
        else:raise AssertionError(result)
        event('complete',14,14)
        ready=user.json(api,msg)['job']
        assert ready['state']=='ready',ready
        return ready
    ids=[]
    for i,detail in enumerate(['rain','silver','water']):
        ready=listen()
        id=ready['id'];ids.append(id)
        job=state()['jobs'][id]
        s=job['story'];beat=s['filmBeat']
        assert beat['number']==i+1 and detail in beat['detail'],beat
        assert not job['reuse'] and id not in state().get('visuals',{})
        assert (s['moment']=='Birthday dedication')==(i==0),s['moment']
        assert len(collection()['keepsakes'])==i
        assert not collection()['films'] if i==0 else collection()['films'][0]['count']==i
        for _ in range(2): user.json(api,dict(owner=2,action='played',id=id))
        item=collection()['films'][0]
        assert item['count']==i+1 and item['complete']==(i==2)
        assert [x['id'] for x in item['scenes']]==ids
        assert len(collection()['keepsakes'])==i+1
        safe=m['briefs'](site)[-1]['chapterNotes']
        assert safe['song_film']['scene']==i+1 and date not in json.dumps(safe)
        assert all(key not in json.dumps(item) for key in ('Rain on the rail','Dave','owner','token','seed','first_name'))
        assert detail in job['prompt'].lower(),job['prompt']
        assert not admin.json(api,dict(owner=1,action='collection'))['films']
        if i==0: assert user.json(api,dict(owner=2,action='story_choice',id=id,choice=s['options'][0]))['accepted']
    assert len(state()['jobs'])==3
    check(True,'three ordinary listens create three different authorized scenes, advance only on delivery and stay out of shared visuals')
    calls=len(m['calls'](site))
    for scene in collection()['films'][0]['scenes']:
        assert user.get(scene['video'])[0]==200
        assert admin.get(scene['video'])[0]==404
    assert calls==len(m['calls'](site))
    check(True,'approved public imagery reaches motion prompts, no raw lyrics reach the film and private replays make no requests to providers')
    switch(False)
    assert not collection()['filmsEnabled'] and collection()['films'][0]['complete']
    assert memory()['film'] and calls==len(m['calls'](site))
    check(True,'pausing sitewide production leaves existing private films available')
    assert memory(preferences=dict(film=False))['film']==False and not collection()['films']
    switch(True)
    assert not memory()['film'] and not collection()['filmAvailable'] and not collection()['films']
    assert memory(preferences=dict(film=True))['film'] and collection()['films'][0]['complete']
    user.json(api,dict(owner=2,action='delete',confirmed=True,id=ids[1]))
    assert collection()['films'][0]['count']==1
    assert user.get(item['scenes'][1]['video'])[0]==404
    memory(reset=True)
    assert not collection()['films'] and not collection()['keepsakes']
    assert len(user.json(api,dict(owner=2,action='library'))['items'])==2
    check(True,'deletion withdraws the scene immediately, reset clears derived story data while keeping remaining private clips')
    findings=json.loads(php("""$state=[];$key='demo';$result=[];
    for($i=1;$i<=9;$i++){
        $m=$state['stories'][$key]??[];
        $s=sf_story_compose($key,$m,[],['acoustic'],'same');
        $offer=in_array($i,[1,2])?['id'=>'sponsor','decision'=>['campaign'=>['step'=>$i]]]:null;
        $job=['story'=>$s,'id'=>'repeat'.$i,'experience'=>['offer'=>$offer]];
        sf_story_observe($state,$job,$i<=2?'skipped':'completed');
        $m=$state['stories'][$key]; $result[]=[$s['arc'],$s['place'],$s['set'],$s['anchor'],sf_chapter_tastes($m)];
    } echo json_encode($result);"""))
    assert [s[0]['step'] for s in findings]==[1,2,3,4,1,2,3,4,1]
    assert findings[0][0]['name']!=findings[4][0]['name']
    assert findings[3][1]==findings[0][1] and findings[3][2]['visits']>=2
    assert findings[3][2]['detail']==findings[0][2]['detail'] and findings[3][2]['light']==findings[0][2]['light']
    assert 'space' in findings[-1][-1] and 'acoustic' in findings[-1][-1]
    check(True,'storylines resolve and restart, sets retain their props and lighting, skip and musical signals influence future scenes')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp);m['seed'](site)
        with server(site) as base:run(site,base)
