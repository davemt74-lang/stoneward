"""Live conversation, eligibility, ownership and shared credit accounting with intercepted providers."""
import json
import runpy
import tempfile
from pathlib import Path

suite = runpy.run_path(str(Path(__file__).with_name('runway-models.py')))
m = suite['m']
Client, api, quality, state, render = [suite[k] for k in ('Client', 'api', 'quality', 'state', 'render')]
settings = dict(action='settings', mode='cinematic', interactions=True, videoReplies=True,
                adaptive=True, confirmVideoReplies=True)


def configure(site, base):
    admin, listener = Client(base), Client(base)
    admin.login('artist')
    listener.login('listener')
    admin.json(m['admin_api'], m['settings'])
    runtime = site/'api/agent-runtime.php'
    content = runtime.read_text().replace("    $copy=$brief['liked_song']", """    if(isset($brief['listening_cues']))
        return $reply(json_encode(['reflection'=>'Try following the words into the next verse.']));
    if(isset($brief['transition'])&&!is_file(SF_ROOT.'/generic'))
        return $reply(json_encode(['line'=>'what image comes to mind when the next song begins?',
            'motion'=>'Track right as the camera reveals more of the hill.']));
    $copy=$brief['liked_song']""").replace("    $angle=$brief['liked_song']", """
    $copy='what caught your ear first, the lyrics or the melody?';
    $angle=$brief['liked_song']""")
    runtime.write_text(content)
    return admin, listener


def key(job, **kw):
    return dict(dict(id=job['id'], owner=2, action='conversation', turn=0, next='song-1'), **kw)


def playable(reply):
    assert reply['choices'][-1] == {'id': 'play', 'label': 'Play song'}, reply
    assert 'signals' not in reply and 'baseline' not in reply


def poll(site, client, ref):
    for _ in range(12):
        job = m['poll'](site, client, key(ref, action='message'))
        if job['state'] == 'ready':
            return job
    raise AssertionError(job)


def run(site, base, admin, user):
    default = admin.json(quality)['quality']['settings']
    assert not default['videoReplies'] and default['adaptive']
    admin.json(quality, dict(settings, confirmVideoReplies=False), 422)
    admin.json(quality, dict(settings, adaptive='false'), 422)
    admin.json(quality, settings)
    other = Client(base)
    other.login('listener')
    primary = render(site, user)
    playable(primary['dialogue'])
    assert primary['dialogue']['videoReplies']
    assert {'favorite', 'playlist', 'album'} <= {c['id'] for c in primary['dialogue']['actions']}
    initial = len(m['calls'](site))
    request = key(primary, choice='lyrics')
    other.json(api, request, 409)
    admin.json(api, dict(request, owner=1), 409)
    for change in [dict(choice='play'), dict(choice='invalid'), dict(text='also'), dict(next='hidden'), dict(turn='0')]:
        user.json(api, dict(request, **change), 422)
    user.json(api, key(primary, text='a'*281), 422)
    one = user.json(api, request)
    playable(one['dialogue'])
    assert 'job' not in one and 'image' in [row['id'] for row in one['dialogue']['choices']], one
    user.json(api, request, 409)
    same = user.json(api, key(primary, turn=1, text='I keep thinking about the lyrics'))
    assert not same['dialogue']['ready'] and 'job' not in same
    current = user.json(api, key(primary, action='message'))['job']['dialogue']
    assert current['turn'] == 2
    assert len(m['calls'](site)) == initial
    m['check'](True, 'live session, valid choices, next track, turn order, replay protection and new information required')
    submit = key(primary, turn=2, text='I imagine a picture of private-zebra-162')
    response = user.json(api, submit)
    assert response['dialogue']['ready'] and response['job']['bridge'], response
    job = response['job']
    assert job['stage'] == 'writing' and job['id'] != primary['id'] and job['seconds'] == 5
    user.json(api, submit, 409)
    for turn in range(3, 8):
        more = user.json(api, key(primary, turn=turn, text='The chorus and drums'))
        assert 'job' not in more
        playable(more['dialogue'])
    assert more['dialogue']['limit']
    user.json(api, key(primary, turn=8, text='Hello'), 422)
    assert state(site)['today'] == 2
    child = poll(site, user, job)
    assert child['bridge'] and 'dialogue' not in child and 'responses' not in child
    assert child['line'].startswith('Dave, ') and 'next song' in child['line'], child
    user.json(api, key(child, choice='lyrics'), 409)
    assert other.json(api, key(child, action='message'))['job']['state'] == 'still'
    assert {primary['id'], job['id']} == {x['id'] for x in user.json(api, dict(action='library', owner=2))['items']}
    brief = m['briefs'](site)[-1]
    assert brief['conversation_signals'] == ['Lyrics', 'An image'] and brief['transition'] and brief['related_song'], brief
    assert 'private-zebra' not in str(state(site)) + str(m['briefs'](site)) + str(m['calls'](site))
    assert 'Dave' not in str(brief) and 'song-0' not in str(brief)
    assert state(site)['engagement']['answered'] == 1
    m['check'](True,'two independent cues produce exactly one private video, fresh writing, speech, no recursion or stored transcript')
    second = render(site, other)
    assert 'An image' in m['briefs'](site)[-1]['conversation_signals']
    carry = m['briefs'](site)[-1]['listening_question']
    assert 'pulse' in carry and second['line'] == 'Dave, ' + carry
    assert len({a['track'] for a in second['actions']}) == 2 and second['dialogue']['message'].endswith('?')
    m['check'](True, 'the next real playback continues the latest cue even when the provider repeats the first line')
    other.json(api, key(second, text='I love the lyrics'))
    assert 'job' not in other.json(api, key(second, turn=1, text='An image'))
    admin.json(quality, dict(settings, videoReplies=False, interactions=False))
    other.json(api, key(second, turn=2, text='Acoustic'), 409)
    previous = len(m['calls'](site))
    m['cli'](site,"sf_privacy_save_profile(2,['listening_history_enabled'=>true,'personalization_enabled'=>false]);")
    assert not user.json(api, dict(action='library', owner=2))['items']
    assert len(m['calls'](site)) == previous
    m['check'](True,'preference continuity, prior cues alone do not purchase another take and disabled personalization hides private clips')


