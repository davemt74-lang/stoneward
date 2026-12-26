"""Only synthetic text, silent audio and a disposable database. No provider access."""
import json
import runpy
import sqlite3
import subprocess
import tempfile
from pathlib import Path

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed, cli, check, php = (fixture[k] for k in ('seed', 'cli', 'check', 'PHP'))


def context(site, song='song-0', recent=()):
    code = """
    define('SF_ROOT',$argv[1]);
    require SF_ROOT.'/api/bootstrap.php';
    require SF_ROOT.'/api/streaming-catalog.php';
    require SF_ROOT.'/api/runway-song-context.php';
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $track=['id'=>$argv[2],'lyrics'=>'Never trust an old copy','title'=>'Stale title'];
    $result=sf_runway_song_context($track,$tracks,json_decode($argv[3],true,512,JSON_THROW_ON_ERROR));
    echo json_encode((object)$result,JSON_THROW_ON_ERROR);
    """
    result = subprocess.run([php, '-d', 'allow_url_fopen=0', '-d',
        'disable_functions=curl_init,curl_exec,stream_socket_client,fsockopen,pfsockopen',
        '-r', code, str(site), song, json.dumps(recent)], capture_output=True, text=True, check=True)
    assert not result.stderr, result.stderr
    return json.loads(result.stdout)


