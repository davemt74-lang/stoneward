(() => {
  'use strict';
  const ctx = window.STONEFELLOW_ADMIN_CONTEXT;
  if (!ctx) return;
  const {api, esc} = ctx;
  const time = value => value ? new Date(value).toLocaleString() : 'Never';
  const modes = {manual:'Manual only', new:'New releases from now', all:'All eligible songs'};
  const button = (key, name, disabled=false, primary=false) =>
    '<button type="button" data-sync="'+key+'" class="'+(primary?'primary':'secondary')+'" '+(disabled?'disabled':'')+'>'+name+'</button>';

  function mount(panel, connection){
    const root = document.createElement('section');
    root.className = 'vpsync';
    root.innerHTML = '<div class="vpsync-head"><h3>Song status</h3>'+button('refresh','Review catalog',false,true)+'</div>'+
      '<p role="status">Compare publication, selection and playback for every song. Reviewing the catalog does not upload music.</p><div data-details></div>';
    panel.replaceChildren(root);
    const status=root.querySelector('[role=status]'), area=root.querySelector('[data-details]');
    let busy=false, data=null, query='', filter='', page=0, mode='manual', excluded=new Set(), preview='';
    let byAlbum=false;
    const art=src=>/^api\/vp3-music\.php\?action=artwork&target=(album|song)&key=[a-f0-9]{64}&v=[a-f0-9]{64}$/.test(src||'')
      ? '<img loading="lazy" decoding="async" alt="" width="48" height="48" src="'+esc(src)+'">' : '';
    const describe=(m={},local=false)=>{
      const title=local?m.local_album:m.album;
      const track=local?m.local_number:m.track_number;
      const cover={song:'Song image',album:'Album cover',none:'No cover'}[local?m.local_source:m.artwork];
      return [title,!local&&m.album_id?'VP3 album #'+m.album_id:'',track?'Track '+track:'',cover].filter(Boolean).join(' · ');
    };
    const group=r=>r.mapping?.local_key|| (r.mapping?.album_id?'vp3-'+r.mapping.album_id:'singles');
    const rows=()=>{
      const found=data.items.filter(r=>(!query||[r.title,r.mapping?.artist,r.mapping?.local_album,r.mapping?.album].join(' ').toLowerCase().includes(query))&&
      (!filter||({selected:r.selected, ready:r.ready, local:r.eligible, errors:!!r.error, planned:planned(r), remote:!r.id, changed:r.mapping?.changed})[filter]));
      if(!byAlbum)return found;
      const groups=new Map();
      for(const item of found){
        if(!groups.has(group(item)))groups.set(group(item),[]);
        groups.get(group(item)).push(item);
      }
      const position=r=>r.mapping?.local_number||r.mapping?.track_number||1e9;
      return [...groups.values()].flatMap(g=>g.sort((a,b)=>position(a)-position(b)));
    };
    const planned=r=>!!(mode==='all'&&r.eligible&&!excluded.has(r.id)&&r.job!=='review'&&r.job!=='failed');
    const field=(id)=>area.querySelector('[data-'+id+']');
    const canWrite=()=>data.enabled&&!data.stale;
    const hasEdits=()=>mode!==data.mode||!!data.items.find(r=>r.id&&!!r.excluded!==excluded.has(r.id));
    function controls(){
      const n=data.items.filter(planned).length;
      field('actions').innerHTML='<label>Publication mode<select data-mode '+(preview?'disabled':'')+'>'+
        Object.entries(modes).map(([k,v])=>'<option value="'+k+'" '+(k===mode?'selected':'')+'>'+v+'</option>').join('')+'</select></label>'+
        (data.revisit&&!preview?button('revisit','Preview previous settings',!canWrite()):'')+
        (preview?'':button('preview','Preview changes',!canWrite()||mode==='manual'))+
        (data.mode==='manual'?'':button('stop','Stop automatic publishing')+button('run','Run a pass now',!canWrite()||hasEdits()||!!preview,true));
      field('proposal').innerHTML=(data.revisit?'<p>Reconnected to the same site. Publishing is manual until you review and confirm a new policy.</p>':'')+
        (mode==='new'?'<p>Existing public tracks stay manual. Only tracks first made public after enabling this policy can be sent.</p>':'')+
        (mode!=='manual'||data.mode!=='manual'?'<p>Schedule <code>php cron-vp3-catalog.php</code> in the site folder for unattended publishing. A pass can start up to four recordings. It stops adding work after 12 seconds or 24 MiB.</p>':'')+
        (!canWrite()&&!data.stale?'<p>Enable site publishing in VP3 before sending a song.</p>':'')+
        (preview?'<div class="vpsync-preview"><b>Preview · '+n+' eligible now · '+excluded.size+' excluded</b>'+
          '<p>Future eligible public songs will be published to this artist workspace. Existing recordings stay intact. Selection for streaming is separate.</p>'+
          '<label><input type="checkbox" data-confirm> I have permission to publish the included recordings on VP3.</label>'+
          '<div class="vpsync-head">'+button('cancel','Cancel')+button('save','Enable automatic publishing',true,true)+'</div></div>':'');
    }
    function activity(row){
      if(!row.last)return 'No confirmed VP3 play';
      const active=Date.now()-row.last;
      return (row.ready&&active>=0&&active<90000?'Recent VP3 play':'Last VP3 play')+' · '+time(row.last);
    }
    function table(){
      const hits=rows(), pages=Math.max(1,Math.ceil(hits.length/20));
      page=Math.min(pages-1,Math.max(0,page));
      field('views').innerHTML=button('songs','Songs',false,!byAlbum)+button('albums','Albums',false,byAlbum);
      field('views').querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.sync===(byAlbum?'albums':'songs'))));
      const groups=new Map();
      if(byAlbum)for(const row of hits)groups.set(group(row),(groups.get(group(row))||0)+1);
      const subset=hits.slice(page*20,page*20+20);
      field('items').innerHTML=subset.map((row,i)=>{
        const m=row.mapping||{}, local=describe(m,true), remote=describe(m);
        const n=groups.get(group(row));
        const heading=byAlbum&&(!i||group(subset[i-1])!==group(row))?
          '<h4 class="vpsync-album">'+art(m.album_image)+esc(m.local_album||m.album||'No album')+' · '+n+(n===1?' song':' songs')+'</h4>':'';
        return heading+'<div class="vpsync-item" data-row="'+i+'"><div>'+art(m.image)+'<strong>'+esc(row.title)+'</strong>'+
        (m.artist?'<small>'+esc(m.artist)+'</small>':'')+
        (local?'<small>Stoneward · '+esc(local)+'</small>':'')+
        (remote?'<small>VP3 · '+esc(remote)+'</small>':'')+
        (row.metadata_conflict?'<small class="vpsync-warn">Review VP3 edits before updating credits or artwork.</small>':
          m.changed?'<small class="vpsync-warn">Review changes in Publish to VP3</small>':'')+
        '<small>'+esc(row.status)+'</small>'+
        (row.error?'<small class="vpsync-warn">'+esc(row.error)+'</small>':'')+
        (row.job?'<small>Queue · '+esc(row.job)+'</small>':'')+'</div>'+
        '<div><b>'+(row.ready?'Ready to stream':row.linked?'Linked':row.selected?'Selected':row.rid?'Not selected':'Local')+'</b>'+
        '<small>'+esc(activity(row))+'</small></div><div>'+
        (preview&&planned(row)?'<small>Will publish</small>':'')+
        (row.id&&(row.eligible||excluded.has(row.id))&&mode!=='manual'?'<label><input type="checkbox" data-exclude '+(excluded.has(row.id)?'checked ':'')+(preview?'disabled':'')+'> Exclude</label>':'')+
        (row.attach?button('attach','Review match',!canWrite()||!!preview):'')+
        (row.job==='failed'?button('retry','Retry',!canWrite()||!!preview):'')+
        button('inspect','Details')+'</div></div>';}).join('')||'<p>No songs in this view.</p>';
      field('pager').innerHTML='<small>'+hits.length+' songs · Page '+(page+1)+' of '+pages+'</small>'+
        button('prev','Previous',page===0)+button('next','Next',page+1>=pages);
    }
    function render(){
      area.innerHTML='<div class="vpsync-brief"><strong>'+modes[data.mode]+'</strong>'+
        '<span>'+data.ready+' ready · '+data.selected+' selected · '+Math.max(0,500-data.selected)+' of 500 remaining · '+data.pending+' pending · '+data.failed+' failed</span>'+
        '<small>Last job claimed '+esc(time(data.last_run))+'</small></div><div class="vpsync-head" data-actions></div><div data-proposal></div>'+
        '<div class="vpsync-head" role="group" aria-label="Catalog views" data-views></div>'+
        '<div class="vpsync-head"><input type="search" data-search placeholder="Songs, albums or artists" aria-label="Search songs, albums or artists">'+
        '<select data-filter aria-label="Filter catalog"><option value="">All songs</option><option value="selected">Selected</option>'+
        '<option value="ready">Ready to stream</option><option value="local">Eligible local</option><option value="remote">VP3 only</option>'+
        '<option value="errors">Needs attention</option><option value="changed">Catalog changes</option>'+(preview?'<option value="planned">Will publish now</option>':'')+
        '</select></div><div data-items></div><div class="vpsync-head" data-pager></div>';
      field('search').value=query;field('filter').value=filter;
      controls(); table();
    }
    function inspect(row,match){
      const d=document.createElement('dialog');
      d.className='vpc vpc-dialog';
      const m=row.mapping||{},local=describe(m,true),remote=describe(m);
      d.innerHTML='<h2>'+esc(row.title)+'</h2><p>'+esc(row.status)+'</p>'+
        (local?'<p>'+art(m.image)+' Stoneward · '+esc(local)+'</p>':'')+
        (remote?'<p>VP3 · '+esc(remote)+'</p>':'')+
        '<p>Stoneward · '+esc(row.id||'No local track')+'<br>VP3 · '+esc(row.rid||row.attach||'No recording')+'</p>'+
        '<p>'+(row.selected?'Selected':'Not selected')+' · '+(row.linked?'Linked':'Not linked')+' · '+(row.ready?'Ready':'Not ready')+'</p>'+
        '<p>'+esc(activity(row))+'</p>'+
        (match?'<p>The full audio matches a public VP3 recording. Attach it to this site with its current credits and selection unchanged?</p>':
          '<p>Use Import songs to link a recording for playback. Updates and withdrawals require separate review.</p>')+
        '<footer>'+button('close','Close')+(match?button('accept','Attach recording',false,true):'')+'</footer>';
      document.body.append(d);
      d.querySelector('[data-sync=close]').onclick=()=>d.close();
      if(match)d.querySelector('[data-sync=accept]').onclick=()=>{d.close();void post('sync_attach',{track_id:row.id,confirmed:true})};
      d.addEventListener('close',()=>d.remove(),{once:true});
      d.showModal();
    }
    async function post(action,fields={}){
      if(busy)return;
      busy=true;area.inert=true;
      root.setAttribute('aria-busy','true');
      status.textContent=action==='sync_run'?'Checking the queue and provider receipts…':'Reviewing the current catalog…';
      try{
        const result=await api('vp3-music.php',{action,expected_revision:connection.revision,
          ...(action==='sync_inventory'?{}:{version:data.version}),...fields});
        if(!root.isConnected)return;
        data=result;preview=data.review||'';
        if(!preview){
          mode=data.mode;
          excluded=new Set(data.items.filter(r=>r.excluded).map(r=>r.id));
          if(filter==='planned')filter='';
        }
        status.classList.toggle('vpsync-warn',!!data.stale);
        status.textContent=(data.stale||({done:(data.processed>1?data.processed+' recordings published.':'Recording published or attached.'),retry:'Delivery uncertain. The next pass checks the receipt first.',failed:'Review the failed item.',idle:'No recordings due.',stopped:'Automatic publishing stopped.'})[data.outcome]||'Catalog reviewed.')+' · '+time(data.time);
        render();
      }catch(e){status.textContent=e.message;status.classList.add('vpsync-warn');}
      finally{busy=false;area.inert=false;root.removeAttribute('aria-busy');}
    }
    const record=node=>rows()[page*20+Number(node.closest('[data-row]')?.dataset.row)];
    root.oninput=e=>{
      if(e.target.matches('[data-search]')){query=e.target.value.toLowerCase();page=0;table();}
    };
    root.onchange=e=>{
      const el=e.target;
      if(el.matches('[data-filter]')){filter=el.value;page=0;table();}
      if(el.matches('[data-mode]')){mode=el.value;controls();table();}
      if(el.matches('[data-exclude]')){
        const id=record(el).id;
        if(el.checked)excluded.add(id);else excluded.delete(id);
        controls();
      }
      if(el.matches('[data-confirm]'))area.querySelector('[data-sync=save]').disabled=!el.checked;
    };
    root.onclick=e=>{
      const b=e.target.closest('button[data-sync]');if(!b||busy||b.disabled)return;
      const key=b.dataset.sync;
      if(key==='songs'||key==='albums'){
        byAlbum=key==='albums';page=0;table();field('views').querySelector('[data-sync='+key+']').focus({preventScroll:true});return;
      }
      if(key==='refresh')return post('sync_inventory');
      if(key==='revisit'&&data.revisit){
        mode=data.revisit.mode;
        excluded=new Set(data.revisit.excluded);
        return post('sync_preview',{mode,excluded:[...excluded]});
      }
      if(key==='preview')return post('sync_preview',{mode,excluded:[...excluded]});
      if(key==='cancel'){preview='';if(filter==='planned')filter='';render();return;}
      if(key==='save')return post('sync_configure',{mode,excluded:[...excluded],confirmed:true,review:preview});
      if(key==='stop')return post('sync_configure',{mode:'manual'});
      if(key==='run')return post('sync_run');
      if(key==='prev'||key==='next'){page+=key==='prev'?-1:1;table();return;}
      const row=record(b);
      if(key==='retry')return post('sync_retry',{track_id:row.id,confirmed:true});
      if(key==='inspect'||key==='attach')inspect(row,key==='attach');
    };
  }
  window.SFVP3CatalogSync={mount};
})();
