"""Admin can rehearse a real account message without a play, public clip or Runway charge.

Use the message suite's disposable database, intercepted chat and Runway requests,
and silent media. Only the confirmed render may submit either Runway task.
"""
import base64
import os
import runpy
import sqlite3
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
seed, cli, server, Client, launch, check, calls, briefs = [
    fixture[k] for k in ('seed', 'cli', 'server', 'Client', 'launch', 'check', 'calls', 'briefs')
]
api = fixture['admin_api']
draft = {'action': 'personal_draft', 'source': 'default', 'track': 'song-0'}
settings = {**fixture['settings'], 'mode': 'off', 'daily': 1}


def history(site):
    with sqlite3.connect(site/'fixture.sqlite') as db:
        return [db.execute('SELECT * FROM ' + table + ' ORDER BY 1').fetchall()
                for table in ('listening_events', 'listening_playbacks', 'user_listening_progress')]


def verify(site, base):
    admin = Client(base)
    admin.login('artist')
    listener = Client(base)
    listener.login('listener')
    guest = Client(base)
    guest.json(api, draft, 401)
    listener.json(api, draft, 403)
    no_token = Client(base)
    no_token.login('artist')
    no_token.csrf = ''
    no_token.json(api, draft, 403)
    cli(site, """sf_ai_save_provider('runway',['clear_key'=>true]);
        sf_ai_save_provider('openai',['clear_key'=>true]);""")
    empty = admin.json(api)['studio']['personal']
    assert not empty['hasHistory'] and 'song-0' in empty['tracks'] and 'hidden' not in empty['tracks']
    admin.json(api, {**draft, 'track': 'hidden'}, 422)
    admin.json(api, {**draft, 'source': 'not-published'}, 422)
    local = admin.json(api, draft)['job']
    assert local['state'] == 'draft' and local['writer'] == 'local' and local['line'].startswith('Artist, ')
    start = {'action': 'personal_start', 'id': local['id'], 'confirmed': True}
    admin.json(api, start, 422)
    admin.json(api, {'action': 'personal_remove', 'id': local['id']})
    assert not briefs(site) and not calls(site)
    check(True, 'admin role and CSRF, published choices and local drafting without keys or history')

    cli(site, """sf_ai_save_provider('runway',['enabled'=>true,'api_key'=>'key_'.str_repeat('a',128)]);
        sf_ai_save_provider('openai',['enabled'=>true,'api_key'=>'fake-llm','model'=>'gpt-4.1-mini']);
        sf_db()->exec("UPDATE users SET display_name='River Parker' WHERE id=1");
        sf_privacy_save_profile(1,['locale'=>'en-GB','timezone'=>'America/Phoenix',
            'listening_history_enabled'=>true,'personalization_enabled'=>true]);
        sf_listen_record(1,'private-session','song-1','pause',6,76);
        sf_listen_record(1,'private-session','song-0','complete',14,14);
        sf_listen_record(2,'another-session','song-2','complete',76,76);""")
    personal = admin.json(api, {**settings, 'budget': 25})['studio']['personal']
    assert personal['first'] == 'River' and personal['hasHistory'] and personal['defaultTrack'] == 'song-0'
    assert set(personal['tracks']) == {'song-0', 'song-1'}
    before = history(site)
    admin.json(api, {**draft, 'track': 'song-2'}, 422)
    old = admin.json(api, {**draft, 'user_id': 2, 'first': 'Mallory', 'line': 'override',
                           'prompt': 'override', 'voice': 'Maya', 'scene': 'bright'})['job']
    assert 'silver light' in old['prompt'] and old['line'] == 'River, what hit you most at the end of that?'
    assert old['voice'] == 'Clint' and old['scene'] == 'acoustic'
    start['id'] = old['id']
    admin.json(api, start, 422)  # Insufficient total budget.
    admin.json(api, settings)
    admin.json(api, {**start, 'confirmed': False}, 422)
    admin.json(api, {'action': 'personal_poll', 'id': old['id']}, 422)
    admin.json(api, {**settings, 'voice': 'Maya'})
    admin.json(api, start, 422)
    admin.json(api, settings)
    admin.json(api, {'action': 'poll', 'id': old['id']}, 422)
    admin.json(api, {'action': 'remove', 'id': old['id']}, 422)
    assert history(site) == before and not calls(site)
    cli(site, "sf_personalization_set_favorite(1,'track','song-0',true);")
    check(True, 'recent tracks belong to this account and drafting cannot reserve credits or change playback')
    return admin, listener, guest, start


