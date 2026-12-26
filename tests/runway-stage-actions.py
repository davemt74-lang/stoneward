"""Catalog-authorized video song buttons, including older private replays. Local providers only."""
import json
import re
import runpy
import tempfile
from pathlib import Path


fixtures = runpy.run_path(str(Path(__file__).with_name('runway-responses.py')))
f, cli, seed, server, Client, stage, studio, check = [
    fixtures[key] for key in ('f', 'cli', 'seed', 'server', 'Client', 'stage', 'studio', 'check')]


def prepare(site):
    seed(site)
    cli(site, "require_once SF_ROOT.'/api/fulfillment-core.php';sf_fulfillment_ensure_schema();")
    path = site/'data/catalog.json'
    tracks = json.loads(path.read_text())
    tracks[2]['genre'] = 'acoustic'
    path.write_text(json.dumps(tracks))
    runtime = site/'api/agent-runtime.php'
    source = runtime.read_text()
    anchor = "    $copy=$brief['liked_song']"
    assert anchor in source
    runtime.write_text(source.replace(anchor, """
    $keys=[];
    foreach($brief['song_options'] as $key=>$song)$keys[$song['title']]=$key;
    if(is_file(SF_ROOT.'/album-only'))return $reply(json_encode([
        'motion'=>'The artist gestures toward the horizon.',
        'lines'=>['what would you play from Acoustic Demos after hearing this one?'],
        'actions'=>[[
            ['song'=>$keys['Earth Girl'],'cue'=>'play','label'=>'The first song'],
            ['song'=>$keys['Two Hands Up'],'cue'=>'play','label'=>'The second song']
        ]]
    ]));
    if(is_file(SF_ROOT.'/play-only'))return $reply(json_encode([
        'motion'=>'The artist gestures toward the horizon.',
        'lines'=>['should we try Earth Girl or Two Hands Up next?'],
        'actions'=>[[
            ['song'=>$keys['Earth Girl'],'cue'=>'play','label'=>'The first song'],
            ['song'=>$keys['Two Hands Up'],'cue'=>'play','label'=>'The second song']
        ]]
    ]));
    return $reply(json_encode([
        'motion'=>'The artist turns toward the microphone and leans in.',
        'lines'=>['would you follow the drums or the voice next?'],
        'actions'=>[[
            ['song'=>$keys['Earth Girl'],'cue'=>'rhythm','label'=>'Follow the drums'],
            ['song'=>$keys['Two Hands Up'],'cue'=>'voice','label'=>'Hear the voice']
        ]]
    ]));
    """+anchor))


def render(site, client):
    start, event = f['record'](site, client)
    event('progress', 7.2, 7.2)
    job = client.json(stage, start)['job']
    assert 'actions' not in job and job['state'] == 'queued', job
    request = dict(action='message', owner=start['owner'], id=job['id'])
    for _ in range(6):
        job = f['poll'](site, client, request)
        assert 'actions' not in job
        if job['state'] == 'waiting':
            break
    assert job['state'] == 'waiting', job
    event('complete', 14, 14)
    return client.json(stage, request)['job']


