"""Runway custom voices on an isolated installation. All media is silent and all API calls are intercepted."""
import fcntl
import io
import json
import re
import runpy
import secrets
import subprocess
import tempfile
import uuid
import wave
from pathlib import Path

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed, cli, server, Client, check = (fixture[k] for k in ('seed', 'cli', 'server', 'Client', 'check'))
endpoint = 'admin/api/runway-voices.php'
provider = 'admin/api/ai-providers.php'
key = 'key_' + secrets.token_hex(64)
remote = str(uuid.uuid4())
name = 'Private narrator'
hero = "require_once SF_ROOT.'/api/runway-hero.php';"


def intercept(site):
    for file in ('runway-voices.php', 'runway-provider.php'):
        path = site/'api'/file
        code = re.sub(r'\bcurl_(?=\w+\()', 'mock_curl_', path.read_text())
        assert 'mock_curl_exec(' in code and not re.search(r'\bcurl_\w+\(', code)
        path.write_text(code)
    with (site/'api/runway-voices.php').open('a') as out:
        out.write(r"""
function mock_curl_init($url){
    $prefix='https://api.dev.runwayml.com/v1/';
    if(!str_starts_with($url,$prefix))throw new RuntimeException('Incorrect host.');
    return (object)['path'=>substr($url,strlen($prefix)),'response'=>json_decode(file_get_contents(SF_ROOT.'/reply'),true)];
}
function mock_curl_setopt_array($ch,$options){
    $headers=$options[CURLOPT_HTTPHEADER];
    if(!in_array('Authorization: Bearer '.sf_ai_provider_secret('runway'),$headers,true)
      ||!in_array('X-Runway-Version: 2024-11-06',$headers,true)||$options[CURLOPT_FOLLOWLOCATION]!==false
      ||$options[CURLOPT_PROTOCOLS]!==CURLPROTO_HTTPS)throw new RuntimeException('Incorrect request options.');
    $ch->method=$options[CURLOPT_CUSTOMREQUEST]??'POST';
    return true;
}
function mock_curl_setopt($ch,$opt,$payload){$ch->body=json_decode($payload,true);return true;}
function mock_curl_getinfo($ch,$key){return $ch->response['http'];}
function mock_curl_errno($ch){return $ch->response['errno'];}
function mock_curl_exec($ch){
    if($ch->path==='organization')return json_encode(['creditBalance'=>973]);
    $call=[$ch->method,$ch->path];
    if($ch->path==='voices'){
        $body=$ch->body;
        if(array_keys($body)!==['name','from']||$body['name']!=='Private narrator'||$body['from']['type']!=='audio')
            throw new RuntimeException('Invalid clone request.');
        [$marker,$encoded]=explode(',',$body['from']['audio'],2);
        if(!base64_decode($encoded,true)||strlen($body['from']['audio'])>5000000)throw new RuntimeException('Invalid sample.');
        $call[]=$marker;
    }elseif($ch->path==='text_to_speech')$call[]=$ch->body['voice'];
    elseif(isset($ch->body))throw new RuntimeException('Unexpected payload.');
    file_put_contents(SF_ROOT.'/calls',json_encode($call)."\n",FILE_APPEND);
    return $ch->response['errno']?false:$ch->response['raw'];
}
""")


def recording(seconds):
    stream = io.BytesIO()
    with wave.open(stream, 'wb') as output:
        output.setnchannels(1)
        output.setsampwidth(1)
        output.setframerate(8000)
        output.writeframes(b'\x80' * (8000 * seconds))
    return stream.getvalue()


def form(client, fields, data=None, ext='wav', status=200):
    boundary = 'fixture' + secrets.token_hex(12)
    body = bytearray()
    for field, value in fields.items():
        body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"\r\n\r\n{value}\r\n'.encode())
    if data is not None:
        body.extend((f'--{boundary}\r\nContent-Disposition: form-data; name="sample"; filename="local-only.{ext}"'
                     '\r\nContent-Type: application/octet-stream\r\n\r\n').encode())
        body.extend(data + b'\r\n')
    body.extend(f'--{boundary}--\r\n'.encode())
    code, _, raw = client.get(endpoint, {'Content-Type': 'multipart/form-data; boundary=' + boundary,
                                         'X-CSRF-Token': client.csrf}, method='POST', data=bytes(body))
    assert code == status, (code, raw[:180])
    assert not any(v.encode() in raw for v in (remote, key, 'PRIVATE-PROVIDER', 'data:audio', 'local-only'))
    return json.loads(raw)