def browser_test(site, base, browser, admin, listener, guest, old_start):
    before = history(site)
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(10000)
    errors = []
    page.on('pageerror', lambda e: errors.append(str(e)))
    # The AI settings page also discovers coding models. Keep those unrelated requests offline.
    page.route('**/admin/api/ai-providers.php?coding_catalog=*',
               lambda route: route.fulfill(json={'ok': True, 'models': []}))
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf}, data={
        'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=ai')
    page.locator('[data-ai-tab="test"]').click()
    panel = page.locator('#runwayPersonal')
    expect(panel.locator('#runwayPersonalTrack')).to_have_value('song-0')
    panel.locator('#runwayPersonalDraft').click()
    prompt = panel.locator('#runwayPersonalPrompt')
    line = panel.locator('#runwayPersonalLine')
    expect(prompt).to_contain_text('amber light')
    expect(line).to_have_text('River, are you up for a spin of Daily Delusions?')
    data = admin.json(api)['studio']
    job = data['personal']['job']
    assert job['writer'] == 'openai' and job['state'] == 'draft' and job['scene'] == 'acoustic'
    assert job['signals'] and job['prompt'] == prompt.text_content() and job['line'] == line.text_content()
    assert not data['today'] and not data['reserved'] and data['settings']['mode'] == 'off'
    admin.json(api, old_start, 422)
    captured = briefs(site)
    assert len(captured) == 2
    brief = captured[-1]
    assert brief['song'] == 'Daily Delusions' and brief['other_recent_songs'] == 1
    assert brief['replay'] and brief['liked_song'] and brief['locale'] == 'en-GB' and brief['daypart'] != 'unspecified'
    assert not any(x in str(captured) for x in ('River', 'Parker', '@example', 'private-session', 'user_id', 'song-0'))
    for width in [1440, 320, 390]:
        page.set_viewport_size({'width': width, 'height': 844})
        assert panel.evaluate('e=>e.scrollWidth<=e.clientWidth+1 && e.getBoundingClientRect().right<=innerWidth+1'), width
        if os.getenv('SF_RUNWAY_CAPTURE'):
            # Fit the entire card between the fixed admin header and composer for the screenshot.
            page.set_viewport_size({'width': width, 'height': int(panel.bounding_box()['height']) + 720})
            panel.evaluate("e=>e.scrollIntoView({block:'center',behavior:'instant'})")
            panel.screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+f'-personal-draft-{width}.png')
            page.set_viewport_size({'width': width, 'height': 844})
    generate = panel.locator('#runwayPersonalStart')
    confirm = page.locator('.sf-admin-confirm')
    panel.locator('#runwayPersonalTrack').select_option('song-1')
    expect(generate).to_be_disabled()
    panel.locator('#runwayPersonalTrack').select_option('song-0')
    expect(generate).to_be_enabled()
    generate.click()
    expect(confirm).to_contain_text('26')
    confirm.get_by_text('Cancel', exact=True).click()
    expect(confirm).not_to_be_visible()
    assert not calls(site)
    check(True, 'exact named draft reflects a new favorite, replay, time and locale, with no Runway call on cancel')

    for failure, expected in [('unauthorized','401'),('empty','credits')]:
        (site/'response').write_text(failure)
        generate.click()
        confirm.locator('[data-accept]').click()
        expect(panel.locator('#runwayPersonalStatus')).to_contain_text(expected)
        blocked = admin.json(api)['studio']
        assert not blocked['today'] and not blocked['reserved'] and blocked['personal']['job']==job
        assert all(p=='organization' and not b for p,b in calls(site))
    (site/'response').unlink()
    check(True, 'failed key and balance checks preserve the reviewed draft and budget')

    generate.click()
    confirm.locator('[data-accept]').click()
    expect(panel.locator('#runwayPersonalStatus progress')).to_be_visible()
    page.locator('[data-ai-tab="runway"]').click()
    expect(page.locator('#runwayToday')).to_have_text('1')
    expect(page.locator('#runwayReserved')).to_have_text('26')
    page.reload()
    page.locator('[data-ai-tab="test"]').click()
    expect(prompt).to_have_text(job['prompt'])
    expect(line).to_have_text(job['line'])
    video = panel.locator('#runwayFresh video')
    expect(video).to_be_attached(timeout=25000)
    assert video.evaluate('v=>v.muted && v.playsInline')
    panel.locator('#runwayFresh').get_by_text('Play with voice').click()
    expect(panel).to_contain_text('Mute voice')
    data = admin.json(api)['studio']
    ready = data['personal']['job']
    assert ready['state'] == 'ready' and ready['id'] == job['id']
    assert not data['jobs'] and not data['visualCount'] and data['reserved'] == 26 and data['today'] == 1
    assert len(briefs(site)) == 2 and history(site) == before
    paid = [(path, body) for path, body in calls(site) if body]
    assert [path for path, _ in paid] == ['image_to_video', 'text_to_speech']
    assert paid[0][1]['promptText'] == job['prompt'] and paid[0][1]['duration'] == 5
    assert base64.b64decode(paid[0][1]['promptImage'].split(',')[1]) == (site/'assets/images/streaming-sunset.webp').read_bytes()
    assert paid[1][1]['promptText'] == job['line'] and paid[1][1]['voice']['presetId'] == job['voice']
    check(True, 'confirmed draft resumes after reload, sends the exact reviewed shot and voice once, and plays privately')

    count = len(calls(site))
    start = {**old_start, 'id': job['id']}
    assert admin.json(api, start)['job'] == ready and len(calls(site)) == count
    admin.json(api, {**settings, 'mode': 'auto'})
    for action in ['message', 'poll', 'match']:
        assert admin.json(fixture['api'], {'action': action, 'owner': 1, 'id': job['id'],
                          'source': 'default', 'track': 'song-0'})['job'] == {'state': 'still'}
    urls = [ready[k].removeprefix('../') for k in ('video', 'audio')]
    for url in urls:
        code, headers, _ = admin.get(url)
        assert code == 200 and 'no-store' in headers['Cache-Control']
        assert listener.get(url)[0] == 404 and guest.get(url)[0] == 404
    cli(site, """sf_db()->exec("UPDATE users SET role='admin' WHERE id=2");""")
    assert not listener.json(api)['studio']['personal']['job']
    for action in ['personal_start', 'personal_poll', 'personal_remove']:
        listener.json(api, {**start, 'action': action}, 422)
    assert all(listener.get(url)[0] == 404 for url in urls)
    check(True, 'repeat confirmation cannot rebill, and other admins and public routes cannot access the test')

    panel.locator('#runwayPersonalRemove').click()
    confirm.locator('[data-accept]').click()
    expect(video).to_have_count(0)
    assert not admin.json(api)['studio']['personal']['job'] and all(admin.get(url)[0] == 404 for url in urls)
    assert not errors, errors
    page.close()
    second = admin.json(api, draft)['job']
    admin.json(api, {**start, 'id': second['id']}, 422)  # Daily limit still applies after removal.
    admin.json(api, {**settings, 'daily': 2})
    cli(site, """sf_db()->exec("UPDATE users SET display_name='Jordan Parker' WHERE id=1");""")
    assert not admin.json(api)['studio']['personal']['job']
    admin.json(api, {**start, 'id': second['id']}, 422)
    renamed = admin.json(api, draft)['job']
    assert renamed['line'].startswith('Jordan, ') and history(site) == before
    check(True, 'removal revokes media access, daily limits survive removal and a name change requires a new script')

    cli(site, "sf_personalization_clear_history(1);")
    cleared = admin.json(api)['studio']['personal']
    assert not cleared['job'] and not cleared['hasHistory']
    admin.json(api, {**start, 'id': renamed['id']}, 422)
    fresh = admin.json(api, draft)['job']
    cli(site, "sf_privacy_save_profile(1,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    personal = admin.json(api)['studio']['personal']
    assert personal['reason'] and not personal['job']
    admin.json(api, {**start, 'id': fresh['id']}, 422)
    admin.json(api, draft, 422)
    assert len(calls(site)) == count
    check(True, 'clearing history invalidates old drafts and opting out blocks both drafting and rendering')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        seed(site)
        with server(site) as base:
            clients = verify(site, base)
            with sync_playwright() as pw:
                browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
                try:
                    browser_test(site, base, browser, *clients)
                finally:
                    browser.close()
