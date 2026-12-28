"""Use local HTTP routes, a disposable database, silent media and intercepted providers."""
import json
import runpy
import tempfile
from pathlib import Path

script = runpy.run_path(str(Path(__file__).with_name('runway-script.py')))
accounting = runpy.run_path(str(Path(__file__).with_name('runway-accounting.py')))
messages = accounting['messages']
hero = script['hero']
cli, server, Client, check, calls = [hero[k] for k in ('cli', 'server', 'Client', 'check', 'calls')]
studio, stage, debug = hero['admin_api'], hero['stage_api'], accounting['debug']
formats = {
    'short': dict(seconds=5, loop=False, minWords=10, maxWords=13, cost=27, voiceCost=2),
    'long': dict(seconds=10, loop=False, minWords=18, maxWords=22, cost=53, voiceCost=3),
    'loop': dict(seconds=5, loop=True, minWords=18, maxWords=22, cost=28, voiceCost=3),
}
first = 'María-Alejandrina'
short = 'in Daily Delusions, what stayed with you after the last line?'
long = ('which detail in Daily Delusions caught your attention this time around? '
        'I wonder what you might discover on another careful listen.')
lower = 'what stands out after Daily Delusions ends? Try the first line again and see what has changed.'
assert len(first + ', ' + long) == 150 and len(long.split()) == 21
assert len(lower.split()) == 17
draft = dict(action='personal_draft', source='default', track='song-0')


def prepare(site, rejected=False):
    script['seed'](site, intercept_request=accounting['keys']['intercept'] if rejected else None)
    catalog = site/'data/catalog.json'
    songs = json.loads(catalog.read_text())
    songs[0]['duration'] = 14
    catalog.write_text(json.dumps(songs))
    cli(site, f"""sf_db()->exec("UPDATE users SET display_name='{first} Parker' WHERE id IN (1,2)");""")


def settings(key, enabled=True):
    return dict(action='listener_settings', format=key, enabled=enabled, confirmed=True, sponsoredOnly=False)


def report(admin, key, mode='auto'):
    state = admin.json(debug)['report']
    listener, limits = state['listener'], state['settings']
    assert listener['enabled'] is (mode == 'auto')
    assert limits['format'] == key and limits['mode'] == mode
    assert limits['personalCost'] == formats[key]['cost'] and limits['voiceCost'] == formats[key]['voiceCost']
    assert {f['id']: {k: f[k] for k in formats[key]} for f in listener['formats'] if f['id'] in formats} == formats
    assert {f['id'] for f in listener['formats']} == set(formats) | {'fifteen','twenty','thirty','dynamic'}
    return limits


def writer(site, key):
    text = short if key == 'short' else long
    # Neither a 151-character take nor 23 words including the prefix may pass.
    lines = [long + '!', ' '.join(['word'] * 22), text]
    if key != 'short':
        lines.extend([lower.replace(' again', ''), lower])
    script['answer'](site, openai={'motion': script['motion'], 'lines': lines})
    return first + ', ' + text


def verify_brief(site, key):
    brief = script['calls'](site)[-1][1]
    assert first not in json.dumps(brief, ensure_ascii=False)
    assert brief['format'] == key and brief['shot_seconds'] == formats[key]['seconds']
    assert brief['max_characters'] == (100 if key == 'short' else 150) - len(first + ', ')
    assert brief['min_words'] == formats[key]['minWords'] - 1
    assert brief['max_words'] == formats[key]['maxWords'] - 1
    target = f"{brief['min_words']} to {brief['max_words']} words"
    assert target in (site/'writing-instructions').read_text()


