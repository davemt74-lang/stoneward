"""Exercise the actual audio sent to the transcriber, with all networking disabled."""
import array
import json
import math
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import wave

ROOT = Path(__file__).resolve().parents[1]
PHP = os.getenv("SF_TEST_PHP", "php")
PROBE = r"""
require 'api/song-lyrics-editor.php';
$chunk=['start_ms'=>500,'end_ms'=>3500];
$options=sf_song_vocal_options(['mix'=>$argv[3],'sung_language'=>'en']);
$clip=sf_song_audio_extract($argv[1],pathinfo($argv[1],PATHINFO_EXTENSION),500,3500);
sf_song_catalog_check_excerpt($clip,$chunk);
try {
    $clip=sf_song_vocal_excerpt($clip,$chunk,$options);
    sf_song_catalog_check_excerpt($clip,$chunk);
    if((fileperms($clip['path'])&0777)!==0600)throw new RuntimeException('Insecure temporary mode');
    copy($clip['path'],$argv[2]);
    echo json_encode($clip,JSON_THROW_ON_ERROR);
} finally {
    unlink($clip['path']);
}
"""


def focus(path, mix='focus', native=False):
    dst = path.with_suffix('.clip')
    cmd = [PHP, '-d', 'sys_temp_dir='+str(path.parent)]
    if native:
        cmd += ['-d', 'disable_functions=proc_open,shell_exec,passthru,exec,system']
    result = subprocess.run(cmd+['-r', PROBE, str(path), str(dst), mix],
                            check=True, capture_output=True, cwd=ROOT, timeout=20)
    assert not result.stderr, result.stderr
    meta = json.loads(result.stdout)
    assert not list(path.parent.glob('sf-lyric-*')), 'temporary audio leak'
    assert 500 <= meta['start_ms'] <= 600 and 3400 <= meta['end_ms'] <= 3500
    assert meta['sung_language'] == 'en'
    if meta['mix'] == 'focus':
        assert meta['mime'] == 'audio/wav' and meta['extension'] == 'wav'
        with wave.open(str(dst), 'rb') as w:
            assert w.getsampwidth() == 2 and w.getnchannels() == 1
            assert abs(1000*w.getnframes()/w.getframerate()-meta['audio_duration_ms']) < 2
            values = array.array('h', w.readframes(w.getnframes()))
            assert 2000 < max(map(abs, values)) <= 29000
    return meta['mix'], dst.read_bytes()


def tones(path, width):
    # Two stationary test signals, one in the bass band and one in the vocal presence band.
    with wave.open(str(path), 'wb') as stream:
        stream.setparams((2,width,16000,0,'NONE','not compressed'))
        data = bytearray()
        for i in range(64000):
            x = .60*math.sin(2*math.pi*i*60/16000)+.15*math.sin(2*math.pi*i*2400/16000)
            sample = round(x*(1<<(8*width-1))) + (128 if width==1 else 0)
            data += sample.to_bytes(width, 'little', signed=width>1)*2
        stream.writeframes(data)


def amplitude(samples, frequency):
    return abs(sum(value*math.cos(i*2*math.pi*frequency/16000) for i,value in enumerate(samples))
               +1j*sum(value*math.sin(i*2*math.pi*frequency/16000) for i,value in enumerate(samples)))


with tempfile.TemporaryDirectory() as tmp:
    path=Path(tmp)/'signal.wav'
    for width in (1,2,3,4):
        tones(path,width)
        original=path.read_bytes()
        mix,data=focus(path,native=True)
        assert mix=='focus'
        samples=array.array('h',data[44:])[-16000:]
        # The original ratio is 1:4. Filtered presence should exceed the bass signal.
        assert amplitude(samples,2400)>amplitude(samples,60)
        assert original==path.read_bytes()
        mix,data=focus(path,'original',native=True)
        assert mix=='original' and data[44:]==original[44+16000*width:44+112000*width]
    print('PASS 8/16/24/32-bit PCM works without subprocesses, lifts vocal frequencies and preserves timing and original audio')

    ffmpeg=shutil.which('ffmpeg')
    if ffmpeg and Path(ffmpeg) in [Path('/usr/bin/ffmpeg'),Path('/usr/local/bin/ffmpeg')]:
        mp3=path.with_suffix('.mp3')
        filters=subprocess.check_output([ffmpeg,'-hide_banner','-filters'],text=True)
        src=(['-f','lavfi','-i','flite=text=This is a private speech test of the catalog editor audio filter.']
             if ' flite ' in filters else ['-i',str(path)])
        subprocess.run([ffmpeg,'-v','error',*src,'-af','apad','-t','5','-ar','44100','-ac','2',
                        '-q:a','4','-metadata','title=PRIVATE-FIXTURE-DO-NOT-SEND',str(mp3)],check=True)
        before=mp3.read_bytes()
        normal,raw=focus(mp3,'original')
        fallback,copy=focus(mp3,native=True)
        assert normal=='original' and fallback=='fallback' and raw==copy
        mode,data=focus(mp3)
        assert mode=='focus' and b'PRIVATE-FIXTURE' not in data and mp3.read_bytes()==before
        print('PASS variable-rate MP3 focus, metadata removal and identical original mix when subprocesses are disabled')
