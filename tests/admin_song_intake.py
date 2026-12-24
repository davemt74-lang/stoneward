"""Exercise actual Admin folder import, naming, scheduling and release persistence on a disposable site."""
import json
import shutil
import sqlite3
import time
from pathlib import Path
from tempfile import TemporaryDirectory


def verify_intake(pw, seed, server, launch, client):
    with TemporaryDirectory(prefix='stoneward-intake-') as tmp:
        site = Path(tmp)
        seed(site)
        templates = site / 'storage/admin/templates'
        templates.mkdir(parents=True, exist_ok=True)
        defaults = dict.fromkeys(('performing_artist', 'words_by', 'music_by',
                                  'master_copyright', 'composition_copyright'), 'Sample Artist')
        (templates / 'trial.json').write_text(json.dumps(
            {'id': 'trial', 'name': 'Sample', 'version': 1, 'defaults': defaults}))
        folder = site / 'demo'
        folder.mkdir()
        for name in ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'a' * 95]:
            shutil.copy(site / 'assets/audio/brief.mp3', folder / (name + '.mp3'))
        with server(site) as base:
            admin = client(base)
            admin.login('artist')
            browser = launch(pw, 'chromium')
            try:
                page = browser.new_page(service_workers='block')
                errors = []
                page.on('pageerror', lambda error: errors.append(str(error)))
                page.on('dialog', lambda dialog: dialog.accept())
                csrf = page.request.get(base+'/api/auth.php').json()['csrf']
                assert page.request.post(base+'/api/auth.php', data={
                    'action': 'login', 'email': 'artist@example.invalid', 'password': 'fixture-only-password'
                }, headers={'X-CSRF-Token': csrf}).ok
                exercise(page, base, admin, site, folder)
                assert not errors, errors
            finally:
                browser.close()