def exercise(site, base):
    pairs = json.loads(cli(site, """
        require_once SF_ROOT.'/api/runway-hero.php';
        $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
        foreach([['lyrics','image'],['melody','chorus'],['quiet','voice'],['opening'],['surprise'],['change']] as $signals){
            $q=sf_runway_carry_question($signals);
            $buttons=sf_runway_action_fallback($q,$tracks,'song-0','fixed');
            $answers=sf_runway_dialogue_start(['line'=>$q])['choices'];
            $rows[]=[array_column($buttons,'id'),array_slice(array_column($answers,'id'),0,2)];
        }
        echo json_encode($rows);
    """))
    expected_pairs = [['lyrics', 'melody'], ['opening', 'chorus'], ['voice', 'instruments'],
                      ['rhythm', 'melody'], ['opening', 'ending'], ['change', 'same']]
    assert pairs == [[pair, pair] for pair in expected_pairs], pairs
    check(True, 'carried questions use the two spoken alternatives for both song buttons and chat')

    admin, owner, second = [Client(base) for _ in range(3)]
    admin.login('artist')
    owner.login('listener')
    second.login('listener')
    admin.json(studio, f['settings'])
    fixtures['settings'](admin, True)
    owner.json(stage, dict(action='journey', owner=2, op='save', memory=True, preferences=[]))

    def library(client, uid=2):
        return client.json(stage, dict(action='library', owner=uid))['items']

    state = site/'storage/runway/index.json'

    def costs():
        data = json.loads(state.read_text())
        return data['reserved'], data['today'], f['calls'](site), f['briefs'](site), f['visions'](site)

    job = render(site, owner)
    expected = [
        dict(id='rhythm', label='Follow the drums', track='song-1', title='Earth Girl'),
        dict(id='voice', label='Hear the voice', track='song-2', title='Two Hands Up')
    ]
    assert job['actions'] == expected, job
    assert library(second)[0]['actions'] == expected
    assert not library(admin, 1)
    before = costs()
    vote = dict(action='engage', event='answered', id=job['id'], owner=2, cta=True,
                choice='rhythm', track='song-1')
    assert not second.json(stage, vote)['accepted']
    assert not admin.json(stage, dict(vote, owner=1))['accepted']
    for payload in (dict(choice=['rhythm']), dict(choice='voice'), dict(track='song-2'),
                    dict(track='hidden'), dict(track='song-3'), dict(track=['song-1'])):
        assert not owner.json(stage, dict(vote, **payload))['accepted']
    check(True, 'the exact cue and track pair require a completed playback and its signed-in session')

    # Unpublishing a destination revokes its link without replacing it under the recorded CTA.
    catalog = site/'data/catalog.json'
    saved = catalog.read_text()
    tracks = json.loads(saved)
    tracks[1]['state'] = 'private'
    catalog.write_text(json.dumps(tracks))
    assert library(second)[0]['actions'] == expected[1:]
    assert not owner.json(stage, vote)['accepted']
    catalog.write_text(saved)
    assert owner.json(stage, dict(action='engage', event='completed', id=job['id'], owner=2))['accepted']
    reply = owner.json(stage, vote)
    assert reply['accepted'] and reply['reply']['track'] == 'song-1'
    assert not owner.json(stage, vote)['accepted']
    assert library(second)[0]['actions'] == expected
    data = json.loads(state.read_text())
    receipt = data['responseReceipts'][job['id']]
    assert receipt['suggested'] == 'song-1' and receipt['events']['accept']
    assert data['engagement']['perChoice'] == {'rhythm': 1}
    assert {'label': 'The rhythm', 'source': 'Conversation'} in owner.json(
        stage, dict(action='journey', owner=2))['journey']['learning']
    assert all(s not in json.dumps(data['insights']) for s in ('Earth Girl', 'Follow the drums', 'song-1'))
    assert costs() == before
    check(True, 'withdrawn tracks vanish, late answers count once, and only the approved cue enters learning')

    # An older clip from a now-expired playback has a question but no stored choices.
    fixtures['settings'](admin, False)
    replay, = library(second)
    assert replay['actions'] == expected
    assert not {'interactive', 'responses', 'dialogue', 'engagement'}.intersection(replay)
    fixtures['settings'](admin, True)
    admin.json(studio, dict(f['settings'], mode='off'))
    data = json.loads(state.read_text())
    old = data['jobs'][job['id']]
    for field in ('actions', 'actionTrack', 'interactive'):
        old.pop(field, None)
    old['created'] -= 172800
    old['line'] = 'should we go acoustic next or turn it up a little?'
    state.write_text(json.dumps(data))
    before = costs()
    stamp = state.stat().st_mtime_ns
    replay, = library(second)
    assert replay['actions'] == [
        dict(id='acoustic', label='Go acoustic', track='song-2', title='Two Hands Up'),
        dict(id='electric', label='Turn it up', track='song-1', title='Earth Girl')
    ], replay
    assert not {'engagement', 'responses', 'dialogue', 'play', 'actionTrack'}.intersection(replay)
    assert state.stat().st_mtime_ns == stamp and costs() == before
    assert not second.json(stage, vote)['accepted']
    old['line'] = 'should we try Paper Wings or The Last Light next?'
    state.write_text(json.dumps(data))
    assert [row['track'] for row in library(owner)[0]['actions']] == ['song-5', 'song-6']
    assert costs() == before

    # Two answers can both be simple plays. The track disambiguates them, and
    # choosing one does not overwrite the listener's earlier musical preference.
    admin.json(studio, f['settings'])
    (site/'play-only').touch()
    direct = render(site, owner)
    assert [action['id'] for action in direct['actions']] == ['play', 'play']
    assert 'The rhythm' in f['briefs'](site)[-1]['conversation_signals']
    reply = owner.json(stage, dict(vote, id=direct['id'], choice='play'))
    assert reply['accepted'] and 'reply' not in reply
    data = json.loads(state.read_text())
    assert data['responseReceipts'][direct['id']]['suggested'] == 'song-1'
    assert [row['choice'] for row in data['answers'].values()] == ['rhythm']
    check(True, 'two direct play buttons remain distinct and preserve the prior approved musical preference')

    # A primary automatic video always gets matching song links, even with replies off.
    fixtures['settings'](admin, False)
    releases = site/'data/releases.json'
    albums = json.loads(releases.read_text())
    albums[0]['title'] = 'Acoustic Demos'
    releases.write_text(json.dumps(albums))
    tracks = json.loads(saved)
    tracks[8]['state'] = 'private'
    catalog.write_text(json.dumps(tracks))
    (site/'album-only').touch()
    album = render(site, owner)
    assert album['line'] == 'Dave, what would you play from Acoustic Demos after hearing this one?', album
    brief = f['briefs'](site)[-1]
    assert sum('same album' in s['tags'] for s in brief['song_options'].values()) == 2
    assert not {'previous_choice', 'conversation_signals', 'response_options'}.intersection(brief)
    assert not {'dialogue', 'interactive', 'responses'}.intersection(album)
    pair = album['actions']
    assert {a['track'] for a in pair} == {'song-6', 'song-7'}, pair
    assert [a['label'] for a in pair] == ['Play', 'Play']
    answer = dict(vote, id=album['id'], choice=pair[0]['id'], track=pair[0]['track'])
    assert not owner.json(stage, answer)['accepted']
    disabled = json.loads(state.read_text())
    assert data['answers'] == disabled['answers']
    assert data['engagement']['perChoice'] == disabled['engagement']['perChoice']
    assert data.get('conversationMemory') == disabled.get('conversationMemory')
    assert data.get('cadence') == disabled.get('cadence')
    assert disabled['jobs'][album['id']]['actions'] == pair
    check(True, 'replies off keeps prompt song choices while disabling replies and conversation learning')

    def replay_actions():
        return next(row['actions'] for row in library(second) if row['id'] == album['id'])

    before = costs()
    assert replay_actions() == pair
    archived = disabled['jobs'][album['id']]
    archived['created'] -= 172800
    for field in ('actions', 'actionTrack', 'interactive'):
        archived.pop(field, None)
    state.write_text(json.dumps(disabled))
    assert replay_actions() == pair
    for legacy in ([], expected):
        archived['actions'] = legacy
        state.write_text(json.dumps(disabled))
        assert replay_actions() == pair
    archived['actions'] = [dict(pair[0], track=[]), dict(pair[1], id=[])]
    state.write_text(json.dumps(disabled))
    assert not replay_actions()
    archived['actions'] = pair
    state.write_text(json.dumps(disabled))
    tracks[6]['state'] = 'private'
    catalog.write_text(json.dumps(tracks))
    assert [a['track'] for a in replay_actions()] == ['song-7']
    tracks[7]['state'] = 'private'
    catalog.write_text(json.dumps(tracks))
    assert not replay_actions()
    archived.pop('actions')
    state.write_text(json.dumps(disabled))
    assert not replay_actions() and costs() == before
    fixtures['settings'](admin, True)
    assert not owner.json(stage, answer)['accepted']
    check(True, 'older missing, empty and mispaired plans resolve within the named album without paid calls')
    owner.json('api/privacy.php', dict(action='clear_history', confirmed=True))
    assert not library(second)
    check(True, 'legacy questions and named songs work on private replays without rendering or retaining revoked access')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        prepare(site)
        with server(site) as base:
            exercise(site, base)
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)', (site/'php.log').read_text())
