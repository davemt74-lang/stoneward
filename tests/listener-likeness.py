"""Exercise private photo storage over HTTP, without a renderer, credentials, or a real face."""
import base64
import json
from pathlib import Path
import runpy
import sqlite3
import struct
import subprocess
import tempfile
import zlib

m = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
Client, cli, server, seed, check = [m[k] for k in ('Client','cli','server','seed','check')]
api = 'api/streaming-likeness.php'
marker=b'Private camera location test'

def png(side=256):
    def chunk(tag,data):
        return struct.pack('>I',len(data))+tag+data+struct.pack('>I',zlib.crc32(tag+data))
    return (b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',side,side,8,2,0,0,0))+
            chunk(b'tEXt',b'Location\0'+marker)+
            chunk(b'IDAT',zlib.compress(b''.join(b'\0'+bytes([i%255,180,50])*side for i in range(side))))+
            chunk(b'IEND',b''))

def jpeg():
    raw=subprocess.check_output(['ffmpeg','-loglevel','error','-f','lavfi','-i','testsrc2=size=240x180',
        '-frames:v','1','-threads','1','-c:v','mjpeg','-f','image2pipe','-'])
    return raw[:2]+b'\xff\xe1'+struct.pack('>H',len(marker)+2)+marker+raw[2:]

def post(client,data,photo=None,expected=200,csrf=True):
    sep='--StonewardTestBoundary'
    buf=[(sep+'\r\nContent-Disposition: form-data; name="'+k+'"\r\n\r\n'+str(v)+'\r\n').encode() for k,v in data.items()]
    if photo is not None:
        buf.append((sep+'\r\nContent-Disposition: form-data; name="file"; filename="test-image.jpg"\r\n'
                    'Content-Type: image/jpeg\r\n\r\n').encode()+photo+b'\r\n')
    buf.append((sep+'--\r\n').encode())
    headers={'Content-Type':'multipart/form-data; boundary='+sep[2:]}
    if csrf:headers['X-CSRF-Token']=client.csrf
    code,_,response=client.get(api,headers,'POST',b''.join(buf))
    assert code==expected,(code,response[:220])
    return json.loads(response).get('profile')

