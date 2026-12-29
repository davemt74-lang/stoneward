'use strict';
const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const source=fs.readFileSync(path.join(__dirname,'../admin/assets/admin.js'),'utf8');

// Execute Admin's actual event handler, speech controls and agent strip without starting the network bootstrap.
function fixture({muted=false,local=true}={}){
  const elements={
    '#adminOrb':{},'#agentStatus':{},'#agentMessage':{textContent:'Ready'},
    '#adminChatPopup':{hidden:true},'#adminChatInput':{value:''},'#adminAgentComposerStatus':{},
    '#adminChatForm':{busy:false,getAttribute(){return String(this.busy);}},
    '#adminApp':{classList:{toggle(){}}},'#viewTitle':{},'#sidebar':{classList:{remove(){}}}
  };
  const document={hidden:false,querySelector:key=>elements[key],querySelectorAll:()=>[]};
  const window=new EventTarget();
  window.SFMediaAdmin={renderMediaLibrary:()=>true};
  const timers=new Map(),spoken=[];
  let next=0;
  const setTimeout=fn=>{timers.set(++next,fn);return next;};
  function flush(){
    for(const [id,fn] of [...timers]){timers.delete(id);fn();}
  }
  class CustomEvent extends Event{constructor(name,{detail}){super(name);this.detail=detail;}}
  const fire=detail=>window.dispatchEvent(new CustomEvent('sf:vp3-publish-batch',{detail}));
  const start=total=>fire({phase:'start',total,done:0});
  const end=(total,done=total)=>fire({phase:'end',total,done});
  window.SpeechSynthesisUtterance=class{constructor(text){this.text=text;}};
  const synth=window.speechSynthesis={
    speaking:false,delayed:false,
    getVoices:()=>[{lang:'en-US',localService:false},...(local?[{lang:'en-US',localService:true}]:[])],
    cancel(){if(this.delayed&&this.speaking)setTimeout(()=>{this.speaking=false;});else this.speaking=false;},
    speak(utterance){spoken.push(utterance);this.speaking=true;utterance.onstart();},
    finish(){this.speaking=false;spoken.at(-1).onend();}
  };
  const script=source.replace(/\n\s*startApp\(\);\s*\}\)\(\);\s*$/,
    '\nwindow.test={app,speakAdminReply,openView,setAdminSpeechEnabled,conversation:on=>{adminConversationEnabled=on;}};})();');
  vm.runInNewContext(script,{window,document,CustomEvent,setTimeout,clearTimeout:id=>timers.delete(id),
    localStorage:{getItem:()=>muted?'off':null,setItem(){}},fetch:()=>assert.fail('Unexpected network access')});
  window.test.app.view='vp3-music';
  return {window,document,elements,synth,spoken,fire,start,end,flush,strip:()=>elements['#agentMessage'].textContent};
}

test('only validated counts and matching Admin batches reach the strip',async()=>{
  const f=fixture();
  for(const detail of [null,{},[],{phase:'start',total:2,done:0,title:'private title'},
    {phase:'start',total:2,done:1},{phase:'other',total:1,done:0}])f.fire(detail);
  for(const value of [0,-3,1.5,Infinity,'5',null,Number.MAX_SAFE_INTEGER+1])f.start(value);
  f.end(4);
  f.window.test.app.view='dashboard';f.start(5);f.flush();
  assert.equal(f.strip(),'Ready');
  assert.equal(f.spoken.length,0);
  f.window.test.app.view='vp3-music';
  f.start(3);f.start(4);f.end(4);f.end(3,4);f.end(3,'2');f.end(3,-1);f.flush();
  assert.equal(f.strip(),'Uploading 3 songs to VP3.');
  f.synth.finish();
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(f.elements['#agentStatus'].textContent,'UPLOADING');
  f.end(3,2);f.end(3);
  assert.equal(f.strip(),'VP3 confirmed 2 of 3 songs. Review the remaining uploads.');
  assert.deepEqual(f.spoken.map(u=>u.text),['Uploading 3 songs to VP3.',f.strip()]);
  assert.ok(f.spoken.every(u=>u.voice.localService));
});

test('instant completion and delayed speech cancellation never replay a stale start',()=>{
  const f=fixture();
  f.start(1);
  assert.equal(f.strip(),'Uploading 1 song to VP3.');
  f.end(1);f.flush();
  assert.deepEqual(f.spoken.map(u=>u.text),['VP3 confirmed publication of 1 song.']);
  f.synth.finish();
  f.start(4);f.flush();f.synth.delayed=true;
  const old=f.spoken.at(-1);
  f.end(4,0);old.onend();f.flush();
  assert.equal(f.strip(),'VP3 confirmed 0 of 4 songs. Review the remaining uploads.');
  assert.equal(f.spoken.at(-1).text,f.strip());
  assert.equal(f.spoken.length,3);
});

test('muted, hidden or remote-only voice remains text only and leaving cancels queued speech',()=>{
  for(const settings of [{muted:true},{local:false},{hidden:true}]){
    const f=fixture(settings);f.document.hidden=!!settings.hidden;
    f.start(2);f.flush();
    assert.equal(f.elements['#agentStatus'].textContent,'UPLOADING');
    f.end(2);f.flush();
    assert.equal(f.elements['#agentStatus'].textContent,'IDLE');
    assert.equal(f.spoken.length,0);
    assert.equal(f.strip(),'VP3 confirmed publication of 2 songs.');
  }
  const f=fixture();
  f.start(2);f.window.test.openView('media');f.end(2);f.flush();
  assert.equal(f.elements['#agentStatus'].textContent,'IDLE');
  assert.doesNotMatch(f.strip(),/Uploading/);
  assert.equal(f.spoken.length,0);
  f.window.test.app.view='vp3-music';
  f.start(2);f.window.test.setAdminSpeechEnabled(false);f.flush();f.end(2);
  assert.equal(f.spoken.length,0);
});

test('private chat, microphone, drafts and pending replies take priority',()=>{
  const f=fixture();
  for(const change of [
    on=>{f.elements['#adminChatPopup'].hidden=!on;},
    on=>{f.elements['#adminChatForm'].busy=on;},
    on=>{f.elements['#adminChatInput'].value=on?'draft':'';},
    on=>f.window.test.conversation(on)
  ]){
    change(true);f.start(3);f.flush();f.end(3);change(false);
    assert.equal(f.strip(),'Ready');assert.equal(f.spoken.length,0);
  }
  f.start(2);f.flush();
  void f.window.test.speakAdminReply('Private reply');
  f.end(2);f.flush();
  assert.equal(f.strip(),'Private reply');
  assert.equal(f.synth.speaking,true);
  assert.equal(f.spoken.length,2);
});
