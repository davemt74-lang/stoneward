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
    let host=null,items=[],selected='',revision=0,removing=null;
    function highlight(id){
      selected=id;
      for(const button of strip.querySelectorAll('[data-clip-id]'))
        button.setAttribute('aria-pressed',String(button.dataset.clipId===id));
    }
    function thumbnail(job){
      const tile=document.createElement('div');
      tile.className='stage-tile';
      const button=document.createElement('button');
      button.type='button';
      button.dataset.clipId=job.id;
      const label=job.title+' · Only you';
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
      button.onclick=()=>{if(host?.isConnected&&items.includes(job)&&job.id!==removing?.id)play(job);};
      const trash=document.createElement('button');
      trash.type='button';
      trash.dataset.deleteClip=job.id;
      trash.setAttribute('aria-label','Delete video · '+job.title);
      trash.title='Delete from My videos';
      trash.innerHTML=view.icon('trash');
      trash.onclick=()=>remove(job);
      tile.append(button,trash);
      return tile;
    }
    function paint(list,message='No videos yet for this account.'){
      items=list.filter(job=>job.personal===true);
      if(!items.length){
        resize?.disconnect();
        area.remove();strip.replaceChildren();
        empty.textContent=message;host.append(empty);
        return;
      }
      empty.remove();
      strip.replaceChildren(...items.map(thumbnail));
      highlight(selected);
      host.append(area);
      strip.scrollLeft=0;
      resize?.observe(strip);
      overflow();
    }
    async function refresh(){
      const owner=view.owner();
      if(!host||!owner||removing)return;
      const serial=++revision;
      try{
        const {items:list}=await send({action:'library',owner});
        if(serial===revision&&owner===view.owner()&&host)paint(list);
      }catch{
        if(serial===revision&&owner===view.owner()&&host)
          paint([],'Videos unavailable. Reopen the stage to try again.');
      }
    }
    async function remove(job){
      const owner=view.owner(),index=items.indexOf(job);
      if(!host?.isConnected||!owner||removing||index<0)return;
      if(!confirm('Delete “'+job.title+'” from My videos? Videos made with your likeness are permanently deleted. Other videos stay in the admin archive.'))return;
      const request=removing={id:job.id};
      let stale=false;
      revision++;
      for(const button of strip.querySelectorAll('[data-delete-clip]'))button.disabled=true;
      try{
        const {items:list}=await send({action:'delete',id:job.id,owner,confirmed:true});
        if(removing!==request||owner!==view.owner())return;
        if(!Array.isArray(list)||list.some(item=>item.id===job.id))throw new Error('Video was not archived.');
        frames.delete(job.id);
        removed(job.id);
        if(host){
          const left=strip.scrollLeft;
          paint(list);
          strip.scrollLeft=left;
          const target=strip.children[Math.min(index,items.length-1)]?.firstElementChild||host.querySelector('.stage-toggle');
          target?.focus({preventScroll:true});
        }
        view.notify('Video removed from My videos.');
      }catch(error){
        if(removing!==request||owner!==view.owner())return;
        if(host&&[401,403,409].includes(error.status))paint([],'Sign in again to view your videos.');
        stale=error.status===404;
        view.notify(stale?'This video is no longer available.':'Could not remove this video. Please try again.');
      }finally{
        if(removing===request){
          removing=null;
          for(const button of strip.querySelectorAll('[data-delete-clip]'))button.disabled=false;
          if(host&&(stale||!items.length&&!empty.isConnected))void refresh();
        }
      }
    }
    function mount(hero){
      if(!hero||!view.owner()){
        if(host){
          revision++;resize?.disconnect();area.remove();empty.remove();empty.textContent='';
          strip.replaceChildren();items=[];host=null;
        }
        return;
      }
      const opening=!host;
      host=hero;
      if(opening)void refresh();
      else{
        const node=items.length?area:empty;
        if(node.parentElement!==hero&&node.textContent)hero.append(node);
      }
    }
    function reset(){
      mount(null);
      revision++;selected='';removing=null;frames.clear();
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
          for(const card of strip.querySelectorAll('[data-clip-id]'))if(card.dataset.clipId===job.id){
            const image=card.querySelector('img');image.hidden=false;image.src=frame;
          }
        }catch{/* The published poster is also available in browsers that block canvas reads. */}
      });
    }
    return {mount,reset,watch,highlight,refresh};
  }
  window.SFStageLibrary={create};
})();