def exercise(page, base, admin, site, folder):
    def get(route, body=None):
        return admin.json('admin/api/' + route, body)

    def drafts():
        return get('media-catalog.php')['drafts']

    def releases():
        return get('releases.php')['releases']

    def assets(q):
        return get('media.php?category=audio&q='+q)['assets']

    name = 'Test Single'
    page.goto(base+'/admin/?view=uploads')
    page.set_input_files('#folderInput', str(folder))
    page.wait_for_selector('[data-g-upload]')
    assert len(page.query_selector_all('[data-g-upload]')) == 9 and not drafts()
    for width in (1475, 1024, 390, 320, 1376):
        page.set_viewport_size({'width': width, 'height': 920})
        assert page.locator('[data-g-upload]').evaluate_all('''els => els.every(el => {
            const r = el.getBoundingClientRect();
            return r.width > 0 && r.left >= 0 && r.right <= innerWidth &&
                el.closest('[data-scan-row]').scrollWidth <= el.closest('[data-scan-row]').clientWidth + 1;
        })'''), width
    assert not page.locator('[data-g-auto]').first.is_checked()
    page.locator('[data-g-title]').first.fill(name)
    page.locator('[data-g-vinyl]').first.check()
    page.locator('[data-g-upload]').first.click()
    page.wait_for_selector('[data-g-review]')
    [draft] = drafts()
    assert draft['title'] == name and draft['status'] == 'draft'
    assert len(assets('Test%20Single')) == 1
    for route in ('media.php?mode=dashboard', 'media.php?category=audio', 'media.php?category=image'):
        assert get(route)['completeness']['unused_assets'] == 0
    [file] = assets(draft['filename'])
    assert file['library_title'] == name and file['song_draft_id'] == draft['id']
    print('PASS nine scanned files, visible actions at five widths, one private save, filename and title search')

    # Over 100 later publication receipts must not hide an older active draft.
    directory = site / 'storage/agent-song-drafts/1'
    saved = json.loads((directory / (draft['id'] + '.json')).read_text())
    for i in range(101):
        record = dict(saved, status='published', created_at='2099-01-01', id='sd_'+format(i, '032x'))
        (directory / (record['id'] + '.json')).write_text(json.dumps(record))
    other = dict(saved, owner_id=99, id='sd_'+'f'*32, title='Foreign Draft')
    (directory / (other['id'] + '.json')).write_text(json.dumps(other))
    assert drafts() == [draft] and not assets('Foreign')
    assert len(get('agent-song-intake.php?draft='+draft['id'])['drafts']) == 1
    # A fast auth response can precede Media Library script registration.
    def slow_module(route):
        time.sleep(0.6)
        route.continue_()

    page.route('**/admin/assets/media.js*', slow_module, times=1)
    page.goto(base+'/admin/?view=media')
    page.click('[data-media-category=audio]')
    page.wait_for_selector('[data-media-category=audio].active')
    page.fill('#mediaSearch', name)
    with page.expect_response(lambda r: 'media.php?category=audio&q=Test' in r.url):
        page.press('#mediaSearch', 'Enter')
    card = page.locator('.media-asset-card', has_text=name)
    assert not card.locator('[data-media-delete]').count()
    assert '1 use' in card.inner_text()
    card.locator('a', has_text='Open draft').click()
    page.wait_for_selector('[data-draft-plan]')
    page.fill('#catalogSearch', 'Unrelated')
    assert not page.locator('[data-draft-plan]').count()
    page.fill('#catalogSearch', draft['filename'])
    page.click('[data-draft-plan]')
    page.wait_for_selector('#operatingPlanForm')
    form = page.locator('#operatingPlanForm')
    for key, value in (('name', name), ('status', 'draft'), ('plan_type', 'single_release'), ('primary_entity', '')):
        assert form.locator('[name='+key+']').input_value() == value, key
    assert form.locator('[name=primary_entity] option[value="track:song-0"]').count() == 1
    form.locator('[name=target_at]').fill('2027-01-31T12:00')
    form.locator('[type=submit]').click()
    page.wait_for_selector('#editPlan')
    assert page.locator('h1').first.inner_text() == name and page.locator('[data-milestone]').count() > 0
    assert drafts() == [draft] and name not in (site / 'data/catalog.json').read_text()
    print('PASS scoped older draft, Open draft, search, schedule private single and keep audio private')

    # Explicit test publication of silence. Check both new and legacy listening copies.
    pub = get('media-catalog.php', {'action': 'publish_draft', 'request_key': draft['request_key'],
              'expected_hash': draft['payload_hash'], 'rights_confirmed': True, 'confirmed': True})
    assert pub['track_id'] and not drafts()
    rows = assets('Test%20Single')
    assert sorted(x['song_role'] for x in rows) == ['Listening copy', 'Private master']
    copy = next(x for x in rows if x['song_role'] == 'Listening copy')
    assert copy['original_name'] == name+' - Listening copy.mp3'
    legacy = 'Stonefellow listening copy.mp3'
    with sqlite3.connect(site / 'fixture.sqlite') as db:
        db.execute('UPDATE media_assets SET original_name=?,title=? WHERE id=?', (legacy, '', copy['id']))
    info = get('media.php?asset_id='+str(copy['id']))['asset']
    assert info['library_title'] == name and info['song_role'] == 'Listening copy'
    assert info['original_name'] == legacy and info['sha256'] == copy['sha256']
    assert len(assets('Test%20Single')) == 2
    print('PASS titled new listening copy and read-only identification of old copy and private master')

    # Simulate a site with an existing generic ID. Exercise the actual empty-ID form twice.
    previous = get('releases.php', {'release': {'id': 'release', 'title': 'Legacy'}})['release']
    page.goto(base+'/admin/?view=releases')
    ids = []
    for _ in range(2):
        page.click('#newRelease')
        page.fill('#releaseTitle', name)
        page.select_option('#releaseType', 'single')
        page.fill('#releaseDate', '2027-02-01')
        with page.expect_response(lambda r: 'api/releases.php' in r.url and r.request.method == 'POST') as response:
            page.click('#releaseForm button[type=submit]')
        ids.append(response.value.json()['release']['id'])
        page.wait_for_selector('#deleteRelease')
        page.click('#backReleases')
    assert ids == ['test-single', 'test-single-2']
    get('releases.php', {'release': {'id': ids[0], 'title': 'Revised single'}})
    by_id = {r['id']: r for r in releases()}
    assert by_id['release'] == previous and by_id[ids[1]]['title'] == name
    assert by_id[ids[0]]['title'] == 'Revised single'
    assert name not in (site / 'assets/js/releases.js').read_text()
    print('PASS distinct IDs for identical singles, stable edits, preserved legacy release and private titles')
