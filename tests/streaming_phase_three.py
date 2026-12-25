"""Streaming, privacy, and opt-in countdowns using isolated accounts and silent fixtures."""
import datetime
import json
import os
import sqlite3
import tempfile
import time
from pathlib import Path


def login(p, base, name):
    csrf = p.request.get(base+'/api/auth.php').json()['csrf']
    assert p.request.post(base+'/api/auth.php', data={
        'action': 'login', 'email': name+'@example.invalid', 'password': 'fixture-only-password'
    }, headers={'X-CSRF-Token': csrf}).ok


def verify_phase_three(pw, seed, server, launch, Client, cli, engine='chromium'):
    with tempfile.TemporaryDirectory(prefix='stone-streaming-') as tmp:
        site = Path(tmp)
        seed(site)
        with server(site) as base:
            admin, user, guest = [Client(base) for _ in range(3)]
            admin.login('artist')
            user.login('listener')
            assert guest.get('api/streaming-library.php')[0] == 401
            assert user.get('admin/api/streaming.php')[0] == 403
            assert user.json('api/streaming-library.php')['historyEnabled']
            browser = launch(pw, engine)
            errors = []

            def new_page(w=1366, h=920):
                p = browser.new_page(service_workers='block', viewport={'width': w, 'height': h})
                p.set_default_timeout(15000)
                p.on('pageerror', lambda error: errors.append(str(error)))
                p.on('dialog', lambda dialog: dialog.accept())
                return p
            try:
                editor = new_page()
                login(editor, base, 'artist')
                release = announce(site, base, editor, admin)
                verify_public(site, base, new_page, release, admin, guest, user)
                verify_sync(site, base, new_page, user, admin, guest, cli)
                assert not errors, errors
                print('PASS Streaming Phase 3 integration in '+engine)
            except Exception:
                print(errors, [line[:320] for line in (site/'php.log').read_text().splitlines()
                               if 'Error' in line or 'Fatal' in line or 'Warning' in line][-8:])
                if os.environ.get('STREAMING_SCREENS'):
                    for n, context in enumerate(browser.contexts):
                        if context.pages:
                            context.pages[-1].screenshot(path=os.environ['STREAMING_SCREENS']+'/debug'+str(n)+'.png')
                raise
            finally:
                browser.close()


def announce(site, base, p, admin):
    p.goto(base+'/admin/?view=releases')
    p.click('.stream-spotlight summary')
    p.select_option('.stream-spotlight [name=track]', 'song-1')
    p.select_option('.stream-spotlight [name=album]', 'release-1')
    p.click('.stream-spotlight button')
    p.wait_for_selector('text=Featured music saved.')
    p.click('#newRelease')
    p.fill('#releaseTitle', 'December Lights')
    p.select_option('#releaseType', 'EP')
    p.select_option('#releaseState', 'scheduled')
    date = datetime.date.today() + datetime.timedelta(days=10)
    p.fill('#releaseDate', date.isoformat())
    p.check('#streamAnnounce')
    p.fill('#streamTime', '16:45')
    p.fill('#streamNote', 'Three songs from the desert.')
    for pic in ['cover', 'profile']:
        selector = '[data-picture='+pic+']'
        p.set_input_files(selector+' input', site/'assets/images/streaming-sunset.webp')
        p.wait_for_selector(selector+' img[src]')
    p.click('#streamAddPreview')
    p.fill('[data-preview-title]', 'Highway at Dusk')
    p.set_input_files('.stream-song input[type=file]', site/'assets/audio/variable.mp3')
    p.wait_for_function("document.querySelector('[data-preview-id]').value!==''")
    p.click('#streamAddPreview')
    p.locator('[data-preview-title]').last.fill('Desert Moon')

    def save():
        with p.expect_response(lambda r: 'api/releases.php' in r.url and r.request.method == 'POST') as resp:
            p.click('#releaseForm button[type=submit]')
        return resp.value
    response = save()
    assert response.status == 422 and 'rights' in response.text(), response.text()
    p.check('#streamRights')
    response = save()
    assert response.ok, response.text()
    rel = response.json()['release']
    p.wait_for_selector('text=Open countdown')
    expected = datetime.datetime.combine(date, datetime.time(23, 45), tzinfo=datetime.timezone.utc)
    assert rel['stream_page']['instant'] == int(expected.timestamp())
    assert rel['stream_page']['profile'] and rel['stream_page']['cover']
    assert rel['stream_page']['songs'][0]['clip'] and not rel['stream_page']['songs'][1].get('clip')
    assert 'stream_page' not in (site/'assets/js/releases.js').read_text()
    assert 'December Lights' not in (site/'assets/js/releases.js').read_text()
    admin.json('admin/api/streaming.php', {'track':'hidden','album':''}, 422)
    print('PASS Artist curation, artwork, Phoenix time and explicit clip rights')
    return rel


