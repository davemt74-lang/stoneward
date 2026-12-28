"""Account-only hero videos and non-destructive deletion, with local sessions and simulated media."""
import json
import runpy
import sqlite3
import tempfile
from pathlib import Path

messages = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
fixtures = runpy.run_path(str(Path(__file__).with_name('runway-catalog-ui.py')))
hero = messages['r']
cli, server, Client, check, calls, api, studio, settings = [
    messages[key] for key in ('cli', 'server', 'Client', 'check', 'calls', 'api', 'admin_api', 'settings')]
catalog = fixtures['catalog']


def library(client, owner):
    response = client.json(api, dict(owner=owner, action='library'))
    assert response['ok']
    ids = set()
    for item in response['items']:
        if 'story' in item:
            story=item['story']
            assert set(story)=={'title','place','question','choices'}
            assert 1<=len(story['choices'])<=3
            assert all(set(c)=={'id','label'} for c in story['choices'])
        assert set(item)-{'story'} == {'id', 'video', 'audio', 'line', 'format', 'seconds', 'loop',
                             'title', 'poster', 'personal', 'created', 'actions'}
        assert len(item['actions']) <= 2
        assert all(set(action) == {'id', 'label', 'track', 'title'} for action in item['actions'])
        assert item['personal'] and item['created'] > 0 and item['id'] not in ids
        ids.add(item['id'])
    return response['items']


def delete(client, owner, item):
    response = client.json(api, dict(owner=owner, action='delete', id=item['id'], confirmed=True))
    assert response['ok'] and response['items'] == library(client, owner)
    assert item['id'] not in {row['id'] for row in response['items']}
    return response['items']


def credits(site):
    state = json.loads((site/'storage/runway/index.json').read_text())
    return (state['reserved'], state['today'], calls(site), messages['briefs'](site), messages['visions'](site))


def playable(client, item, prefix=''):
    media = {}
    for key in ('video', 'audio'):
        if not item[key]:
            continue
        url = prefix + item[key]
        status, headers, data = client.get(url)
        assert status == 200 and data and 'no-store' in headers['Cache-Control'], (url, status)
        partial, _, chunk = client.get(url, {'Range': 'bytes=8-19'})
        assert partial == 206 and chunk == data[8:20]
        media[key] = data
    return media


def hidden(client, item):
    for key in ('video', 'audio'):
        if item[key]:
            assert client.get(item[key])[0] == 404, item[key]


