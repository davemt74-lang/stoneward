(() => {
  'use strict';
  const scope=new URL('../../',document.currentScript.src).pathname;
  const prefix='stonefellow.editDraft:'+scope+':';
  const pointer=prefix+'active';
  const valid=text=>/^\s*\/edit\s+\S/i.test(text);
  const memory=new Map();
  const ownerPrefix=owner=>prefix+owner+':';
  function get(key){
    if(!key)return null;
    try{return memory.get(key)||JSON.parse(localStorage.getItem(key));}catch(_){return memory.get(key)||null;}
  }
  function put(key,row){
    try{localStorage.setItem(key,JSON.stringify(row));memory.delete(key);return true;}
    catch(_){memory.set(key,row);return false;}
  }
  function remove(key){
    memory.delete(key);
    try{localStorage.removeItem(key);}catch(_){}
  }
  function keys(owner){
    const result=new Set(memory.keys());
    try{for(let i=0;i<localStorage.length;i++)result.add(localStorage.key(i));}catch(_){}
    return [...result].filter(k=>k?.startsWith(ownerPrefix(owner)));
  }
  function remember(key){
    try{if(key)sessionStorage.setItem(pointer,key);else sessionStorage.removeItem(pointer);}catch(_){}
  }
  function remembered(){
    try{return sessionStorage.getItem(pointer);}catch(_){return null;}
  }
  // Only the tab that was editing can reopen its pending private text in the public offline shell.
  const offline=document.getElementById('offlineEditDraft');
  if(offline){
    const key=remembered(),row=key?.startsWith(prefix)?get(key):null;
    if(row&&valid(row.text)){
      const field=offline.querySelector('input'),status=offline.querySelector('[role=status]');
      offline.hidden=false;field.value=row.text;
      field.oninput=()=>{
        if(!get(key)){offline.hidden=true;field.value='';return;}
        status.textContent=put(key,{...row,text:field.value})?'Saved on this device':'Device storage unavailable';
      };
      window.addEventListener('storage',()=>{if(!get(key)){field.value='';offline.hidden=true;}});
    }
    if(row){
      let reconnecting=false;
      async function reconnect(){
        if(reconnecting||navigator.onLine===false)return;
        reconnecting=true;
        try{
          const response=await fetch(scope+'version.php',{cache:'no-store'});
          if((await response.json()).stonefellow){location.replace(scope+'index.php');return;}
        }catch(_){/* The online event can arrive before the network is usable. */}
        reconnecting=false;
      }
      window.addEventListener('online',reconnect);
      window.addEventListener('pageshow',reconnect);
      setInterval(reconnect,2500);
    }
    return;
  }
  let editor;
  function mount(options){
    const panel=document.getElementById('canvasEditDraftTools');
    if(!panel)return;
    const input=options.input,button=panel.querySelector('button'),status=panel.querySelector('[role=status]');
    const review=panel.querySelector('[data-review-drafts]');
    const pageId=Array.from(crypto.getRandomValues(new Uint32Array(4)),n=>n.toString(16)).join('-');
    let owner='',current=null,timer,flushing=null,sending=false;
    function reset(preservePointer=false){
      clearTimeout(timer);current=null;status.textContent='';review.hidden=true;if(!preservePointer)remember(null);
    }
    function forget(account){
      for(const key of keys(account))remove(key);
      reset();
    }
    function sync(){
      const account=options.owner(),id=options.scene();
      if(owner!==account){
        if(owner){forget(owner);if(/^\s*\/edit\b/i.test(input.value))input.value='';}
        owner=account;
        if(owner&&keys(owner).length)later();
      }
      if(current&&current.id!==id)reset();
      if(owner&&id&&!current)current={id,revision:0,key:null,text:null,conflict:false,
        slot:ownerPrefix(owner)+id+':'+pageId};
      panel.hidden=!current||(!valid(input.value)&&!current.conflict&&!status.textContent);
      button.disabled=input.readOnly||sending||!valid(input.value);
      review.hidden=!current?.conflict;
    }
    function apply(draft){
      const choice=draft.choices.length===1?draft.choices[0]:null;
      Object.assign(current,{revision:draft.revision,text:choice?.text??null,fromFeedback:choice?.from_feedback===true,key:choice?.key??null,
        conflict:draft.choices.length>1});
      review.hidden=!current.conflict;
    }
    function record(){
      const row={id:current.id,revision:current.revision,text:input.value};
      const durable=put(current.slot,row);
      remember(current.slot);
      status.textContent=durable?'Saved on this device':'Device storage unavailable';
    }
    function later(delay=800){
      clearTimeout(timer);
      if(navigator.onLine!==false)timer=setTimeout(()=>void flush(),delay);
    }
    function changed(){
      sync();if(!current||input.readOnly)return;
      if(!valid(input.value)){remove(current.slot);remember(null);status.textContent='';sync();return;}
      record();later();
    }
    async function upload(account,slot){
      const row=get(slot);
      if(!row||!valid(row.text))return;
      const active=()=>account===options.owner()&&current?.slot===slot;
      try{
        const {draft}=await options.write({action:'draft_save',id:row.id,revision:row.revision,text:row.text});
        if(account!==options.owner())return;
        const next=get(slot);
        if(next?.text===row.text&&next.revision===row.revision)remove(slot);
        else if(next&&next.revision===row.revision&&draft.choices.length===1){
          put(slot,{...next,revision:draft.revision});later();
        }
        if(active()){
          apply(draft);
          if(!get(slot)){
            status.textContent=current.conflict?'Both edits are saved. Choose a text to continue.':'Edit draft saved.';
          }
          sync();
        }
      }catch(e){
        if(account!==options.owner())return;
        if(e.payload?.error==='canvas_draft_retired'||e.payload?.error==='canvas_draft_unavailable'){
          remove(slot);
          if(active()){
            if(valid(input.value))input.value='';current.key=null;current.text=null;current.conflict=false;
            status.textContent=e.message;sync();
            if(e.payload?.error==='canvas_draft_retired')await refresh(false);
          }
        }else if(active()&&e.status&&e.status<500)status.textContent=e.message;
        else if(navigator.onLine!==false)later(8000);
      }
    }
    async function flush(){
      if(flushing)return flushing;
      if(!owner||navigator.onLine===false)return;
      const account=owner;
      flushing=(async()=>{
        for(const slot of keys(account)){
          if(account!==options.owner())break;
          await upload(account,slot);
        }
      })();
      try{await flushing;}finally{flushing=null;}
    }
    async function refresh(restoreText){
      const context=current,account=owner;
      if(!context)return;
      const initial=input.value,revision=context.revision;
      try{
        const {draft}=await options.read(context.id);
        if(context!==current||account!==options.owner()||get(context.slot)||context.revision!==revision||input.value!==initial)return;
        const canRestore=restoreText&&(!initial.trim()||initial.trim().toLowerCase()==='/edit');
        // Never silently advance the base of an unseen competing edit.
        if(draft.choices.length===1&&draft.choices[0].text!==initial&&!canRestore)return;
        apply(draft);
        if(canRestore&&current.text){
          input.value=current.text;status.textContent='Edit draft saved.';options.reveal();
        }
        if(current.conflict){status.textContent='Choose a saved text to continue.';options.reveal();}
        sync();
      }catch(_){/* Pending edits keep their original revision until the server is reachable. */}
    }
    function open(draft,emptyRevision){
      sync();if(!current)return;
      if(draft){apply(draft);status.textContent='';sync();return;}
      if(Number.isInteger(emptyRevision)&&!get(current.slot)){
        if(current.key&&current.text===input.value)input.value='/edit ';
        Object.assign(current,{revision:emptyRevision,key:null,text:null,conflict:false});
      }
      const candidates=keys(owner).filter(k=>get(k)?.id===current.id);
      const slot=candidates.includes(remembered())?remembered():candidates[0];
      if(slot){
        const row=get(slot);
        if(!input.value.trim()||input.value.trim().toLowerCase()==='/edit'){
          // A duplicated tab can inherit the same recovery pointer. Give each live
          // composer its own slot before either one can type over the other's copy.
          current.revision=row.revision;input.value=row.text;
          if(slot!==current.slot&&put(current.slot,row)&&get(slot)?.text===row.text)remove(slot);
          remember(current.slot);
          status.textContent='Saved on this device';options.reveal();sync();
        }
      }
      void refresh(true);later();
    }
    async function save(send){
      sync();if(!current||sending||input.readOnly||!valid(input.value))return;
      const context=current,text=input.value,account=owner;
      if(context.conflict){options.review(context.id);return;}
      sending=true;sync();clearTimeout(timer);
      try{
        if(context.text!==text||!context.key){if(!get(context.slot)||get(context.slot).text!==text)record();}
        await flush();
        if(get(context.slot)&&navigator.onLine!==false)await flush();
        if(context!==current||options.owner()!==account||input.value!==text)return;
        if(context.conflict){options.review(context.id);return;}
        if(get(context.slot)||!context.key)return;
        if(!send){status.textContent='Edit draft saved.';return;}
        if(!options.ready()){status.textContent='Finish the current Canvas request before sending.';return;}
        await options.start(context.id,text,context.key,account,context.fromFeedback);
      }finally{sending=false;sync();}
    }
    input.addEventListener('input',changed);button.onclick=()=>void save(false);
    review.onclick=()=>options.review(current.id);
    window.addEventListener('online',()=>void flush());
    window.addEventListener('storage',event=>{
      if(current&&event.key===current.slot&&!event.newValue&&!flushing)void refresh(false);
    });
    window.addEventListener('pageshow',()=>{if(current)later();});
    document.addEventListener('visibilitychange',()=>{
      if(document.hidden){clearTimeout(timer);void flush();}
      else if(current)later();
    });
    editor={sync,open,reviewed(draft){
      if(draft.id!==current?.id||owner!==options.owner()||get(current.slot))return;
      if(input.value===current.text&&!draft.choices.some(choice=>choice.text===input.value)){
        input.value=draft.choices.length===1?draft.choices[0].text:'/edit ';
      }
      apply(draft);status.textContent='';sync();
    },forget:()=>forget(owner),send(){
      sync();if(!current||!valid(input.value))return false;
      void save(true);return true;
    },submitted(ref){
      if(owner!==ref.owner||current?.key!==ref.key)return;
      if(input.value===current.text)input.value='';
      current.key=null;current.text=null;current.revision++;status.textContent='';sync();
    },clear(preservePointer){
      if(current&&/^\s*\/edit\b/i.test(input.value))input.value='';
      reset(preservePointer);panel.hidden=true;
    }};
    sync();
  }
  window.SFCanvasEditDrafts={mount,sync:()=>editor?.sync(),open:(d,r)=>editor?.open(d,r),reviewed:d=>editor?.reviewed(d),forget:()=>editor?.forget(),
    send:()=>editor?.send(),submitted:r=>editor?.submitted(r),clear:preserve=>editor?.clear(preserve)};
})();
