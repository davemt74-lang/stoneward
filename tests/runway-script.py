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


def verify_cinema(site):
    result = json.loads(cli(site, r"""
        require_once SF_ROOT.'/api/runway-hero.php';
        $source='A musician in the background and a foreground man on the right. Monochrome hills with red roses. Print PRIVATE.';
        $script=['line'=>'How would the PRIVATE ending sound on a second listen?',
            'motionWriter'=>'local','motion'=>'PRIVATE','analysis'=>['description'=>$source]];
        $play=['user_id'=>1,'epoch'=>0,'first'=>'PRIVATE'];
        $brief=['format'=>'short','direction'=>['topic'=>'question','sourcing'=>'new'],
            'daypart'=>'evening','lyrics'=>'PRIVATE','previous_choice'=>'PRIVATE','pictureModel'=>'seedance2_6'];
        $plan=sf_runway_plan($script,$brief,$play,'banner','acoustic',true);
        $draft=sf_runway_plan($script+$plan['planning'],$plan['planning'],$play,'banner','acoustic',true);
        $alternates=[];
        foreach(['morning','night'] as $part)$alternates[]=sf_runway_atmosphere($plan+$script,['daypart'=>$part]);
        $alternates[]=sf_runway_atmosphere(['sha'=>'other']+$plan+$script,$brief);
        $alternates[]=sf_runway_atmosphere(['performance'=>['topic'=>'reflection']]+$plan+$script,$brief);
        $same=sf_runway_atmosphere(['line'=>'another message','analysis'=>['description'=>str_replace('PRIVATE','OTHER',$source)]]+$plan,$brief);
        sf_runway_ensure_dir();
        $state=[];
        foreach(['legacy'=>null,'flash'=>'seedance2_5_flash','standard'=>'seedance2_6'] as $id=>$model){
            file_put_contents(SF_RUNWAY_DIR.'/'.$id.'.mp4','mock');
            $shot=$plan;
            unset($shot['model']);
            if($model)$shot['model']=$model;
            $state['visuals'][$id]=$shot;
        }
        $pool=[];
        foreach(['gen4_turbo','seedance2_5_flash','seedance2_6'] as $model)
            $pool[]=array_keys(sf_runway_candidates($state,['model'=>$model]+$plan,[],null));
        foreach(array_keys($state['visuals']) as $id)unlink(SF_RUNWAY_DIR.'/'.$id.'.mp4');
        echo json_encode([$plan['prompt'],$plan['cinema'],$draft['cinema'],$draft['model'],$same,$alternates,$pool],JSON_THROW_ON_ERROR);
    """))
    prompt, cinema, revised, model, same, alternates, pool = result
    assert 'PRIVATE' not in json.dumps(result)
    assert 'distant ridges' in prompt and 'monochrome' in prompt.lower()
    assert 'Silent reaction' in prompt and 'no dialogue or music' in prompt and len(prompt) < 900
    assert model == 'seedance2_6' and pool == [['legacy'], ['flash'], ['standard']]
    assert cinema == revised == same and len({item['key'] for item in [cinema, *alternates]}) == 5
    for field in ('scenePrompt', 'portraitPrompt'):
        text = cinema[field]
        assert len(text) < 900 and '@artist' in text and 'on the right' in text
        assert cinema['atmosphere'] in text and 'red accents' in text and 'evening light' in text
    assert '@scene' not in cinema['scenePrompt'] and '@scene' in cinema['portraitPrompt']
    check(True, 'matched scene and portrait share only visual cues, and silent reuse respects the selected model')


def verify_conversation(site):
    generic = 'which moment would you play again for a friend?'
    choice = 'what caught your ear first, the lyrics or the melody?'
    take, _ = write(site, dict(lines=[generic, choice]), response_options=['Lyrics','Melody','Both'])
    assert take[3] == [choice, generic]
    take, _ = write(site, dict(lines=[generic, choice]), response_options=['Go acoustic','Turn it up'])
    assert take[3] == [generic, choice]
    write(site, dict(lines=[generic]), previous_choice='PRIVATE', response_options=['Lyrics','PRIVATE',['Melody']])
    assert 'PRIVATE' not in json.dumps(calls(site)) and 'response_options' not in calls(site)[0][1]
    focus = json.loads(cli(site, r"""
        require_once SF_ROOT.'/api/runway-hero.php';
        $ideas=[];
        foreach(SF_RUNWAY_RESPONSES as $key=>[, $answer]){
            $ideas[$key]=sf_runway_conversation_focus(['previous_choice'=>$answer,'lyrics'=>'PRIVATE']);
        }
        $unknown=sf_runway_conversation_focus(['previous_choice'=>'PRIVATE','song'=>'PRIVATE']);
        echo json_encode([$ideas,$unknown],JSON_THROW_ON_ERROR);
    """))
    assert len(set(focus[0].values())) == len(focus[0]) and 'PRIVATE' not in json.dumps(focus)
    assert 'image' in focus[0]['lyrics'] and 'hum' in focus[0]['melody']
    check(True, 'each answer changes the writing direction and a usable spoken choice takes priority')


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


