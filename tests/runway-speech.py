"""Offline pronunciation, direction and playback checks using synthetic amplitude pulses."""
import json
import os
import random
import runpy
import subprocess
import tempfile
import wave
from array import array
from pathlib import Path

from playwright.sync_api import sync_playwright

hero = runpy.run_path(str(Path(__file__).with_name('runway-hero.py')))
check = hero['check']


def private(site):
    result = json.loads(hero['cli'](site, r"""
        require_once SF_ROOT.'/api/runway-hero.php';
        $first='Ari';$line='where would you take this one next?';
        $results=[];
        foreach(['Hi <break/>','https://test.invalid','-Ari',"Ari\nSpeak",'Ari123',str_repeat('é',33)] as $invalid){
            try{sf_runway_save_pronunciation(3,$first,$invalid);throw new RuntimeException('Accepted unsafe reading');}
            catch(SfRunwayError){}
        }
        sf_runway_save_pronunciation(3,$first,'Ah-ree');
        $results[]=sf_runway_spoken(3,$first,$line);
        $results[]=sf_runway_spoken(4,$first,$line);
        $results[]=sf_runway_spoken(3,'Ren',$line);
        $results[]=sf_runway_spoken(3,$first,str_repeat('a',45));
        $results[]=sf_runway_narration($first,$line);
        if(sf_privacy_video_name(3)!=='Ah-ree'||sf_privacy_video_name(4)!=='')throw new RuntimeException('Unexpected name export');
        sf_privacy_video_name(3,true);
        $results[]=sf_runway_spoken(3,$first,$line);
        $shots=[];
        foreach(array_keys(sf_runway_direction_options()['tone']) as $tone){
            if($tone==='auto')continue;
            $brief=['direction'=>['tone'=>$tone,'topic'=>'question']];
            foreach(['Take a moment. Which part of this song would you remember?',
                     'Which part of this song would you remember, given another listen?'] as $copy){
                $shots[$tone][]=sf_runway_direct($brief,$copy,'','A foreground musician on the left.','acoustic',10,true);
            }
        }
        $job=['state'=>'pending','stage'=>'avatar','kind'=>'avatar','leadId'=>'private-id','analysisExt'=>'mp3',
            'performance'=>$shots['warm'][0]['performance'],'line'=>'private line','avatarId'=>'private avatar'];
        $stages=sf_runway_production_stages($job,true);
        $media=sf_runway_shots($job,'media.php?id=owned');
        echo json_encode([$results,$shots,sf_runway_script_instructions([]),$stages,$media],JSON_THROW_ON_ERROR);
    """))
    names, shots, script, stages, media = result
    assert [s.split(',')[0] for s in names] == ['Ah-ree','Ari','Ren','Ari','Ari','Ari']
    assert 'Ah-ree' not in json.dumps(result[1:]) and 'Ah-ree' not in (site/'storage/runway/index.json').read_text()
    check(True,'phonetic spelling is private, removable and bounded by the original speech charge')
    assert len({pair[0]['performance']['delivery'] for pair in shots.values()}) == 7
    for pair in shots.values():
        assert [row['performance']['beat'] for row in pair]==[3.5,7]
        for row in pair:
            p=row['performance']
            assert p['delivery'] in script and p['accent'] in script and p['expression'] in row['prompt']
            assert 'would you remember' not in row['prompt'] and p['movement'] in row['prompt']
    assert 'previous_choice' in script and 'response_options' in script
    check(True,'all seven vocal directions agree with their face cues and adapt movement timing to the line')
    assert 'Avatar lip sync · Pending' in stages and not any('Motion peak' in s or 'Speech ·' in s for s in stages)
    assert media == dict(kind='avatar',leadIn='media.php?id=owned&lead=1',analysisAudio='media.php?id=owned&analysis=1')
    assert 'private' not in json.dumps([stages,media])
    check(True,'avatar diagnostics are redacted and the two optional media URLs refer only to the authorized clip')


def assets(site):
    rng = random.Random(8)
    pulse = array('h', (rng.randint(-26000,26000) if i < 41600 or i >= 73600 else 0 for i in range(99200)))
    with wave.open(str(site/'pulse.wav'),'wb') as f:
        f.setparams((1,2,16000,0,'NONE','not compressed'))
        f.writeframes(pulse.tobytes())
    (site/'next.mp4').write_bytes((site/'test.mp4').read_bytes())
    subprocess.run(['ffmpeg','-loglevel','error','-i',str(site/'test.mp4'),'-i',str(site/'pulse.wav'),
                    '-c:v','copy','-c:a','aac','-shortest','-movflags','+faststart',str(site/'embedded.mp4')], check=True)
    (site/'speech.html').write_text('''<!doctype html><script src="assets/js/runway-speech.js"></script>
        <script src="assets/js/runway-video.js"></script><button id="start">Listen</button>
        <audio id="song"></audio><div id="hero"></div><div id="controls"></div>''')


