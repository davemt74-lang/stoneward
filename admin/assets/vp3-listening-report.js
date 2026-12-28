(() => {
  'use strict';
  const counts=['starts','accepted_ms','qualified','known','completed','natural','site_ms','site_finishes','matched','unmatched','site_skips','partial','observed_ms'];
  const element=(kind,label,cls)=>{
    const node=document.createElement(kind);
    if(label!==undefined)node.textContent=label;
    if(cls)node.className=cls;
    return node;
  };
  function button(label){
    const node=element('button',label,'secondary');
    node.type='button';return node;
  }
  const minutes=ms=>(ms/60000).toLocaleString(undefined,{maximumFractionDigits:1});
  const addCounts=(a,b)=>{for(const key of counts)a[key]=(a[key]||0)+(b[key]||0);return a;};
  function mount(container,post){
    const root=element('section',undefined,'vpc-listening');
    container.append(root);
    const details=(label,handler)=>{
      const node=element('details'),caption=element('summary',label);
      caption.style.cssText='padding:1rem 0;font-weight:600;cursor:pointer';
      node.append(caption);
      node.addEventListener('toggle',()=>{
        if(!node.open||node.children.length>1)return;
        const content=element('div');node.append(content);handler(content);
      });
      root.append(node);if(root.children.length===1)node.open=true;
    };
    details('Listening report',panel=>{
      const select=element('select'),reload=button('Refresh report'),search=element('input');
      select.setAttribute('aria-label','Reporting period');
      for(const days of [7,30,90])select.add(new Option('Last '+days+' days',String(days)));
      search.type='search';search.placeholder='Filter songs';search.setAttribute('aria-label',search.placeholder);
      const controls=element('div',undefined,'vc-tools');controls.append(select,search,reload);
      const status=element('p');status.setAttribute('role','status');
      const output=element('div'),rows=new Map();
      panel.append(controls,status,output,element('p','A play qualifies after 10 accepted seconds. VP3 completion needs 80% of a measured duration. Site finishes follow the player through any local recovery.'),
        element('small','Site and VP3 clocks overlap. Observed time takes the higher reading for each play. Unmatched plays include older clients and missing receipts. No listener identity or location is inferred. Earnings are unconfigured.'));
      function draw(){
        output.replaceChildren();
        const matching=[...rows.values()].filter(x=>x.title.toLowerCase().includes(search.value.trim().toLowerCase())).sort((a,b)=>b.starts-a.starts);
        if(!matching.length){output.append(element('p',rows.size?'No matching songs.':'No VP3 starts reported in this period.'));return;}
        const total=matching.reduce(addCounts,{});
        const metrics=element('div',undefined,'vpc-metrics');
        for(const [name,value] of [
          ['Started plays',total.starts],['Observed minutes',minutes(total.observed_ms)],
          ['Qualified on VP3',total.qualified],['Site finishes',total.site_finishes]
        ]){
          const item=element('div',name);
          item.append(element('strong',value));metrics.append(item);
        }
        output.append(metrics,element('p',total.matched+' of '+total.starts+' matched on this site · '+total.unmatched+' unmatched · '+total.site_skips+' site skips · '+total.partial+' partial VP3 records'));
        for(const x of matching){
          const line=element('div',undefined,'vc-row'),identity=element('div');
          identity.append(element('b',x.title),element('small',x.starts+' starts · '+x.matched+' matched · '+x.unmatched+' unmatched · '+x.site_skips+' skips'));
          const times=element('div',minutes(x.accepted_ms)+' min on VP3');
          times.append(element('small',minutes(x.site_ms)+' min on matched site plays'));
          const result=element('div',x.known?x.completed+' / '+x.known+' VP3 completions':'VP3 duration unknown');
          result.append(element('small',x.natural+' VP3 endings · '+x.site_finishes+' site finishes'));
          line.append(identity,times,result);output.append(line);
        }
      }
      async function load(){
        select.disabled=reload.disabled=search.disabled=true;
        rows.clear();output.replaceChildren();
        try{
          let cursor=null,until_ms,pages=0;const seen=new Set();
          do {
            status.textContent='Loading listening records · page '+(++pages);
            const result=await post({action:'listening_report',days:Number(select.value),cursor,until_ms});
            if(!panel.isConnected)return;
            if(until_ms&&until_ms!==result.until_ms)throw Error('The report period changed. Refresh to retry.');
            until_ms=result.until_ms;
            cursor=result.next_cursor;
            if(cursor&&seen.has(cursor))throw Error('Incomplete report. Refresh to retry.');
            if(cursor)seen.add(cursor);
            for(const row of result.tracks){
              row.unmatched??=Math.max(0,row.starts-row.matched);row.site_skips??=0;
              if(rows.has(row.id))addCounts(rows.get(row.id),row);
              else rows.set(row.id,row);
            }
          }while(cursor);
          status.textContent='Public VP3 sessions on this site · UTC start through '+new Date(until_ms).toISOString().slice(0,16).replace('T',' ')+' UTC';
          draw();
        }catch(error){rows.clear();output.replaceChildren();status.textContent=error.message||'Report unavailable. Refresh to retry.';}
        finally{select.disabled=reload.disabled=search.disabled=false;}
      }
      select.onchange=reload.onclick=load;search.oninput=draw;void load();
    });
    details('Streaming selection',panel=>{
      const input=element('input'),find=button('Search'),previous=button('Previous'),next=button('Next');
      input.type='search';input.placeholder='Search the VP3 catalog';input.maxLength=100;input.setAttribute('aria-label',input.placeholder);
      const list=element('div'),status=element('p'),tools=element('div',undefined,'vc-tools');
      tools.append(input,find,previous,next);status.setAttribute('role','status');
      panel.append(element('p','Change one song at a time without interrupting other recordings. Import newly selected songs to link them to this site. Removing a song stops its VP3 streams.'),tools,status,list);
      let query='',offset=0,more=null;
      async function load(start,change){
        list.replaceChildren();find.disabled=input.disabled=previous.disabled=next.disabled=true;
        status.textContent=change?'Updating selection…':'Loading songs…';
        try{
          if(change)await post({action:'selection_patch',...change});
          const page=await post({action:'selection_patch',offset:start,search:query});
          if(!panel.isConnected)return;
          offset=start;more=page.next_offset;
          status.textContent=page.count+' of 500 songs selected · '+(page.items.length?'Page '+(1+offset/50):'No matching songs');
          for(const song of page.items){
            const line=element('div',undefined,'vc-row'),toggle=button(song.selected?'Remove':'Select');
            toggle.disabled=!song.selected&&!song.ready;
            toggle.onclick=()=>{
              if(!confirm((song.selected?'Remove “':'Select “')+song.title+'” for this site?'))return;
              load(offset,{recording_id:song.id,selected:!song.selected,expected_selection_revision:page.selection_revision,request_id:crypto.randomUUID()});
            };
            line.append(element('b',song.title),element('span',song.selected?'Selected':song.ready?'Available':'Unavailable'),toggle);
            list.append(line);
          }
          previous.disabled=!offset;next.disabled=more===null;
        }catch(error){status.textContent=(error.message||'Selection unavailable.')+' Search again to check the current selection.';}
        finally{find.disabled=input.disabled=false;}
      }
      find.onclick=()=>{query=input.value.trim();load(0);};
      input.onkeydown=event=>{if(event.key==='Enter'){event.preventDefault();find.click();}};
      previous.onclick=()=>load(Math.max(0,offset-50));next.onclick=()=>load(more);void load(0);
    });
    details('Local playback recovery',panel=>{
      const explanation=element('p','Choose only recordings you can stream independently. After a confirmed VP3 outage, an identical public copy can continue at the saved position. A denied or unclear response pauses playback.');
      const status=element('p');status.setAttribute('role','status');
      const list=element('div'),input=element('input'),reload=button('Refresh recordings');
      input.type='search';input.placeholder='Find a linked recording';input.setAttribute('aria-label',input.placeholder);
      const controls=element('div',undefined,'vc-tools');controls.append(input,reload);
      panel.append(explanation,controls,status,list);
      let rows=[];
      function draw(){
        list.replaceChildren();
        for(const x of rows.filter(x=>x.title.toLowerCase().includes(input.value.toLowerCase().trim()))){
          const line=element('div',undefined,'vc-row'),change=button(x.enabled?'Disable':'Enable');
          change.onclick=()=>{
            if(!x.enabled&&!confirm('I have independent permission to stream the full local copy of “'+x.title+'”. Enable recovery?'))return;
            load({recording_id:x.id,enabled:!x.enabled,confirmed:!x.enabled});
          };
          line.append(element('b',x.title),element('span',x.enabled?'Recovery enabled':'Off'),change);
          list.append(line);
        }
      }
      async function load(change={}){
        list.replaceChildren();reload.disabled=input.disabled=true;
        try{
          status.textContent='Checking linked recordings…';
          rows=(await post({action:'recovery_policy',...change})).options;
          status.textContent=rows.length?rows.filter(x=>x.enabled).length+' of '+rows.length+' enabled':'Publish and link a matching local recording to enable recovery.';
          draw();
        }catch(error){rows=[];status.textContent=error.message;}
        finally{reload.disabled=input.disabled=false;}
      }
      input.oninput=draw;reload.onclick=()=>load();void load();
    });
  }
  window.SFVP3Listening={mount};
})();
