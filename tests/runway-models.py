"""Automation, shared artwork, rotated models, accounting and owner checks. No live provider."""
import json, runpy, secrets, tempfile
from pathlib import Path

load=lambda name:runpy.run_path(str(Path(__file__).with_name('runway-'+name+'.py')))
u=load('avatar')
m=u['messages']
cli,Client,api,quality,calls,check=[u[key] for key in ('cli','Client','api','quality','calls','check')]
state=u['state']
studio=m['admin_api']
turbo,flash,latest,avatar='gen4_turbo','seedance2_5_flash','seedance2_6','gwm1_avatars'
prefs=dict(action='settings',confirmed=True,mode='auto',autoScene=True,interactions=True,avatarId='',pictureModel=flash)
def setup(site):
    m['seed'](site)
    load('art-fixture')['install'](site)
    path=site/'api/agent-runtime.php'
    path.write_text(path.read_text().replace('Clouds above the horizon ', 'A man on the right foreground in monochrome, red roses and clouds above the mountains '))

def ready(site,admin):
    for _ in range(19):
        cli(site,"require_once SF_ROOT.'/api/runway-hero.php';sf_runway_update(static function(&$s){foreach($s['productions'] as &$j)$j['next']=0;});")
        jobs=admin.json(quality)['quality']['jobs']
        active=[j for j in jobs if j['state'] not in ['failed','ready']]
        if not active:return jobs
        for item in active:admin.json(quality,dict(action='poll',id=item['id']))
    raise AssertionError(jobs)

def compare(site,admin,listener):
    for change in (dict(mode='invalid'),dict(pictureModel='bad'),dict(activeModels=[]),dict(activeModels=[flash,flash]),
                   dict(activeModels=[avatar]),dict(autoScene='false'),dict(confirmed=False),dict(autoScene=False)):
        admin.json(quality,{**prefs,**change},422)
    admin.json(quality,prefs)
    assert not calls(site)
    private=u['catalog']['private_render'](site,admin)
    original,=admin.json(u['catalog']['catalog'],dict(action='save',id=private['id']))['studio']['catalog']
    item,=admin.json(quality)['quality']['items']
    assert item['quote']=={turbo:25,flash:100,latest:160,avatar:2,'scene':2,'portrait':2},item['quote']
    assert 'monochrome' in item['atmosphere'].lower() and 'red' in item['atmosphere']
    assert all(item['atmosphere'] in item[k] for k in ('scenePrompt','portraitPrompt'))
    def batch(models,price):return dict(action='compare',id=original['id'],confirmed=True,models=models,estimate=price,token=secrets.token_hex(16))
    request=batch([latest,flash,turbo,avatar],291)
    for change in (dict(id=private['id']),dict(models=['bad']),dict(models=[flash,flash]),dict(models=[]),
        dict(models=[avatar,'unsupported']),dict(estimate=1),dict(token=''),dict(confirmed=False)):
        admin.json(quality,{**request,**change},422)
    for settings in (dict(daily=2),dict(budget=100)):
        admin.json(studio,{**m['settings'],**settings})
        admin.json(quality,request,422)
    admin.json(studio,m['settings'])
    before=state(site)
    (site/'response').write_text('empty')
    admin.json(quality,request,422)
    (site/'response').write_text('')
    assert state(site)['today']==before['today'] and state(site)['reserved']==before['reserved']
    check(True,'unsupported models, missing consent, changed quotes, empty account and group allowances never create jobs')
    start=len(calls(site))
    jobs=admin.json(quality,request)['quality']['jobs']
    assert len(jobs)==4 and len(set(j['group'] for j in jobs))==1
    assert admin.json(quality,request)['quality']['jobs']==jobs
    admin.json(quality,batch([latest],162),422)
    after=state(site)
    assert after['today']==before['today']+4 and after['reserved']==before['reserved']+291
    jobs=ready(site,admin)
    assert all(j['state']=='ready' and j['savedId'] for j in jobs),jobs
    response=admin.json(quality)['quality']
    assert len(response['items'])==5 and len(set(i['line'] for i in response['items']))==1
    new=calls(site)[start:]
    paid=[(p,b) for p,b in new if b]
    images=[b for p,b in paid if p=='text_to_image']
    assert len(images)==2 and [len(b['referenceImages']) for b in images]==[1,2]
    assert [b['ratio'] for b in images]==['1680:720','1024:1024']
    assert 'Artist, ' not in json.dumps(images) and 'Dave' not in json.dumps(images)
    assert [r['tag'] for r in images[1]['referenceImages']]==['artist','scene']
    visuals=[b for p,b in paid if p=='image_to_video']
    assert {v['model'] for v in visuals}=={turbo,flash,latest}
    assert len({v['promptImage'] for v in visuals})==len({v['promptText'] for v in visuals})==1
    assert all(v['duration']==5 and (v['model']==turbo or (v['audio'] is False and v['ratio']=='1470:630')) for v in visuals)
    assert all(p!='text_to_speech' for p,b in paid)
    assert len([1 for p,b in paid if p=='avatars'])==1 and len([1 for p,b in new if p.startswith('avatars/')])==2
    cast,=[b for p,b in paid if p=='avatar_videos']
    assert cast['avatar']['avatarId'] not in json.dumps(response) and cast['speech']['type']=='audio'
    check(True,'one private recording, one scene, one matching portrait, one automatic registration and four independently saved takes')
    item=next(i for i in response['items'] if i['id']==original['id'])
    assert item['autoReady'] and item['quote']['scene']==item['quote']['portrait']==0
    for k in ('generatedScene','generatedPortrait'):
        url='admin/'+item[k]
        assert admin.get(url)[0]==200 and listener.get(url)[0]==403
        cli(site,"sf_db()->exec(\"UPDATE users SET role='admin' WHERE id=2\");")
        assert listener.get(url)[0]==404
        listener.json(quality,batch([avatar],2),422)
        cli(site,"sf_db()->exec(\"UPDATE users SET role='user' WHERE id=2\");")
    charged=state(site)['reserved']
    start=len(calls(site))
    admin.json(quality,batch([avatar],2))
    ready(site,admin)
    assert [p for p,b in calls(site)[start:] if b]==['avatar_videos']
    assert state(site)['reserved']==charged+2
    check(True,'private previews deny other accounts and cached automatic avatar IDs work without new image or registration requests')
    start=state(site)
    (site/'response').write_text('reject-video')
    admin.json(quality,batch([latest],160))
    assert ready(site,admin)[0]['state']=='failed'
    assert state(site)['reserved']==start['reserved'] and state(site)['today']==start['today']
    (site/'response').write_text('')
    check(True,'rejected Seedance purchase returns the whole unspent hold and daily slot')

