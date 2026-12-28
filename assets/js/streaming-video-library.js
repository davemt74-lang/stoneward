/* A temporary view of the server-authorized clips. Never persist captions or media on the device. */
(() => {
  'use strict';
  function create(send,view,play,removed){
    const area=document.createElement('section');
    area.className='stage-library';
    area.setAttribute('aria-label','My videos');
    const title=document.createElement('div'),strip=document.createElement('div');
    title.className='stage-library-title';
    title.textContent='My videos';
    const empty=document.createElement('div');
    empty.className='stage-library-empty';
    empty.setAttribute('role','status');
    strip.className='stage-thumbnails';
    const heading=document.createElement('div'),privacy=document.createElement('span');
    heading.className='stage-library-heading';
    privacy.className='stage-library-private';privacy.textContent='Only you';
    heading.append(title,privacy);
    area.append(heading,strip);
    const arrows=[-1,1].map(step=>{
      const button=document.createElement('button');
      button.type='button';
      button.hidden=true;
      button.setAttribute('aria-label',step<0?'Previous videos':'More videos');
      button.innerHTML=view.icon(step<0?'left':'right');
      button.onclick=()=>{
        const [first,second]=strip.children;
        if(!second)return;
        const stride=second.offsetLeft-first.offsetLeft;
        const count=Math.max(1,Math.floor(strip.clientWidth/stride));
        strip.scrollBy({left:step*stride*count,
          behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});
      };
      area.append(button);
      return button;
    });
    function overflow(){
      const extra=strip.scrollWidth-strip.clientWidth;
      // WebKit can anchor a previously full row to the last item as the viewport narrows.
      if(extra>=2&&arrows[0].hidden)strip.scrollLeft=0;
      for(const arrow of arrows)arrow.hidden=extra<2;
      arrows[0].disabled=strip.scrollLeft<1;
      arrows[1].disabled=strip.scrollLeft>=extra-1;
    }
    strip.addEventListener('scroll',overflow,{passive:true});
    const resize=window.ResizeObserver?new ResizeObserver(overflow):null;
    if(!resize)window.addEventListener('resize',overflow);
    const frames=new Map();
    let host=null,grid=null,items=[],selected='',revision=0,editing=null;
    const buttons=selector=>[...strip.querySelectorAll(selector),...(grid?.querySelectorAll(selector)||[])];
    function highlight(id){
      selected=id;
      for(const button of buttons('[data-clip-id]'))
        button.setAttribute('aria-pressed',String(button.dataset.clipId===id));
    }
    function thumbnail(job,full=false){
      const tile=document.createElement('div');
      tile.className=full?'saved-video':'stage-tile';
      const button=document.createElement('button');
      button.type='button';
      button.dataset.clipId=job.id;
      const label=job.title+' · Only you'+(job.saved?' · Saved':'');
      button.setAttribute('aria-label','Play video · '+label);
      button.title=label;
      const image=new Image();
      image.alt='';image.loading='lazy';image.decoding='async';
      image.onerror=()=>{image.hidden=true;};
      image.src=frames.get(job.id)||job.poster;
      const name=document.createElement('span');
      name.textContent=job.title;
      button.innerHTML=view.icon('play');
      button.prepend(image);
      button.append(name);
      if(full){
        const shot=document.createElement('span'),detail=document.createElement('small');
        shot.className='saved-shot';
        shot.append(image,button.querySelector('svg'));
        const date=new Date(job.created*1000);
        const stamp=Number.isFinite(+date)?date.toLocaleDateString(undefined,{month:'short',day:'numeric',year:'numeric'}):'';
        detail.textContent=stamp;
        button.replaceChildren(shot,name,detail);
      }
      button.onclick=()=>{
        if(!button.isConnected||!items.includes(job)||job.id===editing?.id)return;
        if(!full||view.openReplay())play(job);
      };
      if(job.saved){
        const tag=document.createElement('span');
        tag.className='video-saved';tag.textContent='SAVED';
        tag.setAttribute('aria-hidden','true');button.append(tag);
      }
      const settings=document.createElement('button');
      settings.type='button';settings.dataset.clipSettings=job.id;
      settings.setAttribute('aria-label','Video settings · '+job.title);
      settings.setAttribute('aria-haspopup','dialog');
      settings.title='Video settings';settings.innerHTML=view.icon('settings');
      settings.onclick=()=>{
        if(editing||!items.includes(job))return;
        const account=view.owner();
        view.clipSettings(job,image.src,(action,done)=>{
          if(account&&account===view.owner())return edit(job,full,action,done);
          done('Your account changed. Reopen the stage.');
        });
      };
      tile.append(button,settings);
      return tile;
    }
    function paintGrid(message){
      if(!grid)return;
      const focus=grid.contains(document.activeElement)?document.activeElement.dataset.clipId:null;
      const saved=items.filter(job=>job.saved);
      grid.replaceChildren(...saved.map(job=>thumbnail(job,true)));
      if(!saved.length){
        const note=document.createElement('p');
        note.className='collection-note';note.setAttribute('role','status');
        note.textContent=message||'Open the stage and choose Save video in a clip’s settings to keep it here.';
        grid.append(note);
      }
      if(focus)Array.from(grid.querySelectorAll('[data-clip-id]')).find(b=>b.dataset.clipId===focus)?.focus({preventScroll:true});
    }
    function paint(list,message=''){
      items=list.filter(job=>job.personal===true);
      paintGrid(message);
      if(!host){highlight(selected);return;}
      if(!items.length){
        resize?.disconnect();
        area.remove();strip.replaceChildren();
        empty.textContent=message||'No videos yet for this account.';host.append(empty);
        return;
      }
      empty.remove();
      const left=strip.scrollLeft;
      strip.replaceChildren(...items.map(job=>thumbnail(job)));
      highlight(selected);
      host.append(area);
      strip.scrollLeft=left;
      resize?.observe(strip);
      overflow();
    }
    async function refresh(){
      const owner=view.owner();
      if((!host&&!grid)||!owner||editing)return;
      const serial=++revision;
      try{
        const {items:list}=await send({action:'library',owner});
        if(serial===revision&&owner===view.owner()&&(host||grid))paint(list);
      }catch{
        if(serial===revision&&owner===view.owner()&&(host||grid))
          paint([],'Videos unavailable. Please try again.');
      }
    }
    async function edit(job,full,action,done){
      const owner=view.owner(),deleting=action==='delete',saved=!job.saved;
      const current=items.find(v=>v.id===job.id);
      if(!(full?grid:host)?.isConnected||!owner||editing||!current){done('This video is no longer available.');return;}
      if(deleting&&!confirm('Delete “'+job.title+'” from your videos? Videos made with your likeness are permanently deleted. Other videos stay in the admin archive.'))return;
      const request=editing={id:job.id};
      ++revision;
      for(const button of buttons('[data-clip-settings]'))button.disabled=true;
      try{
        const {items:list}=await send({action,id:job.id,owner,...(deleting?{confirmed:true}:{saved})});
        if(editing!==request||owner!==view.owner())return;
        const updated=list.find(v=>v.id===job.id);
        if(deleting?updated:!updated||!!updated.saved!==saved)throw Error();
        if(deleting){frames.delete(job.id);removed(job.id);}
        const restoreFocus=done();
        if(host||grid){
          paint(list);
          if(restoreFocus){
            const context=full?grid:strip;
            const target=Array.from(context?.querySelectorAll('[data-clip-settings]')||[]).find(b=>b.dataset.clipSettings===job.id);
            (target||context?.querySelector('[data-clip-id]')||
              (full?document.getElementById('videos-tab'):host?.querySelector('.stage-toggle')))?.focus({preventScroll:true});
          }
        }
        view.notify(deleting?'Video removed.':saved?'Video saved.':'Video unsaved. It’s still on the stage.');
      }catch(error){
        if(editing!==request||owner!==view.owner())return;
        if([401,403,409].includes(error.status)&&(host||grid))paint([],'Sign in again to view your videos.');
        done(error.status===404?'This video is no longer available.':'Could not update this video. Please try again.');
      }finally{
        if(editing===request){
          editing=null;
          for(const button of buttons('[data-clip-settings]'))button.disabled=false;
        }
      }
    }
    function mount(hero){
      if(!hero||!view.owner()){
        if(host){
          resize?.disconnect();area.remove();empty.remove();empty.textContent='';
          strip.replaceChildren();host=null;
          if(!grid){revision++;items=[];}
        }
        return;
      }
      const opening=!host;
      host=hero;
      if(opening){
        if(grid&&items.length)paint(items);
        else void refresh();
      }
      else{
        const node=items.length?area:empty;
        if(node.parentElement!==hero&&node.textContent)hero.append(node);
      }
    }
    function mountGrid(node){
      if(grid!==node)grid?.replaceChildren();
      grid=node;
      if(!grid){
        if(!host){revision++;items=[];}
        return;
      }
      if(!grid.childElementCount)grid.textContent='Loading videos…';
      void refresh();
    }
    function updateGrid(list){
      if(!grid||editing||!Array.isArray(list))return;
      ++revision;
      paint(list);
    }
    function reset(){
      mountGrid(null);
      mount(null);
      revision++;selected='';editing=null;frames.clear();
    }
    // Grab a small still from a video that is already playing. Other clips use their
    // published banner, so a library of 24 videos never starts 24 media downloads.
    function watch(video,job){
      const owner=view.owner();
      if(frames.has(job.id))return;
      video.addEventListener('timeupdate',function capture(){
        if(video.currentTime<.7||!video.videoWidth||video.readyState<2)return;
        video.removeEventListener('timeupdate',capture);
        if(owner!==view.owner()||!video.isConnected)return;
        try{
          const canvas=document.createElement('canvas');
          canvas.width=320;canvas.height=Math.round(320*video.videoHeight/video.videoWidth);
          canvas.getContext('2d').drawImage(video,0,0,canvas.width,canvas.height);
          const frame=canvas.toDataURL('image/jpeg',.8);
          if(frames.size>=24)frames.delete(frames.keys().next().value);
          frames.set(job.id,frame);
          for(const card of buttons('[data-clip-id]'))if(card.dataset.clipId===job.id){
            const image=card.querySelector('img');image.hidden=false;image.src=frame;
          }
        }catch{/* The published poster is also available in browsers that block canvas reads. */}
      });
    }
    return {mount,mountGrid,updateGrid,reset,watch,highlight,refresh};
  }
  window.SFStageLibrary={create};
})();
