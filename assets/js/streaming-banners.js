/* Banners follow the player's existing state. No polling, profiling or changes to the audio element. */
(() => {
  'use strict';
  function create(config,icon){
    if(!config?.images?.length)return null;
    const {images,scores,seconds}=config;
    const matching=Object.keys(scores).length>0;
    const stage=document.createElement('div');
    stage.className='stream-backdrop';
    stage.setAttribute('aria-hidden','true');
    const multiple=images.length>1;
    const motion=matchMedia('(prefers-reduced-motion: reduce)');
    const failed=new Set();
    let held=false,host=null,controls=null,paused=motion.matches,visible=true,timer=0,loading=null;
    let order=[],rotation=[],current=-1,context='',turn=0,observer=null;
    if(multiple){
      // Advance through equally relevant images on reload. Only a counter is kept in this tab.
      try{
        const key='stonefellow:banner-turn';
        turn=Number(sessionStorage.getItem(key))||0;
        sessionStorage.setItem(key,String(turn+1));
      }catch{}
      controls=document.createElement('div');
      controls.className='banner-transport';
      controls.setAttribute('role','group');
      controls.setAttribute('aria-label','Banner images');
      for(const [symbol,label,step] of [['left','Previous banner',-1],['pause','Pause banners',0],['right','Next banner',1]]){
        const btn=document.createElement('button');
        btn.type='button';btn.innerHTML=icon(symbol);btn.setAttribute('aria-label',label);
        btn.onclick=()=>{
          if(step)advance(step);
          else{paused=!paused;refresh();}
        };
        controls.append(btn);
      }
      motion.addEventListener?.('change',()=>{paused=motion.matches;refresh();});
      document.addEventListener('visibilitychange',schedule);
      window.addEventListener('pagehide',()=>clearTimeout(timer));
      window.addEventListener('pageshow',schedule);
      if('IntersectionObserver' in window)observer=new IntersectionObserver(entries=>{
        for(const entry of entries)if(entry.target===host){visible=entry.isIntersecting;schedule();}
      });
    }
    function schedule(){
      clearTimeout(timer);
      if(multiple&&host?.isConnected&&visible&&!document.hidden&&!held&&!paused&&loading===null&&order.length>1)
        timer=setTimeout(()=>advance(1,true),seconds*1000);
    }
    function refresh(){
      if(!controls)return;
      controls.hidden=order.length<2;
      host?.classList.toggle('banner-controls',!controls.hidden);
      const btn=controls.children[1];
      btn.setAttribute('aria-label',paused?'Resume banners':'Pause banners');
      btn.innerHTML=icon(paused?'play':'pause');
      schedule();
    }
    function advance(step,automatic=false){
      // Keep automatic rotation on the music when several banners match. Manual controls always show the full set.
      const pool=automatic&&rotation.length>1?rotation:order;
      const index=pool.indexOf(loading??current);
      if(pool.length>1)show(pool[(index+step+pool.length)%pool.length]);
    }
    function show(index){
      clearTimeout(timer);
      if(index===current||index===undefined){loading=null;refresh();return;}
      loading=index;
      const img=new Image();
      img.alt='';img.decoding='async';
      if(current<0)img.fetchPriority='high';
      img.style.setProperty('--focus',images[index].focus+'%');
      img.onload=async()=>{
        if(img.decode)try{await img.decode();}catch{img.onerror();return;}
        if(loading!==index)return;
        const old=stage.lastElementChild;
        current=index;loading=null;
        stage.append(img);
        host?.dispatchEvent(new Event('bannerready',{bubbles:true}));
        if(old){
          if(!motion.matches&&img.animate){
            const fade=img.animate([{opacity:0},{opacity:1}],{duration:680,easing:'ease-in-out'});
            fade.finished.then(()=>old.remove(),()=>old.remove());
          }else old.remove();
        }
        refresh();
      };
      img.onerror=()=>{
        if(loading!==index)return;
        failed.add(index);order=order.filter(i=>!failed.has(i));rotation=rotation.filter(i=>!failed.has(i));
        loading=null;
        if(current===-1&&order.length)show(order[0]);
        else if(!order.length)host?.classList.remove('has-banners');
        refresh();
      };
      img.src=images[index].url;
    }
    function rank(id,active,history){
      const recent=history;
      const points=key=>Object.hasOwn(scores,key)?scores[key]:null;
      const now=points(id);
      const weights=images.map((_,i)=>{
        const prior=recent.reduce((v,key,n)=>v+(points(key)?.[i]||0)*(5-n),0);
        return active&&now ? now[i]*10000+prior : prior*1000+(now?.[i]||0);
      });
      const sorted=images.map((_,i)=>i).filter(i=>!failed.has(i)).sort((a,b)=>weights[b]-weights[a]);
      const tied=sorted.filter(i=>weights[i]===weights[sorted[0]]).length;
      const offset=tied?turn%tied:0;
      const ranked=[...sorted.slice(offset,tied),...sorted.slice(0,offset),...sorted.slice(tied)];
      rotation=ranked.filter(i=>active&&now?now[i]>0:weights[i]>0);
      return ranked;
    }
    function detach(){
      clearTimeout(timer);observer?.disconnect();host=null;visible=true;
    }
    function update(container,id,active,history,owner){
      const remount=host!==container||!container.contains(stage);
      if(remount){
        detach();host=container;
        if(failed.size===images.length)return;
        host.classList.add('has-banners');host.prepend(stage);
        if(controls)host.append(controls);
        observer?.observe(host);
      }
      // Keep the current frame through library refreshes, likes, seeking and pausing.
      const next=multiple&&matching?JSON.stringify([owner,id,active,active&&Object.hasOwn(scores,id)?[]:history]):'single';
      if(next!==context){
        context=next;order=multiple?rank(id,active,history):[0];
        if(loading!==order[0])show(order[0]);
      }
      if(remount)refresh();
    }
    return {update,detach,source:()=>loading===null?images[current]?.source:null,hold(value){held=value;schedule();}};
  }
  window.SFStreamBanners={create};
})();
