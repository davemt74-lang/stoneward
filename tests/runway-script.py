"""Personal narration and motion selection with a disposable site and simulated model traffic."""
import json
import re
import runpy
import tempfile
from pathlib import Path

hero = runpy.run_path(str(Path(__file__).with_name('runway-hero.py')))
cli, check, Client = (hero[k] for k in ('cli', 'check', 'Client'))
motion = 'A faint reflection moves across the water.'
line = 'what brought you back to Low Tide this morning?'
brief = dict(song='Low Tide', album='Coastal Light', scene='Acoustic', locale='en-US', daypart='morning',
             liked_song=False, liked_album=False, replay=False, recently_viewed='none', other_recent_songs=0,
             format='short', shot_seconds=5, min_words=9, max_words=12)
first = 'Zélie'
long_first = 'Éléonore-Marie-Christine'
long_title = 'An unusually long title with many words and no room left for a greeting'


def seed(site, *, intercept_request=None):
    hero['prepare'](site, intercept_request=intercept_request)
    runtime = site/'api/agent-runtime.php'
    source = runtime.read_text()
    start = source.index('\n', source.index('function sf_http_json(')) + 1
    runtime.write_text(source[:start] + r"""
    $name=match($url){
        'https://api.openai.com/v1/responses'=>'openai',
        'https://api.anthropic.com/v1/messages'=>'anthropic',
        default=>'unexpected'
    };
    $body=$name==='openai'?$payload['input'][0]['content']:$payload['messages'][0]['content'];
    $vision=is_array($body)&&count($body)===2;
    $brief=$vision?null:json_decode(is_array($body)?$body[0]['text']:$body,true);
    if(!$vision)file_put_contents(SF_ROOT.'/writing-instructions',$payload['instructions']??$payload['system']);
    file_put_contents(SF_ROOT.'/script-calls',json_encode([$name,$brief])."\n",FILE_APPEND);
    $response=json_decode(file_get_contents(SF_ROOT.'/script-answers'),true)[$name]??401;
    if(is_int($response))throw new SfProviderHttpError('private-provider-response',$response);
    $text=$vision?'Sunlight reflects on the water.':(is_string($response)?$response:json_encode($response));
    return $name==='openai'?['output_text'=>$text]:['content'=>[['type'=>'text','text'=>$text]]];
    """ + source[start:])
    cli(site, """sf_ai_save_provider('openai',['enabled'=>true,'api_key'=>'fixture-text-key','model'=>'gpt-4.1-mini']);
        sf_ai_save_provider('runway',['enabled'=>true,'api_key'=>'key_'.str_repeat('a',128)]);""")


def answer(site, **responses):
    (site/'script-answers').write_text(json.dumps(responses))
    (site/'script-calls').write_text('')
    (site/'storage/runway/diagnostics.json').unlink(missing_ok=True)


def calls(site):
    return [json.loads(s) for s in (site/'script-calls').read_text().splitlines()]


def safe_speech(name, text, legacy=False):
    assert text.startswith(name + ', ') and len(text) <= (50 if legacy else 100), text
    continuation = text[len(name) + 2:]
    assert (2 if legacy else 10) <= len(text.split()) <= 13, text
    assert not re.search(r'https?:|www\.|[<>{}\[\]@]|^(hey|hello|hi)\b|suits you|thanks for this morning',
                         continuation, re.I), text


def check_shot(prompt):
    assert motion in prompt and re.search(r'\bripples\b', prompt, re.I), prompt
    assert 'camera' in prompt and '5-second' in prompt
    assert 'Sunlight reflects on the water.' not in prompt and 'nods' not in prompt


