"""Offline review of generated stills, correction limits and cross-listener isolation."""
import json
from pathlib import Path
import runpy
import tempfile

load=lambda name:runpy.run_path(str(Path(__file__).with_name(name+'.py')))
m=load('runway-messages')
art=load('runway-art-fixture')
p=load('partnerships')
l=load('listener-likeness')
Client,server,cli,stage,check=[m[k] for k in ('Client','server','cli','api','check')]
review='admin/api/runway-frame-check.php'


def seed(site):
    m['seed'](site)
    art['install'](site)
    f=site/'api/agent-runtime.php'
    data=f.read_text()
    i=data.index('\n',data.index('function sf_http_json('))+1
    interception=r"""
    if(str_contains($payload['instructions']??$payload['system']??'','Review a single proposed cinematic still')){
        $frames=$payload['input'][0]['content']??$payload['messages'][0]['content'];
        $question=$frames[0]['text']??$frames[array_key_last($frames)]['text'];
        $isListener=str_contains($question,'artist, listener');
        $isProduct=str_contains($question,'product.');
        $mode=file_get_contents(SF_ROOT.'/quality-mode');
        $count=substr_count((string)@file_get_contents(SF_ROOT.'/judgments'),"\n");
        $scores=['artist'=>true,'anatomy'=>true,'framing'=>true];
        if($isListener)$scores['listener']=true;
        if($isProduct)$scores['product']=true;
        if($mode==='deny'||($mode==='repair'&&$count===0))$scores['anatomy']=false;
        if($mode==='bad')$scores=['artist'=>true,'comment'=>'sensitive fixture'];
        $test=['images'=>count($frames)-1,'listener'=>$isListener,'product'=>$isProduct,
            'private'=>str_contains(json_encode($payload),'Dave')||str_contains(json_encode($payload),'song-0')];
        file_put_contents(SF_ROOT.'/judgments',json_encode($test)."\n",FILE_APPEND);
        return ['output_text'=>json_encode($scores),'usage'=>['input_tokens'=>333,'output_tokens'=>17]];
    }
    """
    data=data[:i]+interception+data[i:]
    data=data.replace("return $reply(json_encode(['line'=>$copy","return ['usage'=>['input_tokens'=>500,'output_tokens'=>20]]+$reply(json_encode(['line'=>$copy")
    f.write_text(data)


