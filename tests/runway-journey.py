"""Run a multi-song film with isolated telemetry, disposable accounts and intercepted providers."""
import json
import runpy
import tempfile
from pathlib import Path

s=runpy.run_path(str(Path(__file__).with_name('runway-models.py')))
m=s['m']
Client,api,quality,state,render,check,cli,calls=[s[k] for k in ('Client','api','quality','state','render','check','cli','calls')]
studio=m['admin_api']
artist='admin/api/artist-knowledge.php'
prefs=dict(action='settings',mode='cinematic',interactions=True,autoScene=True,confirmed=True,adaptive=False)
question='Which part of the guitar change caught your ear first?'


def profile(user,op='get',**kw):
    return user.json(api,dict(owner=2,action='journey',op=op,**kw))['journey']


def configure(site,base):
    admin,user=Client(base),Client(base)
    admin.login('artist')
    user.login('listener')
    admin.json(studio,m['settings'])
    admin.json(quality,prefs)
    admin.json(studio,dict(action='listener_settings',enabled=True,confirmed=True,format='short',direction={'topic':'question'}))
    return admin,user


def observe(user,job,event='completed'):
    for name in ['shown',event,'shown',event]:
        reply=user.json(api,dict(owner=2,action='engage',id=job['id'],event=name))
        assert reply['accepted']


def notes(admin,track):
    source=admin.json(artist+'?id='+track)['knowledge']
    return admin.json(artist,dict(action='publish',id=track,revision=source['revision'],trackRevision=source['trackRevision'],
        confirmed=True,notes=dict(story='Written on a rainy porch.',recordedAt='South Mountain',production='A single microphone.',
        moments=[dict(seconds=7,label='A guitar change',question=question)])))['knowledge']


def film(site,base,admin,user):
    assert not profile(user)['memory']
    profile(user,'save',preferences=['melody','acoustic'],memory=True)
    active=profile(user,'start',theme='night')
    assert active['active']['chapter']==1 and active['tracks']
    assert not calls(site)
    last=None
    for n,(label,camera) in enumerate(zip(['Sunset ridge','Lantern path','Fireside','Starlight'],['pull','track','arc','push']),1):
        start=len(calls(site))
        job=render(site,user)
        assert job['state']=='ready',job
        info=state(site)['jobs'][job['id']]
        assert info['chapter']==n and info['film']['title']==label
        assert job['dialogue']['journey']['scene']=={'title':label,'chapter':n}
        assert info['performance']['camera']==camera and info['film']['light'] in info['prompt']
        assert 'Late Night' in m['briefs'](site)[-1]['listening_session']
        assert 'Melody' in m['briefs'](site)[-1]['conversation_signals']
        paid=[(p,b) for p,b in calls(site)[start:] if b]
        assert [p for p,b in paid]==['text_to_image','image_to_video','text_to_speech']
        scene,video=[item[1] for item in paid[:2]]
        assert 'clothing' in scene['promptText'] and 'crescent moon' in scene['promptText']
        assert 'Dave' not in str([scene,video]) and job['id'] not in str([scene,video])
        assert [x['tag'] for x in scene['referenceImages']]==(['artist'] if n==1 else ['artist','previous'])
        if last:
            assert info['film']['priorCamera']==last['performance']['camera']
            assert info['film']['priorArt']==last['artKey']
            assert scene['referenceImages'][1]['uri']==previous_image
        last=info
        previous_image=video['promptImage']
        assert profile(user)['active']['chapter']==n
        observe(user,job)
        assert profile(user)['active']['chapter']==n%4+1
    check(True,'four delivered chapters carry the original artist, previous verified still, lighting and camera through the actual provider payloads')
    # The next cycle may match a silent shot, but no footage from another chapter.
    admin.json(studio,dict(action='listener_settings',enabled=True,confirmed=True,format='short',direction={'topic':'question','sourcing':'reuse'}))
    start=len(calls(site))
    reuse=render(site,user)
    item=state(site)['jobs'][reuse['id']]
    assert item['state']=='ready' and item['reuse'],item
    assert state(site)['jobs'][item['reuse']]['chapter']==1
    assert [p for p,b in calls(site)[start:] if b]==['text_to_speech']
    check(True,'chapter-aware reuse buys narration only and never cuts from one location into the wrong scene')
    other=Client(base);other.login('listener')
    assert profile(other)['active']['count']==5
    assert profile(other,'stop')['active'] is None
    assert not profile(other,'clear')['learning']
    assert not state(site)['journeys']
    check(True,'sessions resume across login, explicit playback confirmation advances once, stop and forget work independently')