def verify_extended(site):
    # Validate reusable topic, duration and privacy boundaries independently of paid media work.
    text = ('is there a place you picture when you hear Low Tide? '
            'The last part makes me wonder whether the person looking out over the water is arriving or saying goodbye.')
    assert 30 <= len(text.split()) + 1 <= 38
    def extended(answer_data, *, topic='auto', fmt='fifteen'):
        answer(site, openai=answer_data)
        data = {**brief, 'format':fmt, 'direction':dict(topic=topic, tone='curious',
                    camera='pull', sourcing='reuse', variety='high', internal='Never forward this')}
        (site/'script-input').write_text(json.dumps([first, data]))
        result = cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
            [$first,$b]=json_decode(file_get_contents(SF_ROOT.'/script-input'),true);
            $spec=sf_runway_format($b['format']);
            $b['max_characters']=$spec['maxCharacters']-2-sf_runway_length($first);
            $b['min_words']=$spec['minWords']-1;$b['max_words']=$spec['maxWords']-1;
            echo json_encode(sf_runway_write($b,[],$first),JSON_THROW_ON_ERROR);""")
        sent = calls(site)
        assert len(sent) == 1 and sent[0][1]['direction'] == dict(topic=topic,tone='curious')
        assert first not in json.dumps(sent, ensure_ascii=False) and 'Never forward' not in json.dumps(sent)
        return json.loads(result)
    chosen = extended({'lines':[text], 'motion':motion, 'topic':'reflection'})
    assert chosen[1] == text and chosen[5] == 'reflection' and chosen[2] == 'openai'
    assert '29 to 37 words' in (site/'writing-instructions').read_text()
    chosen = extended({'lines':[text], 'motion':motion, 'topic':'humor'}, topic='question')
    assert chosen[5] == 'question'
    chosen = extended({'lines':[text], 'topic':['bad']})
    assert len(chosen) == 5
    check(True, 'only an approved topic suggestion is accepted, manual direction wins and visual controls stay private')

    chosen = extended({'lines':['too short', 'word '*75, text], 'topic':'question'}, fmt='dynamic')
    assert chosen[3] == [text]
    assert '9 to 74 words' in (site/'writing-instructions').read_text()
    chosen = extended({'lines':[text], 'topic':'storytelling'}, fmt='thirty')
    assert chosen[2] == 'local' and 60 <= len(chosen[1].split()) + 1 <= 75
    check(True, 'dynamic scripts enforce both boundaries and a short provider response receives a full-length local alternative')

    matrix = json.loads(cli(site, """require_once SF_ROOT.'/api/runway-hero.php';
        $result=[];$first=str_repeat('A',24);
        foreach(SF_RUNWAY_FORMATS as $key=>$spec){
            foreach(array_keys(sf_runway_performances()) as $topic){
                foreach([1,2] as $sample){
                    $brief=['song'=>$sample===1?'Tide Song':str_repeat('An overlong title ',4),
                        'related_song'=>'Echoes of the River','format'=>$key,
                        'min_words'=>$spec['minWords']-1,'max_words'=>$spec['maxWords']-1,
                        'max_characters'=>$spec['maxCharacters']-26];
                    if($sample===1)$brief+=['lyrics'=>'Water over an old bridge', 'recent_lyrics'=>['A distant view across the river']];
                    $takes=sf_runway_local_conversation($brief,$first,$topic);
                    $result[$key][$topic][]=array_map(fn($take)=>sf_runway_narration($first,$take),$takes);
                }
            }
        }
        echo json_encode($result,JSON_THROW_ON_ERROR);"""))
    limits = dict(short=(10,13,100), long=(18,22,150), loop=(18,22,150),
                  fifteen=(30,38,260), twenty=(40,50,340), thirty=(60,75,510), dynamic=(10,75,510))
    assert set(matrix) == set(limits)
    for fmt, profiles in matrix.items():
        assert len(profiles) == 12
        lower, upper, cap = limits[fmt]
        for key, versions in profiles.items():
            for takes in versions:
                assert takes, (fmt, key)
                for take in takes:
                    assert lower <= len(take.split()) <= upper and len(take) <= cap, (fmt,key,take)
                    assert 'Water over an old' not in take and 'A distant view' not in take
    short, long = matrix['dynamic']['connection'][1][0], matrix['dynamic']['connection'][0][0]
    assert len(short.split()) < len(long.split()) and 'water' in long
    check(True, 'all 12 local topics fit every format with a long name, and shared imagery supports a richer dynamic script')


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
    bridge = write(site, None, expected=(), lyrics='The train moves east', recent_lyrics=['A railroad in the rain'],
                   expect_connection='Both this song and a recently heard song evoke a train.')[0]
    assert bridge[5] == 'connection' and 'a train' in bridge[1]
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
        verify_cinema(site)
        verify_conversation(site)
        verify_extended(site)
        verify_writer(site)
        with hero['server'](site) as base:
            verify_admin(site, base)
        verify_local(site)