def poll_admin(site, admin, job):
    cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_update(static function(&$s){foreach($s['tests'] as &$j)$j['next']=0;});""")
    return admin.json(studio, dict(action='personal_poll', id=job['id']))['job']


def verify(site, base):
    admin, listener, missing = Client(base), Client(base), Client(base)
    admin.login('artist')
    listener.login('listener')
    missing.login('artist')
    missing.csrf = ''
    body = settings('long')
    listener.json(studio, body, 403)
    missing.json(studio, body, 403)
    for invalid in ({'format':'invalid'}, {'confirmed':False}, {'enabled':'false'}):
        admin.json(studio, {**body, **invalid}, 422)
    admin.json(studio, {**draft, 'format':'invalid'}, 422)
    report(admin, 'short', 'off')
    admin.json(studio, {**messages['settings'], 'mode':'library', 'variants':4})
    admin.json(studio, settings('long', False))
    report(admin, 'long', 'library')
    admin.json(studio, settings('short'))
    admin.json(studio, settings('loop', False))
    report(admin, 'loop', 'off')
    assert not calls(site) and not (site/'script-calls').exists()
    check(True, 'Admin confirmation, type checks and CSRF protect all three formats and preserve library-only mode')

    reserved = 0
    for key, spec in formats.items():
        default = 'short' if key != 'short' else 'long'
        admin.json(studio, settings(default, False))
        line = writer(site, key)
        before = len(calls(site))
        job = admin.json(studio, {**draft, 'format':key})['job']
        takes = [line] if key == 'short' else [line, first + ', ' + lower]
        assert job['format'] == key and job['line'] == line and job['takes'] == takes, job
        assert all(job[k] == spec[k] for k in ('seconds','loop','cost'))
        verify_brief(site, key)
        assert report(admin, default, 'off')['reserved'] == reserved and len(calls(site)) == before
        request = dict(action='personal_start', id=job['id'], confirmed=True)
        ready = admin.json(studio, request)['job']
        for _ in range(3):
            ready = poll_admin(site, admin, ready)
        assert ready['state'] == 'ready' and ready['line'] == line, ready
        assert admin.json(studio, request)['job'] == ready
        video, voice = [b for _, b in calls(site)[before:] if b]
        assert video['duration'] == spec['seconds'] and video['promptText'] == job['prompt']
        assert voice['promptText'] == line
        reserved += spec['cost']
        assert report(admin, default, 'off')['reserved'] == reserved
        admin.json(studio, dict(action='personal_remove', id=job['id']))
    check(True, 'private drafts admit 18 and 22 spoken words on long formats, reject 17 and 23 and keep the reviewed duration')

    # Two matching five-second visuals may be shared. Neither can replace a ten-second render.
    admin.json(studio, {**messages['settings'], 'variants':2})
    for key, reuse in [('short', False), ('loop', False), ('long', False), ('loop', True)]:
        spec = formats[key]
        admin.json(studio, settings(key))
        assert report(admin, key)['reserved'] == reserved
        line = writer(site, key)
        # Loop used the lead take on the preceding listen. Prefer an unheard line.
        if key == 'long':
            line = first + ', ' + lower
        before = len(calls(site))
        start, event = messages['record'](site, listener)
        event('progress', 7.2, 7.2)
        # A listener cannot override the format by editing the request.
        job = listener.json(stage, {**start, 'format':'long' if key == 'short' else 'short'})['job']
        verify_brief(site, key)
        request = dict(action='message', owner=start['owner'], id=job['id'])
        for _ in range(5):
            job = messages['poll'](site, listener, request)
            if job['state'] == 'waiting':
                break
        assert job['state'] == 'waiting' and 'line' not in job and 'audio' not in job
        event('complete', 14, 14)
        ready = listener.json(stage, request)['job']
        assert ready['state'] == 'ready' and ready['line'] == line
        assert ready['format'] == key and ready['seconds'] == spec['seconds'] and ready['loop'] is spec['loop']
        paid = [(path,b) for path, b in calls(site)[before:] if b]
        assert [path for path, _ in paid] == (['text_to_speech'] if reuse else ['image_to_video', 'text_to_speech'])
        if not reuse:
            assert paid[0][1]['duration'] == spec['seconds']
        assert paid[-1][1]['promptText'] == line
        reserved += spec['voiceCost'] if reuse else spec['cost']
        assert report(admin, key)['reserved'] == reserved
    check(True, 'listener delivery uses each saved format and its exact cost after a verified song completion')


def verify_rejections(site, base):
    admin = Client(base)
    admin.login('artist')
    for failed_stage in ('image_to_video', 'text_to_speech'):
        accounting['responses'](site, failure=failed_stage)
        writer(site, 'long')
        job = admin.json(studio, {**draft, 'format':'long'})['job']
        job = admin.json(studio, dict(action='personal_start', id=job['id'], confirmed=True))['job']
        for _ in range(2):
            job = poll_admin(site, admin, job)
        assert job['state'] == 'failed'
        totals = (0, 0, 53) if failed_stage == 'image_to_video' else (50, 1, 56)
        accounting['totals'](admin, *totals)
        admin.json(studio, dict(action='personal_remove', id=job['id']))
    check(True, 'a rejected 10-second video releases 53 credits while rejected narration releases only three')


if __name__ == '__main__':
    for test in (verify, verify_rejections):
        with tempfile.TemporaryDirectory() as folder:
            site = Path(folder)
            prepare(site, rejected=test is verify_rejections)
            with server(site) as base:
                test(site, base)