def test_catalog(site, guest, user, admin):
    sample = hero['finish'](site, admin, admin.json(studio, hero['sample'])['job'])
    # Reproduce a sample marked as played by the previous listener-facing library.
    cache = site/'storage/runway/index.json'
    data = json.loads(cache.read_text())
    data['jobs'][sample['id']]['firstPlayed'] = data['jobs'][sample['id']]['created']
    cache.write_text(json.dumps(data))
    stamp = cache.stat().st_mtime_ns
    for client, uid in [(guest, 0), (user, 2), (admin, 1)]:
        assert library(client, uid) == []
        assert client.json(api, dict(owner=uid, action='played', id=sample['id']))['items'] == []
    assert cache.stat().st_mtime_ns == stamp
    for client, uid in [(guest, 0), (user, 2)]:
        assert client.json(api, {**hero['query'], 'owner': uid})['job'] == {'state': 'still'}
        assert client.get('api/runway-media.php?id='+sample['id'])[0] == 404
    check(True, 'guests and signed-in listeners cannot retrieve legacy shared samples')

    test = fixtures['private_render'](site, admin)
    data = json.loads(cache.read_text())
    data['tests'][test['id']]['created'] -= 172800
    cache.write_text(json.dumps(data))
    admin.json(studio, settings)
    draft, = library(admin, 1)
    assert draft['id'] == test['id'] and draft['line'] == test['line']
    original = playable(admin, draft)
    saved, = admin.json(catalog, dict(action='save', id=test['id']))['studio']['catalog']
    own, = library(admin, 1)
    assert own['id'] == saved['id'] and own['line'] == test['line'] and playable(admin, own) == original
    admin.json(catalog, dict(action='save', id=sample['id']))
    entries = library(admin, 1)
    assert len(entries) == 2
    for client, uid in [(guest, 0), (user, 2)]:
        assert not library(client, uid)
        for item in entries:
            hidden(client, item)
    check(True, 'the owner sees their private test once, then its saved copy and explicitly saved sample')

    before = credits(site)
    remaining, = delete(admin, 1, own)
    assert remaining['id'] != own['id'] and remaining['id'] != test['id']
    hidden(admin, own)
    assert admin.get(own['poster'])[0] == 404
    archived, = [entry for entry in admin.json(catalog)['studio']['catalog'] if entry['archived']]
    assert archived['id'] == saved['id'] and playable(admin, archived, 'admin/') == original
    admin.json(catalog, dict(action='restore', id=saved['id']))
    assert own['id'] in {row['id'] for row in library(admin, 1)}
    admin.json(studio, dict(action='personal_remove', id=test['id']))
    assert own['id'] in {row['id'] for row in library(admin, 1)}
    assert before == credits(site)
    check(True, 'removing a saved video archives the playable DDD copy and hides the duplicate test')

    unsaved = fixtures['private_render'](site, admin)
    item, = [row for row in library(admin, 1) if row['id'] == unsaved['id']]
    original = playable(admin, item)
    before = credits(site)
    delete(admin, 1, item)
    hidden(admin, item)
    archived, = [row for row in admin.json(catalog)['studio']['catalog'] if row['id'] == item['id']]
    assert archived['archived'] and playable(admin, archived, 'admin/') == original
    assert credits(site) == before
    check(True, 'an unsaved personal test also moves to Archived without a new render')


