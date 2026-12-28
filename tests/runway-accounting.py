"""Exercise the real request classifier against simulated HTTP, never a live Runway account."""
import hashlib
import json
import runpy
import tempfile
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

messages = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
keys = runpy.run_path(str(Path(__file__).with_name('runway-api-key.py')))
hero = messages['r']
cli, check, Client = (messages[k] for k in ('cli', 'check', 'Client'))
studio = messages['admin_api']
debug = 'admin/api/runway-debug.php'
sample = hero['sample']
video, voice, organization = 'image_to_video', 'text_to_speech', 'organization'
task = 'a' * 36
poll = 'tasks/' + task
private = 'private-response-never-show'


def responses(site, *, balance=964.25, failure=None, code=401, errno=0):
    replies = {organization: {'creditBalance': balance, 'name': private},
               video: {'id': task}, voice: {'id': task},
               poll: {'status': 'SUCCEEDED', 'output': ['https://cdn.example.invalid/signed?never-return=1']}}
    by_path = {path: dict(path=path, code=200, errno=0, reply=json.dumps(reply))
               for path, reply in replies.items()}
    if failure:
        by_path[failure].update(code=code, errno=errno, reply=json.dumps({'error': private}))
    header = hashlib.sha256(('Authorization: Bearer ' + hero['secret']).encode()).hexdigest()
    (site/'runway-response').write_text(json.dumps(dict(header=header, byPath=by_path)))


def requests(site):
    log = site/'runway-endpoints'
    return log.read_text().splitlines() if log.exists() else []


def totals(admin, reserved, today, released):
    report = admin.json(debug)['report']
    settings = report['settings']
    state = admin.json(studio)['studio']
    assert (state['reserved'], state['today']) == (reserved, today), state
    assert (settings['reserved'], settings['today'], settings['released']) == (reserved, today, released), settings
    assert not settings['legacyUnlinked'], settings
    assert all(term not in json.dumps(report) for term in (hero['secret'], private, task, 'secret_payload'))
    return report


def verify_balance(site, base, admin, listener):
    action = {'action': 'balance'}
    listener.json(studio, action, 403)
    missing = Client(base)
    missing.login('artist')
    missing.csrf = ''
    missing.json(studio, action, 403)
    assert admin.json(debug)['report']['balance']['credits'] is None and not requests(site)
    responses(site)
    result = admin.json(studio, action)
    report = totals(admin, 0, 0, 0)
    assert result['balance'] == 964.25 and abs(time.time() - result['checkedAt']) < 30
    assert report['balance'] == {'credits': 964.25, 'checkedAt': result['checkedAt'], 'stale': False}
    assert admin.json(studio, action)['balance'] == 964.25
    assert requests(site) == [organization]
    cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
        sf_runway_update(static function(&$s){$s['balance']['checkedAt']-=61;});""")
    assert admin.json(debug)['report']['balance']['stale']
    responses(site, balance=951.5)
    refreshed = admin.json(studio, action)
    assert refreshed['balance'] == 951.5 and requests(site) == [organization] * 2
    responses(site, failure=organization, code=503)
    admin.json(studio, {'action': 'check'}, 422)
    old = admin.json(debug)['report']['balance']
    assert old['stale'] and old['checkedAt'] == refreshed['checkedAt'] and old['credits'] == 951.5
    admin.json(studio, action, 422)
    assert requests(site) == [organization] * 3
    check(True, 'fresh balances avoid repeat calls, expired balances refresh and recent failures suppress passive retries')
    responses(site, balance=0)
    assert admin.json(studio, {'action': 'check'})['balance'] == 0
    assert admin.json(debug)['report']['balance']['credits'] == 0
    admin.json(keys['endpoint'], {**keys['save'], 'api_key': 'key_' + 'b' * 128})
    assert admin.json(debug)['report']['balance']['credits'] is None
    admin.json(keys['endpoint'], {**keys['save'], 'api_key': hero['secret']})
    check(True, 'Admin-only API balance, fractional and zero values, stale failures and credential isolation')


def verify_submissions(site, admin):
    admin.json(studio, {**messages['settings'], 'daily': 1, 'budget': 26})
    before = requests(site)
    cli(site, """sf_db()->prepare('UPDATE ai_provider_settings SET secret_payload=? WHERE provider=?')
        ->execute([sf_ai_encrypt('key_incomplete'),'runway']);""")
    failed = admin.json(studio, sample)['job']
    assert failed['state'] == 'failed' and requests(site) == before
    admin.json(studio, {'action': 'remove', 'id': failed['id']})
    admin.json(keys['endpoint'], {**keys['save'], 'api_key': hero['secret']})
    released = 26
    totals(admin, 0, 0, released)
    check(True, 'local credential errors release an unsent reservation without an HTTP request')

    for status in (400, 401, 402, 403, 404, 405, 413, 415, 422, 429):
        responses(site, failure=video, code=status)
        start = admin.json(studio, sample)
        failed = start['job']
        assert failed['state'] == 'failed' and start['reserved'] == start['today'] == 0, start
        before = requests(site)
        released += 26
        report = totals(admin, 0, 0, released)
        job, = report['jobs']
        assert job['scope'] == 'Sample' and job['reserved'] == 0 and job['released'] == 26
        assert any(e['stage'] == 'budget' and e['ref'] == job['ref'] for e in report['events'])
        admin.json(studio, {'action': 'poll', 'id': failed['id']})
        admin.json(studio, {'action': 'remove', 'id': failed['id']})
        totals(admin, 0, 0, released)
        assert requests(site) == before and before[-1] == video
    check(True, 'rejected video POSTs restore the full budget and daily slot exactly once across polls and removal')

    def simultaneous_start(_):
        return json.loads(cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
            echo json_encode(sf_runway_start(['source'=>'default','scene'=>'welcome','confirmed'=>true],true,0));"""))

    before = len(requests(site))
    responses(site, failure=video, code=401)
    with ThreadPoolExecutor(max_workers=2) as pool:
        first, second = pool.map(simultaneous_start, range(2))
    assert first['id'] == second['id'] and requests(site)[before:] == [video]
    released += 26
    totals(admin, 0, 0, released)
    admin.json(studio, {'action': 'remove', 'id': first['id']})
    check(True, 'concurrent workers share one rejected submission and one release')

    draft = admin.json(studio, {'action': 'personal_draft', 'source': 'default', 'track': 'song-0'})['job']
    responses(site, failure=video, code=403)
    start = {'action': 'personal_start', 'id': draft['id'], 'confirmed': True}
    result = admin.json(studio, start)
    assert result['job']['state'] == 'failed' and result['reserved'] == result['today'] == 0
    assert requests(site)[-2:] == [organization, video]
    released += 26
    job, = totals(admin, 0, 0, released)['jobs']
    assert job['scope'] == 'Test' and job['released'] == 26 and job['reserved'] == 0
    count = len(requests(site))
    admin.json(studio, start)
    admin.json(studio, {'action': 'personal_remove', 'id': draft['id']})
    totals(admin, 0, 0, released)
    assert len(requests(site)) == count
    check(True, 'a private test that passes preflight and fails video submission releases once without rebilling')

    responses(site, failure=voice, code=401)
    admin.json(studio, {'action': 'check'})
    assert not admin.json(debug)['report']['balance']['stale']
    job = admin.json(studio, sample)['job']
    assert job['state'] == 'pending' and totals(admin, 26, 1, released)['balance']['stale']
    job = hero['progress'](site, admin, job)
    assert job['stage'] == 'voice'
    job = hero['progress'](site, admin, job)
    assert job['state'] == 'failed' and requests(site)[-3:] == [video, poll, voice]
    released += 1
    row, = totals(admin, 25, 1, released)['jobs']
    assert row['reserved'] == 25 and row['released'] == 1
    admin.json(studio, {'action': 'remove', 'id': job['id']})
    totals(admin, 25, 1, released)
    check(True, 'rejected speech preserves the accepted video cost and daily slot and releases only one credit')


