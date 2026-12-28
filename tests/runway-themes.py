"""Check recent-song context and voice variation using silent plays on an isolated site."""
import json
import runpy
import tempfile
from pathlib import Path

script = runpy.run_path(str(Path(__file__).with_name('runway-script.py')))
messages = runpy.run_path(str(Path(__file__).with_name('runway-messages.py')))
hero = script['hero']
Client, cli, server, check = [hero[k] for k in ('Client', 'cli', 'server', 'check')]
api = messages['api']


def verify(site, base):
    admin, user = Client(base), Client(base)
    admin.login('artist')
    user.login('listener')
    admin.json(hero['admin_api'], messages['settings'])
    # There is no funded partnership in this isolated, simulated provider fixture.
    admin.json(hero['admin_api'], dict(action='listener_settings', format='short',
                                        enabled=True, confirmed=True, sponsoredOnly=False))
    # Each line is synthetic test data. An unplayed release, a skim, a draft and another account are excluded.
    catalog = site/'data/catalog.json'
    songs = json.loads(catalog.read_text())
    examples = ['A red boat entering the harbor.', 'A small train leaving the station.',
                'An old car on the road.', 'Another train leaves a distant city.', 'Incomplete draft.',
                'Brief start only.', 'No history entry.']
    for i, text in enumerate(examples):
        songs[i]['lyrics'] = text
    songs[0]['duration'] = 14
    catalog.write_text(json.dumps(songs))
    cli(site, """
        for($i=0;$i<7;$i++)sf_songbook_save(['track_id'=>"song-$i",'language'=>'en',
            'status'=>$i===4?'draft':'published','sections'=>[['label'=>'Text','start_line'=>1,'end_line'=>1]]],1);
        sf_story_save(['entry_type'=>'track_story','title'=>'Location','summary'=>'Recorded in a boathouse.',
            'body_text'=>'The artist recorded beside the water.','entity_id'=>'song-0','status'=>'published'],1);
        sf_db()->exec("UPDATE users SET display_name='River Parker' WHERE id=2");
        sf_listen_record(2,'fixture-owner','song-1','complete',76,76);
        sf_listen_record(2,'fixture-owner','song-2','pause',40,76);
        sf_listen_record(1,'fixture-elsewhere','song-3','complete',76,76);
        sf_listen_record(2,'fixture-owner','song-4','complete',76,76);
        sf_listen_record(2,'fixture-owner','song-5','start',0,76);
    """)
    lines = ['a train leaves while a boat arrives. Which feels like coming home?',
             'I recorded this song in a boathouse. Can you hear it?',
             'would you play this journey again, or follow the train?']
    link = 'Arriving and leaving give the journeys different endings.'
    script['answer'](site, openai={'motion':script['motion'], 'connection':link, 'lines':lines})

    def listen(client):
        start, event = messages['record'](site, client)
        event('progress', 7.2, 7.2)
        job = client.json(api, start)['job']
        assert job['state'] == 'queued', job
        req = dict(action='message', owner=start['owner'], id=job['id'])
        for _ in range(5):
            job = messages['poll'](site, client, req)
            if job['state'] == 'waiting':
                break
        assert job['state'] == 'waiting' and 'line' not in job
        event('complete', 14, 14)
        return client.json(api, req)['job']['line']

    heard = listen(user)
    assert heard == 'River, ' + lines[0] and len(heard.split()) == 13
    brief = script['calls'](site)[-1][1]
    assert brief['max_characters'] == 100 - len('River, ')
    assert brief['banner_description'] == 'Sunlight reflects on the water.'
    video, speech = [body for _, body in hero['calls'](site) if body]
    script['check_shot'](video['promptText'])
    assert video['duration'] == 5 and 'River' not in video['promptText']
    assert speech['promptText'] == heard and lines[0] not in video['promptText']
    assert admin.json(hero['admin_api'])['studio']['reserved'] == 27
    assert brief['lyrics'] == examples[0] and sorted(brief['recent_lyrics']) == sorted(examples[1:3])
    assert brief['song_note'] == 'Recorded in a boathouse.'
    assert brief['related_song'] in {songs[k]['title'] for k in [6,8]}
    assert all(t not in json.dumps(brief) for t in ['River', 'Parker', 'fixture-owner', 'song-0', *examples[3:]])
    check(True, 'automatic delivery combines current lyrics with public recent plays, a story and a playable recommendation')
    assert listen(user) == 'River, ' + lines[1]
    assert listen(admin) == 'Artist, ' + lines[0]
    assert script['calls'](site)[-1][1]['recent_lyrics'] == [examples[3]]
    check(True, 'repeat plays prefer another take for the same listener without affecting another account')
    stored = (site/'storage/runway/index.json').read_text()
    diagnostics = json.dumps(admin.json('admin/api/runway-debug.php')['report'])
    paid = json.dumps(hero['calls'](site))
    assert all(t not in stored + diagnostics + paid for t in examples + [link, 'Recorded in a boathouse.'])
    assert all(t not in diagnostics for t in lines + ['River', 'Parker'])
    check(True, 'no source lyrics, story text, listening context or comparison sent as Runway fields or cached in automatic jobs')
    cli(site, """sf_personalization_clear_track_history(2,'song-1');
        $book=sf_songbook_get('song-2');$book['status']='draft';sf_songbook_save($book,1);""")
    listen(user)
    assert not script['calls'](site)[-1][1].get('recent_lyrics')
    check(True, 'clearing a play or withdrawing lyrics immediately removes its influence from future briefs')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        script['seed'](site)
        with server(site) as base:
            verify(site, base)
