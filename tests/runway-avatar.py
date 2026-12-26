"""End-to-end avatar and hybrid accounting against a disposable local provider only."""
import base64
import json
import runpy
import secrets
import tempfile
from pathlib import Path

messages = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
catalog = runpy.run_path(str(Path(__file__).with_name('runway-catalog-ui.py')))
Client, api, check, cli, calls = [messages[k] for k in ('Client', 'api', 'check', 'cli', 'calls')]
quality = 'admin/api/runway-quality.php'
avatar = '550e8400-e29b-41d4-a716-446655440000'
prefs = dict(action='settings', avatarId=avatar, pronunciation='Ar-tist', mode='hybrid', interactions=True, confirmed=True)


def state(site):
    return json.loads((site/'storage/runway/index.json').read_text())


def verify(site, base):
    admin, listener, guest = Client(base), Client(base), Client(base)
    admin.login('artist')
    listener.login('listener')
    assert guest.get(quality)[0] == 401 and listener.get(quality)[0] == 403
    admin.json(messages['admin_api'], messages['settings'])
    assert admin.json(quality)['quality']['settings']['mode'] == 'cinematic'
    for change in ({'confirmed': False}, {'avatarId': 'not a valid id'}, {'pronunciation': '<name>'}, {'mode': 'fake'}):
        admin.json(quality, {**prefs, **change}, 422)
    saved = admin.json(quality, prefs)['quality']
    assert saved['settings']['mode'] == 'hybrid' and saved['first'] == 'Artist'
    assert not calls(site)
    check(True, 'only Admin can configure production and choosing a mode makes no paid calls')

    private = catalog['private_render'](site, admin)
    assert private['line'].startswith('Artist, ')
    assert next(v['promptText'] for p, v in calls(site) if p == 'text_to_speech').startswith('Ar-tist, ')
    source, = admin.json(catalog['catalog'], {'action': 'save', 'id': private['id']})['studio']['catalog']
    item, = admin.json(quality)['quality']['items']
    assert item['estimate'] == 2 and item['canShare'] and not item['shared'], item
    review = dict(action='review', id=source['id'], sceneLabel='Mountain after dark', shared=True,
                  review='approved', face='pass', sync='pending')
    admin.json(quality, {**review, 'review': 'rejected'}, 422)
    assert admin.json(quality, review)['quality']['metrics']['scenes'] == 1
    check(True, 'the private name stays in the transcript, the phonetic override goes only to speech, scene sharing needs approval')

    def submit():
        return dict(action='avatar', id=source['id'], confirmed=True, avatarId=avatar, estimate=2, token=secrets.token_hex(16))
    request = submit()
    for bad in ({'estimate': 0}, {'confirmed': False}, {'id': private['id']}, {'token': 'oops'}):
        admin.json(quality, {**request, **bad}, 422)
    before = state(site)
    result = admin.json(quality, request)['quality']
    job, = result['jobs']
    assert job['state'] == 'pending', job
    for retry in [request, submit()]:
        assert admin.json(quality, retry)['quality']['jobs'] == [job]
    body, = [body for path, body in calls(site) if path == 'avatar_videos']
    assert body == {'model': 'gwm1_avatars', 'avatar': {'type': 'custom', 'avatarId': avatar},
                    'speech': {'type': 'audio', 'audio': 'data:audio/mp3;base64,'+
                               base64.b64encode((site/'assets/audio/brief.mp3').read_bytes()).decode()}}
    assert state(site)['reserved'] == before['reserved']+2
    cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
            sf_runway_update(static function(&$s){foreach($s['productions'] as &$j)$j['next']=0;});""")
    result = admin.json(quality, {'action': 'poll', 'id': job['id']})['quality']
    dubbed = next(v for v in result['items'] if v['kind'] == 'avatar')
    assert not dubbed['audio'] and not dubbed['canShare'] and result['jobs'][0]['savedId'] == dubbed['id']
    for key in ('video', 'analysisAudio'):
        assert admin.get('admin/'+dubbed[key])[0] == 200
        assert listener.get('admin/'+dubbed[key])[0] == 403
    admin.json(quality, {**review, 'id': dubbed['id']}, 422)
    admin.json(quality, {**review, 'id': dubbed['id'], 'shared': False}, 422)
    admin.json(quality, {**review, 'id': dubbed['id'], 'shared': False, 'sync': 'pass'})
    assert len(admin.json(quality, request)['quality']['jobs']) == 1
    check(True, 'avatar uses the exact private audio, single billing across retries, independent catalog save and owner-only review')

    def render():
        start, event = messages['record'](site, listener)
        event('progress', 7.2, 7.2)
        status = listener.json(api, start)['job']
        assert status['state'] == 'queued', status
        msg = dict(owner=2, action='message', id=status['id'])
        for _ in range(6):
            status = messages['poll'](site, listener, msg)
            if status['state'] in ('waiting', 'failed'):
                break
        if status['state'] == 'failed':
            event('complete', 14, 14)
            return status
        assert status['state'] == 'waiting' and 'video' not in status and 'analysisAudio' not in status, status
        assert listener.get('api/runway-media.php?id='+status['id']+'&lead=1')[0] == 404
        event('complete', 14, 14)
        return listener.json(api, msg)['job']

    before = state(site)
    start_calls = len(calls(site))
    ready = render()
    assert ready['state'] == 'ready' and ready['kind'] == 'avatar' and not ready['audio'], ready
    assert ready['line'].startswith('Dave, ') and avatar not in json.dumps(ready)
    after = state(site)
    assert after.get('visuals', {}) == before.get('visuals', {})
    assert [p for p,v in calls(site)[start_calls:] if v] == ['text_to_speech','avatar_videos']
    assert after['reserved']-before['reserved'] == 2+(len(ready['line'])+49)//50
    mine, = listener.json(api, dict(owner=2, action='library'))['items']
    for item2 in (ready, mine):
        for key in ('leadIn','video','analysisAudio'):
            assert listener.get(item2[key])[0] == 200 and admin.get(item2[key])[0] == 404
    stats = admin.json(quality)['quality']['metrics']
    assert stats['saved'] == 23 and stats['credits'] == after['reserved']-before['reserved']
    check(True, 'halfway hybrid holds shrink to measured duration, secure opening and caption audio follow verified completion and never enter the visual pool')

    admin.json(quality, {**review,'shared': False})
    assert listener.get(mine['leadIn'])[0] == 200
    fresh = render()
    assert 'leadIn' not in fresh and fresh['kind']=='avatar'
    check(True, 'revoking the scene prevents fresh use and preserves private replay')

    before = state(site)
    (site/'response').write_text('reject-avatar')
    assert render()['state'] == 'failed'
    after = state(site)
    failure = list(after['jobs'].values())[-1]
    assert failure['reservation']['released'] == 2 and after['reserved']-before['reserved'] == failure['speechCredits']
    assert after['today'] == before['today']+1
    denied = admin.json(quality, submit())['quality']['jobs'][0]
    assert denied['state'] == 'failed'
    assert state(site)['reserved'] == after['reserved'] and state(site)['today'] == after['today']
    (site/'response').write_text('reject-voice')
    assert render()['state'] == 'failed'
    assert state(site)['reserved'] == after['reserved'] and state(site)['today'] == after['today']
    check(True, 'rejected avatar, rejected test and rejected first voice release exactly unsubmitted credits and daily slots')

    (site/'response').write_text('')
    admin.json(quality, {**prefs, 'mode':'cinematic'})
    admin.json(quality, review)
    # Align the approved cut with this track and check selection under the reuse-only policy.
    cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_update(static function(&$s){
            $s['direction']=sf_runway_preferences(['sourcing'=>'reuse']);
            foreach($s['catalog'] as &$item)if(!empty($item['shared'])){
                $item['scene']=array_values($s['jobs'])[0]['scene'];
                unset($item['performance']);
            }
        });""")
    start_calls = len(calls(site))
    reused = render()
    assert reused['audio'] and 'leadIn' not in reused and 'kind' not in reused
    assert [p for p,v in calls(site)[start_calls:] if v] == ['text_to_speech']
    admin.json(catalog['catalog'], dict(action='archive', id=source['id']))
    admin.json(catalog['catalog'], dict(action='restore', id=source['id']))
    assert admin.json(quality)['quality']['metrics']['scenes'] == 0
    assert listener.get(reused['video'])[0] == 200
    check(True, 'approved cinematic footage saves a purchase and archive/restore never silently republishes it')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as directory:
        site=Path(directory)
        messages['seed'](site)
        provider=site/'api/runway-provider.php'
        provider.write_text(provider.read_text().replace("if($mode==='timeout')throw", """
            if(($mode==='reject-avatar'&&$path==='avatar_videos')||($mode==='reject-voice'&&$path==='text_to_speech'))
                throw new SfRunwayRejected('Denied',403);
            if($mode==='timeout')throw"""))
        with messages['server'](site) as base:
            verify(site,base)
