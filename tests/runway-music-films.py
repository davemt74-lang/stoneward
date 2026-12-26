"""Live song-film policy on normal plays, with private local provider fixtures."""
from pathlib import Path
import json, runpy, tempfile

m=runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
api,Client,check=[m[k] for k in ('api','Client','check')]
endpoint='admin/api/runway-music-films.php'

def verify(site,base):
    admin=Client(base);admin.login('artist')
    user=Client(base);user.login('listener')
    admin.json(m['admin_api'],m['settings'])
    def php(body):
        return m['cli'](site,"require_once SF_ROOT.'/api/runway-hero.php';"+body)
    def state():return json.loads((site/'storage/runway/index.json').read_text())
    def prefs(**options):
        body=dict(owner=2,action='experience')
        if options:body['preferences']=options
        return user.json(api,body)['experience']
    def switch(enabled):
        before=state()
        assert admin.json(endpoint,dict(action='save',enabled=enabled))['enabled'] is enabled
        assert admin.json(endpoint,dict(action='status'))['enabled'] is enabled
        after=state()
        for k in ('jobs','today','reserved','settings','storySettings','stories','filmOptOuts'):
            assert before.get(k)==after.get(k),k
    def begin(film):
        request,event=m['record'](site,user)
        event('progress',7.2,7.2)
        job=user.json(api,request)['job']
        assert job['state']=='queued',job
        row=state()['jobs'][job['id']]
        assert ('filmBeat' in row['story'])==film
        assert bool(row.get('musicFilm'))==film
        return dict(owner=2,action='message',id=job['id']),event

    enable=dict(action='save',enabled=True)
    assert Client(base).get(endpoint,method='POST',data=json.dumps(enable).encode())[0]==401
    user.json(endpoint,enable,403)
    assert admin.get(endpoint,method='POST',data=json.dumps(enable).encode())[0]==403
    assert admin.get(endpoint)[0]==405
    for invalid in [0,'true',None,1,{}]:admin.json(endpoint,dict(action='save',enabled=invalid),422)
    user.json(api,dict(owner=2,action='experience',preferences=dict(filmsEnabled=True)),422)
    assert not admin.json(endpoint,dict(action='status'))['enabled']
    assert not m['calls'](site)
    check(True,'only an authenticated admin with CSRF and a boolean can save the live setting')

    # A brand new listener should not have to open the preferences UI to get a first scene.
    assert not state().get('storySettings')
    switch(True)
    admin.json(m['admin_api'],m['settings'])
    assert prefs()['film'] and prefs()['filmsEnabled']
    msg,event=begin(True)
    for _ in range(12):
        if m['poll'](site,user,msg)['state']=='waiting':break
    else:raise AssertionError('No completed film render')
    event('complete',14,14)
    assert user.json(api,msg)['job']['state']=='ready'
    user.json(api,dict(msg,action='played'))
    item=user.json(api,dict(owner=2,action='collection'))['films'][0]
    assert item['count']==1 and item['scenes'][0]['id']==msg['id']
    assert not state().get('storySettings') and not state()['jobs'][msg['id']].get('experience',{}).get('photos')
    check(True,'a first ordinary listen earns a private film scene without saved preferences or photos')

    prefs(frequency='often')
    for global_stop in (True,False):
        before=state()
        msg,event=begin(True)
        requests=len(m['calls'](site))
        if global_stop:switch(False)
        else:prefs(film=False)
        m['poll'](site,user,msg)
        after=state()
        assert after['jobs'][msg['id']]['state']=='failed'
        assert len(m['calls'](site))==requests
        assert after['reserved']==before['reserved'] and after['today']==before['today']
        event('complete',14,14)
        if global_stop:switch(True)
    check(True,'either switch stops a queued film before submission and releases its reservation')

    switch(False);switch(True)
    assert not prefs()['film']
    msg,event=begin(False)
    event('complete',14,14)
    assert not prefs()['film'] and prefs()['enabled']
    prefs(film=True)
    switch(False)
    msg,event=begin(False)
    event('complete',14,14)
    assert prefs()['film'] and not prefs()['filmsEnabled']
    check(True,'both off paths leave ordinary personalized messages enabled')

    switch(True)
    prefs(film=False)
    php("sf_listening_playback_forget(2);")
    assert not prefs()['film']
    php("""sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);
        sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>true]);""")
    assert not prefs()['film']
    assert prefs(film=True)['film']
    assert not state().get('filmOptOuts')
    check(True,'clearing listening history or toggling privacy cannot silently reverse an opt-out')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site=Path(temp);m['seed'](site)
        with m['server'](site) as base:verify(site,base)
