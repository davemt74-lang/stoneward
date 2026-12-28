"""HTTP integration for private performance memory, matching, and the extra shots in long clips."""
import json
import re
import runpy
import sqlite3
import tempfile
from pathlib import Path

fixture = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
server, Client, cli, check, calls = [fixture[key] for key in ('server', 'Client', 'cli', 'check', 'calls')]
studio = fixture['admin_api']
stage = fixture['api']
catalog = 'admin/api/runway-catalog.php'
debug = 'admin/api/runway-debug.php'
direction = dict(topic='question', tone='warm', camera='arc', intensity='expressive', variety='high', sourcing='new')
line = ('when you hear a song again, do you ever find yourself listening for something completely different? '
        'It could be one little detail near the end that you missed the first time. '
        'Think of the moment that made you want to play this one again. '
        'Would you point a friend toward that very same moment or let them discover their own?')
assert 60 <= len(line.split()) + 1 <= 75


def setup(site):
    # Reuse the intercepted media and writing transports. Only this temporary site gets a portrait.
    fixture['seed'](site)
    cli(site, "require_once SF_ROOT.'/api/fulfillment-core.php';sf_fulfillment_ensure_schema();")
    runtime = site/'api/agent-runtime.php'
    text = runtime.read_text().replace("return $reply('Clouds above the horizon '.substr($sha,0,8));",
                                      "return $reply('A foreground singer on the right, looking toward distant hills.');")
    start = text.index("    $copy=$brief['liked_song']")
    end = text.index('\n', text.index('    return $reply(json_encode(', start))
    runtime.write_text(text[:start] + """
    return $reply(json_encode(['lines'=>[file_get_contents(SF_ROOT.'/test-line')],
        'motion'=>'The camera pulls back.', 'topic'=>'humor']));
    """ + text[end:])
    (site/'test-line').write_text(line)
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("""INSERT INTO users (id,email,display_name,password_hash,role,status,created_at,updated_at,last_login_at)
                   SELECT 3,'twin@example.invalid',display_name,password_hash,role,status,created_at,updated_at,last_login_at
                   FROM users WHERE id=2""")


def state(site):
    return json.loads((site/'storage/runway/index.json').read_text())


def spend(site):
    data = state(site)
    return data['reserved'], data['today'], len([b for _, b in calls(site) if b])


def configure(admin, **updates):
    body = dict(action='listener_settings', direction={**direction, **updates}, format='thirty',
                enabled=True, confirmed=True)
    admin.json(studio, body)
    report = admin.json(debug)['report']['listener']
    assert report['direction'] == body['direction']
    return body


def played(user, owner, clip):
    return user.json(stage, dict(action='played', id=clip['id'], owner=owner))['items']


def begin(site, user):
    start, event = fixture['record'](site, user)
    event('progress', 7.2, 7.2)
    # A deliberately conflicting client request must have no influence over production.
    job = user.json(stage, {**start, 'format': 'short', 'direction': {'sourcing':'new', 'topic':'humor'}})['job']
    return job, start['owner'], event


def listen(site, user, *, reuse):
    balance, today, requests = spend(site)
    before = len(calls(site))
    memory = state(site).get('rotation')
    job, owner, event = begin(site, user)
    assert job['state'] == 'queued', job
    message = dict(action='message', owner=owner, id=job['id'])
    for _ in range(6):
        status = fixture['poll'](site, user, message)
        if status['state'] == 'waiting':
            break
    assert status['state'] == 'waiting' and not {'video','audio','line','shots'} & status.keys(), status
    played(user, owner, job)
    assert state(site).get('rotation') == memory
    event('complete', 14, 14)
    ready = user.json(stage, message)['job']
    assert ready['state'] == 'ready' and ready['line'] == 'Dave, ' + line, ready
    assert state(site).get('rotation') == memory
    saved = state(site)['jobs'][job['id']]
    plan = saved['performance']
    assert all(plan[field] == direction[field] for field in ('topic','tone','camera','intensity')), plan
    assert plan['seconds'] == 10 and plan['loop'] and saved['format'] == 'thirty'
    assert plan['movement'] in saved['prompt'] and 'camera arcs' in saved['prompt']
    assert bool(saved['reuse']) == reuse
    assert not {'performance','direction','prompt','reuse','shotIds'} & ready.keys()
    actual = [(path, body) for path, body in calls(site)[before:] if body]
    assert [path for path, _ in actual] == (['text_to_speech'] if reuse else ['image_to_video','text_to_speech'])
    if not reuse:
        assert actual[0][1]['promptText'] == saved['prompt'] and actual[0][1]['duration'] == 10
        assert 'Dave' not in saved['prompt'] and line not in saved['prompt']
    assert actual[-1][1]['promptText'] == ready['line']
    cost = (len(ready['line']) + 49)//50 + (0 if reuse else 50)
    assert spend(site) == (balance + cost, today + 1, requests + len(actual))
    return ready, saved


