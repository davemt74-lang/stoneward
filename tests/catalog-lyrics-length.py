"""Check whole-song transcription against conflicting catalog and asset durations, using silent fixtures."""
import os, re, runpy, sqlite3, subprocess, tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

fixture=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,cli,server,Client,launch,check=[fixture[k] for k in ('seed','cli','server','Client','launch','check')]
api='admin/api/song-lyrics-import.php'
catalog='admin/api/catalog.php'


def setup(site):
    seed(site)
    subprocess.run(['ffmpeg','-loglevel','error','-f','lavfi','-i','anullsrc=r=44100:cl=mono:d=120',
                    '-c:a','pcm_s16le',str(site/'storage/media/master.wav')],check=True)
    cli(site,"""
        require_once SF_ROOT.'/api/agent-runtime.php';
        sf_ai_save_provider('openai',['enabled'=>true,'api_key'=>'sk-fixture-no-network','model'=>'fixture-model']);
        $full=sf_media_register_existing_file('storage/media/fixture.mp3','fixture.mp3',1);
        copy(SF_ROOT.'/assets/audio/variable.mp3',SF_ROOT.'/storage/media/variable.mp3');
        $variable=sf_media_register_existing_file('storage/media/variable.mp3','variable.mp3',1);
        $master=sf_media_register_existing_file('storage/media/master.wav','master.wav',1);
        sf_db()->prepare('UPDATE media_assets SET duration_seconds=120,technical_json=? WHERE id=?')
            ->execute([json_encode(['source'=>'mp3_frame']),$variable['id']]);
        $songs=sf_catalog();
        foreach([$full,$variable,$full,$variable] as $i=>$asset){
            $songs[$i]['audio']='api/media.php?id='.$asset['uuid'];
            $songs[$i]['media_primary_asset']=(int)$asset['id'];
            $songs[$i]['duration']=$i%2?120:76;
            if($i)sf_media_attach((int)$asset['id'],'track','song-'.$i,'primary_audio',['public_visible'=>true]);
        }
        foreach([0=>'full',2=>'preview'] as $i=>$kind){
            $songs[$i]['editorial_duration_seconds']=120;
            $songs[$i]['public_stream_kind']=$kind;
            $songs[$i]['public_stream_seconds']=76;
        }
        $songs[1]['audio_publishing_mode']='preview_only';
        $songs[3]['audio_publishing_mode']='preview_master_split';
        $songs[3]['media_private_master_asset']=(int)$master['id'];
        $songs[3]['private_master_audio']='api/media.php?id='.$master['uuid'];
        sf_media_attach((int)$master['id'],'track','song-3','master_audio',['public_visible'=>false]);
        file_put_contents(SF_ROOT.'/data/catalog.json',json_encode($songs));
    """)
    # Only the provider transport is replaced, only inside this temporary site.
    path=site/'api/agent-song-catalog-core.php'
    source=path.read_text()
    offset=source.index('{',source.index('function sf_song_catalog_transport('))+1
    path.write_text(source[:offset]+"""
        file_put_contents(SF_ROOT.'/calls.log',"clip\\n",FILE_APPEND);
        return ['text'=>$clip['start_ms']<100?'First block':'Last block'];
    """+source[offset:])


def run(site,base,page):
    admin=Client(base)
    admin.login('artist')
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    login=page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
        data={'action':'login','email':'artist@example.invalid','password':'fixture-only-password'})
    assert login.ok
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    actions=[]
    def capture(response):
        if response.request.method=='POST' and response.url in (base+'/'+api,base+'/'+catalog):
            body=response.request.post_data_json
            actions.append((body.get('action','save'),response.status,body.get('job_id',body.get('lyrics_job_id'))))
    page.on('response',capture)
    def open_song(song):
        page.goto(base+'/admin/?view=catalog&track='+song)
        expect(page.locator('#translateLyrics')).to_be_enabled()
        actions.clear()
    def saved(song):
        return next(row for row in admin.json(catalog)['catalog'] if row['id']==song)

    for song,label in [('song-2','longer editorial duration for a preview'),('song-3','longer verified private master')]:
        message=admin.json(api,dict(action='prepare',track_id=song),422)['message']
        assert '1:16' in message and '2:00' in message,message
        open_song(song)
        page.click('#translateLyrics')
        expect(page.locator('#lyricsStatus')).to_contain_text(message)
        assert actions==[('prepare',422,None)],actions
        assert not (site/'calls.log').exists() and not saved(song).get('lyrics')
        check(True,label+' prevents provider calls and shows both lengths')

    for song,label in [('song-0','republished full recording with a stale editorial duration'),
                       ('song-1','first-frame estimate copied to the catalog for a VBR recording')]:
        before=saved(song)
        job=admin.json(api,dict(action='prepare',track_id=song))['job']
        assert abs(job['duration_ms']-76000)<100 and job['total_chunks']==2,job
        assert '1:16' in job['duration_note'] and '2:00' in job['duration_note'],job
        open_song(song)
        page.click('#translateLyrics')
        expect(page.locator('#lyricsStatus')).to_contain_text('All 2 parts processed',timeout=15000)
        expect(page.locator('#lyricsStatus')).to_contain_text(job['duration_note'])
        text='First block\n\nLast block'
        expect(page.locator('[data-p=lyrics]')).to_have_value(text)
        assert not saved(song).get('lyrics')
        page.click('#saveWithLyrics')
        expect(page.locator('#lyricsSaveError')).to_contain_text('Saved lyrics')
        assert actions==[('prepare',200,None)]+[(action,200,job['id']) for action in
            ['transcribe','transcribe','draft','save']],actions
        after=saved(song)
        assert after['lyrics']==text and after['audio']==before['audio']
        check(True,label+' completes prepare, both transcription requests, draft and save')
    with sqlite3.connect(site/'fixture.sqlite') as db:
        assert db.execute("SELECT COUNT(*) FROM token_ledger WHERE source LIKE 'song-import:%'").fetchone()[0]==4
    check((site/'calls.log').read_text().splitlines()==['clip']*4,'only four complete-song chunks reach the mock transport')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp,sync_playwright() as pw:
        site=Path(tmp)
        setup(site)
        with server(site) as base:
            browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
            try:
                page=browser.new_page(viewport={'width':1376,'height':940},service_workers='block')
                errors=[]
                page.on('pageerror',lambda error:errors.append(str(error)))
                run(site,base,page)
                assert not errors,errors
            finally:
                browser.close()
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)',(site/'php.log').read_text())