def verify_public(site, base, new_page, release, admin, guest, user):
    p = new_page()
    p.goto(base)
    assert p.inner_text('#hero h1') == 'Earth Girl'
    assert p.inner_text('.featured-album strong') == 'The In Between'
    p.click('.premieres button')
    url = p.url
    assert '?view=release&id=' in url
    p.reload()
    assert p.locator('meta[property="og:title"]').get_attribute('content') == 'December Lights · Stonefellow'
    assert p.inner_text('h1') == 'December Lights'
    assert p.locator('.teaser').count() == 2 and p.locator('[data-teaser]').count() == 1
    assert p.locator('.premiere img').count() == 2
    projection = p.inner_text('#library')
    assert all(key not in json.dumps(json.loads(projection)['upcoming']) for key in ('asset_id', 'sha256', 'stored_path', 'variable.mp3"'))
    info = json.loads(projection)['upcoming'][0]
    path = info['songs'][0]['audio']
    assert 'clip=' in path
    code, headers, body = guest.get(path)
    assert code == 200 and 'no-store' in headers['Cache-Control'], (code, body[:130])
    assert 0 < len(body) < (site/'assets/audio/variable.mp3').stat().st_size
    assert user.get(path+'&listen=full')[2] == body
    assert guest.get(path, {'Range':'bytes='+str(len(body))+'-'})[0] == 416
    assert guest.get(path, {'Range':'bytes=0-1'})[2] == body[:2]
    assert guest.get(path+'x')[0] == 404
    p.evaluate("window.a=document.querySelector('audio')")
    clock = p.inner_text('.countdown')
    p.wait_for_function("s=>document.querySelector('.countdown').innerText!==s", arg=clock)
    for w in [1366, 390, 320]:
        p.set_viewport_size({'width': w, 'height': 844})
        assert p.evaluate('document.documentElement.scrollWidth<=window.innerWidth'), w
        if os.environ.get('STREAMING_SCREENS'):
            p.screenshot(path=os.environ['STREAMING_SCREENS']+'/release'+str(w)+'.png', full_page=True)
    p.click('[data-teaser]')
    p.wait_for_function('!a.paused&&a.currentTime>0&&a.duration<=60.1')
    assert p.locator('audio').count() == 1
    p.evaluate('a.currentTime=a.duration-.25')
    p.wait_for_function('a.ended')
    assert not p.locator('#sheet').is_visible()
    guest.json('api/newsletter.php', {'release_id':release['id'],'email':'blocked@example.invalid'}, 422)
    p.fill('#release-signup [name=email]', 'fan@example.invalid')
    p.check('#release-signup [name=consent]')
    p.click('#release-signup button')
    p.wait_for_selector('text=on the Stonefellow list')
    with sqlite3.connect(site/'fixture.sqlite') as db:
        assert db.execute("SELECT marketing_opt_in FROM fan_contacts WHERE email='fan@example.invalid'").fetchone() == (1,)
        assert db.execute("SELECT COUNT(*) FROM fan_crm_events WHERE event_type='release_newsletter_interest'").fetchone() == (1,)
        assert not db.execute("SELECT COUNT(*) FROM listening_events").fetchone()[0]
        message = db.execute("SELECT body_text FROM transactional_email_outbox WHERE kind='newsletter_welcome' AND status='logged'").fetchone()[0]
    guest.json('api/newsletter.php', {'release_id':release['id'],'email':'fan@example.invalid','consent':True})
    p.goto(base+'/?view=community&unsubscribe='+message.split('unsubscribe=')[-1].strip())
    p.click('[data-action=unsubscribe]')
    p.wait_for_selector('text=You have been unsubscribed')
    with sqlite3.connect(site/'fixture.sqlite') as db:
        assert db.execute("SELECT marketing_opt_in FROM fan_contacts WHERE email='fan@example.invalid'").fetchone() == (0,)
        assert db.execute("SELECT COUNT(*) FROM transactional_email_outbox WHERE kind='newsletter_welcome'").fetchone() == (1,)
    admin.json('admin/api/releases.php', {'action':'lifecycle','state':'hidden','id':release['id'],'confirmed':True})
    assert guest.get(path)[0] == 404 and b'December Lights' not in guest.get('')[2]
    admin.json('admin/api/releases.php', {'release':dict(release,state='published',public_visible=True,track_ids=['song-1'])})
    assert guest.get(path)[0] == 404
    p.goto(url)
    assert p.inner_text('h1') == 'December Lights' and p.locator('.song').count() == 1
    assert not p.locator('.countdown').count() and 'stream_page' not in (site/'assets/js/releases.js').read_text()
    assert b'stream_page' not in guest.get('api/site-data.php')[2]
    print('PASS Desktop and mobile countdown, capped range requests, CRM, withdrawal and publication')