def test_delivery(site, base, guest, user, admin, twin):
    start, event = messages['record'](site, user)
    event('progress', 7.2, 7.2)
    job = user.json(api, start)['job']
    message = dict(owner=2, action='message', id=job['id'])
    for _ in range(5):
        if messages['poll'](site, user, message)['state'] == 'waiting':
            break
    else:
        raise AssertionError('The simulated personal clip never reached the song boundary')
    assert not library(user, 2)
    assert user.get('api/runway-media.php?id='+job['id'])[0] == 404
    event('complete', 14, 14)
    ready = user.json(api, message)['job']
    assert ready['state'] == 'ready'
    check(True, 'completed media is withheld until the account has a verified song completion')

    # Older releases never wrote firstPlayed. The original browser session is gone.
    cache = site/'storage/runway/index.json'
    data = json.loads(cache.read_text())
    record = data['jobs'][job['id']]
    record.pop('firstPlayed', None)
    record['created'] -= 172800
    cache.write_text(json.dumps(data))
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute('UPDATE listening_playbacks SET last_at_ms=last_at_ms-172800000 WHERE play_id=?', (start['play'],))
    before = credits(site)
    other = Client(base)
    other.login('listener')
    admin.json(studio, {**settings, 'mode': 'off', 'voice': 'Lara'})
    stamp = cache.stat().st_mtime_ns
    private, = library(other, 2)
    assert private['id'] == ready['id'] and private['title'] == 'Daily Delusions'
    assert private['line'] == ready['line'] and private['line'].startswith('Dave, ')
    assert library(user, 2) == [private]
    media = playable(other, private)
    assert set(media) == {'video', 'audio'}
    assert other.get(private['poster'])[0] == 200
    assert cache.stat().st_mtime_ns == stamp
    assert credits(site) == before
    check(True, 'older videos survive cleanup, a fresh login, changed voice and disabled generation')

    body = dict(action='delete', id=private['id'], owner=2, confirmed=True)
    for client, uid in ((guest, 0), (admin, 1), (twin, 3)):
        client.json(api, dict(owner=2, action='library'), 409)
        assert private['id'] not in json.dumps(library(client, uid))
        hidden(client, private)
        hidden(client, ready)
        client.json(api, {**body, 'owner': uid}, 404 if uid else 401)
    twin.json(api, body, 409)
    no_token = Client(base)
    no_token.login('listener')
    no_token.csrf = ''
    no_token.json(api, body, 403)
    user.json(api, dict(owner=2, action='delete', id=private['id']), 422)
    for value in (False, 'true', 1):
        user.json(api, {**body, 'confirmed': value}, 422)
    for bad in ('', [], '../', 'a'*32):
        user.json(api, {**body, 'id': bad}, 404)
    assert library(other, 2) == [private]
    check(True, 'even an identical display name cannot grant access or deletion rights, and CSRF and confirmation are required')

    admin.json(studio, settings)
    cli(site, "sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    assert not library(other, 2)
    hidden(other, private)
    cli(site, "sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>true]);")
    assert 'story' in private
    assert library(other, 2) == [{k:v for k,v in private.items() if k!='story'}]
    check(True, 'withdrawal blocks private media and restoring personalization cannot revive old story choices')

    assert not delete(other, 2, private)
    assert not library(user, 2)
    user.json(api, body, 404)
    assert user.json(api, message)['job'] == {'state': 'still'}
    for client in (user, other, guest, twin):
        hidden(client, private)
        hidden(client, ready)
    archived, = [entry for entry in admin.json(catalog)['studio']['catalog']
                 if entry.get('listenerArchive') and entry['id'] == private['id']]
    assert archived['archived'] and playable(admin, archived, 'admin/') == media
    assert user.get('admin/'+archived['video'])[0] == 403
    assert guest.get('admin/'+archived['video'])[0] == 401
    assert private['id'] not in json.dumps(library(admin, 1))
    for action in ('restore', 'delete', 'rename'):
        admin.json(catalog, dict(action=action, id=archived['id'], title='Ignored', confirmed=True), 422)
    assert playable(admin, archived, 'admin/') == media
    assert credits(site) == before
    check(True, 'Delete revokes listener URLs on every session and retains the exact video and voice in DDD without charges')


def test_reused_shot(site, user, admin, twin):
    # Reusing an existing silent shot must not share its private narration or its deletion state.
    admin.json(studio, {**settings, 'variants': 1})
    start, event = messages['record'](site, twin)
    event('progress', 7.2, 7.2)
    job = twin.json(api, start)['job']
    response = dict(owner=3, action='message', id=job['id'])
    for _ in range(3):
        if messages['poll'](site, twin, response)['state'] == 'waiting':
            break
    event('complete', 14, 14)
    ready = twin.json(api, response)['job']
    before = credits(site)
    fresh, = library(twin, 3)
    data = json.loads((site/'storage/runway/index.json').read_text())
    source = data['jobs'][fresh['id']]['reuse']
    assert source in data['listenerArchive'] and fresh['id'] != source
    assert not library(user, 2)
    hidden(user, fresh)
    assert playable(twin, fresh) == playable(twin, ready)
    assert not delete(twin, 3, fresh)
    hidden(twin, ready)
    hidden(twin, fresh)
    assert twin.json(api, response)['job'] == {'state': 'still'}
    archives = {item['id']: item for item in admin.json(catalog)['studio']['catalog'] if item['archived']}
    for key in (source, fresh['id']):
        assert set(playable(admin, archives[key], 'admin/')) == {'video', 'audio'}
    assert credits(site) == before
    check(True, 'archiving a reused shot leaves each account isolated and both archived copies playable')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        messages['seed'](site)
        with sqlite3.connect(site/'fixture.sqlite') as db:
            db.execute("""INSERT INTO users (id,email,display_name,password_hash,role,status,created_at,updated_at,last_login_at)
                       SELECT 3,'twin@example.invalid',display_name,password_hash,role,
                       status,created_at,updated_at,last_login_at FROM users WHERE id=2""")
        with server(site) as base:
            guest, user, admin, twin = [Client(base) for _ in range(4)]
            guest.json('api/auth.php')
            user.login('listener')
            admin.login('artist')
            twin.login('twin')
            admin.json(studio, settings)
            test_catalog(site, guest, user, admin)
            test_delivery(site, base, guest, user, admin, twin)
            test_reused_shot(site, user, admin, twin)
