"""Exercise actual Admin folder import, naming, scheduling and release persistence on a disposable site."""
import json
import shutil
import sqlite3
import time
import wave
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
        with server(site, upload_limit='2M') as base:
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
                exercise(page, base, admin, site, folder, client(base))
                assert not errors, errors
            finally:
                browser.close()


def exercise(page, base, admin, site, folder, guest):
    def public_songs(title):
        status, _, html = guest.get('')
        assert status == 200
        data = html.split(b'id="library">', 1)[1].split(b'</script>', 1)[0]
        return [row for row in json.loads(data)['tracks'] if row['title'] == title]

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
    page.wait_for_selector('#attachFolder')
    assert page.input_value('#scanTemplate') == 'trial'
    page.set_input_files('#folderInput', str(folder))
    page.wait_for_selector('[data-g-upload]')
    assert len(page.query_selector_all('[data-g-upload]')) == 9 and not drafts()
    for width in (1475, 1024, 390, 320, 1376):
        page.set_viewport_size({'width': width, 'height': 920})
        page.wait_for_function('''() => Array.from(document.querySelectorAll('[data-g-upload]')).every(el => {
            const r = el.getBoundingClientRect();
            return r.width > 0 && r.left >= 0 && r.right <= innerWidth &&
                el.closest('[data-scan-row]').scrollWidth <= el.closest('[data-scan-row]').clientWidth + 1;
        })''', timeout=3000)
    assert not page.locator('[data-g-auto], [data-g-rights]').count()
    page.locator('[data-g-title]').first.fill(name)
    page.locator('[data-g-vinyl]').first.check()
    page.locator('[data-g-upload]').first.click()
    page.wait_for_selector('[data-g-library]')
    page.click('[data-g-library]')
    page.wait_for_selector('.media-song-focus [data-media-add-catalog]')
    assert name in page.locator('.media-song-focus').inner_text() and not public_songs(name)
    [draft] = drafts()
    assert draft['title'] == name and draft['status'] == 'draft' and draft['template']['id'] == 'trial'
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
        key = format(i, '032x')
        record = dict(saved, status='published', created_at='2099-01-01', id='sd_'+key,
                      request_key=key, asset_id=1000+i)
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

    # Vinyl use requires review. Cancel is private, then a confirmed Add publishes from the same card.
    page.goto(base+'/admin/?view=media')
    card = page.locator('.media-asset-card', has_text=name)
    card.locator('[data-media-add-catalog]').click()
    page.click('#catalogPublishCancel')
    assert not public_songs(name) and drafts() == [draft]
    card.locator('[data-media-add-catalog]').click()
    assert page.is_checked('#catalogPublishVinyl')
    page.check('#catalogPublishRights')
    page.click('#catalogPublishConfirm')
    page.wait_for_selector('.media-song-focus [data-media-open-catalog]')
    [public] = public_songs(name)
    assert guest.get(public['audio'])[0] == 200 and not drafts()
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
    assert guest.get('api/media.php?id='+file['uuid'])[0] in (403, 404)
    assert len(assets('Test%20Single')) == 2
    print('PASS titled new listening copy and read-only identification of old copy and private master')

    # Direct upload must land in Media Library, even after 100 previous publications.
    page.goto(base+'/admin/?view=catalog')
    direct = 'Direct Library Song'
    recording = site / 'assets/audio/variable.mp3'
    page.click('#catalogQuickUpload')
    page.set_input_files('#catalogQuickForm [name=audio]', str(recording))
    page.fill('#catalogQuickForm [name=title]', direct)
    assert not page.locator('#catalogQuickForm [name=streaming], #catalogQuickForm [name=rights_confirmed]').count()
    def previous_client(route):
        stale = dict(route.request.post_data_json, auto_publish=True, confirmed=True, rights_confirmed=True)
        route.continue_(post_data=json.dumps(stale))
    page.route('**/admin/api/media-catalog.php', previous_client, times=1)
    page.click('#catalogQuickSubmit')
    current = page.locator('.media-song-focus', has_text=direct)
    current.locator('[data-media-rights]').wait_for()
    for width in (1376, 1024, 414, 390, 320, 1376):
        page.set_viewport_size({'width': width, 'height': 896})
        page.wait_for_function('''() => {
            const card = document.querySelector('.media-song-focus');
            const buttons = card.querySelectorAll('.media-asset-actions :is(button,a)');
            const box = card.getBoundingClientRect();
            return buttons.length >= 4 && [...buttons].every(button => {
                const r = button.getBoundingClientRect();
                return r.width > 0 && r.height > 0 && r.height <= 64 &&
                    r.left >= Math.max(0,box.left) && r.right <= Math.min(innerWidth,box.right) &&
                    button.scrollWidth <= button.clientWidth + 1;
            });
        }''', timeout=3000)
    [private] = drafts()
    assert private['title'] == direct and not public_songs(direct)
    [audio] = assets('Direct%20Library')
    assert guest.get('api/media.php?id='+audio['uuid'])[0] in (403, 404)
    request = dict(action='publish_draft', request_key=private['request_key'],
                   expected_hash=private['payload_hash'], confirmed=True, rights_confirmed=True)
    for change in [dict(confirmed=False), dict(rights_confirmed='false'), dict(rights_confirmed=False)]:
        admin.json('admin/api/media-catalog.php', {**request, **change}, 422)
    admin.json('admin/api/media-catalog.php', dict(request, expected_hash='a'*64), 409)
    assert not public_songs(direct)
    current.locator('[data-media-rights]').check()
    current.locator('[data-media-add-catalog]').click()
    current.locator('[data-media-open-catalog]').wait_for()
    [published] = public_songs(direct)
    assert not drafts() and guest.get(published['audio'])[0] == 200
    assert not get('media-catalog.php', request)['changed']
    page.click('#mediaUploadSong')
    page.set_input_files('#catalogQuickForm [name=audio]', str(recording))
    page.click('#catalogQuickSubmit')
    current.locator('.media-song-receipt', has_text='No duplicate').wait_for()
    assert not drafts() and len(public_songs(direct)) == len(assets('Direct%20Library')) == 1
    print('PASS direct private upload, exact rights and revision, inline publication, replay and duplicate protection')

    # Generic file uploads and raw legacy audio use the same publication boundary.
    raw = site / 'Library recording.mp3'
    raw.write_bytes((folder / 'one.mp3').read_bytes() + b'TAG' + bytes(125))
    with page.expect_file_chooser() as choice:
        page.click('#mediaUploadLibrary')
    choice.value.set_files(str(raw))
    raw_card = page.locator('.media-song-focus', has_text=raw.stem)
    raw_card.locator('[data-media-add-catalog]').click()
    form = page.locator('[data-catalog-intake-form]')
    form.locator('[name=template_id]').select_option('trial')
    form.locator('[name=title]').fill(raw.stem)
    assert not drafts() and not public_songs(raw.stem)
    form.locator('[name=rights_confirmed]').check()
    form.locator('[type=submit]').click()
    raw_card.locator('[data-media-open-catalog]').wait_for()
    assert len(public_songs(raw.stem)) == 1 and not drafts()
    print('PASS generic MP3 upload, private file, explicit Add to Catalog and listener visibility')

    # A common 2 MB PHP limit should be explained before starting an oversized upload.
    page.click('#mediaUploadSong')
    page.set_input_files('#catalogQuickForm [name=audio]', str(site/'assets/audio/test.wav'))
    page.click('#catalogQuickSubmit')
    assert 'server upload limit of 2 MB' in page.inner_text('#catalogQuickError') and not drafts()
    # Use four seconds of the same silent fixture for a valid upload without a template.
    wav = site/'short-sample.wav'
    with wave.open(str(site/'assets/audio/test.wav'), 'rb') as source, wave.open(str(wav), 'wb') as sample:
        sample.setparams(source.getparams())
        sample.writeframes(source.readframes(4 * source.getframerate()))
    page.set_input_files('#catalogQuickForm [name=audio]', str(wav))
    assert not page.inner_text('#catalogQuickError')
    page.select_option('#catalogQuickForm [name=template_id]', '')
    title = 'No Template Song'
    page.fill('#catalogQuickForm [name=title]', title)
    page.fill('#catalogQuickForm [name=release]', 'Unpublished')
    page.click('#catalogQuickSubmit')
    card = page.locator('.media-song-focus', has_text=title)
    card.locator('[data-media-add-catalog]').click()
    writer = page.locator('[data-catalog-review=words_by]')
    writer.fill('A different writer')
    page.check('#catalogReviewSameCredits')
    assert writer.input_value() == 'A different writer'
    page.uncheck('#catalogReviewSameCredits')
    assert not page.input_value('[data-catalog-review=music_by]')
    page.check('#catalogReviewSameCredits')
    page.check('#catalogPublishRights')
    page.click('#catalogPublishConfirm')
    page.locator('#catalogPublishError', has_text='not public').wait_for()
    assert len(drafts()) == 1 and not public_songs(title)
    page.fill('[data-catalog-review=release]', 'Unreleased')
    page.click('#catalogPublishConfirm')
    card.locator('[data-media-open-catalog]').wait_for()
    assert len(public_songs(title)) == 1 and not drafts()
    print('PASS WAV, no template, missing credits, private release blocked and corrected in Media Library')

    # Also support a folder on a fresh site with no templates configured.
    (site/'storage/admin/templates/trial.json').unlink()
    empty = site/'new-folder'
    empty.mkdir()
    (empty/'Ready Later.mp3').write_bytes((folder/'one.mp3').read_bytes()+b'TAG'+b'New'+bytes(122))
    for attempt in range(2):
        page.goto(base+'/admin/?view=uploads')
        page.wait_for_selector('#attachFolder')
        assert page.input_value('#scanTemplate') == ''
        page.set_input_files('#folderInput', str(empty))
        page.click('[data-g-upload]')
        page.click('[data-g-library]')
        focused = page.locator('.media-song-focus', has_text='Ready Later')
        focused.locator('[data-media-add-catalog]').wait_for()
        if attempt:
            assert 'No duplicate' in focused.inner_text()
        assert len(drafts()) == len(assets('Ready%20Later')) == 1 and not public_songs('Ready Later')
    print('PASS no-template folder scan, repeat upload opens the existing private song')

    large = site/'large-folder'
    large.mkdir()
    shutil.copy(site/'assets/audio/test.wav', large/'Oversized.wav')
    page.goto(base+'/admin/?view=uploads')
    page.wait_for_selector('#attachFolder')
    page.set_input_files('#folderInput', str(large))
    page.click('[data-g-upload]')
    page.locator('[data-g-status]', has_text='server upload limit of 2 MB').wait_for()
    assert len(drafts()) == 1 and not assets('Oversized')
    print('PASS direct and folder limits explained before transfer, smaller WAV accepted')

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