def verify(site):
    seed(site)
    catalog = site/'data/catalog.json'
    tracks = json.loads(catalog.read_text())
    tracks[0].update(lyrics='Inicio <b>de prueba</b>\nLínea final', genre='Acoustic', mood=['Quiet'],
                     lyrics_translations=[dict(language='French', text='Unapproved translation')])
    tracks[1].update(genre='ACOUSTIC', mood=['quiet'], lyrics='Another track')
    tracks[2].update(genre='Acoustic')
    catalog.write_text(json.dumps(tracks))
    cli(site, """
        foreach(['song-0','song-1'] as $id)sf_songbook_save([
            'track_id'=>$id,'language'=>'es','status'=>$id==='song-0'?'draft':'published',
            'sections'=>[['label'=>'Verse','start_line'=>1,'end_line'=>$id==='song-0'?2:1]],
            'annotations'=>[['line'=>1,'note'=>'Not a lyric']],'notes'=>'Private editor note'],1);
        sf_story_save(['entry_type'=>'track_story','title'=>'Hidden story','body_text'=>'Draft story',
            'entity_id'=>'song-0','status'=>'draft','featured'=>true],1);
        sf_story_save(['entry_type'=>'track_story','title'=>'Another song','body_text'=>'Wrong story',
            'entity_id'=>'song-1','status'=>'published'],1);
        sf_story_save(['entry_type'=>'essay','title'=>'Another essay','body_text'=>'Wrong type',
            'entity_type'=>'track','entity_id'=>'song-0','status'=>'published','featured'=>true],1);
    """)
    assert context(site) == {'related_song': tracks[6]['title']}
    assert context(site, recent={'song-6': False}) == {'related_song': tracks[8]['title']}
    assert context(site, recent={'song-6': True, 'song-8': True}) == {'related_song': tracks[1]['title']}
    assert context(site, song='song-3') == {}
    for hidden in ('hidden', 'hidden-release', 'private-master', 'absent'):
        assert context(site, song=hidden) == {}
    check(True, 'Only short exact playable titles are recommended, using release, shared tags and recent plays')

    cli(site, """
        $book=sf_songbook_get('song-0');$book['status']='published';sf_songbook_save($book,1);
        sf_story_save(['entry_type'=>'track_story','title'=>'Session','body_text'=>'Longer recording note',
            'summary'=>'A <i>public</i> summary','entity_id'=>'song-0','status'=>'published'],1);
    """)
    db = site/'fixture.sqlite'
    info = context(site)
    assert info == {'lyrics': 'Inicio de prueba\nLínea final', 'song_note': 'A public summary',
                    'related_song': tracks[6]['title']}, info
    check(True, 'Only approved original Songbook lines and the matching published track story enter the brief')

    with sqlite3.connect(db) as conn:
        conn.execute("UPDATE story_entries SET summary='',body_text=? WHERE slug='session'", ('界'*500,))
    tracks[0]['lyrics'] = 'Opening ' + 'α'*3000 + '\nMiddle ' + '界'*3000 + ' Ending'
    catalog.write_text(json.dumps(tracks))
    info = context(site)
    assert info['song_note'] == '界'*320
    text = info['lyrics']
    assert text.startswith('Opening ') and 'Middle ' in text and text.endswith(' Ending') and len(text) <= 4000
    check(True, 'Long songs retain beginning, middle and ending excerpts with Unicode-safe bounds')

    tracks[2]['lyrics'] = 'Start ' + 'λ'*1830 + ' Middle ' + '語'*1830 + ' Finish'
    for i in (3, 4, 5, 6, 8):
        tracks[i]['lyrics'] = f'Recent fixture {i}'
    tracks[5]['lyrics'] = tracks[4]['lyrics']
    catalog.write_text(json.dumps(tracks))
    cli(site, """
        foreach([2,3,4,5,6,8] as $i)sf_songbook_save(['track_id'=>"song-$i",'language'=>'en',
            'status'=>$i===3?'draft':'published',
            'sections'=>[['label'=>'Test','start_line'=>1,'end_line'=>1]]],1);
    """)
    flags = {'song-0': True, 'song-1': False, 'song-2': True, 'song-3': True,
             'song-4': True, 'song-5': True, 'song-6': True, 'song-8': 1, 'hidden': True}
    texts = context(site, recent=flags)['recent_lyrics']
    assert texts == context(site, recent=dict(reversed(list(flags.items()))))['recent_lyrics']
    assert texts[:2] == ['Recent fixture 4', 'Recent fixture 6'] and len(texts) == 3
    assert texts[2].startswith('Start ') and ' Middle ' in texts[2] and texts[2].endswith(' Finish')
    assert len(texts[2]) <= 1500
    assert 'recent_lyrics' not in context(site, recent={'song-1': 1, 'song-2': 'true', 'song-0': True})
    check(True, 'Only qualifying other plays contribute distinct public text, with no titles, IDs or chronology')
    flags = {f'song-{i}': True for i in (3, 4, 5, 7, 8, 2)}
    assert context(site, recent=flags)['recent_lyrics'] == ['Recent fixture 4', 'Recent fixture 8']
    with sqlite3.connect(db) as conn:
        conn.execute("UPDATE songbooks SET status='archived' WHERE track_id IN ('song-4','song-5')")
    assert context(site, recent=flags)['recent_lyrics'] == ['Recent fixture 8']
    flags = {f'song-{i}': True for i in (1, 2, 6, 8)}
    assert len(context(site, recent=flags)['recent_lyrics']) == 3
    check(True, 'Comparison reads check at most five eligible songs, exclude withdrawals and return at most three')

    with sqlite3.connect(db) as conn:
        conn.execute("UPDATE story_entries SET status='archived' WHERE slug='session'")
    tracks[0]['lyrics'] += '\nNew uncovered text'
    catalog.write_text(json.dumps(tracks))
    assert context(site) == {'related_song': tracks[6]['title']}
    check(True, 'Archived stories and Songbooks that fail the current publication checks are excluded')

    cli(site, """
        require_once SF_ROOT.'/api/song-moments-core.php';
        $lyric=['track_id'=>'song-0','kind'=>'lyric','status'=>'published','confirmed'=>true,
            'lyric_state'=>'approved','at_ms'=>100,'end_ms'=>1600,'body'=>'Public timing'];
        sf_song_moments_admin_save(1,$lyric);
        sf_song_moments_admin_save(1,['at_ms'=>2000,'end_ms'=>3100,'status'=>'draft','body'=>'Draft timing']+$lyric);
        sf_song_moments_admin_save(1,['kind'=>'note','body'=>'Not a lyric']+$lyric);
    """)
    assert context(site) == {'lyrics': 'Public timing', 'related_song': tracks[6]['title']}
    with sqlite3.connect(db) as conn:
        conn.execute("UPDATE song_timeline_moments SET source_annotation_id=99 WHERE body='Public timing'")
    assert 'lyrics' not in context(site)
    with sqlite3.connect(db) as conn:
        conn.execute("UPDATE song_timeline_moments SET source_annotation_id=0,lyric_state='unverified'")
    assert 'lyrics' not in context(site)
    with sqlite3.connect(db) as conn:
        conn.execute("UPDATE song_timeline_moments SET lyric_state='approved',source_fingerprint='stale'")
    assert 'lyrics' not in context(site)
    check(True, 'Only public, approved cues tied to the current listening copy can supply the fallback lyrics')

    tracks[6]['state'] = 'private'
    tracks[8]['title'] = tracks[0]['title'].upper()
    tracks[1]['title'] = 'https://example.invalid'
    catalog.write_text(json.dumps(tracks))
    assert context(site) == {'related_song': tracks[2]['title']}
    tracks[0]['state'] = 'private'
    catalog.write_text(json.dumps(tracks))
    assert context(site) == {}
    check(True, 'Withdrawal takes effect on the next draft and ambiguous or unsuitable titles are skipped')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as directory:
        verify(Path(directory))