def render(site,listener):
    start,event=m['record'](site,listener)
    event('progress',7.2,7.2)
    status=listener.json(api,start)['job']
    msg=dict(owner=2,action='message',id=status['id'])
    for _ in range(20):
        status=m['poll'](site,listener,msg)
        if status['state'] in ('waiting','failed'):break
    assert status['state'] in ('failed','waiting') and 'video' not in status,status
    event('complete',14,14)
    return listener.json(api,msg)['job']

def automatic(site,admin,listener):
    def topic(name):
        admin.json(studio,dict(action='listener_settings',enabled=True,confirmed=True,format='short',direction=dict(topic=name,sourcing='new')))
    admin.json(quality,{**prefs,'activeModels':[flash,latest]})
    topic('reflection')
    for model in (flash,latest):
        start=len(calls(site))
        before=state(site)['reserved']
        job=render(site,listener)
        assert job['state']=='ready' and job['audio'] and job['video'],job
        paid=[(p,b) for p,b in calls(site)[start:] if b]
        assert [p for p,b in paid if p!='text_to_image']==['image_to_video','text_to_speech']
        assert paid[-2][1]['model']==model and paid[-2][1]['audio'] is False
        charge=state(site)['reserved']-before
        assert charge==(100 if model==flash else 160)+2*(len(paid)-2)+(len(job['line'])+49)//50,charge
    check(True,'real halfway listener flow rotates active models, makes one automatic picture and voice at a time and gates playback on completion')
    # One additional engine is enabled but has no matching take. Reuse-only
    # may search the other active engine without purchasing a replacement.
    admin.json(quality,{**prefs,'activeModels':[turbo,flash]})
    admin.json(studio,dict(action='listener_settings',enabled=True,confirmed=True,format='short',direction=dict(topic='reflection',sourcing='reuse')))
    before=len(calls(site))
    reused=render(site,listener)
    assert reused['state']=='ready' and state(site)['jobs'][reused['id']]['model']==flash
    assert [p for p,b in calls(site)[before:] if b]==['text_to_speech']
    check(True,'reuse-only looks across the active list and submits just the new narration')
    topic('question')
    before=state(site)
    start=len(calls(site))
    job=render(site,listener)
    assert job['state']=='ready' and job['kind']=='avatar' and not job['audio'],job
    paid=[p for p,b in calls(site)[start:] if b]
    assert paid==['text_to_image','text_to_image','avatars','text_to_speech','avatar_videos'],paid
    assert state(site)['reserved']-before['reserved']==6+(len(job['line'])+49)//50
    assert sum(1 for j in state(site)['visuals'].values() if j['model']==avatar)==0
    check(True,'direct question uses an automatic speaking portrait and measured voice, with no extra cinematic take')
    start=len(calls(site))
    assert render(site,listener)['kind']=='avatar'
    assert [p for p,b in calls(site)[start:] if b]==['text_to_speech','avatar_videos']
    check(True,'the automatic listener path reuses a matching cast while creating a new private recording')
    topic('appreciation')
    (site/'response').write_text('reject-portrait')
    before=state(site)
    job=render(site,listener)
    assert job['state']=='failed',job
    after=state(site)
    assert after['reserved']-before['reserved']==2 and after['today']==before['today']+1
    (site/'response').write_text('')
    check(True,'portrait rejection retains only the accepted scene, before any voice, avatar or video charge')