def write(site, response, *, name=first, expected=('openai',), expect_connection='', legacy=False, **signals):
    answer(site, openai=response)
    data = {**brief, **signals}
    if legacy:
        for key in ('min_words', 'max_words', 'format', 'shot_seconds'):
            del data[key]
    data['max_characters'] = (50 if legacy else 100) - len(name + ', ')
    (site/'script-input').write_text(json.dumps([name, data]))
    result = cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
        [$first,$brief]=json_decode(file_get_contents(SF_ROOT.'/script-input'),true);
        $connection='';
        $result=sf_runway_write($brief,[],$first,$connection);
        $spoken=sf_runway_narration($first,$result[1]);
        echo json_encode([$result,$spoken,$connection,sf_runway_debug_rows()],JSON_THROW_ON_ERROR);""")
    chosen, spoken, connection, events = json.loads(result)
    assert connection == expect_connection, connection
    assert tuple(p for p, _ in calls(site)) == expected, calls(site)
    assert name not in json.dumps(calls(site), ensure_ascii=False)
    assert all(b['max_characters'] == data['max_characters'] for _, b in calls(site))
    safe_speech(name, spoken, legacy)
    for take in chosen[3]:
        safe_speech(name, name + ', ' + take, legacy)
    assert 10 <= len(chosen[0]) <= 180
    assert events and all(e['stage'] == 'script' and len(e['message']) <= 250 for e in events)
    private = [name, motion, line, *chosen[3], 'Low Tide', 'private-provider-response', 'fixture-text-key', 'fixture.invalid',
               'azure panel', 'grey curtains', 'opposite directions']
    assert not any(s in json.dumps(events, ensure_ascii=False) for s in private), events
    return chosen, events


def verify_writer(site):
    old = 'glad you came back to Low Tide.'
    chosen, _ = write(site, {'motion': motion, 'line': old}, legacy=True)
    assert chosen == [motion, old, 'openai', [old], 'openai'], chosen
    check(True, 'legacy motion and line survive intact with the account name added locally')

    detail = 'what detail did you notice in Low Tide on your second listen?'
    assert len((first + ', ' + detail).split()) == 13
    chosen, _ = write(site, {'motion': motion, 'lines': [old, detail]}, replay=True)
    assert chosen[1] == detail and chosen[3] == [detail], chosen
    check(True, 'modern briefs keep a complete 13-word thought and reject undersized takes')

    short = 'which moment would you share with a friend first?'
    longest = 'quel souvenir de cette traversée garderas-tu après la toute dernière note?'
    assert len(long_first + ', ' + longest) == 100
    chosen, events = write(site, {'motion': motion, 'lines': [longest + '!', longest]}, name=long_first, locale='fr')
    assert chosen == [motion, longest, 'openai', [longest], 'openai'], chosen
    assert any('character limit' in e['message'] for e in events)
    chosen, _ = write(site, {'motion': motion, 'lines': [long_title, short, short, line]})
    assert chosen[1] == short and chosen[3] == [short, line], chosen
    check(True, 'one call keeps exactly 100 Unicode characters including the name and rejects 101')

    chosen, _ = write(site, {'motion': 'x', 'line': line})
    assert chosen[0] != 'x' and chosen[1:] == [line, 'openai', [line], 'local'], chosen
    invalid = [long_title, 'one two three four five six seven eight nine ten eleven twelve thirteen',
               'visit https://fixture.invalid', '[name]']
    chosen, events = write(site, {'motion': motion, 'lines': invalid})
    assert chosen[0] == motion and chosen[2] == 'local' and chosen[4] == 'openai', chosen
    assert chosen[1] not in invalid and any(e['level'] == 'warning' for e in events)
    assert any('word limit' in e['message'] for e in events)
    check(True, 'valid speech or motion is retained independently when its companion is unusable')

    unsafe = ['www.fixture.invalid', 'https://fixture.invalid', '{first_name}', '[First Name]', first + ',',
              'Hello,', 'Hey,', '<break/>', 'first@fixture.invalid']
    for candidate in unsafe:
        candidate += ' ' + line
        chosen, _ = write(site, {'motion': motion, 'lines': [candidate, line]})
        assert chosen[3] == [line], chosen
    for invalid in ['private-provider-response', {'motion': None, 'lines': [False, None, '{}']}]:
        chosen, events = write(site, invalid)
        assert chosen[2] == chosen[4] == 'local' and any(e['level'] == 'warning' for e in events)
    check(True, 'unsafe takes, duplicate greetings and invalid responses leave usable private narration')

    # Synthetic fixture text only. The opening, punctuation and case can change without making a quote safe.
    current = 'The azure panel opens at sundown.'
    previous = 'Two grey curtains close at sunrise.'
    bridge = 'Both scenes mark a change in daylight, in opposite directions.'
    original = 'one scene opens, the other closes. Which change feels bigger?'
    response = {'motion': motion, 'connection': bridge,
                'lines': ['listen for this image. ' + current,
                          'notice those GREY curtains, close at dawn in the other scene.', original]}
    chosen, _ = write(site, response, lyrics=current, recent_lyrics=[previous], expect_connection=bridge)
    assert chosen[3] == [original], chosen
    write(site, response, lyrics=current)
    write(site, {**response, 'connection': previous}, lyrics=current, recent_lyrics=[previous])
    check(True, 'quotes and four-word fragments are excluded, and only a new two-song connection is retained')

    chosen, events = write(site, 401)
    assert chosen[2] == 'local' and sum(e['http'] == 401 for e in events) == 1
    cli(site, """sf_ai_save_provider('anthropic',['enabled'=>true,'api_key'=>'fixture-claude-key']);
        sf_ai_save_routing(['preferred_llm'=>'anthropic','fallback_enabled'=>true]);""")
    chosen, events = write(site, {'motion': motion, 'line': line}, expected=('anthropic', 'openai'))
    assert chosen[:3] == [motion, line, 'openai'] and sum(e['http'] == 401 for e in events) == 1
    check(True, 'authorization failures are logged without private content or retries of the failed provider')


def verify_admin(site, base):
    cli(site, """sf_ai_save_routing(['preferred_llm'=>'anthropic','fallback_enabled'=>true]);
        sf_db()->exec("UPDATE users SET display_name='Zélie Taylor' WHERE id=1");""")
    admin = Client(base)
    admin.login('artist')
    continuation = 'in Daily Delusions, what stayed with you after the last line?'
    answer(site, anthropic=401, openai={'motion': motion, 'lines': [long_title, continuation]})
    endpoint = hero['admin_api']
    job = admin.json(endpoint, {'action': 'personal_draft', 'track': 'song-0', 'source': 'default'})['job']
    assert job['state'] == 'draft' and job['writer'] == 'openai' and job['line'] == first + ', ' + continuation
    check_shot(job['prompt'])
    assert not hero['calls'](site)
    assert calls(site)[:2] == [['anthropic', None], ['openai', None]]
    assert len(calls(site)) == 3 and calls(site)[2][0] == 'openai'
    assert calls(site)[2][1]['banner_description'] == 'Sunlight reflects on the water.'
    assert calls(site)[2][1]['max_characters'] == 100 - len(first + ', ')
    instructions = (site/'writing-instructions').read_text()
    assert first not in instructions and '9 to 12 words' in instructions
    assert 'recent_lyrics' in instructions and 'banner_description' in instructions
    assert first not in job['prompt'] and continuation not in job['prompt']
    assert first not in json.dumps(calls(site), ensure_ascii=False)
    state = admin.json(endpoint)['studio']
    assert state['personal']['job']['line'] == job['line'] and not state['reserved'] and not state['today']
    check(True, 'the writer skips the provider that rejected banner authentication and uses the image description')
    check(True, 'a named draft survives reload before confirmation with no Runway calls or reservations')


def verify_local(site):
    cli(site, """sf_ai_save_provider('openai',['clear_key'=>true]);
        sf_ai_save_provider('anthropic',['clear_key'=>true]);""")
    def local(**signals):
        chosen, _ = write(site, None, expected=(), **signals)
        assert chosen[2] == chosen[4] == 'local'
        return chosen[1]
    favorite = local(liked_song=True)
    replay = local(replay=True)
    album = local(liked_album=True)
    assert len({favorite, replay, album}) == 3, (favorite, replay, album)
    assert local(song=long_title) != local(song=long_title, daypart='night')
    local(song=long_title, name=long_first, replay=True)
    local(song='https://fixture.invalid', liked_song=True)
    assert not hero['calls'](site)
    check(True, 'local voice lines reflect favorites, replays, albums and daypart and fit a long name')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site = Path(tmp)
        seed(site)
        verify_writer(site)
        with hero['server'](site) as base:
            verify_admin(site, base)
        verify_local(site)
