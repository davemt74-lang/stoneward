"""Real Admin multipart endpoint, login, CSRF and private image previews on a disposable site."""
import json
from pathlib import Path
import runpy
import struct
import tempfile
import zlib

app = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))


def image(level):
    def chunk(kind, body):
        return struct.pack('>I', len(body)) + kind + body + struct.pack('>I', zlib.crc32(kind + body))
    return (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 8, 8, 8, 2, 0, 0, 0)) +
            chunk(b'IDAT', zlib.compress((b'\0' + bytes([level, 100, 200])*8)*8)) + chunk(b'IEND', b''))


def read(site):
    rows = app['cli'](site, "require_once SF_ROOT.'/api/vp3-music-export-source.php';"
                            "$excluded=[];echo json_encode(sf_vp3_music_export_candidates($excluded,true));")
    return {row['track_id']: row for row in json.loads(rows)}


def upload(client, row, target, data, expected=200, csrf=True):
    fields = dict(action='set_artwork', track_id=row['track_id'], revision=row['revision'],
                  expected_revision='1', target=target)
    if data is None:
        fields['use_album'] = '1'
    body = b''
    for key, value in fields.items():
        body += ('--boundary\r\nContent-Disposition: form-data; name="' + key + '"\r\n\r\n' + value + '\r\n').encode()
    if data is not None:
        body += (b'--boundary\r\nContent-Disposition: form-data; name="artwork"; filename="cover.png"\r\n'
                 b'Content-Type: image/png\r\n\r\n' + data + b'\r\n')
    code, _, raw = client.get('admin/api/vp3-music.php', {
        'Content-Type': 'multipart/form-data; boundary=boundary',
        'X-CSRF-Token': client.csrf if csrf else 'invalid'
    }, 'POST', body + b'--boundary--\r\n')
    if expected:
        assert code == expected and json.loads(raw)['ok'] == (code == 200), (code, raw[:240])
    else:
        assert code in (401, 403, 419), (code, raw[:240])


with tempfile.TemporaryDirectory() as folder:
    site = Path(folder)
    app['seed'](site)
    releases = site / 'data/releases.json'
    albums = json.loads(releases.read_text())
    for album in albums:
        album['release_date'] = '2024-01-01'
    releases.write_text(json.dumps(albums))
    path = site / 'data/catalog.json'
    (site / 'storage/media/managed.png').write_bytes(image(10))
    ref = app['cli'](site, """$asset=sf_media_register_existing_file('storage/media/managed.png','managed.png',1);
        sf_media_attach((int)$asset['id'],'track','song-1','primary_artwork',['public_visible'=>true]);
        echo sf_media_managed_url($asset,'large');""")
    tracks = json.loads(path.read_text())
    tracks[1]['artwork'] = ref
    # Saving a release can copy its first song's public Media Library URL.
    albums[1]['artwork'] = dict(cover=ref)
    albums[2]['artwork'] = dict(cover=ref)  # No link or authorized member here
    (site / 'assets/album.png').write_bytes(image(11))
    albums[3]['artwork'] = dict(cover='https://artist.example.com/assets/album.png')
    albums[4]['artwork'] = dict(cover='https://foreign.example.com/assets/album.png')
    (site / 'assets/link.png').symlink_to(site / 'storage/media/managed.png')
    albums[5]['artwork'] = dict(cover='assets/link.png')
    for key in (7, 8):
        albums[0]['track_ids'].remove('song-' + str(key))
        tracks[key].pop('release_id')
        tracks[key]['release'] = 'Legacy album'
    tracks[7]['metadata'] = dict(album_cover='assets/album.png', release_date='2020-01-01', genre='Blues')
    releases.write_text(json.dumps(albums))
    path.write_text(json.dumps(tracks))
    originals = path.read_bytes(), releases.read_bytes()
    app['cli'](site, """require_once SF_ROOT.'/api/vp3-music-core.php';
        sf_ai_meta_set('site.base_url','https://artist.example.com');
        sf_vp3_music_mutate(static function(&$s){
            $s['revision']=1;
            $s['connection']=['state'=>'ready','site_id'=>'91115692-0819-4892-9aed-baad0ff791dc',
                'installation_id'=>'c056bdaf-822a-4f61-ad48-84572bed2374','origin'=>'https://artist.example.com',
                'recording_ids'=>[],'selection_revision'=>0,'provider_url'=>'https://vp3.me/api/music-provider-v1.php'];
        });""")
    with app['server'](site) as base:
        admin, guest, listener = (app['Client'](base) for _ in range(3))
        admin.login('artist')
        listener.login('listener')
        before = read(site)
        assert before['song-1']['artwork_source'] == 'album'
        assert before['song-3']['artwork_source'] == 'album'
        assert all(not before['song-'+str(i)]['artwork'] for i in [2, 4, 5])
        print('PASS Inherited managed cover and same-site URL resolve, foreign, unlinked and symlink images excluded')
        assert before['song-7']['album'] == before['song-8']['album']
        assert before['song-8']['album']['release_date'] == '2020-01-01'
        assert before['song-8']['album']['genre'] == 'Blues' and before['song-8']['artwork_source'] == 'album'
        print('PASS Legacy metadata templates supply shared cover, release date and genre')
        row = before['song-0']
        assert not row['artwork']
        upload(guest, row, 'album', image(1), 0)
        upload(listener, row, 'album', image(1), 0)
        upload(admin, row, 'album', image(1), 0, False)
        upload(admin, row, 'album', b'<svg onload="alert(1)"/>', 422)
        upload(admin, row, 'album', b'not an image', 422)
        assert before == read(site)
        print('PASS Denied guest, non-admin, bad CSRF, SVG and mislabeled non-image requests')
        upload(admin, row, 'album', image(1))
        upload(admin, row, 'song', image(2), 409)
        after = read(site)
        assert after['song-0']['artwork_source'] == 'album'
        assert after['song-0']['artwork'] == after['song-6']['artwork']
        assert after['song-1'] == before['song-1']
        upload(admin, after['song-0'], 'song', image(2))
        updated = read(site)
        direct = updated['song-0']
        assert direct['artwork_source'] == 'song' and updated['song-6'] == after['song-6']
        for expected, art in [(image(1), direct['album']['artwork']), (image(2), direct['artwork'])]:
            url = 'admin/' + art
            code, headers, body = admin.get(url)
            assert code == 200 and body == expected and headers.get_content_type() == 'image/png', (code, body[:240])
            assert 'no-store' in headers['Cache-Control'] and headers['X-Content-Type-Options'] == 'nosniff'
            assert guest.get(url)[0] != 200 and listener.get(url)[0] != 200
            assert admin.get(url + '&file=../private')[0] != 200
        print('PASS Shared release image, per-song override, stale review rejection and private HTTP previews')
        upload(admin, direct, 'song', None)
        assert read(site) == after
        assert admin.get('admin/' + direct['artwork'])[0] == 404
        upload(admin, after['song-1'], 'album', image(3))
        changed = read(site)['song-1']
        assert changed['artwork_source'] == 'album'
        assert admin.get('admin/' + changed['artwork'])[2] == image(3)
        assert originals == (path.read_bytes(), releases.read_bytes())
        print('PASS Switching back to inherited artwork preserves both original catalog files')