def run(site,base,mode):
    (site/'quality-mode').write_text(mode)
    settings=dict(enabled=True,retries=2)
    admin,listener,guest=Client(base),Client(base),Client(base)
    admin.login('artist')
    listener.login('listener')
    admin.json(m['admin_api'],m['settings'])
    if mode=='repair':
        assert guest.get(review)[0]==401 and listener.get(review)[0]==403
        assert admin.get(review,method='POST',data=b'{}')[0]==403
        assert admin.json(review)['frameCheck']==dict(enabled=False,retries=0)
        for change in [dict(enabled=1),dict(retries='2'),dict(retries=-1),dict(retries=3)]:
            admin.json(review,{**settings,**change},422)
        assert not m['calls'](site)
        check(True,'review controls deny invalid inputs, guests, non-admins and missing CSRF with no paid calls')
    status=admin.json(review,settings)
    assert status['frameCheck']==settings and status['providers']==['OpenAI']
    with_photo=mode in ['technical','repair','continuity','withdraw']
    if with_photo:
        profile=listener.json(l['api']+'?owner=2')['profile']
        profile=l['post'](listener,dict(owner=2,action='upload',revision=profile['revision'],slot=1),l['png']())
        l['post'](listener,dict(owner=2,action='settings',enabled=1,consent=1,revision=profile['revision']))
        if mode!='technical':
            listener.json(stage,dict(action='experience',owner=2,preferences=dict(review=True,frequency='often')))
    has_campaign=mode not in ['continuity','artist']
    if mode=='artist':
        admin.json('admin/api/runway-quality.php',dict(action='settings',mode='cinematic',autoScene=True,interactions=True,confirmed=True))
        listener.json(stage,dict(action='experience',owner=2,preferences=dict(frequency='often')))
    if has_campaign:
        partner=admin.json(p['api'],dict(action='save',partner=dict(p['demo'],budget=100)))['partner']
    def render():
        start,event=m['record'](site,listener)
        event('progress',7.2,7.2)
        job=listener.json(stage,start)['job']
        assert job['state']=='queued',job
        message=dict(owner=2,id=job['id'],action='message')
        if mode=='reduced':
            # There is still room for the cinematic hold, but no longer
            # enough for even one review. No image or video should be bought.
            admin.json(p['api'],dict(action='save',partner=dict(partner,budget=38)))
        if mode=='withdraw':
            m['poll'](site,listener,message)
            listener.json(stage,dict(action='experience',owner=2,preferences=dict(review=False)))
        for _ in range(14):
            job=m['poll'](site,listener,message)
            if job['state'] in ('waiting','failed','still'):break
        if job['state']=='waiting':
            event('complete',14,14)
            listener.json(stage,message)
        return job
    job=render()
    state=json.loads((site/'storage/runway/index.json').read_text())
    reviews=admin.json(review)['reviews']
    assert 'sensitive fixture' not in json.dumps(reviews)
    expected=dict(repair=['retry','approved'],technical=['local'],bad=['unavailable'],
                  deny=['retry','retry','rejected'],continuity=['approved'],artist=['approved'],withdraw=['local'],reduced=[])[mode]
    assert sorted([r['result'] for r in reviews])==sorted(expected),(mode,job,reviews)
    accepted=mode not in ['deny','bad','reduced']
    assert job['state']==('waiting' if accepted else 'failed'),job
    calls=m['calls'](site)
    images=[b for k,b in calls if k=='text_to_image']
    assert len(images)==len(expected)
    assert len([k for k,b in calls if k=='image_to_video'])==int(accepted)
    if mode=='repair':assert images[1]['promptText'].startswith('Natural hands')
    if mode in ['technical','withdraw','reduced']:
        assert not (site/'judgments').exists()
    else:
        judgments=[json.loads(i) for i in (site/'judgments').read_text().splitlines()]
        assert len(judgments)==len(expected) and all(not r['private'] and r['listener']==with_photo for r in judgments)
        assert all(r['images']==2+int(with_photo)+int(has_campaign) for r in judgments)
    assert (mode=='artist' or not state.get('artwork')) and 'data:image/' not in json.dumps(state)
    if has_campaign:
        costs=json.loads(cli(site,"require_once SF_ROOT.'/api/partnerships.php';echo json_encode(sf_partner_budget_report('"+partner['id']+"',100));"))
        assert costs['held']==0 and costs['input']==500+(0 if mode in ['technical','withdraw'] else 333*len(expected)),costs
        assert costs['runway']==state['reserved'],(state['reserved'],costs)
        if not accepted:assert costs['runway']==len(images)*2 and not listener.json(p['inbox'])['vouchers']
    if not has_campaign:
        listener.json(stage,dict(owner=2,action='played',id=job['id']))
        again=render()
        refs=[b for k,b in m['calls'](site) if k=='text_to_image'][-1]
        tags=['artist','listener','previous'] if with_photo else ['artist','previous']
        assert again['state']=='waiting' and [r['tag'] for r in refs['referenceImages']]==tags,refs['promptText']
        assert '@previous' in refs['promptText']
        wrong=cli(site,"""require_once SF_ROOT.'/api/runway-hero.php';$state=sf_runway_read();
            $job=end($state['jobs']);$play=sf_runway_owner($job);
            $play['user_id']=1;echo (int)(sf_runway_previous_source($job,$play)===null);""")
        assert wrong=='1'
        listener.json(stage,dict(action='experience',owner=2,reset=True))
        assert not any('story' in j for j in json.loads((site/'storage/runway/index.json').read_text())['jobs'].values())
    check(True,mode+' review, bounded provider calls, private scene checks and cost settlement')


if __name__=='__main__':
    for scenario in ['reduced','artist','withdraw','continuity','repair','deny','bad','technical']:
        with tempfile.TemporaryDirectory() as tmp:
            site=Path(tmp)
            seed(site)
            with server(site) as base:run(site,base,scenario)