def verify(site,base):
    anon,listener,other=Client(base),Client(base),Client(base)
    listener.login('listener')
    other.login('artist')
    get=lambda:listener.json(api+'?owner=2')['profile']
    def refs(p,limit=3,uid=2):
        return json.loads(cli(site,f"echo json_encode(sf_likeness_references({uid},'{p['revision']}',{limit}));"))
    def save(p,enabled=True,consent=True,expected=200):
        return post(listener,dict(action='settings',owner=2,revision=p['revision'],
                                  enabled=int(enabled),consent=int(consent)),expected=expected)
    def upload(p,slot,data,expected=200):
        return post(listener,dict(action='upload',owner=2,revision=p['revision'],slot=slot),data,expected)
    def remove(p,slot):
        return post(listener,dict(action='delete',owner=2,revision=p['revision'],slot=slot))
    empty=get()
    assert not empty['count'] and not empty['enabled'] and empty['allowed']
    anon.json(api+'?owner=2',expected=401)
    other.json(api+'?owner=2',expected=409)
    save(empty,expected=422)
    data=dict(action='upload',owner=2,revision=empty['revision'],slot=1)
    post(listener,data,png(),403,csrf=False)
    post(other,data,png(),409)
    post(listener,data,b'<svg xmlns="http://www.w3.org/2000/svg"></svg>'*8,422)
    post(listener,data,png(88),422)
    post(listener,data,png()[:-6],422)
    post(listener,data,b'a'*1499999,413)
    for slot in (0,4,'1 OR 1'):
        upload(empty,slot,png(),422)
    assert get()==empty
    check(True,'reject guest, wrong account, missing CSRF, unsupported or malformed images and invalid slots')
    first=upload(empty,1,png())
    url=first['slots'][0]['url']
    assert not first['enabled'] and not refs(first)
    save(first,consent=False,expected=422)
    for client,code in [(anon,401),(other,409)]:
        assert client.get(url)[0]==code
    assert other.get(url.replace('owner=2','owner=1'))[0]==404
    code,h,img=listener.get(url)
    assert code==200 and h['Content-Type']=='image/png' and 'no-store' in h['Cache-Control']
    assert h['X-Content-Type-Options']=='nosniff' and marker not in img and b'PNG' in img[:8]
    one=save(first)
    assert one['enabled'] and listener.get(url)[0]==404
    assert refs(one)==['data:image/png;base64,'+base64.b64encode(img).decode()]
    assert not refs(one,uid=1) and not refs(one,limit=0)
    check(True,'single reference with explicit consent, metadata stripped and previews private and account-bound')
    two=upload(one,3,jpeg())
    assert two['enabled'] and two['count']==2 and not refs(one)
    code,h,img2=listener.get(two['slots'][1]['url'])
    assert code==200 and h['Content-Type']=='image/jpeg' and b'\xff\xd8'==img2[:2] and marker not in img2
    assert refs(two)[1]=='data:image/jpeg;base64,'+base64.b64encode(img2).decode()
    three=upload(two,2,png(192))
    assert three['enabled'] and three['count']==3 and [s['slot'] for s in three['slots']]==[1,2,3]
    assert refs(three,limit=2)==refs(three)[:2] and len(refs(three,limit=20))==3
    upload(two,1,png(),409)
    assert get()==three
    with sqlite3.connect(site/'fixture.sqlite') as db:
        row=db.execute('SELECT photo1,photo2,photo3 FROM listener_likenesses WHERE user_id=2').fetchone()
        assert all(x.startswith(('v1:sodium:','v1:gcm:')) for x in row)
        assert base64.b64encode(img).decode() not in ''.join(row)
    check(True,'slots 1–3 are encrypted, ordered, bounded and protected against stale edits')
    newer=upload(three,1,png(200))
    assert newer['enabled'] and newer['count']==3 and not refs(three)
    assert listener.get(three['slots'][0]['url'])[0]==404
    off=save(newer,enabled=False,consent=False)
    assert not off['enabled'] and not refs(newer) and not refs(off)
    one=save(off)
    cli(site,"sf_privacy_save_profile(2,['personalization_enabled'=>false,'listening_history_enabled'=>true]);")
    off=get()
    assert not off['enabled'] and not off['allowed'] and not refs(one)
    upload(off,1,png(),409)
    save(off,expected=409)
    off=remove(off,1)
    assert off['count']==2 and off['slots'][0]['slot']==2
    cli(site,"sf_privacy_save_profile(2,['personalization_enabled'=>true,'listening_history_enabled'=>true]);")
    assert not get()['enabled']
    two=save(get())
    one=remove(two,2)
    assert one['enabled'] and not refs(two) and len(refs(one))==1
    zero=remove(one,3)
    assert not zero['enabled'] and not zero['count'] and not refs(one)
    check(True,'replacement, account privacy changes, withdrawal and last deletion invalidate prior jobs')
    current=save(upload(zero,1,png()))
    # Exercise the normal privacy endpoint on a fully initialized account.
    cli(site,"""
        sf_fulfillment_ensure_schema();sf_playlists_ensure_schema();sf_personalization_ensure_schema();
        sf_crm_ensure_schema();sf_ops_ensure_schema();sf_listening_playback_schema();
        sf_search_ensure_schema();sf_seo_ensure_schema();sf_artist_home_ensure_schema();
        sf_story_ensure_schema();sf_songbook_ensure_schema();sf_video_ensure_schema();
        sf_gallery_ensure_schema();sf_queue_ensure_schema();sf_listening_sessions_ensure_schema();
    """)
    data=listener.json('api/privacy.php',dict(action='export',confirmed=True))['export']
    assert data['profile']['video_likeness']==dict(enabled=True,slots=[1])
    assert current['revision'] not in json.dumps(data) and base64.b64encode(img).decode() not in json.dumps(data)
    listener.json('api/privacy.php',dict(action='reset_personalization',confirmed=True))
    assert not refs(current) and get()['count']==1 and not get()['enabled']
    current=save(get())
    listener.json('api/privacy.php',dict(action='close_account',confirmed=True,
                  current_password='fixture-only-password',confirmation='DELETE'))
    assert not refs(current) and listener.get(current['slots'][0]['url'])[0]==401
    with sqlite3.connect(site/'fixture.sqlite') as db:
        assert not db.execute('SELECT 1 FROM listener_likenesses WHERE user_id=2').fetchone()
    assert marker not in (site/'php.log').read_bytes()
    check(True,'closed accounts lose access and cleanup erases encrypted payloads without logging photo contents')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        seed(site)
        with server(site) as base:
            verify(site,base)
