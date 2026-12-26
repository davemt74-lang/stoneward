"""Verify private render access, consent cleanup and reservations without paid calls."""
import datetime as dt
import json
from pathlib import Path
import runpy
import sqlite3
import tempfile
import time

f=runpy.run_path(str(Path(__file__).with_name('listener-likeness.py')))
Client,cli,server,seed,check,post,png=[f[k] for k in ('Client','cli','server','seed','check','post','png')]
stage='api/streaming-stage.php'
media='api/runway-media.php?library=1&id='
archive='admin/api/runway-catalog-media.php?id='
image='admin/api/runway-quality-image.php?part=scene&id='

def verify(site,base):
    listener,other,anon=Client(base),Client(base),Client(base)
    listener.login('listener')
    other.login('artist')
    def save(profile,action='settings',photo=None,**params):
        return post(listener,dict(action=action,owner=2,revision=profile['revision'],**params),photo)
    def enable(p):
        return save(p,enabled=1,consent=1)
    p=listener.json('api/streaming-likeness.php?owner=2')['profile']
    p=enable(save(p,'upload',png(),slot=1))
    clock=dt.datetime.now(dt.timezone.utc)
    play='5'*32
    root=site/'storage/runway'
    path=root/'index.json'
    get=lambda:json.loads(path.read_text())
    cli(site,"""
        require_once SF_ROOT.'/api/runway-hero.php';
        sf_listening_playback_schema(); sf_partner_schema();
        sf_runway_update(static function(&$state){});
    """)
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("""INSERT INTO listening_playbacks
            (play_id,actor_hash,user_id,privacy_epoch,track_id,session_key,attribution_json,playback_method,state,
             last_position,last_reported,listened_seconds,playback_rate,last_at_ms,completed,created_at)
            VALUES(?,?,2,0,'song-0','fixture','{"kind":"app"}','main','ended',76,76,76,1,?,1,?)""",
            (play,'d'*64,int(clock.timestamp()*1000),clock.isoformat()))
    def add(n,profile,pending=False):
        data=get()
        data['jobs']=data['jobs'] or {}
        id='%032x'%n
        key='%064x'%n
        data['jobs'][id]=dict(id=id,created=int(time.time()),auto=True,state='ready',voice='Clint',stage='voice',
            play=play,audio='mp3',line='Test message',duration=76,scene='coast',sha='1'*64,artKey=key,
            experience=dict(revision=profile['revision'],photos=1))
        if pending:
            offer=dict(id='f'*32,revision='d'*32)
            with sqlite3.connect(site/'fixture.sqlite') as db:
                db.execute("""INSERT INTO video_partners (id,revision,payload,active,any_song,expires,created_at,updated_at)
                    VALUES(?,?,'{"budget":1200}',1,1,'',?,?)""",(offer['id'],offer['revision'],clock.isoformat(),clock.isoformat()))
            cli(site,"require_once SF_ROOT.'/api/partnerships.php';"+
                "if(!sf_partner_budget_hold(json_decode('"+json.dumps(offer)+"',true),'"+id+"',28000))exit(1);")
            data['reserved']+=28
            data['today']+=1
            data['jobs'][id].update(state='pending',stage='video',audio='',spent=2,
                reservation=dict(credits=28,released=0,date=data['date']),artTask='fixture')
            data['jobs'][id]['experience'].update(offer=offer,audience='e'*64)
            data.setdefault('artwork',{})[key]=dict(scene=True)
            (root/('art-'+key+'-scene')).write_bytes(b'private-scene')
        else:
            (root/(id+'.mp4')).write_bytes(b'private-clip')
            (root/(id+'.mp3')).write_bytes(b'private-voice')
        path.write_text(json.dumps(data))
        return id
    def missing(id):
        data=get()
        assert id not in data['jobs'] and id not in data.get('listenerArchive',{}) and id not in data.get('visuals',{})
        assert not list(root.glob(id+'.*'))
        assert other.get(archive+id)[0]==404
        assert listener.get(media+id)[0]==404
    private=add(1,p)
    code,headers,body=listener.get(media+private,{'Range':'bytes=0-6'})
    assert code==206 and body==b'private' and 'no-store' in headers['Cache-Control'],(code,body)
    assert listener.get(media+private+'&part=audio')[2]==b'private-voice'
    for client in [anon,other]:
        assert client.get(media+private,{'Range':'bytes=0-6'})[0]==404
    assert other.get(archive+private)[0]==404 and other.get(image+private)[0]==404
    assert cli(site,"""require_once SF_ROOT.'/api/runway-hero.php';$state=sf_runway_read();
        try {sf_runway_catalog_job($state,1,$state['jobs']['%s']);}catch(SfRunwayError){echo 'denied';}"""%private)=='denied'
    listener.json(stage,dict(owner=2,action='delete',id=private,confirmed=True))
    missing(private)
    check(True,'private clips require their listener, never enter the admin catalog or archive, and cannot be served after deletion')
    ready=add(2,p)
    pending=add(3,p,True)
    unrelated=add(4,dict(revision='9'*32))
    new=save(p,'upload',png(180),slot=1)
    missing(ready)
    missing(pending)
    assert unrelated in get()['jobs'] and (root/(unrelated+'.mp4')).exists() and listener.get(media+unrelated)[0]==404
    assert not get()['artwork'] and not list(root.glob('art-*-scene'))
    assert get()['reserved']==2 and get()['released']==26
    with sqlite3.connect(site/'fixture.sqlite') as db:
        assert db.execute('SELECT runway,remaining_hold,state FROM video_partner_costs WHERE render_id=?',(pending,)).fetchone()==(2,0,'failed')
    check(True,'replacing a photo retires only that grant, erases the generated still and releases only unspent provider and sponsor credits')
    ready=add(5,new)
    off=save(new,enabled=0,consent=0)
    missing(ready)
    p=enable(off)
    ready=add(6,p)
    cli(site,"sf_privacy_save_profile(2,['personalization_enabled'=>true,'listening_history_enabled'=>false]);")
    missing(ready)
    assert 'Private video cleanup incomplete' not in (site/'php.log').read_text()
    check(True,'explicit opt-out and disabling history purge media after the playback record is gone')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        seed(site)
        with server(site) as base:verify(site,base)
