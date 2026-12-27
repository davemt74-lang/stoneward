"""Account-bound bookmarks using real sessions and local, silent video fixtures."""
import json
import runpy
import tempfile
from pathlib import Path

lib = runpy.run_path(str(Path(__file__).with_name('runway-library.py')))
m = lib['messages']
Client, api, catalog, check = [lib[k] for k in ('Client', 'api', 'catalog', 'check')]


def verify(site, base):
    guest, user, admin, other, invalid = (Client(base) for _ in range(5))
    guest.json('api/auth.php')
    admin.login('artist')
    admin.json(lib['studio'], lib['settings'])
    for session in (user, other, invalid):
        session.login('listener')
    invalid.csrf = ''
    index = site/'storage/runway/index.json'

    def state():
        return json.loads(index.read_text())

    start, event = m['record'](site, user)
    event('progress', 7.2, 7.2)
    identifier = user.json(api, start)['job']['id']
    save = dict(action='save_video', owner=2, id=identifier, saved=True)
    msg = dict(action='message', owner=2, id=identifier)
    for _ in range(5):
        if m['poll'](site, user, msg)['state'] == 'waiting':
            break
    user.json(api, save, 404)
    event('complete', 14, 14)
    assert user.json(api, msg)['job']['state'] == 'ready'
    video, = lib['library'](user, 2)
    before = lib['credits'](site)
    original = state()
    media = lib['playable'](user, video)
    guest.json(api, {**save, 'owner':0}, 401)
    invalid.json(api, save, 403)
    admin.json(api, save, 409)
    admin.json(api, {**save, 'owner':1}, 404)
    for value in (None, 'true', 1, [], {}):
        user.json(api, {**save, 'saved':value}, 422)
    for value in (None, '../', [], 'f'*32):
        user.json(api, {**save, 'id':value}, 404)
    assert state() == original
    check(True, 'bookmarks require a completed clip, matching account, valid CSRF and a boolean choice')

    saved = {**video, 'saved':True}
    for session in (user, other):
        assert session.json(api, save)['items'] == [saved]
    assert other.json(api, dict(action='library', owner=2))['items'] == [saved]
    assert all(k=='savedVideos' or original.get(k)==v for k,v in state().items())
    assert lib['playable'](other, saved)==media
    assert user.json(api, dict(action='played', id=identifier, owner=2))['items'][0]['saved'] is True
    for session in (user, other):
        assert 'saved' not in session.json(api, {**save,'saved':False})['items'][0]
    assert not state().get('savedVideos')
    assert user.json(api, save)['items'][0]['saved'] is True
    assert lib['credits'](site)==before
    check(True, 'saves and removals persist across sessions, are idempotent and never spend credits or duplicate media')

    lib['cli'](site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    user.json(api, {**save, 'saved':False}, 404)
    assert not lib['library'](other, 2)
    lib['hidden'](other, video)
    lib['cli'](site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>true]);")
    assert not lib['delete'](user, 2, saved)
    assert not state().get('savedVideos')
    other.json(api, save, 404)
    lib['hidden'](other, video)
    check(True, 'a bookmark cannot bypass a privacy change and deleting a clip clears the bookmark')

    draft = lib['fixtures']['private_render'](site, admin)
    bookmark = dict(action='save_video', owner=1, id=draft['id'], saved=True)
    before = lib['credits'](site)
    assert admin.json(api, bookmark)['items'][0]['saved'] is True
    admin.json(catalog, dict(action='save', id=draft['id']))
    copy, = admin.json(api, dict(action='library',owner=1))['items']
    assert copy['saved'] is True and copy['id']!=draft['id']
    assert draft['id'] not in state()['savedVideos']
    admin.json(api, bookmark, 404)
    assert not lib['delete'](admin, 1, copy)
    admin.json(catalog, dict(action='restore',id=copy['id']))
    restored, = lib['library'](admin, 1)
    assert restored['id']==copy['id'] and 'saved' not in restored
    admin.json(api, {**bookmark,'id':copy['id']})
    admin.json(catalog, dict(action='delete', id=copy['id'], confirmed=True))
    assert not state().get('savedVideos') and not lib['library'](admin, 1)
    assert lib['credits'](site)==before
    check(True, 'catalog supersession carries one bookmark, listener removal clears it and permanent deletion cleans up')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as folder:
        site=Path(folder)
        m['seed'](site)
        with lib['server'](site) as base:
            verify(site,base)
        assert 'PHP Warning' not in (site/'php.log').read_text()
