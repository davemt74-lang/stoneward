"""Disposable admin lyric repair regression. All recordings are silent. Only local mock responses are used."""
import json, os, re, runpy, sqlite3, tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

fixture=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,cli,server,Client,launch,check=[fixture[k] for k in ('seed','cli','server','Client','launch','check')]
api='admin/api/song-lyrics-import.php'
saved_text='Previously reviewed text\nKeep until the editor saves'
tail='Cached final section from the first provider pass.'
repairs=['Recovered opening words from the first smaller window.',
         'Second recording window supplied these additional test words.',
         'Third recovered section contains the last missing marker.']


def setup(site):
    seed(site)
    cli(site,"""
        require_once SF_ROOT.'/api/agent-runtime.php';
        sf_ai_save_provider('openai',['enabled'=>true,'api_key'=>'sk-fixture-no-network','model'=>'fixture-model']);
        copy(SF_ROOT.'/assets/audio/variable.mp3',SF_ROOT.'/storage/media/variable.mp3');
        $a=sf_media_register_existing_file('storage/media/variable.mp3','variable.mp3',1);
        sf_media_attach((int)$a['id'],'track','song-1','primary_audio',['public_visible'=>true]);
        $songs=sf_catalog();
        $songs[1]['audio']='api/media.php?id='.$a['uuid'];
        $songs[1]['media_primary_asset']=(int)$a['id'];
        file_put_contents(SF_ROOT.'/data/catalog.json',json_encode($songs));
    """)
    catalog=site/'data/catalog.json'
    songs=json.loads(catalog.read_text())
    for song in songs[:2]:
        song['lyrics']=saved_text
    catalog.write_text(json.dumps(songs))
    # Replace only the transport, after the real extractor, source and metering guards.
    deep=['Distinct short section number '+str(i) for i in range(6)]
    (site/'responses.json').write_text(json.dumps(['','  ','[Music]',tail,*repairs,'Second pass',*deep]))
    (site/'calls.log').write_text('')
    source=site/'api/agent-song-catalog-core.php'
    php=source.read_text()
    offset=php.index('{',php.index('function sf_song_catalog_transport('))+1
    source.write_text(php[:offset]+"""
        $log=SF_ROOT.'/calls.log';
        $i=count(file($log));
        $texts=json_decode(file_get_contents(SF_ROOT.'/responses.json'),true);
        file_put_contents($log,json_encode([$clip['start_ms'],$clip['end_ms']])."\\n",FILE_APPEND);
        if($i>=8&&($clip['sung_language']!=='en'||$clip['mix']!=='original'||$clip['extension']!=='mp3'
            ||empty($clip['vocal_prompt'])))throw new RuntimeException('Missing selected language, mix or vocal instructions.');
        if(!isset($texts[$i]))throw new RuntimeException('Unexpected provider retry.');
        return ['text'=>$texts[$i]];
    """+php[offset:])