def cooldown(site, base, admin, user):
    for _ in range(2):
        job = render(site, user)
        for _ in range(2):
            user.json(api, key(job, action='engage', event='skipped'))
    for _ in range(2):
        start, event = m['record'](site, user)
        event('progress', 7.2, 7.2)
        for _ in range(2):
            assert user.json(api, start)['job']['state'] == 'still'
        event('complete', 14, 14)
    assert state(site)['today'] == 2
    primary = render(site, user)
    user.json(api, key(primary, choice='lyrics'))
    result = user.json(api, key(primary, turn=1, choice='image'))
    assert result['dialogue']['ready'] and 'job' not in result and state(site)['today'] == 3
    m['check'](True,'two distinct skips suppress the next two eligible songs. The default opt-out still allows conversation')


def budget(site, base, admin, user):
    admin.json(quality, settings)
    admin.json(m['admin_api'], dict(m['settings'], daily=1))
    primary = render(site, user)
    before = len(m['calls'](site))
    user.json(api, key(primary, choice='lyrics'))
    result = user.json(api, key(primary, turn=1, choice='image'))
    assert 'job' not in result and result['dialogue']['ready']
    assert len(m['calls'](site)) == before and state(site)['today'] == 1
    m['check'](True,'daily cap is shared by both stages and never blocks the next reply')


def interruption(site, base, admin, user):
    admin.json(quality, settings)
    job = render(site, user)
    before = state(site)
    user.json(api, key(job, choice='lyrics'))
    pending = user.json(api, key(job, turn=1, choice='image'))['job']
    admin.json(quality, dict(settings, videoReplies=False))
    calls = len(m['calls'](site))
    stopped = m['poll'](site, user, key(pending, action='message'))
    after = state(site)
    assert stopped['state'] == 'failed' and after['reserved'] == before['reserved'] and after['today'] == before['today']
    assert len(m['calls'](site)) == calls
    m['check'](True, 'turning off follow-ups before submission releases the entire pending hold without any paid call')


def generic(site, base, admin, user):
    admin.json(quality, settings)
    (site/'generic').touch()
    primary = render(site, user)
    user.json(api, key(primary, choice='lyrics'))
    child = user.json(api, key(primary, turn=1, choice='image'))['job']
    final = poll(site, user, child)
    assert final['bridge'] and 'picture' in final['line'] and m['briefs'](site)[-1]['related_song'] in final['line']
    assert 'melody' not in final['line'] and final['line'].endswith('?'), final
    m['check'](True, 'an unrelated writing response falls back to a cue-specific question about the selected next song')