def verify_sync(site, base, new_page, user, admin, guest, cli):
    path = 'api/streaming-library.php'
    a = new_page()
    login(a, base, 'listener')
    failures = []

    def watch(r):
        if 'api/listening.php' in r.url and not r.ok:
            failures.append((r.status, r.url))
    a.on('response', watch)
    a.goto(base+'/?view=release&id=release-0')
    a.click('.detail [data-action=like-album]')
    a.wait_for_selector('.detail [data-action=like-album][aria-pressed=true]')
    assert user.json(path)['albums'] == ['release-0']
    a.goto(base+'/?view=track&id=song-0')
    assert a.inner_text('h1') == 'Daily Delusions'
    a.evaluate("window.audio=document.querySelector('audio')")
    a.click('.detail [data-action=like]')
    a.wait_for_selector('.detail [data-action=like][aria-pressed=true]')
    assert user.json(path)['likes'] == ['song-0']
    a.click('.detail [data-action=add]')
    a.fill('#playlist [name=title]', 'Night drive')
    a.click('#playlist [type=submit]')
    a.wait_for_selector('#rail .list-tile')
    private = user.json(path)['lists'][0]
    assert private['visibility'] == 'private' and private['ids'] == ['song-0']
    public = path+'?public_id='+private['id'].split('-')[1]
    assert guest.get(public)[0] == 404
    user.json(path, {'action':'favorite','id':'song-1','owner':1,'favorite':True}, 409)
    admin.json(path, {'action':'delete','owner':1,'id':private['id'],'revision':private['revision']}, 409)
    user.json(path, {'action':'visibility','owner':2,'id':private['id'],'visibility':'public',
                     'revision':private['revision']}, 422)
    a.click('.detail [data-action=all]')
    a.wait_for_function('!audio.paused && audio.currentTime>1.2')
    a.evaluate('audio.currentTime=22')
    a.wait_for_function('audio.currentTime>23.5&&!audio.seeking')
    a.click('#play')
    a.wait_for_function('audio.paused')
    deadline = time.monotonic()+10
    while True:
        book = user.json(path)
        if book['resume'] or time.monotonic()>=deadline:
            break
        a.wait_for_timeout(100)
    assert not failures, failures
    assert book['history'] and book['resume'] and 22 <= book['resume'][0]['position'] <= 28, book
    assert admin.json(path)['history'] == []
    assert user.json('api/listening-history.php')['history']['rows'][0]['track_id'] == 'song-0'
    print('PASS Account isolation, existing listening history, likes and private playlists')

    b = new_page(390, 844)
    login(b, base, 'listener')
    b.goto(base)
    b.wait_for_selector('#content [data-action=resume]')
    assert 'Recently played' in b.inner_text('#content')
    assert b.locator('#content [data-id=song-0][data-action=like]').first.get_attribute('aria-pressed') == 'true'
    assert b.inner_text('#content .list-tile[data-go=list]').startswith('Night drive')
    b.click('#content [data-action=resume]')
    b.wait_for_function("!document.querySelector('audio').paused&&document.querySelector('audio').currentTime>=22")
    assert b.evaluate("document.querySelector('audio').currentTime<30")
    b.click('#play')
    b.click('#content [data-go=list]')
    b.click('[data-action=edit]')
    b.fill('#playlist [name=title]', 'Late drive')
    b.click('#playlist .pick label:nth-child(2)')
    b.click('#playlist [type=submit]')
    b.wait_for_selector('h1:text("Late drive")')
    changed = user.json(path)['lists'][0]
    assert len(changed['ids']) == 2 and changed['revision'] != private['revision']
    user.json(path, {'action':'delete','owner':2,'id':private['id'],'revision':private['revision']}, 409)
    b.click('[data-action=visibility]')
    b.wait_for_selector('button:text("Make private")')
    data = guest.json(public)['playlist']
    assert set(data) == {'id','title','visibility','ids'}
    b.evaluate("Object.defineProperty(navigator,'share',{value:async input=>window.shared=input.url})")
    b.click('.detail [data-action=share]')
    url = b.evaluate('window.shared')
    assert url.startswith(base+'/?view=music&playlist=user-')
    shared = new_page()
    shared.goto(url)
    shared.wait_for_selector('h1:text("Late drive")')
    assert shared.locator('.song').count() == 2 and not shared.locator('[data-action=edit]').count()
    b.click('[data-action=visibility]')
    b.wait_for_selector('button:text("Make public")')
    assert guest.get(public)[0] == 404
    shared.reload()
    shared.wait_for_selector('text=This collection is unavailable.')
    a.click('#rail [data-go=history]')
    a.wait_for_selector('.history-item')
    a.wait_for_selector('#rail .list-tile:has-text("Late drive")')
    print('PASS Second device resume, stale edit guard, public link and revocation')

    stats = admin.json('admin/api/analytics.php?days=30')['overall']['music']
    track = next(t for t in stats['tracks'] if t['id']=='song-0')
    album = next(t for t in stats['albums'] if t['id']=='release-0')
    assert track['starts'] == album['starts'] == 1 and track['resumes'] >= 1, (track,album)
    assert 0 < track['seconds_heard'] < 15 and track['seconds_heard'] == album['seconds_heard'], track
    a.click('button[data-action=clear-history]')
    a.wait_for_selector('text=No listening history yet.')
    assert not user.json(path)['resume']
    cli(site,"sf_privacy_save_profile(2,['listening_history_enabled'=>false]);")
    a.reload()
    a.wait_for_selector('text=Listening history is off')
    assert not user.json(path)['historyEnabled']
    b.click('[data-action=edit]')
    b.click('[data-action=delete]')
    b.click('[data-action=confirm]')
    b.wait_for_selector('text=Create your first playlist.')
    assert not user.json(path)['lists']
    print('PASS Song and album analytics count measured time only, history clearing, opt-out and deletion')
