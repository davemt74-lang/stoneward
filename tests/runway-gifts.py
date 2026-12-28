"""A complete listening render with synthetic identities and offline provider fixtures."""
import base64, json, runpy, tempfile, sqlite3, concurrent.futures as futures
from pathlib import Path

load=lambda name:runpy.run_path(str(Path(__file__).with_name(name+'.py')))
m=load('runway-messages')
a=load('runway-art-fixture')
p=load('partnerships')
l=load('listener-likeness')
Client,server,cli,api,check=[m[k] for k in ('Client','server','cli','api','check')]

def watch(user,stage,gift,ready):
    import time
    user.json(stage,gift,409)
    seconds=ready.get('seconds',5)
    first=user.json(stage,dict(gift,action='gift_watch',step=0,elapsed=15))
    user.json(stage,dict(gift,step=2,watch=first['watch'],elapsed=400*seconds),409)
    time.sleep(seconds*.105)
    user.json(stage,dict(gift,action='gift_watch',step=1,watch=first['watch'],elapsed=200*seconds))
    time.sleep(seconds*.105)
    gift.update(step=2,watch=first['watch'],elapsed=400*seconds)

def test(site,base,mode):
    admin=Client(base);admin.login('artist')
    user=Client(base);user.login('listener')
    admin.json(m['admin_api'],m['settings'])
    def save(partner):
        return admin.json(p['api'],dict(action='save',partner=partner))['partner']
    partner=save(dict(p['demo'],budget=1 if mode=='limited' else 100,photos=[p['png']]*3))
    key=partner['id']
    def report():
        return json.loads(cli(site,f"require_once SF_ROOT.'/api/partnerships.php';echo json_encode(sf_partner_budget_report('{key}',100));"))
    if mode=='personal':
        admin.json('admin/api/runway-music-films.php',dict(action='save',enabled=True))
        profile=user.json(l['api']+'?owner=2')['profile']
        for i in range(1,4):
            profile=l['post'](user,dict(action='upload',owner=2,revision=profile['revision'],slot=i),l['png'](250+i))
        profile=l['post'](user,dict(action='settings',enabled=1,consent=1,revision=profile['revision'],owner=2))
    start,event=m['record'](site,user)
    event('progress',7.2,7.2)
    job=user.json(api,start)['job']
    assert job['state']=='queued',job
    brief=m['briefs'](site)[0]
    if mode=='limited':
        assert not report()['renders'] and 'partnership' not in brief and 'Desert Coffee' not in json.dumps(brief)
        check(True,'insufficient funds keep brand, imagery and terms out of the script writer')
        partner=save(dict(partner,budget=30))
        def concurrent(i):
            src=f"""require_once SF_ROOT.'/api/partnerships.php';$o=['id'=>'{key}','revision'=>'{partner['revision']}'];
                echo (int)sf_partner_budget_hold($o,'{i:032x}',28000);"""
            return int(cli(site,src))
        with futures.ThreadPoolExecutor(3) as pool:
            assert sum(pool.map(concurrent,range(5)))==1
        check(True,'only one concurrent reservation can use the last 30 campaign credits')
        return
    assert brief['partnership']['mission']==p['demo']['mission'] and brief['listener_in_scene']==(mode=='personal'),list(brief)
    assert 'data:image' not in json.dumps(brief) and key not in json.dumps(brief) and 'Dave' not in json.dumps(brief)
    assert report()['held']>0 and report()['input']==825 and report()['output']==75,report()
    msg=dict(action='message',id=job['id'],owner=2)
    gift=dict(msg,action='gift')
    user.json(api,gift,404)
    if mode=='reject':(site/'response').write_text('reject-scene')
    for _ in range(10):
        job=m['poll'](site,user,msg)
        if job['state'] in ['waiting','failed','still']:break
    costs=report()
    if mode=='reject':
        assert costs['held']==0 and costs['spent']==.9 and costs['renders'][0]['state']=='failed',costs
        assert not user.json(p['inbox'])['vouchers']
        check(True,'rejected generation releases video, scene and voice holds, preserving only metered script tokens')
        return
    assert job['state']=='waiting',(job,costs)
    assert costs['held']==0 and costs['spent']==costs['runway']+.9 and not costs['renders'][0]['estimated'],costs
    assert costs['runway']>=28,costs
    req=dict(m['calls'](site))
    refs=req['text_to_image']['referenceImages']
    assert [r['tag'] for r in refs]==(['artist','listener','product'] if mode=='personal' else ['artist','product'])
    assert all(r['uri'].startswith('data:image/') for r in refs)
    assert 'Sunrise blend' in req['text_to_image']['promptText'] and 'Sunrise blend' in req['image_to_video']['promptText']
    assert 'Golden light across the stage.' in req['text_to_image']['promptText']
    assert '10%' in req['text_to_speech']['promptText'] and 'Dave' in req['text_to_speech']['promptText']
    assert base64.b64decode(req['image_to_video']['promptImage'].split(',')[1])==(site/'assets/images/streaming-sunset.webp').read_bytes()
    assert [path for path,body in m['calls'](site) if body]==['text_to_image','image_to_video','text_to_speech']
    assert refs[-1]['uri'].startswith('data:image/jpeg;'), 'The product and logo sheet was not assembled'
    if mode=='personal':assert refs[1]['uri'].startswith('data:image/jpeg;')
    state=json.loads((site/'storage/runway/index.json').read_text())
    assert not state.get('artwork') and not state.get('visuals') and 'data:image/' not in json.dumps(state)
    assert not user.json(p['inbox'])['vouchers']
    user.json(api,gift,404)
    event('complete',14,14)
    ready=user.json(api,msg)['job']
    assert ready['gift'] and 'inbox' in ready['line'].lower(),ready
    assert '10%' in ready['line'],ready['line']
    admin.json(api,dict(gift,owner=1),404)
    watch(user,api,gift,ready)
    first=user.json(api,gift)['voucher']
    assert user.json(api,gift)['voucher']['id']==first['id']
    assert len(user.json(p['inbox'])['vouchers'])==1
    assert user.json(api,dict(gift,action='played'))['items'][0]['gift']
    assert report()==costs
    with sqlite3.connect(site/'fixture.sqlite') as db:
        assert db.execute('SELECT COUNT(*) FROM video_partner_image_usage').fetchone()[0]==4
        assert db.execute('SELECT did_brief,did_image,did_video,did_ready,did_shown FROM video_partner_usage').fetchall()==[(1,1,1,1,1)]
    check(True,mode+' scene, exact script costs, owned voucher, replay idempotence and usage')
    if mode=='personal':
        collection=dict(owner=2,action='collection')
        assert user.json(api,collection)['films'][0]['scenes'][0]['id']==gift['id']
        l['post'](user,dict(action='settings',enabled=0,consent=0,revision=profile['revision'],owner=2))
        assert not user.json(api,dict(owner=2,action='library'))['items']
        assert not user.json(api,collection)['films']
        state=json.loads((site/'storage/runway/index.json').read_text())
        assert not any(story.get('films') for story in state['stories'].values())
        assert user.get('api/runway-media.php?library=1&id='+gift['id'])[0]==404
        assert len(user.json(p['inbox'])['vouchers'])==1
        check(True,'withdrawing likeness consent revokes access to footage while retaining the earned voucher')

if __name__=='__main__':
    for mode in ['personal','sponsor','reject','limited']:
        with tempfile.TemporaryDirectory() as temp:
            site=Path(temp)
            m['seed'](site,sponsored_only=mode!='limited')
            a['install'](site)
            f=site/'api/agent-runtime.php'
            f.write_text(f.read_text().replace('return $reply(json_encode([\'line\'=>$copy',"""return ['usage'=>['input_tokens'=>825,'output_tokens'=>75]]+$reply(json_encode(['frame'=>'Golden light across the stage.','line'=>$copy"""))
            with server(site) as base:test(site,base,mode)
