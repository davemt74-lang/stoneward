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
    let tab='projects',familyId=null,marksOnly=false,draftsOnly=false,scope=new AbortController(),busy=false,previewController=null;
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
    const tabs={projects:'Projects',saved:'Saved versions',approval:'Needs approval',work:'Build activity',plans:'Planning',published:'Submissions'};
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
      if(item.version_count){
        const browse=(onlyMarks,onlyDrafts=false)=>{familyId=item.id;marksOnly=onlyMarks;draftsOnly=onlyDrafts;search.value='';return list('project_versions');};
        if(item.draft_count)row.append(action('Resume draft',()=>item.draft_count===1?draftPanel(item.draft_id):browse(false,true)));
        row.append(action('Version history',()=>browse(false)));
        if(item.checkpoint_count)row.append(action('Named checkpoints',()=>browse(true)));
      }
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
        const params={tab:key,q:search.value.trim(),...(before?{before}:{}),...(key==='project_versions'?{root:familyId,checkpoints:marksOnly?'1':'0',drafts:draftsOnly?'1':'0'}:{})};
        const data=key==='published'?await options.publications(params.q,Number(before)||1,signal):await options.read(params,signal);
        if(!alive(signal))return;
        body.querySelector('[data-more]')?.remove();
        if(key==='project_versions'&&!before)body.append(action('Back to projects',()=>{search.value='';return list('projects');}),element('h3',draftsOnly?'Saved edit drafts':marksOnly?'Named checkpoints':'Version history'));
        for(const item of data.items){
          const row=element('article');row.append(element('h3',item.title||label(item.request_kind)||'Canvas plan'));
          row.append(element('small',[label(item.workflow_state||item.status||item.state||item.canvas_kind),stamp(item.updated_at||item.created_at||item.submitted_at)].filter(Boolean).join(' · ')));
          if(key==='projects')projectCard(row,item);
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
        const next=key==='published'?(data.has_more?String((Number(before)||1)+1):null):data.next;
        if(next){const more=action('Load more',()=>list(key,next));more.dataset.more='1';body.append(more);}
        status.textContent=body.querySelector('article')?'':'No matching projects.';
      }catch(e){if(alive(signal))status.textContent=e.message||'Could not load projects.';}
      finally{if(alive(signal))busy=false;}
    }
    async function copyReport(data,signal){
      if(!alive(signal))return;
      const report=JSON.stringify({build:options.build,...data},null,2);
      try{await navigator.clipboard.writeText(report);if(alive(signal))status.textContent='Project report copied.';}
      catch(_){if(alive(signal))window.prompt('Copy project report',report);}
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
    async function version(id){
      const signal=reset();form.hidden=true;
      try{
        const {version:v}=await options.read({version:id},signal);if(!alive(signal))return;
        heading.textContent='My Canvas Projects';
        body.append(action('Back to list',()=>list(tab)),element('h3',v.title),element('p','Saved '+stamp(v.created_at)+' · '+label(v.details.review)),
          element('p',v.details.brief||'No original brief recorded.'),action('Open version',()=>{close();return options.openScene(id);}));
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