def verify_uncertain(site, admin):
    admin.json(studio, {**messages['settings'], 'variants': 1})
    before_jobs = admin.json(debug)['report']['settings']
    # A nonzero cURL errno means no definitive answer even if some headers were parsed.
    for n, (path, code, errno) in enumerate([(video, 0, 28), (video, 503, 0), (video, 200, 0),
                                             (video, 401, 28), (poll, 401, 0)], 1):
        responses(site, failure=path, code=code, errno=errno)
        job = admin.json(studio, sample)['job']
        if path == poll:
            assert job['state'] == 'pending'
            job = hero['progress'](site, admin, job)
        assert job['state'] == 'failed'
        before = requests(site)
        admin.json(studio, {'action': 'poll', 'id': job['id']})
        admin.json(studio, {'action': 'remove', 'id': job['id']})
        totals(admin, before_jobs['reserved'] + 26 * n, before_jobs['today'] + n, before_jobs['released'])
        assert requests(site) == before and before[-1] == path
    check(True, 'timeouts, interrupted responses, server errors, malformed success and rejected polls stay counted')


def verify_listener(site, admin, listener):
    def prepare():
        request, event = messages['record'](site, listener)
        event('progress', 7.2, 7.2)
        job = listener.json(messages['api'], request)['job']
        assert job['state'] == 'queued', job
        return {'action': 'message', 'owner': request['owner'], 'id': job['id']}, event

    counters = admin.json(debug)['report']['settings']
    reserved = counters['reserved'] + 26
    today = counters['today'] + 1
    released = counters['released']
    responses(site)
    message, event = prepare()
    for _ in range(4):
        job = messages['poll'](site, listener, message)
    assert job['state'] == 'waiting'
    event('complete', 14, 14)
    assert listener.json(messages['api'], message)['job']['state'] == 'ready'
    totals(admin, reserved, today, released)
    for n in (1, 2):
        responses(site, failure=voice, code=429)
        message, event = prepare()
        totals(admin, reserved + 1, today + 1, released)
        if n == 2:
            # Move the reservation to yesterday while keeping today's other slots in use.
            cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
                sf_runway_update(static function(&$s){
                    $s['jobs']['%s']['reservation']['date']=gmdate('Y-m-d',time()-86400);
                    $s['today']--;
                });""" % message['id'])
        before = len(requests(site))
        job = messages['poll'](site, listener, message)
        assert job['state'] == 'failed' and job['stage'] == 'voice'
        messages['poll'](site, listener, message)
        assert requests(site)[before:] == [voice]
        event('complete', 14, 14)
        released += 1
        totals(admin, reserved, today, released)
    check(True, 'reused shots release a rejected voice-only reservation once and respect the original UTC day')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as folder:
        site = Path(folder)
        messages['seed'](site, intercept_request=keys['intercept'])
        with messages['server'](site) as base:
            admin, listener = Client(base), Client(base)
            admin.login('artist')
            listener.login('listener')
            verify_balance(site, base, admin, listener)
            verify_submissions(site, admin)
            verify_uncertain(site, admin)
            verify_listener(site, admin, listener)