def story(site,base,admin,user):
    notes(admin,'song-0');notes(admin,'song-1')
    profile(user,'save',memory=True,preferences=['lyrics'])
    profile(user,'start',theme='stories')
    j=render(site,user)
    observe(user,j)
    info=j['dialogue']['journey']
    assert info['discovery']['id']=='song-1' and info['discovery']['seconds']==7,info
    assert 'A single microphone.' in m['briefs'](site)[-1]['song_note']
    q=dict(id=j['id'],owner=2,action='conversation',turn=0,text='Where was this recorded?',next='song-1')
    count=len(calls(site))
    answer=user.json(api,q)
    assert 'South Mountain' in answer['dialogue']['message'] and 'job' not in answer
    result=user.json(api,dict(q,turn=1,text='I like the guitar and the opening'))
    assert result['dialogue']['journey']['recommendation']['id']=='song-1'
    assert len(calls(site))==count
    intent=dict(action='journey_event',id=j['id'],owner=2,event='jump',seconds=7,track='song-0')
    assert not user.json(api,dict(intent,seconds=8))['accepted']
    assert not admin.json(api,dict(intent,owner=1))['accepted']
    assert user.json(api,intent)['accepted'] and not user.json(api,intent)['accepted']
    assert user.json(api,dict(intent,track='song-1',event='accept'))['accepted']
    after=render(site,user)
    assert after['dialogue']['journey']['followup']==question
    assert m['briefs'](site)[-1]['listening_question']==question
    observe(user,after)
    assert profile(user)['learning']
    data=admin.json(quality)['quality']['intelligence']
    assert data['answered']==1 and data['shown']==2 and data['turns']==2 and data['jumps']==1 and data['afterSeconds']>=12,data
    assert data['recommended']==2 and data['accepted']==1
    assert all(word not in str(data) for word in ['Dave','song-0',j['id'],question,'South Mountain'])
    check(True,'artist-approved facts and timecodes drive chat and next script. Private metrics count only verified receipts')
    profile(user,'save',preferences=[],memory=False)
    assert not profile(user)['learning']
    user.json(api,dict(action='journey',op='save',owner=2,memory=True,preferences=['unapproved']),422)
    user.json(api,dict(action='journey',op='start',owner=2,theme='hidden'),422)
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    assert not profile(user)['enabled'] and profile(user)['active'] is None
    user.json(api,dict(action='journey',op='start',owner=2,theme='night'),409)
    check(True,'memory opt-out, invalid session and preference rejection and personalization gates')


def resume(site,base,admin,user):
    profile(user,'start',theme='night')
    _,event=m['record'](site,user)
    event('pause',3,3)
    other=Client(base);other.login('listener')
    paused=profile(other)
    assert paused['tracks'][0]=='song-0' and paused['active']['count']==0,paused
    event('resume',3,3)
    event('complete',14,14)
    assert profile(other)['active']['count']==1
    _,next_event=m['record'](site,user)
    event('complete',14,14)
    assert profile(other)['active']['count']==1
    next_event('seek',13,0)
    next_event('playing',13,0)
    next_event('complete',14,1)
    assert profile(other)['active']['count']==1
    assert not calls(site)
    check(True,'pause preserves the current song across visits, a natural end counts once, and seeking past the song never counts as a completed listen')


if __name__=='__main__':
    for test in [resume,film,story]:
        with tempfile.TemporaryDirectory() as directory:
            site=Path(directory)
            s['setup'](site)
            with m['server'](site) as base:
                test(site,base,*configure(site,base))
            assert 'PHP Warning' not in (site/'php.log').read_text()
