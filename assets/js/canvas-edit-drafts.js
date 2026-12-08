(() => {
  'use strict';
  let editor=null;
  function mount(options){
    const panel=document.getElementById('canvasEditDraftTools');
    if(!panel)return;
    const button=panel.querySelector('button'),status=panel.querySelector('[role=status]'),input=options.input;
    let owner=options.owner(),bound=null,busy=false;
    function sync(){
      const next=options.owner();
      if(owner!==next){
        if(owner&&/^\s*\/edit\b/i.test(input.value))input.value='';
        bound=null;owner=next;status.textContent='';
      }
      const id=options.scene();
      panel.hidden=!owner||!id||!/^\s*\/edit\s+\S/i.test(input.value);
      if(bound&&bound.id!==id){bound=null;status.textContent='';}
      button.disabled=busy||input.readOnly;
    }
    function bind(draft){
      const choice=draft.choices[0];
      bound={id:draft.id,revision:draft.revision,key:choice.key,text:choice.text};
      status.textContent='';sync();
    }
    async function save(send){
      sync();if(busy||input.readOnly||panel.hidden)return;
      const account=owner,id=options.scene(),text=input.value;
      const active=()=>account===options.owner()&&id===options.scene();
      busy=true;button.disabled=true;
      try{
        let current=bound;
        if(send&&current&&!current.key){options.review(id);return;}
        if(!current||text!==current.text||!send){
          const {draft}=await options.write({action:'draft_save',id,revision:current?.revision||0,text,
            ...(current?.text===text?{key:current.key}:{})});
          if(!active())return;
          if(draft.choices.length!==1){
            bound={id,revision:draft.revision,key:null,text:null};status.textContent='Both edits are saved. Choose a text to continue.';options.review(id);return;
          }
          bind(draft);current=bound;
        }
        if(!active()||input.value!==text)return;
        if(!send){status.textContent='Edit draft saved.';return;}
        if(!options.ready()){status.textContent='Finish the current Canvas request before sending.';return;}
        await options.start(id,text,current.key,account);
      }catch(error){if(active())status.textContent=error.message||'The draft could not be saved. Your text is still here.';}
      finally{busy=false;sync();}
    }
    button.onclick=()=>void save(false);
    input.addEventListener('input',()=>{status.textContent='';sync();});
    editor={sync,bind,send(){
      if(!bound||!/^\s*\/edit(?:\s|$)/i.test(input.value))return false;
      if(bound.id!==options.scene()||owner!==options.owner())return false;
      void save(true);return true;
    },submitted(ref){
      if(owner!==ref.owner||bound?.key!==ref.key)return;
      if(input.value===bound.text)input.value='';
      bound=null;status.textContent='';sync();
    },clear(){if(bound&&/^\s*\/edit\b/i.test(input.value))input.value='';bound=null;status.textContent='';panel.hidden=true;}};
    sync();
  }
  window.SFCanvasEditDrafts={mount,sync:()=>editor?.sync(),bind:d=>editor?.bind(d),send:()=>editor?.send(),submitted:ref=>editor?.submitted(ref),clear:()=>editor?.clear()};
})();
