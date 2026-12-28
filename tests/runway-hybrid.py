"""Artist and funded product share a single private take. No provider, money or media."""
import json, os, subprocess
from pathlib import Path

site=Path(os.environ.get('SF_STREAM_ROOT',Path(__file__).resolve().parents[1]))
php=os.environ.get('SF_TEST_PHP','php')
script=r"""
define('SF_ROOT',getcwd());
require SF_ROOT.'/api/runway-hero.php';
$offer=['brand'=>'Desert Coffee','product'=>'Sunrise blend','reward'=>'Save 10%',
    'mission'=>'An approved perk after the song','description'=>'Coffee from the valley.',
    'code'=>'private-redemption','url'=>'https://example.invalid/private',
    'decision'=>['theme'=>'music','campaign'=>['step'=>1,'total'=>2,'rewardNow'=>false,
      'objective'=>'Reach listeners','beat'=>'Hide a 90% discount in this shot.']]];
$early=sf_runway_gift_brief(['photos'=>1,'offer'=>$offer],$offer);
$offer['decision']['campaign']=['step'=>2,'total'=>2,'rewardNow'=>true,'objective'=>'Close the story','beat'=>'Pass the cup'];
$final=sf_runway_gift_brief(['offer'=>$offer],$offer);
$art=['lyrics'=>'A river behind the curtain of a violet morning',
    'recent_lyrics'=>['The sea beyond the glass of a distant lamp']];
$guide=sf_runway_gift_instructions($early+$art);
$camera=['performance'=>['camera'=>'track']];
$shots=[];
foreach([$early,$final] as $b)$shots[]=sf_runway_experience_plan($camera,$b+$art);
$examples=[];
foreach([true,false] as $intro)foreach(SF_RUNWAY_FORMATS as $id=>$format){
  foreach([[],['liked_song'=>true],['replay'=>true],['daypart'=>'night'],['daypart'=>'morning'],
      $art,['conversation_signals'=>['lyrics']]] as $signals){
    foreach(['Dave',str_repeat('z',24)] as $first){
        $b=($intro?$early:$final)+$signals+['min_words'=>$format['minWords']-1,'max_words'=>$format['maxWords']-1,
            'max_characters'=>$format['maxCharacters']-sf_runway_length($first)-2];
        $writer='mock';
        $lines=sf_runway_gift_lines(['Desert Coffee offers a free gift, what song next?'],$b,$first,$writer);
        $errors=[];
        if($writer!=='local'||sf_runway_takes($lines,$b,$first,$errors)!==$lines)
            throw new RuntimeException(json_encode([$id,$intro,$signals,$lines,$errors]));
        foreach($lines as $line){
            $voice=sf_runway_narration($first,$line);
            if(substr_count($voice,$first)!==1||!str_contains($line,'Desert Coffee')||!str_contains($line,'?')||
              (str_contains($line,'inbox')===$intro)||($intro&&sf_runway_commercial_claim($line)))
              throw new RuntimeException($voice);
        }
        if($id==='short'&&!$intro&&$first==='Dave')$examples[]=$lines[0];
    }
  }
}
$b=$final+['min_words'=>9,'max_words'=>12,'max_characters'=>94];
$good='Keep that rhythm? Save 10% with Desert Coffee. Check your inbox.';
$checks=[];
foreach([$good,'Save 10% with Desert Coffee. Check your inbox for details.',
    'Keep that rhythm? Save 20% with Desert Coffee. Check your inbox.',
    'What song next? Save 10% with Other Coffee. Check your inbox.',
    'Which song? Save 10% with Desert Coffee. Free shipping. Check your inbox.',
    'My favorite Desert Coffee! Save 10% in your inbox. Which song next?',
    'Which song, Dave? Save 10% with Desert Coffee. Check your inbox.',
    'What song next? Check your inbox for Desert Coffee. Save 10% today only.'] as $line){
    $writer='openai';
    $checks[]=sf_runway_gift_lines([$line],$b,'Dave',$writer)[0]===$line&&$writer==='openai';
}
$b['partnership']['brand']='The Long Valley Coffee and Tea Company';
$b['partnership']['reward']='Bring the whole family to the local cafe and enjoy two drinks for one';
$writer='local';
$long=sf_runway_gift_lines([],$b,'Dave',$writer)[0];
echo json_encode(compact('early','final','guide','shots','examples','checks','long'));
"""
if __name__=='__main__':
    raw=subprocess.run([php,'-r',script],cwd=site,capture_output=True,text=True)
    assert not raw.returncode and not raw.stderr,raw.stderr
    data=json.loads(raw.stdout)
    assert not data['early']['partnership']['campaign']['beat']
    assert not {'mission','description','reward'} & set(data['early']['partnership'])
    assert data['final']['partnership']['reward']=='Save 10%'
    assert all(k not in raw.stdout for k in ('private-redemption','example.invalid','violet morning','distant lamp'))
    assert 'water' in data['guide'] and 'next-song' in data['guide']
    print('PASS music guidance uses shared imagery without lyric excerpts, voucher codes or future terms')
    for index,shot in enumerate(data['shots']):
        still=shot['cinema']['scenePrompt']
        assert all(ref in still for ref in ('@artist','@product'))
        assert ('@listener' in still)==(index==0)
        for prompt in [still,shot['prompt']]:
            assert 'Desert Coffee' in prompt and 'Sunrise blend' in prompt
            assert '10%' not in prompt and len(prompt.encode('utf-16-le'))<=2000
        assert 'water' in shot['prompt']
        assert ('stays on the table' in shot['prompt'])==(index==0)
    print('PASS artist and product share one composition and a musical motion, with a handoff only in the finale')
    assert data['checks']==[True,False,False,False,False,False,False,False]
    assert len(set(data['examples']))>=5 and all('Save 10%' in line for line in data['examples'])
    assert 'The Long Valley Coffee and Tea Company' in data['long'] and 'inbox' in data['long']
    assert len(data['long'].split())<=12
    print('PASS each duration preserves the first name, musical question and sponsor, without invented or partial offers')