def account(site,base,browser):
    stage='api/streaming-stage.php'
    action=dict(owner=2,action='pronunciation')
    guest,admin,listener=[hero['Client'](base) for _ in range(3)]
    guest.json('api/auth.php')
    guest.json(stage,dict(action,owner=0),401)
    admin.login('artist')
    admin.json(stage,action,409)
    listener.login('listener')
    listener.json(stage,dict(action,value=['Test']),422)
    listener.json(stage,dict(action,value='Not valid!'),422)
    assert listener.json(stage,action)['value']==''
    page=browser.new_page(service_workers='block',viewport={'width':320,'height':680})
    errors=[]
    page.on('pageerror',lambda exc:errors.append(str(exc)))
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
        data={'action':'login','email':'listener@example.invalid','password':'fixture-only-password'}).ok
    def open_form():
        page.goto(base)
        page.locator('#profile').click()
        page.get_by_role('button',name='Name pronunciation').click()
        page.wait_for_selector('#nameReading input:enabled',timeout=5000)
        assert page.locator('#sheet').evaluate('e=>e.scrollWidth<=e.clientWidth+1')
    open_form()
    field=page.locator('#nameReading input')
    save=page.get_by_role('button',name='Save pronunciation')
    assert field.input_value()==''
    field.fill('Lis-uh-ner')
    save.click()
    page.get_by_text('Pronunciation saved.',exact=True).wait_for(timeout=5000)
    assert listener.json(stage,action)['value']=='Lis-uh-ner'
    assert admin.json(stage,dict(action,owner=1))['value']==''
    assert 'Lis-uh-ner' not in str(admin.json('admin/api/runway-debug.php'))
    open_form()
    assert field.input_value()=='Lis-uh-ner'
    field.fill('')
    save.click()
    page.get_by_text('Using your account name.',exact=True).wait_for(timeout=5000)
    assert listener.json(stage,action)['value']=='' and not hero['calls'](site)
    assert not errors,errors
    page.close()
    check(True,'signed-in listeners set and clear their own pronunciation on a 320px screen, with no paid requests')


def verify(base,browser):
    page=browser.new_page(service_workers='block')
    page.set_default_timeout(11000)
    page.route('**/*',lambda route: route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    errors=[]
    page.on('pageerror',lambda exc:errors.append(str(exc)))
    page.goto(base+'/speech.html')
    page.evaluate("""()=>{
        window.script='Dave, where would you take this song? What would you play right now?';
        window.job={line:script,video:'test.mp4',audio:'pulse.wav',shots:['next.mp4'],loop:true};
        window.events=[];
        const hero=document.querySelector('#hero'),song=document.querySelector('#song');
        song.volume=.75;
        window.Audio=new Proxy(Audio,{construct(target,args){
          window.voice=new target(...args);return voice;
        }});
        document.querySelector('#start').onclick=()=>{
          window.clip=SFRunwayVideo.message(hero,document.querySelector('#controls'),job,song,result=>{
            events.push(result);
            clip.destroy();hero.replaceChildren();
          });
        };
    }""")
    run=page.locator('#start')
    run.click()
    page.wait_for_function('window.voice && voice.currentTime>.8 && voice.volume<.65')
    assert page.evaluate('song.volume===.75&&!voice.muted&&voice.volume>.2')
    page.wait_for_function('voice.currentTime>=3.9')
    assert page.locator('.runway-line').text_content().startswith('Dave,')
    page.wait_for_function('document.querySelector("#hero video")?.getAttribute("src")==="next.mp4"')
    assert page.evaluate("voice.currentTime<5 && !voice.paused")
    page.wait_for_function('document.querySelector(".runway-line").textContent.startsWith("What would")')
    assert page.evaluate("voice.currentTime>4.35")
    page.wait_for_function('events.length===1')
    assert page.evaluate('events[0]==="completed"&&voice.paused&&song.volume===.75')
    check(True,'pulse recording trims high levels, moves captions to the measured pause and cuts the picture without pausing speech')
    page.evaluate("job={kind:'avatar',line:script,loop:true,video:'embedded.mp4',analysisAudio:'pulse.wav'}")
    run.click()
    page.wait_for_function('document.querySelector("#hero video")?.currentTime>.3')
    assert page.evaluate('!clip.driver().loop && !clip.driver().muted && clip.driver().tagName==="VIDEO"')
    page.wait_for_function('clip.driver().volume<.65')
    assert page.evaluate('voice.paused && !voice.getAttribute("src")')

    page.wait_for_function('events.length===2')
    assert page.evaluate("events[1]==='completed' && !document.querySelector('#hero video')")
    check(True,'an embedded speaking video remains the only media clock and finishes exactly once')
    assert not errors,errors
    page.close()


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp:
        site = Path(temp)
        hero['prepare'](site)
        private(site)
        assets(site)
        with hero['server'](site) as base,sync_playwright() as pw:
            browser=hero['launch'](pw,os.getenv('SF_BROWSER','chromium'))
            try:
                account(site,base,browser)
                verify(base,browser)
            finally:
                browser.close()