def continuity(site, base, admin, user):
    admin.json(quality, settings)
    primary = render(site, user)
    for i, text in enumerate(['Why did you record the guitar?', 'Play a quiet song', 'OK', 'Lyrics and imagery']):
        result = user.json(api, key(primary, turn=i, text=text))
        assert 'job' not in result and not result['dialogue']['ready']
    assert state(site)['today'] == 1
    details = state(site)['threads'][primary['id']]['dialogue']
    assert details['signals'] == ['lyrics', 'image'] and set(details['evidence'].values()) == {4}
    runtime = site/'api/agent-runtime.php'
    runtime.write_text(runtime.read_text().replace("    $copy=$brief['liked_song']", """
    if(isset($brief['listening_question']))return $reply(json_encode([
        'lines'=>['what caught your ear first, the lyrics or the melody?',
                  'did the scene come from the tune or the words?'],
        'actions'=>[[],[['song'=>'S1','label'=>'Hear the tune','cue'=>'melody'],
                          ['song'=>'S2','label'=>'Hear the words','cue'=>'lyrics']]],
        'motion'=>'Move slowly to the left and reveal the hills.']));
    $copy=$brief['liked_song']"""))
    second = render(site, user)
    question = m['briefs'](site)[-1]['listening_question']
    assert 'picture' in question and 'scene' in second['line'], second
    assert [row['label'] for row in second['actions']] == ['Hear the tune', 'Hear the words']
    checks = json.loads(m['cli'](site, """
        require_once SF_ROOT.'/api/runway-hero.php';
        $s=sf_runway_read();
        $row=reset($s['journeys']);
        $d=$row['delivery'];
        $p=sf_runway_play($d['play']);
        $id=$p['track_id'];
        $carry=static fn($state,$play)=>sf_runway_follow_through($state,$play,$id,[$id=>[]]);
        $result=[$carry($s,$p)];
        foreach(['play_id'=>'other','user_id'=>1,'privacy_epoch'=>-1,'track_id'=>'other'] as $k=>$v)
            $result[]=$carry($s,[$k=>$v]+$p);
        $changed=$s;$changed['quality']['interactions']=false;$result[]=$carry($changed,$p);
        $changed=$s;$changed['jobs'][$d['job']]['libraryHidden']=true;$result[]=$carry($changed,$p);
        $changed=$s;$changed['threads'][$d['job']]['time']=time()-86401;$result[]=$carry($changed,$p);
        $changed=$s;$changed['journeys'][sf_runway_memory_key($p)]['delivery']['time']=time()-86401;
        $result[]=$carry($changed,$p);
        $result[]=sf_runway_reply_times(['time'=>time(),'signals'=>['lyrics','image'],
            'times'=>['lyrics'=>time()-31*86400,'image'=>time()]]);
        echo json_encode($result);
    """))
    assert checks[0] == question and not any(checks[1:-1]) and list(checks[-1]) == ['image'], checks
    m['check'](True, 'strong writer variation keeps its song plan, carry is private to one play and each cue expires independently')


def quick_to_chat(site, base, admin, user):
    admin.json(quality, settings)
    job = render(site, user)
    assert user.json(api, key(job, action='engage', event='answered', choice='lyrics'))['accepted']
    reply = user.json(api, key(job, choice='lyrics'))
    assert reply['dialogue']['turn'] == 1 and state(site)['engagement']['answered'] == 1
    next_video = user.json(api, key(job, turn=1, choice='image'))['job']
    assert next_video['bridge'] and state(site)['engagement']['answered'] == 1
    m['check'](True, 'continuing from a quick answer still counts one answered delivery')
    before = state(site)['today']
    user.json(api, dict(owner=2,action='journey',op='clear'))
    assert job['id'] not in state(site)['threads']
    user.json(api, key(job, choice='lyrics'))
    assert 'job' not in user.json(api, key(job, turn=1, choice='image'))
    assert state(site)['today'] == before
    m['check'](True, 'forgetting a conversation never authorizes a second paid reply')


if __name__ == '__main__':
    for test in [run, cooldown, budget, interruption, generic, quick_to_chat, continuity]:
        with tempfile.TemporaryDirectory() as directory:
            site = Path(directory)
            m['seed'](site)
            with m['server'](site) as base:
                test(site, base, *configure(site, base))