def verify(site, base):
    admin, other, guest = [Client(base) for _ in range(3)]
    admin.login('artist')
    other.login('listener')
    guest.json(endpoint, None, 401)
    other.json(endpoint, None, 403)
    assert admin.get(endpoint, method='PUT')[0] == 405
    assert not admin.json(endpoint)['enabled']
    user = {'action': 'save_provider', 'enabled': True, 'provider': 'runway', 'api_key': key}
    admin.json(provider, user)
    code, headers, raw = admin.get(endpoint)
    result = json.loads(raw)
    assert code == 200 and 'no-store' in headers['Cache-Control'] and result['enabled']
    assert result['csrf'] and not result['voices'] and result['selected'] == 'Clint' and 'Clint' in result['presets']
    clone = dict(action='clone', name=name, confirmed='1')
    sample = recording(10)
    old = admin.csrf
    admin.csrf = 'invalid'
    form(admin, clone, sample, status=403)
    admin.csrf = old
    for fields in ({'confirmed': '0'}, {'name': '<bad>'}, {'name': ''}):
        form(admin, {**clone, **fields}, sample, status=422)
    for blob, ext in [(None, 'wav'), (sample, 'mp4'), (sample, 'mp3'), (recording(9), 'wav'),
                      (recording(301), 'wav'), (sample[:-1], 'wav'), (bytes(3750000), 'wav')]:
        form(admin, clone, blob, ext, 422)
    assert not (site/'calls').exists()
    check(True, 'Local list, Admin, CSRF, own-voice consent, upload type, integrity, size and duration guards')

    def respond(http=200, body=None, errno=0):
        (site/'reply').write_text(json.dumps(dict(http=http, errno=errno, raw=json.dumps(body) if body else '')))

    def calls():
        return [json.loads(line) for line in (site/'calls').read_text().splitlines()]

    def reset():
        cli(site, hero + """sf_runway_update(static function(&$s){
           unset($s['voiceCreateAfter']);foreach(array_keys($s['customVoices']??[]) as $v)unset($s['customVoices'][$v]['checkAfter']);
        });""")

    with (site/'storage/runway/.voices-lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        form(admin, clone, sample, status=422)
    respond(body={'id': remote})
    created = form(admin, clone, sample)['voices'][0]
    value = created['value']
    assert re.fullmatch('custom:[a-f0-9]{32}', value)
    assert created == dict(value=value, name=name, status='PROCESSING', preview='', active=False)
    assert calls() == [['POST', 'voices', 'data:audio/wav;base64']]
    form(admin, clone, sample, status=422)
    select = dict(action='select', value=value, confirmed='1')
    refresh = dict(action='refresh', value=value)
    delete = dict(action='delete', value=value, confirmed='1')
    form(admin, select, status=422)
    form(admin, {**refresh, 'value': remote}, status=422)
    assert admin.json(endpoint)['voices'][0] == created and len(calls()) == 1
    check(True, 'Concurrent and accidental duplicate submissions are blocked, processing voices cannot be selected')

    preview = 'https://cdn.example.invalid/narrator.mp3?token=demo'
    respond(body={'id': remote, 'status': 'READY', 'previewUrl': preview})
    assert form(admin, refresh)['voices'][0]['preview'] == preview
    form(admin, refresh)
    assert calls()[-1] == ['GET', 'voices/' + remote] and len(calls()) == 2
    form(admin, {**select, 'confirmed': 0}, status=422)
    chosen = form(admin, select)
    assert chosen['selected'] == value and chosen['voices'][0]['active']
    form(admin, delete, status=422)
    assert len(calls()) == 2
    respond(body={'id': str(uuid.uuid4())})
    cli(site, hero + "sf_runway_create(['line'=>'Fixture test','voice'=>'" + value + "'],null);")
    assert calls()[-1] == ['POST', 'text_to_speech', {'type': 'custom', 'id': remote}]
    check(True, 'Refresh throttling, preview, selection and TTS use the saved custom voice in the current project')

    cli(site, """sf_db()->exec("UPDATE users SET role='admin' WHERE id=2");""")
    before = len(calls())
    assert not other.json(endpoint)['voices']
    for fields in (refresh, select, delete):
        form(other, fields, status=422)
    admin.json(provider, {**user, 'api_key': 'key_' + secrets.token_hex(64)})
    assert not admin.json(endpoint)['voices']
    for fields in (refresh, select, delete):
        form(admin, fields, status=422)
    assert cli(site, hero + "try{sf_runway_voice_payload('" + value + "');}catch(SfRunwayError){echo 'blocked';}") == 'blocked'
    admin.json(provider, user)
    assert admin.json(endpoint)['voices'][0]['value'] == value and len(calls()) == before
    check(True, 'A different admin or developer key cannot use or manage the saved clone')

    form(admin, {**select, 'value': 'Clint'})
    form(admin, {**delete, 'confirmed': '0'}, status=422)
    cli(site, hero + """sf_runway_update(function(&$state){$state['jobs']['active']=['state'=>'queued','voice'=>$state['customVoices']?array_key_first($state['customVoices']):''];});""")
    form(admin, delete, status=422)
    cli(site, hero + """sf_runway_update(function(&$state){unset($state['jobs']['active']);});""")
    assert len(calls()) == before
    respond(403, {'error': 'PRIVATE-PROVIDER ' + key})
    form(admin, delete, status=422)
    assert admin.json(endpoint)['voices'][0]['value'] == value
    respond(204)
    assert not form(admin, delete)['voices']
    form(admin, delete, status=422)
    assert calls()[-2:] == [['DELETE', 'voices/' + remote]] * 2
    check(True, 'Consent and active-job checks protect deletion, refused requests leave the clone intact')

    for ext, mime in [('mp3', 'mpeg'), ('flac', 'flac'), ('aac', 'aac'), ('m4a', 'mp4')]:
        path = site/('silent.' + ext)
        subprocess.run(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i',
                        'anullsrc=r=44100:cl=mono:d=11', str(path)], check=True)
        reset()
        respond(body={'id': str(uuid.uuid4()), 'status': 'FAILED', 'failureReason': 'PRIVATE-PROVIDER'})
        assert form(admin, clone, path.read_bytes(), ext)['voices'][0]['status'] == 'FAILED'
        assert calls()[-1] == ['POST', 'voices', 'data:audio/' + mime + ';base64']
    check(True, 'Silent MP3, FLAC, AAC and M4A uploads use canonical MIME types with neutral failure details')

    reset()
    respond(body={'id': remote, 'status': 'READY', 'previewUrl': 'https://user@localhost/unsafe'})
    item = form(admin, clone, recording(300))['voices'][0]
    assert not item['preview']
    reset()
    respond(0, errno=28)
    form(admin, clone, sample, status=422)
    form(admin, clone, sample, status=422)
    report = json.dumps(admin.json('admin/api/runway-debug.php')['report'])
    cache = site/'storage/runway'
    for text in (report, (cache/'diagnostics.json').read_text(), (site/'php.log').read_text()):
        assert all(token not in text for token in (name, key, remote, preview, 'data:audio', 'PRIVATE-PROVIDER', 'local-only'))
    assert 'data:audio' not in (cache/'index.json').read_text()
    assert not any(path.suffix in ('.mp3','.wav','.m4a','.aac','.flac') for path in cache.rglob('*'))
    check(True, 'Preview links are checked and recordings, provider IDs and private details stay out of logs and DDD')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as folder:
        site = Path(folder)
        seed(site)
        intercept(site)
        with server(site, upload_limit='8M') as base:
            verify(site, base)
