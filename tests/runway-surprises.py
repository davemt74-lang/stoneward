"""Real HTTP bonus permissions, receipts and optional artist uploads with silent local audio."""
from pathlib import Path
import tempfile,runpy,json,secrets
m=runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
server,Client,api,cli,check=[m[k] for k in ('server','Client','api','cli','check')]
path='admin/api/runway-surprises.php'

def upload(client,data,expected=200,**fields):
    boundary=secrets.token_hex(16)
    defaults=dict(action='publish',title='A secret session',occasion='birthday',limit=1,budget=50,confirmed=1)
    blob=b''
    for name,value in {**defaults,**fields}.items():
        blob+=f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
    blob+=f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="session.mp3"\r\nContent-Type: audio/mpeg\r\n\r\n'.encode()+data+f'\r\n--{boundary}--\r\n'.encode()
    code,_,data=client.get(path,{'Content-Type':'multipart/form-data; boundary='+boundary,'X-CSRF-Token':client.csrf},'POST',blob)
    assert code==expected,(expected,code,data[:180])
    return json.loads(data)

def test(site,base):
    admin=Client(base);admin.login('artist')
    user=Client(base);user.login('listener')
    admin.json(m['admin_api'],m['settings'])
    def php(body):return cli(site,"require_once SF_ROOT.'/api/runway-hero.php';"+body)
    def config():return admin.json(path)['reward']
    def private(**options):return user.json(api,dict(action='collection',owner=2,**options))['keepsakes']
    raw=(site/'storage/media/fixture.mp3').read_bytes()
    assert not config()
    user.json(path,expected=403)
    upload(admin,b'not sound',422)
    upload(admin,raw,422,confirmed='0')
    assert not config()
    reward=upload(admin,raw)['reward']
    assert reward['kind']=='audio' and reward['issued']==0 and reward['spent']==0
    assert not set(reward).intersection(['id','holds','winners','url'])
    check(True,'artist confirmation, file validation, administrator permissions and metadata minimization')
    today=php("""echo (new DateTimeImmutable('now',new DateTimeZone('America/Phoenix')))->format('m-d');""").strip()
    user.json(api,dict(action='experience',owner=2,preferences={'birthday':today,'surprises':True,'frequency':'often'}))
    start,event=m['record'](site,user)
    event('progress',7.2,7.2)
    queued=user.json(api,start)['job']
    id=queued['id']
    link='api/runway-media.php?bonus=1&id='+id
    assert config()['spent']>0 and not config()['issued'] and not private()
    for _ in range(10):
        if m['poll'](site,user,dict(action='message',owner=2,id=id))['state']=='waiting':break
    else:raise AssertionError(queued)
    event('complete',14,14)
    assert user.get(link)[0]==404
    for _ in range(2):user.json(api,dict(owner=2,action='played',id=id))
    bonus=private()[0]['bonus']
    assert bonus['url']==link and bonus['title']==reward['title']
    assert config()['issued']==1 and 0<config()['spent']<=50
    assert not any('secret session' in json.dumps(b).lower() for b in m['briefs'](site))
    assert admin.get(link)[0]==404 and Client(base).get(link)[0]==404
    code,header,chunk=user.get(link,{'Range':'bytes=2-50'})
    assert code==206 and chunk==raw[2:51] and header['Content-Type']=='audio/mpeg'
    check(True,'exclusive recording unlocks once on actual delivery, supports seeking and rejects guests and other accounts')
    gate=json.loads(php("""$state=sf_runway_read();$r=&$state['bonusReward'];
        $job=reset($state['jobs']);$job['id']='fresh';
        $play=['user_id'=>3,'epoch'=>0];
        $test=[];$test[]=sf_surprise_hold($state,$job,$play);
        $r['limit']=2;$r['budget']=1;$test[]=sf_surprise_hold($state,$job,$play);
        $r['budget']=100;$test[]=(bool)sf_surprise_hold($state,$job,$play);
        $job['state']='failed';$job['reservation']['released']=$job['reservation']['credits'];sf_surprise_settle($state,$job);
        $test[]=$r['spent'];$test[]=count($r['holds']);echo json_encode($test);"""))
    assert gate==[None,None,True,config()['spent'],0],gate
    calls=len(m['calls'](site))
    assert not upload(admin,b'',action='disable')['reward']['enabled']
    assert user.get(link)[0]==404 and 'bonus' not in private()[0]
    assert not list((site/'storage/runway').glob('reward-*')) and calls==len(m['calls'](site))
    check(True,'inventory and budget hard stops, rejected hold release and immediate revocation with no credit spend')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp);m['seed'](site)
        with server(site) as base:test(site,base)
