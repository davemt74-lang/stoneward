"""A video owns the exact song choices returned with its accepted line. No external calls."""
import json
import re
import runpy
import tempfile
from pathlib import Path

script = runpy.run_path(str(Path(__file__).with_name('runway-script.py')))
hero, answer, calls, cli, check = [script[k] for k in ('hero', 'answer', 'calls', 'cli', 'check')]
endpoint = hero['admin_api']


def verify(site, base):
    admin = hero['Client'](base)
    admin.login('artist')
    body = dict(action='personal_draft', source='default', track='song-0', direction={'topic': 'question'})
    first = 'would you take another listen to the opening or ending?'
    second = 'what caught your ear first, the lyrics or the melody?'

    def job(payload):
        return admin.json(endpoint, payload)['job']

    def write(lines, plans):
        answer(site, openai={'motion':script['motion'], 'lines':lines, 'actions':plans})
        return job(body)

    def take(j, index):
        return job(dict(action='personal_take', id=j['id'], take=index, revision=j['revision']))

    # Probe the actual private brief and use its aliases as a text model would.
    initial = write([first], [])
    options = calls(site)[-1][1]['song_options']
    assert 2 <= len(options) <= 8 and all(re.fullmatch('S[1-8]', key) for key in options)
    assert all(set(v)=={'title','tags'} for v in options.values())
    assert all(t not in str(options) for t in ['Private song', 'Daily Delusions', 'Master only', 'song-',
                                              'arbitrary private content', 'user_id', 'http', 'storage/'])
    keys = {v['title']:k for k,v in options.items()}
    instructions = (site/'writing-instructions').read_text()
    assert '"actions"' in instructions and 'song_options' in instructions
    assert len(initial['actions'])==2
    check(True, 'writer receives bounded catalog aliases and controlled music cues only')

    def pick(title, label, cue='play'):
        return dict(song=keys[title], label=label, cue=cue)

    a = [pick('Earth Girl','Start at the opening','opening'), pick('Two Hands Up','Follow the fade','ending')]
    b = [pick('Paper Wings','Let words lead','lyrics'), pick('Walking Home','Follow that tune','melody')]
    # First take cannot survive format validation. The last one is promoted by the spoken question.
    selected = write(['too short', '“'+first+'”', second], [[],a,b])
    assert selected['line'].endswith(second),selected
    assert [v['label'] for v in selected['actions']]==[v['label'] for v in b]
    assert [v['track'] for v in selected['actions']]==['song-5','song-4']
    assert len(calls(site))==1
    other = take(selected,1)
    assert other['line'].endswith(first) and [v['label'] for v in other['actions']]==[v['label'] for v in a]
    assert take(other,0)['actions']==selected['actions']
    assert admin.json(endpoint)['studio']['personal']['job']['actions']==selected['actions']
    assert len(calls(site))==1 and not hero['calls'](site)
    check(True,'invalid, normalized and re-ranked takes keep their own links through switching and reload')

    current = admin.json(endpoint)['studio']['personal']['job']
    edited = job(dict(action='personal_edit',id=current['id'],revision=current['revision'],
                      line=current['line'].split(', ',1)[0]+', shall we play Westbound or The Last Light instead?',
                      prompt=current['prompt']))
    assert [v['track'] for v in edited['actions']]==['song-8','song-6'],edited
    assert take(edited,1)['actions']==other['actions'] and len(calls(site))==1
    check(True, 'manual rewrite replaces stale links with named titles and does not rewrite other takes')

    named='shall we play Paper Wings or Walking Home together next?'
    for invalid in [a, [b[0],b[0]], [dict(b[0],song='hidden'),b[1]], [dict(b[0],label='<i>Unsafe'),b[1]],
                    [dict(b[0],cue='electric'),b[1]], [dict(b[0],song=['S1']),b[1]], None]:
        resp = write([named],[invalid])
        assert [v['track'] for v in resp['actions']]==['song-5','song-4']
        assert all(v['label']=='Play' for v in resp['actions']),resp
    reversed_pair = write([named],[b[::-1]])
    assert [v['label'] for v in reversed_pair['actions']]==[v['label'] for v in b]
    assert not hero['calls'](site)
    check(True, 'named targets win in spoken order and malformed or contradictory button plans fail safely')

    album = [pick('Westbound','Go west'), pick('The Last Light','Follow the light')]
    for question in ['which track from this record would you play for a friend?',
                     'what would you play from Happier Than Hay after hearing this one?']:
        offered = write([question], [album])
        assert [row['label'] for row in offered['actions']] == ['Go west', 'Follow the light'], offered
        assert [row['track'] for row in offered['actions']] == ['song-8', 'song-6']
    check(True,'valid album choices keep the writer’s own labels and order')

    stable = json.loads(cli(site, """
        require_once SF_ROOT.'/api/runway-hero.php';
        $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
        $line='What would you play from this album next?';
        $matches=[];
        for($i=0;$i<24;$i++){
            $seed="album-$i";
            $archived=sf_runway_stage_actions(['play'=>$seed,'line'=>$line],'song-0',$tracks);
            $matches[]=count($archived)===2
                &&$archived===sf_runway_action_fallback($line,$tracks,'song-0',$seed,'Westbound')
                &&$archived===sf_runway_action_fallback($line,$tracks,'song-0',$seed,'The Last Light');
        }
        echo json_encode($matches);
    """))
    assert len(stable)==24 and all(stable), stable
    check(True,'reconstructed album choices keep the same order without the original listening context')

    data = json.loads(cli(site, """
        require_once SF_ROOT.'/api/runway-hero.php';
        $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
        $job=['id'=>'local','line'=>'Should we try another song tonight?'];
        $subset=array_intersect_key($tracks,array_flip(['song-0','song-2','song-3']));
        $subset['song-3']['teaser']=true;
        $one=sf_runway_stage_actions($job,'song-0',$subset);
        unset($subset['song-2']);
        echo json_encode([$one,sf_runway_stage_actions($job,'song-0',$subset)]);
    """))
    assert [c['track'] for c in data[0]]==['song-2'] and not data[1]
    check(True,'small catalogs never offer a teaser or duplicate the one eligible track')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        script['seed'](site)
        with hero['server'](site) as base:
            verify(site,base)
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)', (site/'php.log').read_text())
