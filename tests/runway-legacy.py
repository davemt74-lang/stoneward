"""Upgrade disposable local budgets, including historical attempts removed before per-job accounting."""
import concurrent.futures
import json
import runpy
import tempfile
import time
from pathlib import Path

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed, server, cli, Client, check = (fixture[k] for k in ('seed', 'server', 'cli', 'Client', 'check'))
api = 'admin/api/runway.php'
ddd = 'admin/api/runway-debug.php'
correction = dict(action='release_legacy', confirmed=True, expected=26)
rejected = 'Runway rejected the API key or its permissions.'
bootstrap = "require_once SF_ROOT.'/api/runway-hero.php';"


def verify(site, base):
    admin, other, listener = Client(base), Client(base), Client(base)
    admin.login('artist')
    other.login('artist')
    listener.login('listener')
    directory = site/'storage/runway'
    directory.mkdir(exist_ok=True)
    index = directory/'index.json'
    now = int(time.time())

    def old_job(n, **extra):
        return dict(id=f'{n:032x}', stage='video', state='failed', message=rejected, progress=0,
                    created=now, source='default', scene='welcome', audio='', next=0) | extra

    def install(reserved, today, *jobs, **options):
        old = dict(date=time.strftime('%Y-%m-%d', time.gmtime(now)), reserved=reserved, today=today,
                   jobs={job['id']: job for job in jobs}, settings={'daily': 10}, **options)
        index.write_text(json.dumps(old))
        return old

    def totals(reserved, today, released, unlinked):
        report = admin.json(ddd)['report']
        assert report['checks']['index']
        fields = ('reserved', 'today', 'released', 'legacyUnlinked')
        assert tuple(report['settings'][k] for k in fields) == (reserved, today, released, unlinked), report['settings']
        return report

    # A denied status poll has the same legacy error as a rejected POST, but also has a task ID.
    old = install(26*6+1, 6, old_job(1, created=now-86400), old_job(2, task='accepted'),
                  old_job(3, stage='voice', progress=75), old_job(4, message='Submission unconfirmed.'),
                  old_job(5, message='Runway video submission failed (HTTP 422). Unexpected response.'),
                  old_job(6, stage='voice', reuse='a'*32), old_job(7, message='Runway stopped this task.'))
    for _ in range(2):
        report = totals(103, 4, 54, 0)
        assert sorted(j['released'] for j in report['jobs']) == [0, 0, 0, 1, 1, 26, 26]
        assert json.loads(index.read_text()) == old
    cli(site, bootstrap + 'sf_runway_update(static function(&$s){});')
    totals(103, 4, 54, 0)
    check(True, 'legacy projection is read-only and idempotent, distinguishes poll errors, voice and prior UTC days')

    install(78, 2, old_job(8, created=now-86400), old_job(9, state='ready', stage='voice', progress=100))
    totals(52, 2, 26, 26)
    Client(base).json(api, correction, 401)
    listener.json(api, correction, 403)
    other.csrf = ''
    other.json(api, correction, 403)
    for invalid in ({'confirmed': False}, {'expected': '26'}, {'expected': 52}, {'expected': 0}):
        admin.json(api, correction | invalid, 422)
    totals(52, 2, 26, 26)
    check(True, 'older deleted jobs require authenticated Admin confirmation, CSRF and the current amount')

    # Two independent PHP processes race to apply the same review. The index lock covers its precondition.
    race = bootstrap + """try{sf_runway_release_legacy(['confirmed'=>true,'expected'=>26]);echo 'applied';}
        catch(SfRunwayError){echo 'refused';}"""
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
        assert sorted(pool.map(lambda _:cli(site, race), range(2))) == ['applied', 'refused']
    admin.json(api, correction, 422)
    totals(26, 1, 52, 0)
    assert json.loads(index.read_text())['jobs'][old_job(9)['id']]['state'] == 'ready'
    check(True, 'concurrent corrections release one deleted job exactly once and preserve the successful render')

    install(52, 0, old_job(10, state='ready', created=now-86400), visuals={'a'*32: {}})
    totals(52, 0, 0, 0)
    cli(site, bootstrap + "sf_runway_remove('"+old_job(10)['id']+"');")
    admin.json(api, correction, 422)
    totals(52, 0, 0, 0)
    check(True, 'orphaned completed visuals and newly deleted jobs cannot create a legacy allowance')

    install(52, 1, old_job(11, state='pending', task='accepted'))
    assert admin.json(api, correction)['today'] == 1
    totals(26, 1, 26, 0)
    check(True, 'prior-day unlinked amount cannot lower the daily count for a current paid job')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        seed(site)
        with server(site) as base:
            verify(site, base)
