"""Exercise the listener library with real sessions and disposable, offline media."""
import json
import runpy
import tempfile
from pathlib import Path

messages = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
hero = messages['r']
cli, server, Client, check, calls, api, studio, settings = [
    messages[key] for key in ('cli', 'server', 'Client', 'check', 'calls', 'api', 'admin_api', 'settings')]


def library(client, owner, played=None):
    body = dict(owner=owner, action='library')
    if played is not None:
        body.update(action='played', id=played)
    response = client.json(api, body)
    assert response['ok']
    for item in response['items']:
        assert set(item) == {'id', 'video', 'audio', 'line', 'format', 'seconds', 'loop', 'title', 'poster', 'personal'}
    return response['items']


def verify(site, base):
    guest, user, admin, other = [Client(base) for _ in range(4)]
    guest.json('api/auth.php')
    user.login('listener')
    other.login('listener')
    admin.login('artist')
    admin.json(studio, settings)
    cache = site/'storage/runway/index.json'
    sample = admin.json(studio, hero['sample'])['job']
    assert not library(guest, 0, sample['id'])
    sample = hero['finish'](site, admin, sample)
    assert not library(guest, 0)
    Client(base).json(api, dict(owner=0, action='played', id=sample['id']), 403)
    guest.json(api, dict(owner=1, action='played', id=sample['id']), 409)
    for bad in ('', [], '../', 'a'*32):
        assert not library(guest, 0, bad)
    check(True, 'unplayed and unfinished videos stay out of the library, with CSRF and account checks')

    before = calls(site)
    public, = library(guest, 0, sample['id'])
    assert not public['personal'] and public['title'] == 'Welcome' and public['line'] == sample['line']
    assert guest.get(public['poster'])[0] == guest.get(public['video'])[0] == 200
    stamp = cache.stat().st_mtime_ns
    assert library(user, 2, sample['id']) == library(admin, 1) == [public]
    assert stamp == cache.stat().st_mtime_ns and before == calls(site)
    check(True, 'public first play is shared across visitors and replay never rewrites the index')

    fixtures = runpy.run_path(str(Path(__file__).with_name('runway-catalog-ui.py')))
    test = fixtures['private_render'](site, admin)
    saved, = admin.json(fixtures['catalog'], dict(action='save', id=test['id']))['studio']['catalog']
    for item in (test, saved):
        assert library(admin, 1, item['id']) == library(guest, 0, item['id']) == [public]
    check(True, 'DDD tests and saved catalog videos remain private even if their IDs are submitted')

    start, event = messages['record'](site, user)
    event('progress', 7.2, 7.2)
    job = user.json(api, start)['job']
    message = dict(owner=2, action='message', id=job['id'])
    for _ in range(5):
        if messages['poll'](site, user, message)['state'] == 'waiting':
            break
    else:
        raise AssertionError('The simulated personal clip never reached the song boundary')
    assert library(user, 2, job['id']) == [public]
    event('complete', 14, 14)
    ready = user.json(api, message)['job']
    assert library(user, 2) == [public]
    assert library(other, 2, ready['id']) == library(admin, 1, ready['id']) == [public]
    assert library(user, 2) == [public]
    before = calls(site)
    prior = json.loads(cache.read_text())
    private, second = library(user, 2, ready['id'])
    assert second == public and private['title'] == 'Daily Delusions' and private['personal']
    assert private['line'] == ready['line'] and private['line'].startswith('Dave, ')
    assert library(user, 2) == [private, public]
    for client, owner in ((guest, 0), (admin, 1), (other, 2)):
        assert library(client, owner) == [public]
        assert client.get(private['video'])[0] == client.get(private['audio'])[0] == 404
    after = json.loads(cache.read_text())
    assert after['jobs'][ready['id']].pop('firstPlayed') > after['jobs'][sample['id']]['firstPlayed']
    assert before == calls(site) and prior == after
    check(True, 'only the original session sees a played personal clip after completion, without new credit activity')

    admin.json(studio, {**settings, 'mode': 'library'})
    assert library(user, 2) == [public] and user.get(private['audio'])[0] == 404
    for changes in ({'mode': 'off'}, {'voice': 'Lara'}):
        admin.json(studio, {**settings, **changes})
        assert not library(user, 2) and not library(guest, 0)
    admin.json(studio, settings)
    assert library(user, 2) == [private, public]
    cli(site, "sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    assert library(user, 2) == [public] and user.get(private['audio'])[0] == 404
    check(True, 'mode, voice and privacy changes apply to existing video entries')

    cli(site, "sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>true]);")
    old = json.loads(cache.read_text())
    old['jobs'][private['id']]['created'] -= 86401
    cache.write_text(json.dumps(old))
    assert library(user, 2) == [public] and user.get(private['video'])[0] == 404
    check(True, 'the original 24-hour limit applies to both private media and its thumbnail')

    image = site/public['poster']
    original = image.read_bytes()
    image.write_bytes(original+b'new banner')
    assert not library(guest, 0)
    image.write_bytes(original)
    assert library(guest, 0) == [public]
    admin.json(studio, dict(action='remove', id=sample['id']))
    assert not library(guest, 0, sample['id']) and guest.get(public['video'])[0] == 404
    check(True, 'replacing the reference image or removing a public clip drops its thumbnail')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        messages['seed'](site)
        with server(site) as base:
            verify(site, base)