def from_draft(site,admin,listener):
    admin.json(quality,prefs)
    initial=admin.json(studio,dict(action='personal_draft',source='default',track='song-0',format='short'))['job']
    draft=admin.json(quality)['quality']['draft']
    assert initial['id']==draft['id'] and draft['line']==initial['line']
    prices=draft['quote']
    before=state(site)
    request=dict(action='compare',id=draft['id'],draft=True,revision=draft['revision'],take=draft['take'],
        models=[avatar,flash,latest],estimate=sum(prices[k] for k in (avatar,flash,latest,'voice','scene','portrait')),
        confirmed=True,token=secrets.token_hex(16))
    for change in (dict(draft=False),dict(take=45),dict(revision=999),dict(estimate=0)):
        admin.json(quality,{**request,**change},422)
    assert not calls(site)
    assert len(admin.json(quality,request)['quality']['jobs'])==3
    assert len(admin.json(quality,request)['quality']['jobs'])==3
    jobs=ready(site,admin)
    assert len(jobs)==3 and all(j['state']=='ready' and j['savedId'] for j in jobs),jobs
    paid=[(p,b) for p,b in calls(site) if b]
    assert [p for p,b in paid].count('text_to_speech')==1 and paid[0][1]['promptText']==initial['line']
    assert {b['model'] for p,b in paid if p=='image_to_video'}=={flash,latest}
    assert state(site)['reserved']==before['reserved']+100+160+4+2+prices['voice']
    result=admin.json(quality)['quality']
    assert result['draft']['state']=='draft' and len(result['items'])==3
    assert all(i['line']==initial['line'] for i in result['items'])
    check(True,'one fresh personal draft produces three selected takes with one voice purchase, measured avatar billing and no mandatory starter video')
    count=len(calls(site))
    before=state(site)
    (site/'response').write_text('timeout')
    admin.json(quality,{**request,'token':secrets.token_hex(16),'estimate':request['estimate']-4})
    assert all(j['state']=='failed' for j in ready(site,admin)[:3])
    assert [p for p,b in calls(site)[count:] if b]==['text_to_speech']
    assert state(site)['reserved']==before['reserved']+prices['voice'] and state(site)['today']==before['today']+1
    check(True,'ambiguous voice submission stops all dependent renders, retains only uncertain speech cost and releases unused model holds')

if __name__=='__main__':
    for test in (from_draft,compare,automatic):
        with tempfile.TemporaryDirectory() as directory:
            site=Path(directory)
            setup(site)
            with m['server'](site) as base:
                admin,listener=Client(base),Client(base)
                admin.login('artist');listener.login('listener')
                admin.json(studio,m['settings'])
                test(site,admin,listener)