def check_urls(user, item, others, originals, prefix=''):
    assert len(item['shots']) == 2
    for i, url in enumerate(item['shots']):
        assert url == item['video'] + '&shot=' + str(i) and all(x not in url for x in originals)
        status, headers, raw = user.get(prefix + url)
        assert status == 200 and headers['Content-Type'] == 'video/mp4' and 'no-store' in headers['Cache-Control']
        status, _, part = user.get(prefix + url, {'Range':'bytes=3-19'})
        assert status == 206 and part == raw[3:20]
        for other in others:
            assert other.get(prefix + url)[0] in (401,403,404)
    for bad in ('-1', '2', '00', '1.0', 'abc', originals[0], ''):
        assert user.get(prefix + item['video'] + '&shot=' + bad)[0] == 404


def extra_memory(site, client, stranger, clip, record):
    before = state(site)['rotation']
    body = dict(owner=3, id=clip['id'], action='played')
    stranger.json(stage, {**body,'owner':2,'shot':0})
    for index in ('0', -1, 2, [], True):
        client.json(stage, {**body, 'shot':index})
    assert state(site)['rotation'] == before
    key, = [k for k, entries in before.items() if len(entries)==1]
    for index, shot in enumerate(record['shotIds']):
        for _ in range(2):
            client.json(stage, {**body,'shot':index})
        data = state(site)
        entries = data['rotation'][key]
        assert len(entries) == index + 2 and entries[0]['shot'] == shot
        assert entries[0]['variant'] == data['visuals'][shot]['performance']['variant']
        assert all(before[k]==rows for k, rows in data['rotation'].items() if k!=key)
    check(True, 'only the active owner can record actual extra-shot transitions, and immediate repeat events are coalesced')


def interrupted(site, client):
    before = spend(site)
    memory = state(site)['rotation']
    job, owner, event = begin(site, client)
    assert job['stage'] == 'voice' and job['state'] == 'queued'
    amount = (len('Dave, ' + line) + 49)//50
    assert spend(site) == (before[0]+amount, before[1]+1, before[2])
    request = dict(action='message', owner=owner, id=job['id'])
    (site/'response').write_text('timeout')
    try:
        failed = fixture['poll'](site, client, request)
        assert failed['state'] == 'failed', failed
    finally:
        (site/'response').unlink()
    assert fixture['poll'](site, client, request)['state'] == 'failed'
    assert spend(site) == (before[0]+amount, before[1]+1, before[2]+1)
    event('complete', 14, 14)
    assert job['id'] not in json.dumps(played(client, owner, job))
    assert state(site)['rotation'] == memory
    check(True, 'an interrupted speech submission is never retried, exposed or counted as a viewed performance')