def run(site,base,page):
    admin,listener=Client(base),Client(base)
    admin.login('artist')
    listener.login('listener')
    calls=lambda:[json.loads(line) for line in (site/'calls.log').read_text().splitlines()]
    def saved(song):
        return next(t['lyrics'] for t in admin.json('admin/api/catalog.php')['catalog'] if t['id']==song)
    def prepare(song):
        return admin.json(api,dict(action='prepare',track_id=song))['job']
    def draft(job):
        return admin.json(api,dict(action='draft',track_id=job['track_id'],job_id=job['id']))
    def counts():
        with sqlite3.connect(site/'fixture.sqlite') as db:
            return (db.execute("SELECT COUNT(*) FROM song_lyrics_import_jobs").fetchone()[0],
                    db.execute("SELECT COUNT(*) FROM token_ledger WHERE source LIKE 'song-import:%'").fetchone()[0])

    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    login=page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
        data={'action':'login','email':'artist@example.invalid','password':'fixture-only-password'})
    assert login.ok
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    words=page.locator('[data-p=lyrics]')
    review=page.locator('#lyricsReview')
    use=page.locator('#lyricsUseDraft')
    rescan=page.locator('#lyricsRescan')
    def open_scan(song):
        page.goto(base+'/admin/?view=catalog&track='+song)
        expect(words).to_have_value(saved_text)
        page.once('dialog',lambda d:d.accept())
        page.click('#translateLyrics')
        expect(review.locator('input[name=lyricsPart]')).to_have_count(2,timeout=15000)
        expect(review).to_be_visible()
        expect(words).to_have_value(saved_text)
        assert saved(song)==saved_text

    open_scan('song-0')
    empty=prepare('song-0')
    data=draft(empty)
    assert empty['status']=='ready' and not data['lyrics'] and data['partial']
    assert data['silent_blocks']==[1,2] and [p['issue'] for p in data['sections']]==['empty','empty']
    assert all(not p['words'] and not p['text'] for p in data['sections'])
    expect(use).to_be_disabled()
    admin.json('admin/api/catalog.php',dict(id='song-0',lyrics_job_id=empty['id'],track={'lyrics':''}),422)
    open_scan('song-0')
    assert prepare('song-0')['id']==empty['id'] and len(calls())==2 and counts()==(1,2)
    check(True,'empty completed scans remain reviewable without replacing saved text or automatically charging again')

    open_scan('song-1')
    original=prepare('song-1')
    data=draft(original)
    assert original['status']=='ready' and data['partial'] and data['lyrics']==tail and data['silent_blocks']==[1]
    first,second=data['sections']
    assert first['part']==1 and first['issue']=='empty' and first['start_ms']==0 and first['end_ms']==60000
    assert second['part']==2 and not second['issue'] and second['text']==tail and second['words']>=6
    expect(use).to_be_enabled()
    review.locator('summary').click()
    expect(review.locator('details p')).to_have_text(tail)
    page.once('dialog',lambda d:d.accept())
    use.click()
    expect(words).to_have_value(tail)
    page.click('#lyricsRestore')
    expect(words).to_have_value(saved_text)
    check(len(calls())==4 and counts()==(2,4),'partial results show the missing minute and preserve the usable ending for review')

    request=dict(action='rescan',track_id='song-1',job_id=original['id'],parts=[1],confirmed=True)
    listener.json(api,request,403)
    admin.json(api,dict(request,confirmed=False),422)
    admin.json(api,dict(request,parts=[3]),422)
    part1=review.locator('input[name=lyricsPart][value="1"]')
    part2=review.locator('input[name=lyricsPart][value="2"]')
    expect(part1).to_be_checked()
    expect(part2).not_to_be_checked()
    page.click('#lyricsSelectAll')
    expect(part2).to_be_checked()
    page.click('#lyricsSelectAll')
    expect(rescan).to_be_disabled()
    part1.check()
    page.once('dialog',lambda d:d.dismiss())
    rescan.click()
    assert counts()==(2,4) and len(calls())==4 and saved('song-1')==saved_text
    check(True,'listeners, invalid selections and unconfirmed or cancelled repair cannot spend or create a new job')

    page.once('dialog',lambda d:d.accept())
    with page.expect_response(lambda r:r.url==base+'/'+api and r.request.method=='POST'
                              and r.request.post_data_json.get('action')=='rescan') as result:
        rescan.click()
    assert result.value.ok and result.value.request.post_data_json['parts']==[1]
    replacement=result.value.json()['job']
    assert replacement['id']!=original['id'] and replacement['total_chunks']==4 and replacement['completed_chunks']==1
    expect(page.locator('#lyricsStatus')).to_contain_text('All 4 parts processed',timeout=15000)
    recovered=prepare('song-1')
    final=draft(recovered)
    assert recovered['id']==replacement['id'] and recovered['status']=='ready' and not final['partial']
    assert [s['text'] for s in final['sections']]==repairs+[tail] and not final['silent_blocks']
    assert all(final['lyrics'].count(text)==1 for text in repairs+[tail])
    expect(words).to_have_value(final['lyrics'])
    assert saved('song-1')==saved_text
    windows=calls()[4:]
    assert len(windows)==3 and all(0<=a<b<=60000 and b-a<30000 for a,b in windows),windows
    assert windows[0][0]<=100 and windows[-1][1]>=59900 and all(
        a<c<b<d for (a,b),(c,d) in zip(windows,windows[1:])),windows
    check(counts()==(3,7),'only the selected minute is billed in three shorter overlapping clips and the ending is reused')

    page.click('#saveWithLyrics')
    expect(page.locator('#lyricsSaveError')).to_contain_text('Saved lyrics')
    assert saved('song-1')==final['lyrics'] and saved('song-0')==saved_text
    admin.json(api,request,422)
    assert prepare('song-1')['id']==recovered['id'] and draft(recovered)['lyrics']==final['lyrics']
    check(len(calls())==7 and counts()==(3,7),'save keeps the repaired draft and a stale rescan request cannot replay provider work')

    short=admin.json(api,dict(request,track_id='song-0',job_id=empty['id'],parts=[2],mix='original',sung_language='es'))['job']
    assert short['total_chunks']==2 and short['completed_chunks']==1
    admin.json(api,dict(action='pause',track_id='song-0',job_id=short['id']))
    assert prepare('song-0')['scan_options']==dict(mix='original',language='es')
    admin.json(api,dict(action='resume',track_id='song-0',job_id=short['id']))
    done=admin.json(api,dict(action='transcribe',track_id='song-0',job_id=short['id']))['job']
    assert done['status']=='ready' and counts()==(4,8) and len(calls())==8
    a,b=calls()[-1]
    assert 58000<=a<=58100 and 75900<=b<=76000
    partial=draft(done)
    assert partial['sections'][1]['sung_language']=='es' and partial['sections'][1]['mix']=='original'
    assert [s['issue'] for s in partial['sections']]==['empty','sparse']
    check(partial['lyrics']=='Second pass' and saved('song-0')==saved_text,
          'rescanning a short ending costs one request and sparse words remain available for review')

    # Confirm a deeper scan for just one weak minute. The short ending stays untouched.
    open_scan('song-0')
    assert counts()==(4,8)
    invalid=dict(request,track_id='song-0',job_id=done['id'])
    for bad in [dict(mix='url'),dict(sung_language='en,es'),dict(deep='1')]:
        admin.json(api,dict(invalid,**bad),422)
    assert counts()==(4,8)
    part2.uncheck()
    expect(page.locator('#lyricsSelection')).to_contain_text('3 OpenAI requests')
    page.select_option('#lyricsRescanMode','deep')
    page.select_option('#lyricsMix','original')
    page.select_option('#lyricsSungLanguage','en')
    expect(page.locator('#lyricsSelection')).to_contain_text('6 OpenAI requests · about 1:10')
    review.locator('.lyric-listen').first.click()
    expect(review.locator('audio')).to_have_attribute('src',re.compile(r'^\.\./api/media\.php\?id=M[A-F0-9]{20}#t=0,60$'))
    audition=dict(action='audition',track_id='song-0',job_id=done['id'],part=1)
    listener.json(api,audition,403)
    admin.json(api,dict(audition,part=999),422)
    sample=review.locator('.lyric-audition')
    sample.click()
    expect(sample).to_have_text(re.compile(r'Vocal focus (·|unavailable)'),timeout=15000)
    if 'unavailable' not in sample.inner_text():
        expect(review.locator('audio')).to_have_attribute('src',re.compile('^data:audio/wav;base64,UklGR'))
        expect(sample).to_contain_text('0:25 – 0:35')
    assert counts()==(4,8) and len(calls())==8
    check(True,'a ten-second focus audition has no provider, usage or job side effects')
    prompts=[]
    page.once('dialog',lambda d:(prompts.append(d.message),d.accept()))
    rescan.click()
    expect(page.locator('#lyricsStatus')).to_contain_text('All 7 parts processed',timeout=25000)
    assert len(prompts)==1 and '6 OpenAI requests' in prompts[0] and 'charges' in prompts[0]
    windows=calls()[8:]
    assert len(windows)==6 and windows[0][0]<=100 and windows[-1][1]>=59900
    assert all(0<=a<b<=60000 and b-a<=13000 for a,b in windows)
    assert all(a<c<b<d for (a,b),(c,d) in zip(windows,windows[1:]))
    result=draft(prepare('song-0'))
    assert result['previous_id']==done['id'] and result['partial']
    assert all(s['sung_language']=='en' and s['mix']=='original' and s['deep_requests']==1
               for s in result['sections'][:-1])
    assert result['sections'][-1]['text']=='Second pass'
    expect(words).to_have_value(saved_text)
    page.click('#lyricsPrevious')
    expect(review.locator('pre')).to_have_text('Second pass')
    assert saved('song-0')==saved_text and counts()==(5,14) and len(calls())==14
    check(True,'deep scan costs exactly the confirmed six clips, retains the ending and keeps prior words available without another provider call')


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
