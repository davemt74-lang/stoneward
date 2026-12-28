/* Local schematic illustrations. The production prompt, not the drawing,
 * supplies the actual shot description. No banner or video request is made. */
(() => {
  'use strict';
  const node=(type,copy='',css='')=>{
    const el=document.createElement(type);
    el.textContent=copy;el.className=css;return el;
  };
  function landscape(scene){
    const n=scene+1;
    const [sky,glow,ridge,accent]=[
      ['#534363','#ffc47f','#885866','#fff9ce'],
      ['#353c66','#e99b77','#665873','#ffd177'],
      ['#14253d','#996575','#41435a','#ffaa51'],
      ['#0c1836','#526994','#344566','#c8e9fd']
    ][scene];
    // All coordinates and colors below are local drawing constants.
    const stars=Array.from({length:scene*16},(_,i)=>
      '<circle cx="'+(i*53%300)+'" cy="'+(i*i*13%47)+'" r="'+(i%4===0?1:.5)+'" fill="#fbf7eb"/>').join('');
    const pines=Array.from({length:14},(_,i)=>
      '<path d="M0 0l-4 12h2l-4 8h12l-4-8h2z" transform="translate('+
      (i<6?i*8:300-(i-6)*8)+' '+(60+(17*i%13))+') scale('+(i%2+1)+')"/>').join('');
    const cabin='<path d="M160 62l33-20 37 20v23h-70z" fill="#17202f"/>'+
      '<path d="M151 62l42-23 45 23-9 1-36-18-35 18z" fill="#091528"/>'+
      '<path fill="'+accent+'" d="M171 65h7v9h-7zm10 0h7v9h-7zm20 0h11v18h-11z"/>';
    const fire='<ellipse fill="#ee661e" opacity=".28" cx="140" cy="83" rx="29" ry="7"/>'+
      '<path d="M132 84q-10-6 2-20l1 7q10-8 6-20 13 16 6 21l5-4q4 10-9 16z" fill="#ef6d35"/>'+
      '<path d="M138 84q-6-6 3-16l-1 5 5-3q6 9-3 14z" fill="#ffdc78"/>';
    const silhouette='<path fill="#0a111f" d="M-5-27q0-6 5-6t5 6q0 5-3 6l1 2 5 2 4 16h-23l4-16 5-2v-2q-3-1-3-6z"/>'+
      '<path d="M-3-21l-3 3-4 16" fill="none" stroke="'+accent+'" opacity=".85" stroke-width=".55"/>';
    const drawing=node('span','','rs-drawing');
    drawing.setAttribute('aria-hidden','true');
    drawing.innerHTML='<svg viewBox="0 0 300 100" preserveAspectRatio="xMidYMid slice" focusable="false" xmlns="http://www.w3.org/2000/svg">'+
      '<defs><linearGradient id="rsSky'+n+'" x2="0" y2="1"><stop stop-color="'+sky+'"/><stop offset=".75" stop-color="'+glow+'"/></linearGradient></defs>'+
      '<path d="M0 0h300v100H0z" fill="url(#rsSky'+n+')"/>'+stars+
      '<circle cx="'+[103,113,111,117][scene]+'" cy="'+[49,60,69,23][scene]+'" r="'+(n===4?6:12)+'" fill="'+accent+'"/>'+
      '<path d="M0 28l22 9 14-2 42 21 6-6 20 10 20-20 15 7 21-22 31 19 19-14 38 22 42-10 22 15v44H0z" fill="'+ridge+'"/>'+
      '<path d="M0 45l72 24 25-4 47 16 51-18 26 4 52-19 27 2v50H0z" fill="#203045" opacity=".85"/>'+
      '<g fill="#101b2c">'+pines+'<path d="M0 64q144 31 300 4v32H0z"/></g>'+
      (n===2||n===3?cabin:'')+
      (n===2?'<path d="M205 81q-11 2-35 4t-50 15h44q-2-9 14-11t34-8z" fill="#efbb78" opacity=".38"/>':'')+
      (n===3?fire:'')+
      '<g transform="'+['translate(197 87) scale(1.05)','translate(104 94) scale(1.48)','translate(179 97) scale(1.7)','translate(164 146) scale(4)'][scene]+'">'+silhouette+'</g></svg>';
    return drawing;
  }
  function board(host,detail,plan){
    const {storyboard=[],chapter,continuity}=plan;
    host.hidden=!storyboard.length||!continuity;
    detail.hidden=true;detail.replaceChildren();
    if(host.hidden){host.replaceChildren();return;}
    const cards=storyboard.slice(0,4).map((scene,i)=>{
      const card=node('button','','rs-scene');card.type='button';
      const number=String(i+1).padStart(2,'0');
      const active=i+1===chapter;
      card.append(landscape(i),node('small',number+(active?'  ·  Current':'')),node('span',scene.title));
      card.setAttribute('aria-expanded','false');card.setAttribute('aria-controls',detail.id);
      if(active)card.setAttribute('aria-current','step');
      card.onclick=()=>{
        const open=card.getAttribute('aria-expanded')!=='true';
        for(const tile of cards)tile.setAttribute('aria-expanded',String(open&&tile===card));
        detail.hidden=!open;detail.replaceChildren();
        if(!open)return;
        const dl=node('dl');
        for(const [label,key] of [['Light','light'],['Wardrobe','wardrobe'],['Camera','camera'],['Movement','action']]){
          if(scene[key])dl.append(node('dt',label),node('dd',scene[key]));
        }
        detail.append(node('strong',number+'  /  '+scene.title),dl,node('small','Director’s prompt'),node('p',scene.prompt),
          node('small','Storyboard preview only. Enable “Generate matching scenes & avatars” in Models for location changes. Otherwise, motion starts from the original banner.'));
      };
      return card;
    });
    host.replaceChildren(...cards);
  }

  // Both reports use the same summary. Only the simulator can pass synthetic outcomes.
  function report(target,stats,simulation=false){
    const selected=target.querySelector('select')?.value;
    target.replaceChildren();
    if(!stats)return;
    const {shown,completed,skipped,answered,turns,returns,afterSeconds,recommended,accepted,credits,meaningful,groups=[],warnings=[]}=stats;
    const rate=(value,total)=>total?Math.round(100*value/total)+'%':'—';
    const ratio=(value,total)=>total?(value/total).toFixed(1):'—';
    const summary=node('div','','rs-facts');
    for(const [name,value,caption] of [
      ['Finished',rate(completed,shown),completed+' of '+shown+' impressions'],
      ['Skipped',rate(skipped,shown),skipped+' of '+shown+' impressions'],
      ['Reply depth',ratio(turns,answered),turns+' turns · '+answered+' replies'],
      ['Picks accepted',rate(accepted,recommended),accepted+' of '+recommended+' offers'],
      ['Listening time',afterSeconds?Math.floor(afterSeconds/60)+'m '+afterSeconds%60+'s':'—','Total after videos'],
      ['Artist notes',stats.stories+(stats.stories===1?' story':' stories'),stats.jumps+(stats.jumps===1?' jump':' jumps')+' to a marked moment'],
      ['Returns',returns,'Return visits'],
      ['Credits per result',ratio(credits,meaningful),credits+' estimated credits · '+meaningful+' meaningful results']
    ]){
      const card=node('div');
      card.append(node('small',name),node('strong',value),node('small',caption));
      summary.append(card);
    }
    target.append(summary);
    const notice=node('div','','rs-notices');
    if(warnings.length){
      for(const item of warnings){
        const row=node('div');
        row.append(node('strong',item.title),node('small',item.detail));
        notice.append(row);
      }
    }else notice.append(node('small',shown?'No engagement warnings for this sample.':
       simulation?'Play or skip a simulated song to add an outcome.':'Engagement warnings appear as listeners respond.'));
    target.append(notice);
    const types=[...new Set(groups.map(group=>group.type))];
    if(!types.length)return;
    const filter=node('select'),caption=node('label','Compare by'),list=node('ol','','rs-rank');
    filter.setAttribute('aria-label','Compare engagement by');
    for(const type of types)filter.add(new Option(type.slice(0,1).toUpperCase()+type.slice(1),type));
    if(types.includes(selected))filter.value=selected;
    function draw(){
      list.replaceChildren(...groups.filter(group=>group.type===filter.value).sort((a,b)=>(b.score??-101)-(a.score??-101)).map(group=>{
        const row=node('li'),bar=node('progress');
        const text=group.label.replace(/_/g,' ');
        bar.value=group.answered;bar.max=Math.max(1,group.shown);bar.setAttribute('aria-label',text+' reply rate');
        row.append(node('span',text),bar,node('strong',rate(group.answered,group.shown)),
          node('small',group.shown+' views · '+group.answered+' replies · '+ group.completed+' finished · '+group.skipped+' skips · '+group.credits+' cr'),
          node('small',group.accepted+' of '+group.recommended+' picks · '+group.retained+' of '+group.afterPlays+' listened 30s+ · '+
            (group.score==null?'Learning':'Score '+group.score)));
        return row;
      }));
    }
    filter.onchange=draw;caption.append(filter);target.append(caption,list);draw();
  }
  window.SFRunwayStory={board,report};
})();
