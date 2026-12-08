(() => {
  'use strict';
  let current=null;
  const element=(tag,text)=>{const node=document.createElement(tag);if(text!==undefined)node.textContent=text;return node;};
  const label=value=>String(value||'').replaceAll('_',' ');
  const stamp=value=>{const date=new Date(value);return Number.isFinite(date.getTime())?date.toLocaleString():'';};
  function open(options,initial={}){
    current?.close();
    const owner=options.owner(),opener=document.activeElement;
    if(!owner)return;
    const dialog=element('dialog');dialog.className='sf-canvas-workspace';dialog.setAttribute('aria-label','My Canvas Projects');
    const head=element('header'),heading=element('h2','My Canvas Projects'),nav=element('nav'),body=element('section');
    const status=element('p');status.setAttribute('role','status');
    const form=element('form'),search=element('input');search.type='search';search.placeholder='Search projects';search.setAttribute('aria-label','Search projects');
    let feedbackOnly=false,tab='projects',familyId=null,marksOnly=false,draftsOnly=false,scope=new AbortController(),busy=false,previewController=null;
    const alive=signal=>current?.dialog===dialog&&owner===options.owner()&&!signal.aborted;
    function action(text,fn){
      const button=element('button',text);button.type='button';
      button.onclick=async()=>{
        if(button.disabled||owner!==options.owner())return;
        const signal=scope.signal;button.disabled=true;
        try{await fn(signal);}catch(e){if(alive(signal)&&e.name!=='AbortError')status.textContent=e.message||'Action failed. Try again.';}
        finally{button.disabled=false;}
      };
      return button;
    }
    function reset(){
      scope.abort();scope=new AbortController();previewController?.abort();previewController=null;
      body.replaceChildren();status.textContent='';busy=false;return scope.signal;
    }
    function close(){scope.abort();previewController?.abort();dialog.close();dialog.remove();if(current?.dialog===dialog)current=null;if(opener?.isConnected)opener.focus();}
    const instance={dialog,close,owner};current=instance;
    document.body.append(dialog);head.append(heading,action('Close',close));dialog.append(head,nav,form,status,body);
    dialog.addEventListener('cancel',event=>{event.preventDefault();close();});
    const tabs={projects:'Projects',archived:'Archived',saved:'Saved versions',approval:'Needs approval',work:'Build activity',plans:'Planning',published:'Submissions'};
    for(const [key,name] of Object.entries(tabs)){
      const button=action(name,()=>{search.value='';return list(key);});button.dataset.tab=key;nav.append(button);
    }
    const submit=element('button','Search');submit.type='submit';form.append(search,submit);
    form.onsubmit=event=>{event.preventDefault();void list(tab);};
    const nextLabels={edit:'Continue editing',approval:'Review approval',review:'Resume build review',image_review:'Review image choices',waiting:'Check build status',inspect:'Inspect build'};
    function projectCard(row,item){
      row.append(element('p',[item.version_count+' saved '+(item.version_count===1?'version':'versions'),
        item.approval_count?item.approval_count+' awaiting approval':'',item.checkpoint_count?item.checkpoint_count+' named '+(item.checkpoint_count===1?'checkpoint':'checkpoints'):''].filter(Boolean).join(' · ')));
      if(item.target_title!==item.title)row.append(element('p',item.target_title));
      row.append(action(nextLabels[item.next_action],async signal=>{
        const data=await options.read({tab:'projects',card:item.id},signal);
        if(!alive(signal))return;
        const live=data.items[0];
        if(!live||live.next_action!==item.next_action||live.target!==item.target||live.request_id!==item.request_id){
          await list('projects');if(current===instance)status.textContent='The project changed. Choose its updated action.';return;
        }
        if(live.next_action==='approval'){
          const {proposal}=await options.read({id:live.target},signal);
          if(!alive(signal))return;
          if(!['awaiting_approval','approved'].includes(proposal.status)){await list('projects');return;}
          close();options.review(proposal);return;
        }
        if(live.next_action==='waiting'){status.textContent='This build is still in progress. Check again for its saved version.';return;}
        if(live.next_action==='edit'){await editVersion(live.target,signal);return;}
        close();
        if(live.next_action==='image_review')return options.reviewImages(live.request_id);
        return options.openScene(live.target,live.next_action==='review'?live.request_id:undefined);
      }));
      const manage=element('details'),summary=element('summary','Organize project');manage.append(summary);
      const change=async(field,value,s)=>{
        await options.write({action:'project_label',id:item.id,field,value,expected:item[field]},s);
        if(alive(s))await list(tab);
      };
      const nameLabel=element('label','Project name '),name=element('input');name.maxLength=80;name.value=item.project_name??item.title;nameLabel.append(name);
      manage.append(nameLabel,action('Rename project',s=>change('project_name',name.value,s)),
        action(item.pinned?'Unpin project':'Pin project',s=>change('pinned',item.pinned?0:1,s)),
        action(item.archived?'Return to projects':'Archive project',s=>change('archived',item.archived?0:1,s)));
      row.append(manage);
      if(item.music_version)row.append(action('Test playback',()=>playbackPanel(item.music_version)));
      if(item.version_count){
        const browse=(onlyMarks,onlyDrafts=false,notes=false)=>{feedbackOnly=notes;familyId=item.id;marksOnly=onlyMarks;draftsOnly=onlyDrafts;search.value='';return list('project_versions');};
        const feedback=action('Checkpoint feedback',()=>browse(false,false,true)),count=element('small');
        count.dataset.feedbackRoot=String(item.id);
        function update(total){count.textContent=total+' open feedback '+(total===1?'comment':'comments');}
        update(item.open_feedback||0);feedback.hidden=count.hidden=!item.reviewed_versions;
        row.append(feedback,count);
        if(item.draft_count)row.append(action('Resume draft',()=>item.draft_count===1?draftPanel(item.draft_id):browse(false,true)));
        row.append(action('Version history',()=>browse(false)));
        if(item.checkpoint_count)row.append(action('Named checkpoints',()=>browse(true)));
      }
    }
    function watchFeedback(signal){
      let loading=false;
      async function refresh(){
        if(loading||document.hidden||!alive(signal))return;
        const badges=[...body.querySelectorAll('[data-feedback-root]')];loading=true;
        try{
          for(let i=0;i<badges.length;i+=64){
            const batch=badges.slice(i,i+64);
            const {counts}=await options.read({feedback_counts:batch.map(node=>node.dataset.feedbackRoot).join(',')},signal);
            if(!alive(signal))return;
            for(const badge of batch){
              const total=Number(counts[badge.dataset.feedbackRoot]||0);
              badge.textContent=total+' open feedback '+(total===1?'comment':'comments');
              if(total){badge.hidden=false;badge.previousElementSibling.hidden=false;}
            }
          }
        }catch(_){/* Retry on focus or the next interval. */}finally{loading=false;}
      }
      const timer=setInterval(refresh,10000);
      window.addEventListener('focus',refresh,{signal});document.addEventListener('visibilitychange',refresh,{signal});
      signal.addEventListener('abort',()=>clearInterval(timer),{once:true});
    }
    async function playbackPanel(id){
      const signal=reset();form.hidden=true;
      const {version:v}=await options.read({version:id},signal);if(!alive(signal))return;
      body.append(action('Back to projects',()=>list(tab)),element('h3','Test playback · '+v.title));
      const tracks=options.tracks(v.tracks);
      if(!tracks.length){body.append(element('p','No playable published tracks for this version.'));return;}
      const label=element('label','Song '),select=element('select'),probe=element('p'),result=element('p');
      for(const t of tracks)select.add(new Option(t.title,t.id));
      label.append(select);probe.setAttribute('role','status');
      const selected=()=>tracks.find(t=>t.id===select.value),clock=n=>Number.isFinite(n)?Math.floor(n/60)+':'+String(Math.floor(n)%60).padStart(2,'0'):'unknown';
      function report(){
        const data=options.playerReport(),events=data.events.filter(e=>e.track===select.value);
        const current=data.track_id===select.value?data:null;
        const t=selected(),last=events.at(-1),end=events.findLast(e=>e.event==='natural_end'||e.event==='early_end');
        const next=events.findLast(e=>e.event==='playlist_advance');
        return {version_id:id,track_id:t.id,source:t.audio_source?.kind==='vp3'?'VP3':(t.public_stream_kind||'local'),
          expected_seconds:t.public_stream_seconds||t.duration||null,position_seconds:current?.position_seconds??last?.seconds??null,
          last_completion:end?.event??null,playlist_advanced_at:next?.time??null,events,
          current:current?{...current,events}:null};
      }
      function update(){
        const r=report();result.textContent=r.source+' · Expected '+clock(r.expected_seconds)+' · Position '+clock(r.position_seconds)+
          (r.last_completion?' · '+(r.last_completion==='natural_end'?'Reached the end':'Ended early'):'')+
          (r.playlist_advanced_at?' · Playlist advanced':'');
      }
      let probing;
      select.onchange=()=>{probing?.abort();probe.textContent='';update();};
      signal.addEventListener('abort',()=>probing?.abort(),{once:true});
      body.append(label,action('Test stream',async()=>{
        const run=new AbortController();probing=run;
        try{const seconds=await options.inspectTrack(selected(),run.signal,message=>{if(!run.signal.aborted)probe.textContent=message;});
          if(!run.signal.aborted)probe.textContent='Stream checked · decoded duration '+clock(seconds);}
        catch(e){if(!run.signal.aborted)probe.textContent='Stream check failed. '+(e.message||'');}
      }),action('Play / replay song',()=>options.playTrack(selected(),0)),
      action('Play as playlist',()=>options.playTracks(id,tracks,select.selectedIndex)),probe,result,
      action('Copy playback report',s=>copyReport(report(),s,'Playback')));
      for(const playlist of v.playlists||[]){
        const queue=options.tracks({ids:playlist.ids});
        if(queue.length)body.append(action('Play playlist · '+playlist.title,()=>options.playTracks(id,queue,0,playlist.title)));
      }
      const timer=setInterval(update,500);signal.addEventListener('abort',()=>clearInterval(timer),{once:true});update();
    }
    async function draftPanel(id){
      const signal=reset();form.hidden=true;
      try{
        const {draft,latest_id:latest}=await options.read({edit_draft:id},signal);
        if(!alive(signal))return;
        body.append(action('Back to projects',()=>list('projects')),element('h3','Edit draft · '+draft.title),element('p','Version #'+id));
        const conflict=draft.choices.length>1;
        if(conflict)body.append(element('p','These edits were saved from different drafts. Choose the text to keep.'));
        if(!draft.choices.length){body.append(element('p','There is no saved edit draft for this version.'));return;}
        if(latest!==id)body.append(element('p','A newer version is available (#'+latest+').'));
        async function resume(target,s){
          if(!options.canEdit(target.id,target.choices[0].text))return;
          if(!alive(s))return;
          close();return options.openScene(target.id,undefined,true,target);
        }
        for(const choice of draft.choices){
          const row=element('article');row.append(element('pre',choice.text));
          const args={id,revision:draft.revision,key:choice.key};
          if(conflict)row.append(action('Keep this text',async s=>{
            const {draft:updated}=await options.write({action:'draft_resolve',...args},s);
            if(alive(s)){window.SFCanvasEditDrafts?.reviewed(updated);await draftPanel(id);}
          }));
          else{
            row.append(action(latest===id?'Continue editing':'Continue on original',s=>resume(draft,s)));
            if(latest!==id)row.append(action('Copy draft to latest',async s=>{
              const result=await options.write({action:'draft_copy',...args,target:latest},s);if(!alive(s))return;
              if(result.draft.choices.length>1)await draftPanel(latest);else await resume(result.draft,s);
            }));
          }
          row.append(action('Discard this text',async s=>{
            if(!confirm('Discard this saved edit text?'))return;
            const {draft:updated}=await options.write({action:'draft_discard',...args},s);
            if(alive(s)){window.SFCanvasEditDrafts?.reviewed(updated);await draftPanel(id);}
          }));body.append(row);
        }
      }catch(e){if(alive(signal))status.textContent=e.message||'Could not open the saved edit.';}
    }
    async function feedbackDraft(source,note,target){
      const signal=reset();form.hidden=true;
      body.append(action('Back to feedback',()=>version(source.id)),element('h3','Create edit draft from feedback'));
      const {draft,latest_id:latest}=await options.read({edit_draft:target||source.id},signal);
      if(!alive(signal))return;
      if(!target&&latest!==source.id){
        body.append(action('Edit this checkpoint',()=>feedbackDraft(source,note,source.id)),
          action('Apply to latest',()=>feedbackDraft(source,note,latest)));return;
      }
      if(draft.choices.length>1){
        body.append(element('p','Choose which saved draft to keep before adding feedback.'),action('Review saved texts',()=>draftPanel(draft.id)));return;
      }
      const song=note.track?(options.tracks({ids:[note.track]})[0]?.title||note.track):'';
      const time=Math.floor(note.seconds/60)+':'+String(note.seconds%60).padStart(2,'0');
      const origin=(note.checkpoint||source.checkpoint_name||source.title)+' (#'+source.id+')';
      const context='Feedback on '+origin+(song?' · '+song+' at '+time:'');
      const addition=context+' — '+note.text;
      const existing=draft.choices[0]?.text||'/edit';
      const label=element('label','Edit draft preview '),field=element('textarea');field.rows=4;
      const instruction=addition.replace(/[\u0000-\u001f\u007f]+/g,' ');
      field.value=note.application?.target===draft.id&&existing.includes(instruction)?existing:(existing+' '+instruction).trim();label.append(field);
      const operation=crypto.randomUUID().replaceAll('-','');
      body.append(element('p','Saving to '+draft.title+' (#'+draft.id+')'),label,
        action('Save edit draft',async s=>{
          await options.write({action:'apply_feedback',id:source.id,target:draft.id,note:note.nonce,
            application:note.application?.key||null,revision:draft.revision,text:field.value,operation},s);
          if(alive(s))await draftPanel(draft.id);
        }),action('Refresh draft preview',()=>feedbackDraft(source,note,draft.id)));
    }
    async function feedbackResults(source,note){
      const signal=reset();form.hidden=true;
      body.append(action('Back to feedback',()=>version(source.id)),element('h3','Review result'),element('p',note.text));
      async function page(before){
        const {items}=await options.read({feedback_results:source.id,note:note.nonce,...(before?{before}:{})},signal);
        if(!alive(signal))return;
        body.querySelector('[data-more]')?.remove();
        if(!items.length&&!before)body.append(element('p','No newer saved result of this edit yet.'));
        for(const result of items.slice(0,24)){
          const row=element('article');row.append(element('h4',result.title+' (#'+result.id+')'),
            action('Review this version',()=>version(Number(result.id),{source,note})));body.append(row);
        }
        if(items.length>24){const more=action('Load more',()=>page(items[23].id));more.dataset.more='1';body.append(more);}
      }
      await page(null);
    }
    async function editVersion(id,signal){
      if(!options.canEdit(id))return;
      await options.write({action:'remember_edit',id:Number(id)},signal);
      if(!alive(signal))return;
      close();return options.openScene(id,undefined,true);
    }
    async function list(key,before=null){
      if(before&&busy)return;
      const signal=before?scope.signal:reset();tab=key;form.hidden=false;
      for(const node of nav.children)node.setAttribute('aria-pressed',String(node.dataset.tab===key));
      busy=true;status.textContent='Loading…';
      try{
        const params={tab:key==='archived'?'projects':key,...(key==='archived'?{archived:'1'}:{}),q:search.value.trim(),...(before?{before}:{}),...(key==='project_versions'?{root:familyId,feedback:feedbackOnly?'1':'0',checkpoints:marksOnly?'1':'0',drafts:draftsOnly?'1':'0'}:{})};
        const data=key==='published'?await options.publications(params.q,Number(before)||1,signal):await options.read(params,signal);
        if(!alive(signal))return;
        body.querySelector('[data-more]')?.remove();
        if(key==='project_versions'&&!before)body.append(action('Back to projects',()=>{search.value='';return list('projects');}),element('h3',feedbackOnly?'Checkpoint feedback':draftsOnly?'Saved edit drafts':marksOnly?'Named checkpoints':'Version history'));
        for(const item of data.items){
          const row=element('article');row.append(element('h3',item.title||label(item.request_kind)||'Canvas plan'));
          row.append(element('small',[label(item.workflow_state||item.status||item.state||item.canvas_kind),stamp(item.updated_at||item.created_at||item.submitted_at)].filter(Boolean).join(' · ')));
          if(key==='projects'||key==='archived')projectCard(row,item);
          if(key==='project_versions'&&item.has_draft)row.append(action('Resume draft',()=>draftPanel(item.id)));
          if(key==='project_versions'&&item.checkpoint_name)row.append(element('p','Checkpoint · '+item.checkpoint_name));
          if(key==='saved'||key==='project_versions')row.append(action('Version details',()=>version(item.id)));
          if(key==='approval')row.append(action('Review brief',async s=>{
            const value=await options.read({id:item.id},s);if(!alive(s))return;close();options.review(value.proposal);
          }));
          if(key==='work'){
            const id=Number(item.candidate_scene_id||item.scene_id);
            if(id)row.append(action('Open build activity',()=>{close();return options.openScene(id);}));
            else row.append(element('p','The build has not saved a candidate yet.'));
            if(item.scene_id&&item.request_id&&(!item.workflow_state||['testing','reviewing','needs_repair','repairing','ready'].includes(item.workflow_state))){
              row.append(action('Resume review',()=>{close();return options.openScene(Number(item.scene_id),item.request_id);}));
            }
          }
          if(key==='plans'&&item.recoverable)row.append(action('Recover project',async s=>{
            const result=await options.write({action:'recover_plan',request_id:item.id},s);
            if(alive(s)){await list(key);if(current===instance)status.textContent=result.state==='failed'?'Interrupted plan closed. Its token hold is released. You can request a new plan.':'Planning status updated.';}
          }));
          if(['plans','approval','work'].includes(key))row.append(action('Copy project report',async s=>{
            const {report}=await options.read({report:key==='plans'?'plan':'proposal',target:item.id},s);
            await copyReport(report,s);
          }));
          if(key==='published')publication(row,item,()=>list(key));
          body.append(row);
        }
        if(!before&&(key==='projects'||key==='archived'))watchFeedback(signal);
        const next=key==='published'?(data.has_more?String((Number(before)||1)+1):null):data.next;
        if(next){const more=action('Load more',()=>list(key,next));more.dataset.more='1';body.append(more);}
        status.textContent=body.querySelector('article')?'':'No matching projects.';
      }catch(e){if(alive(signal))status.textContent=e.message||'Could not load projects.';}
      finally{if(alive(signal))busy=false;}
    }
    async function copyReport(data,signal,kind='Project'){
      if(!alive(signal))return;
      const report=JSON.stringify({build:options.build,...data},null,2);
      try{await navigator.clipboard.writeText(report);if(alive(signal))status.textContent=kind+' report copied.';}
      catch(_){if(alive(signal))window.prompt('Copy '+kind.toLowerCase()+' report',report);}
    }
    function publication(row,item,refresh){
      if(item.status!=='withdrawn')row.append(action('Preview as guest',async s=>{
        const value=await options.preview(item.id,s);if(!alive(s))return;
        previewController?.abort();previewController=new AbortController();
        for(const old of body.querySelectorAll('.sf-project-preview'))old.remove();
        const host=element('section');host.className='sf-project-preview';
        host.append(element('h4','Guest preview'),element('p',(value.scene.image_assets?.length||0)+' submitted images · no personal grants'));
        row.append(host);await options.renderPreview(value,host,previewController.signal);
      }));
      if(['approved','pending','returned'].includes(item.status))row.append(action(item.status==='approved'?'Withdraw public version':'Withdraw submission',async s=>{
        if(!confirm('Withdraw this version? Its shared link will stop opening. Existing private remixes stay with their owners.'))return;
        await options.withdraw(item.id,s);if(alive(s))await refresh();
      }));
    }
    async function version(id,review=null){
      const signal=reset();form.hidden=true;
      try{
        const {version:v}=await options.read({version:id},signal);if(!alive(signal))return;
        heading.textContent='My Canvas Projects';
        body.append(action('Back to list',()=>list(tab)),element('h3',v.title),element('p','Saved '+stamp(v.created_at)+' · '+label(v.details.review)),
          element('p',v.details.brief||'No original brief recorded.'),action('Open version',()=>{close();return options.openScene(id);}));
        if(review){
          const {source,note}=review;
          body.append(element('h4','Feedback from '+(note.checkpoint||source.title)+' (#'+source.id+')'),element('p',note.text),
            action('Mark resolved in this version',async s=>{
              await options.write({action:'resolve_feedback',id:source.id,note:note.nonce,target:Number(id),application:note.application.key},s);
              if(alive(s))await version(source.id);
            }),action('Back to feedback',()=>version(source.id)));
        }
        const checkpoint=element('form'),name=element('input'),caption=element('label','Checkpoint name'),save=element('button','Save checkpoint');
        name.maxLength=80;name.value=v.checkpoint_name||'';caption.append(name);save.type='submit';
        checkpoint.append(caption,save);
        const storeName=async value=>{
          const s=scope.signal;save.disabled=true;
          try{
            await options.write({action:'checkpoint',id:Number(id),name:value,expected:v.checkpoint_name},s);
            if(alive(s)){await version(id);if(current===instance)status.textContent=value?'Checkpoint saved.':'Checkpoint removed.';}
          }catch(error){if(alive(s))status.textContent=error.message||'Could not save checkpoint.';}
          finally{save.disabled=false;}
        };
        checkpoint.onsubmit=event=>{event.preventDefault();if(!save.disabled&&name.value.trim())void storeName(name.value.trim());};
        if(v.checkpoint_name)checkpoint.append(action('Remove checkpoint',()=>storeName('')));
        body.append(action('Edit this version',s=>editVersion(id,s)),checkpoint);
        if(v.checkpoint_name){
          body.append(action('Copy checkpoint review link',async s=>{
            const {key}=await options.write({action:'share_checkpoint',id:Number(id)},s);if(!alive(s))return;
            const url=new URL('checkpoint-review.php',document.baseURI);url.hash=id+'.'+key;
            try{await navigator.clipboard.writeText(url.href);}catch(_){window.prompt('Copy checkpoint review link',url.href);}
            if(alive(s)){await version(id);if(current===instance)status.textContent='Anyone with the link can preview this version and leave feedback.';}
          }));
          if(v.shared)body.append(action('Close review link',async s=>{
            await options.write({action:'close_checkpoint',id:Number(id)},s);if(alive(s))await version(id);
          }));
        }
        if(v.notes?.length){
          body.append(element('h4','Checkpoint feedback'));
          for(const note of v.notes){
            const row=element('article'),at=Number(note.seconds),time=Math.floor(at/60)+':'+String(at%60).padStart(2,'0');
            row.append(element('p',note.text),action(note.track?'Open version at '+time:'Open version',async()=>{
              if(note.track&&!await options.playNote(note.track,at))throw Error('Could not play the marked time. You can still open this version.');
              if(current===instance){close();await options.openScene(Number(id));}
            }));
            if(note.resolved_in){
              row.append(element('p','Resolved in version #'+note.resolved_in),action('View resolved version',()=>version(note.resolved_in)));
            }else{
              if(note.application)row.append(element('p','Drafted on version #'+note.application.target),
                action('Review result',()=>feedbackResults(v,note)));
              row.append(action('Create edit draft',()=>feedbackDraft(v,note)));
            }
            body.append(row);
          }
        }
        const requestId=crypto.randomUUID().replaceAll('-','');
        body.append(action('Restore as a new version',async s=>{
          const result=await options.write({action:'restore_version',id:Number(id),request_id:requestId},s);
          if(alive(s)){await version(result.id);if(current===instance)status.textContent='Restored as a new saved version.';}
        }));
        const relations=[...(v.previous_id?[{id:v.previous_id,title:'Previous version'}]:[]),...v.children];
        if(v.latest_id!==id&&!relations.some(item=>Number(item.id)===v.latest_id)){
          relations.push({id:v.latest_id,title:'Latest version'});
        }
        if(relations.length)body.append(element('h4','Related versions'));
        const comparison=element('section');
        for(const related of relations){
          const row=element('div');row.append(action(related.title+' (#'+related.id+')',()=>version(related.id)),
            action('Compare',async s=>{
              const result=await options.read({version:related.id},s);if(!alive(s))return;
              comparison.replaceChildren(element('h4','Selected version compared with #'+related.id));
              let changes=0;
              for(const [field,value] of Object.entries(v.details)){
                const other=result.version.details[field];if(JSON.stringify(value)===JSON.stringify(other))continue;
                const pretty=x=>typeof x==='string'?x:JSON.stringify(x,null,2);
                comparison.append(element('strong',label(field)),element('pre',pretty(value)??'None'),element('pre',pretty(other)??'None'));changes++;
              }
              if(!changes)comparison.append(element('p','No recorded differences in the compared fields.'));
            }));body.append(row);
        }
        body.append(comparison,element('h4','Publication'));
        if(!v.publications.length)body.append(element('p','Private version · no submissions.'));
        for(const item of v.publications){const row=element('article');row.append(element('strong',item.title+' · '+label(item.status)));publication(row,item,()=>version(id));body.append(row);}
        if(v.canvas_kind==='custom')body.append(action('Submit this version',()=>{close();return options.submit(id);}));
        body.append(action('Copy project report',s=>copyReport(v.report,s)));
        if(v.details.song||v.details.music||v.details.playlists)body.append(action('Copy playback report',()=>options.playback()));
        body.append(action('Delete private version',async s=>{
          if(!confirm('Delete this private version? Submitted and published copies keep their current status.'))return;
          await options.remove(Number(id),s);if(alive(s))await list('saved');
        }));
      }catch(e){if(alive(signal))status.textContent=e.message||'Could not open version.';}
    }
    dialog.showModal();if(initial.draft)void draftPanel(initial.draft);else if(initial.id)void version(initial.id);else void list(initial.tab||'projects');
  }
  window.SFCanvasWorkspace=Object.freeze({open,syncOwner(owner){if(current&&current.owner!==owner)current.close();},close(){current?.close();}});
})();