def verify(site, base):
    admin, user, twin, guest = [Client(base) for _ in range(4)]
    admin.login('artist')
    user.login('listener')
    twin.login('twin')
    guest.json('api/auth.php')
    admin.json(studio, {**fixture['settings'], 'variants': 2})
    settings = configure(admin, sourcing='reuse')
    user.json(studio, settings, 403)
    for key in [*direction, 'unknown']:
        admin.json(studio, {**settings, 'direction': {key:'invalid'}}, 422)
    initial = spend(site)
    job, _, event = begin(site, user)
    assert job['state'] == 'still' and spend(site) == initial
    event('complete', 14, 14)
    check(True, 'DDD validates every direction field and forced reuse without any footage costs nothing')

    configure(admin)
    originals = []
    for i in range(3):
        ready, saved = listen(site, user, reuse=False)
        assert saved['performance']['variant'] == f'question-{i+1}'
        assert not ready.get('shots')
        originals.append(ready['id'])
        items = played(user, 2, ready)
        assert ready['id'] in {item['id'] for item in items}
        played(user, 2, ready)
        history, = state(site)['rotation'].values()
        assert history[0]['shot'] == ready['id'] and len(history) == i+1
        assert all(set(entry) <= {'time','shot','topic','variant','camera','tone','intro','opening','question'} for entry in history)
        assert re.fullmatch('[a-f0-9]{20}', history[0]['intro']) and history[0]['tone']=='warm'
        assert all(secret not in json.dumps(history) for secret in [line[:16], 'Dave', 'Evans', 'track_id', 'user_id'])
    pool = state(site)['visuals']
    assert set(pool) == set(originals)
    assert not any(v in json.dumps(pool) for v in ['Dave', 'Evans', 'track_id', 'user_id', 'recipient', line])
    check(True, '30-second scripts direct distinct portrait gestures after real playback and charge only for the requested media')

    configure(admin, sourcing='reuse', camera='steady')
    before = spend(site)
    job, _, event = begin(site, twin)
    assert job['state'] in ('still','failed') and spend(site) == before, (job, before, spend(site))
    event('complete', 14, 14)
    check(True, 'an incompatible camera in reuse-only mode releases the writing hold and sends no paid request')

    configure(admin, sourcing='reuse')
    before = state(site)['rotation']
    twin.json(stage, dict(action='played', owner=2, id=ready['id']), 409)
    assert not played(twin, 3, ready) and not played(guest, 0, ready)
    assert before == state(site)['rotation']
    fresh, copy = listen(site, twin, reuse=True)
    assert copy['reuse'] == originals[0] and len(copy['shotIds']) == 2
    assert set([copy['reuse'], *copy['shotIds']]) == set(originals)
    check_urls(twin, fresh, [guest,user,admin], originals)
    playable, = played(twin, 3, fresh)
    assert len(state(site)['rotation']) == 2
    check_urls(twin, playable, [guest,user,admin], originals)
    another = Client(base)
    another.login('twin')
    check_urls(another, playable, [guest,user,admin], originals)
    check(True, 'a second account with the same name starts its own rotation and every extra shot is protected on delivery and replay')

    configure(admin, sourcing='auto')
    second, reranked = listen(site, another, reuse=True)
    assert reranked['reuse'] == originals[1] and reranked['reuse'] != copy['reuse']
    assert second['audio'] != fresh['audio']
    assert len(state(site)['visuals']) == 3 and len(second['shots']) == 2
    assert all(v not in json.dumps(fixture['briefs'](site)) for v in [*originals, 'Dave', 'rotation', 'user_id'])
    check(True, 'automatic selection reuses a different silent shot across logins without sending playback memory to the writer')

    extra_memory(site, another, user, fresh, copy)
    interrupted(site, another)

    before = spend(site)
    twin.json(stage, dict(action='delete', owner=3, id=fresh['id'], confirmed=True))
    for url in fresh['shots'] + playable['shots']:
        assert twin.get(url)[0] == 404 and another.get(url)[0] == 404
    archived, = [item for item in admin.json(catalog)['studio']['catalog'] if item['id'] == fresh['id']]
    assert archived['archived'] and archived['listenerArchive']
    check_urls(admin, archived, [guest,twin,user], originals, 'admin/')
    check_urls(another, second, [guest,user,admin], originals)
    assert spend(site) == before
    check(True, 'archives retain every shot through admin-only media while other performances remain playable')

    user.json('api/privacy.php', dict(action='clear_history', confirmed=True))
    assert not played(user, 2, ready)
    reset, after = listen(site, user, reuse=True)
    assert after['reuse'] == originals[0] and reset['id'] != originals[0]
    check(True, 'clearing listening history changes the account epoch and starts the rotation afresh')

    cli(site, "sf_privacy_save_profile(3,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    before = state(site)['rotation']
    assert not played(another, 3, second)
    assert state(site)['rotation'] == before and all(another.get(url)[0]==404 for url in second['shots'])
    assert not re.search(r'PHP (?:Warning|Notice|Fatal error)', (site/'php.log').read_text())
    check(True, 'withdrawing personalization blocks both memory recording and delivery of all secondary shots')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as folder:
        site = Path(folder)
        setup(site)
        with server(site) as base:
            verify(site, base)
