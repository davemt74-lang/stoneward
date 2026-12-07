(() => {
  'use strict';

  const kinds = Object.freeze({
    canvas: {title: 'Choose canvases', search: 'Search canvases', loading: 'Loading your canvases…', empty: 'No saved canvases are available yet.', fallback: 'Untitled canvas'},
    knowledge: {title: 'Choose artist knowledge', search: 'Search artist knowledge', loading: 'Loading published knowledge…', empty: 'No artist knowledge is available yet.', fallback: 'Artist knowledge'},
    production: {title: 'Choose production projects', search: 'Search production projects', loading: 'Loading production projects…', empty: 'No authorized projects are available.', fallback: 'Production project'},
    lyrics: {title: 'Choose lyrics', search: 'Search songs with lyrics', loading: 'Loading published lyrics…', empty: 'No song lyrics are published yet.', fallback: 'Untitled song'},
    me: {title: 'Choose your account data', search: 'Search account data or fields', loading: 'Loading account data categories…', empty: 'No account data categories are available.', fallback: 'Account data'},
    merch: {title: 'Choose merch', search: 'Search merch', loading: 'Loading public merch…', empty: 'No public merch is available yet.', fallback: 'Untitled merch'},
    playlists: {title: 'Choose playlists', search: 'Search playlists and tracks', loading: 'Loading available playlists…', empty: 'No playlists are available.', fallback: 'Untitled playlist'},
    stories: {title: 'Choose stories', search: 'Search stories', loading: 'Loading published stories…', empty: 'No stories are published yet.', fallback: 'Untitled story'},
    tickets: {title: 'Choose ticket offers', search: 'Search ticket offers', loading: 'Loading public ticket offers…', empty: 'No public ticket offers are available yet.', fallback: 'Untitled ticket offer'}
  });
  let current = null;
  let nextId = 0;

  const node = (tag, className, text) => {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  };
  const button = (text, className = '') => {
    const element = node('button', className, text);
    element.type = 'button';
    return element;
  };
  const textValue = value => typeof value === 'string' ? value.trim() : '';
  const validStoryTag = value => typeof value === 'string' && value.length <= 64 && /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(value);
  const imageUrl = value => {
    if (typeof value !== 'string' || !value.trim()) return '';
    try {
      const url = new URL(value, document.baseURI);
      return ['http:', 'https:'].includes(url.protocol) && url.origin === window.location.origin && !url.username && !url.password ? url.href : '';
    } catch (_) {
      return '';
    }
  };
  function validId(kind, value) {
    if (typeof value !== 'string') return false;
    if (kind === 'stories') return /^[1-9][0-9]{0,18}$/.test(value) && (value.length < 19 || value <= '9223372036854775807');
    if (kind === 'canvas') return /^[1-9][0-9]*$/.test(value);
    if (kind === 'lyrics') return /^[A-Za-z0-9_-]{1,180}$/.test(value);
    if (kind === 'me') return /^[a-z][a-z0-9_]{0,63}$/.test(value);
    if (kind === 'playlists') return /^(?:own|artist)-[1-9][0-9]{0,18}$/.test(value);
    return /^[A-Za-z0-9_-]+$/.test(value);
  }

  function open(options = {}) {
    if (!options || typeof options !== 'object') return Promise.resolve(null);
    const config = Object.prototype.hasOwnProperty.call(kinds, options.kind) ? kinds[options.kind] : null;
    if (!config || typeof options.load !== 'function' || options.signal?.aborted) return Promise.resolve(null);
    const opener = current?.opener || document.activeElement;
    current?.close(null, false);

    return new Promise(resolve => {
      const prefix = 'canvasResourcePicker-' + (++nextId);
      const dialog = node('dialog', 'sf-canvas-resource-picker');
      dialog.setAttribute('aria-labelledby', prefix + '-title');
      dialog.setAttribute('aria-describedby', prefix + '-description');
      const panel = node('section', 'sf-canvas-resource-picker-panel');
      const header = node('header');
      const title = node('h2', '', config.title);
      title.id = prefix + '-title';
      const accountPicker = options.kind === 'me';
      const selectionLimit = ['knowledge', 'production'].includes(options.kind) ? 8 : Infinity;
      const description = node('p', '', accountPicker
        ? 'Choose which data categories your canvas can request. You control access to each category separately when the canvas opens.'
        : options.kind==='playlists'?'Choose your own or published artist playlists. Track order is preserved; the agent designs the experience you request. Selection does not play music or start a build.':'Choose items to add to your prompt. Adding selections does not start a build.');
      description.id = prefix + '-description';
      const searchLabel = node('label', 'sf-canvas-resource-search');
      const search = node('input');
      search.type = 'search';
      search.placeholder = config.search;
      searchLabel.append(node('span', '', config.search), search);
      header.append(title, description, searchLabel);
      const storyPicker = options.kind === 'stories';
      const lyricsPicker = options.kind === 'lyrics';
      let storyTag = storyPicker && validStoryTag(options.storyTag) ? options.storyTag : '';
      const body = node('div', 'sf-canvas-resource-picker-body');
      const status = node('p', 'sf-canvas-resource-status');
      status.setAttribute('role', 'status');
      const retry = button('Try again');
      retry.hidden = true;
      const results = node('div', 'sf-canvas-resource-options');
      body.append(status, retry);
      let allStoriesRow, allStoriesInput, allStoriesDetail, tagFilter, tagLabel, clearTag;
      if (storyPicker) {
        tagFilter = node('div', 'sf-canvas-resource-tag-filter');
        tagFilter.hidden = true;
        tagLabel = node('span');
        clearTag = button('Clear tag filter');
        clearTag.hidden = options.storyTagLocked === true;
        tagFilter.append(tagLabel, clearTag);
        allStoriesRow = node('label', 'sf-canvas-resource-row');
        allStoriesRow.hidden = true;
        allStoriesInput = node('input');
        allStoriesInput.type = 'checkbox';
        const copy = node('span', 'sf-canvas-resource-row-copy');
        const heading = node('strong', '', 'All Stories');
        allStoriesDetail = node('small');
        heading.id = prefix + '-all-stories';
        allStoriesDetail.id = prefix + '-all-stories-detail';
        allStoriesInput.setAttribute('aria-labelledby', heading.id);
        allStoriesInput.setAttribute('aria-describedby', allStoriesDetail.id);
        copy.append(heading, allStoriesDetail);
        allStoriesRow.append(allStoriesInput, copy);
        body.append(tagFilter, allStoriesRow);
      }
      body.append(results);
      const footer = node('footer');
      const count = node('span', 'sf-canvas-resource-count');
      count.setAttribute('aria-live', 'polite');
      const actions = node('div', 'sf-canvas-resource-actions');
      const cancel = button('Cancel');
      const add = button('Add selections', 'sf-canvas-resource-primary');
      actions.append(cancel, add);
      footer.append(count, actions);
      panel.append(header, body, footer);
      dialog.append(panel);

      const request = new AbortController();
      const selected = new Set();
      const paged=options.kind==='canvas'&&options.paged===true;
      let nextPage=null,loadSequence=0,searchTimer;
      const more=button('Load more canvases'),chosen=node('div');
      if(paged){
        for(const id of options.selectedIds||[])if(validId('canvas',id))selected.add(id);
        more.hidden=true;body.append(more,chosen);more.onclick=()=>load(true);
      }
      const rows = [];
      let allStories = storyPicker && options.selectedAll === true;
      let items = [];
      let ready = false;
      let loading = false;
      let settled = false;

      function close(value = null, restoreFocus = true) {
        if (settled) return;
        settled = true;
        clearTimeout(searchTimer);request.abort();
        options.signal?.removeEventListener('abort', aborted);
        window.removeEventListener('pagehide', leaving);
        if (current?.dialog === dialog) current = null;
        if (dialog.open) dialog.close();
        dialog.remove();
        if (restoreFocus && opener?.isConnected) opener.focus({preventScroll: true});
        resolve(value);
      }
      const aborted = () => close();
      const leaving = () => close(null, false);
      current = {dialog, opener, close};

      function sync() {
        if(paged){
          chosen.replaceChildren();
          for(const id of selected){const remove=button('Remove '+(items.find(item=>item.id===id)?.title||'canvas #'+id));remove.onclick=()=>{selected.delete(id);sync();};chosen.append(remove);}
          more.hidden=!nextPage;more.disabled=loading;
        }
        count.textContent = allStories ? 'All published stories selected' : selected.size + ' selected';
        const unavailable=items.some(item=>item.unavailable&&selected.has(item.id));
        add.disabled = !ready || loading || unavailable;
        for (const {input, id} of rows) {
          input.checked = selected.has(id);
          if (selectionLimit !== Infinity) input.disabled = !input.checked && selected.size >= selectionLimit;
        }
        if (allStoriesRow) {
          tagFilter.hidden = !ready || !storyTag;
          tagLabel.textContent = storyTag ? 'Showing stories tagged “' + storyTag + '”' : '';
          allStoriesRow.hidden = !ready;
          allStoriesInput.checked = allStories;
          allStoriesDetail.textContent = storyTag
            ? 'Use every published story tagged “' + storyTag + '”, including stories published later.'
            : 'Use every published story, including stories published later.';
        }
      }

      function render() {
        rows.length = 0;
        results.replaceChildren();
        if (!ready) { sync(); return; }
        const query = search.value.trim().toLocaleLowerCase();
        let shown = 0;
        for (const item of items) {
          if (storyTag && !item.unavailable && !item.tags.includes(storyTag)) continue;
          if (!paged && query && !item.search.includes(query)) continue;
          const label = node('label', 'sf-canvas-resource-row');
          const input = node('input');
          input.type = 'checkbox';
          input.value = item.id;
          const copy = node('span', 'sf-canvas-resource-row-copy');
          const heading = node('strong', '', item.title);
          heading.id = prefix + '-option-' + shown;
          input.setAttribute('aria-labelledby', heading.id);
          copy.append(heading);
          if (item.detail) {
            const detail = node('small', '', item.detail);
            detail.id = prefix + '-detail-' + shown;
            input.setAttribute('aria-describedby', detail.id);
            copy.append(detail);
          }
          label.append(input);
          if (item.image) {
            const image = node('img', 'sf-canvas-resource-image');
            image.alt = '';
            image.loading = 'lazy';
            image.decoding = 'async';
            image.addEventListener('error', () => image.remove(), {once: true});
            image.src = item.image;
            label.append(image);
          }
          label.append(copy);
          if (item.price) label.append(node('span', 'sf-canvas-resource-price', item.price));
          input.addEventListener('change', () => {
            if (settled || !ready) return;
            if (input.checked) {
              allStories = false;
              selected.add(item.id);
            }
            else selected.delete(item.id);
            sync();
          });
          rows.push({input, id: item.id});
          if(accountPicker&&item.fields?.length){
            const group=node('section');
            const details=node('details','sf-canvas-resource-account-fields');
            const summary=node('summary','',item.fields.length+' available field'+(item.fields.length===1?'':'s'));
            summary.setAttribute('aria-label',summary.textContent+' for '+item.title);
            const fields=node('ul');
            for(const field of item.fields){
              const entry=node('li','',field.label+' ');
              entry.append(node('code','',field.id),node('small','',' · '+field.type));
              fields.append(entry);
            }
            details.append(summary,fields);
            group.append(label,details);
            results.append(group);
          } else if(options.kind==='playlists'){
            const group=node('section','sf-canvas-resource-playlist');group.append(label);
            if(item.changed)group.append(node('p','sf-canvas-resource-status','Updated since your selected version. Adding selections uses the version shown here.'));
            if(item.unavailable)group.append(node('p','sf-canvas-resource-status','This selected playlist is unavailable. Remove it or choose another playlist before adding selections.'));
            else{
              const details=node('details'),summary=node('summary','',item.tracks.length+' ordered track'+(item.tracks.length===1?'':'s'));
              summary.style.cssText='min-height:44px;padding:8px 12px;cursor:pointer;box-sizing:border-box';
              const members=node('ol');members.style.cssText='padding-left:36px;overflow-wrap:anywhere';
              for(const track of item.tracks){
                const unavailable=!track.available;
                const line=node('li','',unavailable?'Unavailable track':track.title||'Untitled track');
                if(unavailable)line.append(node('small','',' · Not currently available'));
                else if(Number.isFinite(track.duration_seconds)&&track.duration_seconds>0){const seconds=Math.floor(track.duration_seconds);line.append(node('small','',' · '+Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0')));}
                members.append(line);
              }
              if(!item.tracks.length)members.append(node('li','','This playlist has no track entries.'));
              details.append(summary,members);group.append(details);
            }
            results.append(group);
          } else results.append(label);
          shown++;
        }
        if (!shown) results.append(node('p', 'sf-canvas-resource-empty', query ? 'No items match your search.' :
          storyTag ? 'No published stories match this tag.' : config.empty));
        status.textContent = '';
        sync();
      }

      async function load(append=false) {
        if ((!paged&&loading) || settled) return;
        const sequence=++loadSequence;
        loading = true;
        ready = false;
        retry.hidden = true;
        status.textContent = config.loading;
        results.replaceChildren();
        sync();
        try {
          const result = await options.load(request.signal,{q:search.value.trim(),...(append&&nextPage?{before:nextPage}:{})});
          if (settled || request.signal.aborted || sequence!==loadSequence) return;
          if (!Array.isArray(result?.items) || result.ok === false) throw new Error('The selection list could not be read.');
          const seen = new Map();
          if(!append)items = [];
          nextPage=result.next||null;
          for (const item of result.items) {
            if (!validId(options.kind, item?.id) || seen.has(item.id) || accountPicker && item.enabled===false) continue;
            const title = textValue(item.title) || config.fallback;
            const metadata = (accountPicker ? ['description','time_window'] : ['description','category','show_title','show_date','venue','location','availability_label'])
              .map(key => textValue(item[key])).filter(Boolean);
            const tags = storyPicker && Array.isArray(item.tags) ? Array.from(new Set(item.tags.filter(validStoryTag))) : [];
            seen.set(item.id, tags);
            metadata.push(...tags);
            if (lyricsPicker) {
              const release = textValue(item.release);
              if (release) metadata.push(release);
              metadata.push(item.timed === true ? 'Timed lyrics available' : 'Plain lyrics');
            }
            if(accountPicker&&Number.isSafeInteger(item.max_rows)&&item.max_rows>0)metadata.push('Up to '+item.max_rows+' rows');
            const detail = Array.from(new Set(metadata)).join(' · ');
            const price = accountPicker ? '' : textValue(item.price_text);
            const fields = accountPicker ? Object.entries(item.fields??{}).filter(([id,type])=>
              /^[a-z][a-z0-9_]{0,63}$/.test(id)&&['text','number','long_text'].includes(type)).map(([id,type])=>({
              id,type,label:textValue(item.field_labels?.[id])||id.replaceAll('_',' ').replace(/^./,letter=>letter.toUpperCase())
            })) : [];
            const playlist=options.kind==='playlists';
            const version=playlist&&typeof item.revision_hash==='string'&&/^[a-f0-9]{64}$/.test(item.revision_hash)?item.revision_hash:null;
            if(playlist&&!version)throw new Error('A playlist version could not be verified. Refresh the list.');
            if(playlist&&!Array.isArray(item.items))throw new Error('The ordered playlist entries could not be read. Refresh the list.');
            const tracks=playlist&&Array.isArray(item.items)?item.items.map(track=>({title:textValue(track.title),available:track.available===true,duration_seconds:track.duration_seconds})):[];
            const scope=playlist?(item.source==='own'||item.category==='own'?'My playlist':'Published artist playlist'):'';
            const playlistDetail=playlist?[scope,tracks.filter(track=>track.available).length+' of '+tracks.length+' tracks available',textValue(item.description)].filter(Boolean).join(' · '):detail;
            items.push({id: item.id, title, detail:playlistDetail, price, image: accountPicker ? '' : imageUrl(item.image_url),version,tracks,tags,fields,
              changed:playlist&&options.selectedVersions?.[item.id]&&options.selectedVersions[item.id]!==version,
              search: [title, playlistDetail, price,...tracks.filter(track=>track.available).map(track=>track.title),
                ...fields.flatMap(field=>[field.id,field.label])].join(' ').toLocaleLowerCase()});
          }
          if(!paged)selected.clear();
          for (const id of !paged && !allStories && Array.isArray(options.selectedIds) ? options.selectedIds : []) {
            if(seen.has(id)){
              if(!storyTag||seen.get(id).includes(storyTag))selected.add(id);
            }
            else if((storyPicker||lyricsPicker||accountPicker||options.kind==='playlists')&&validId(options.kind,id)){
              selected.add(id);
              const title = accountPicker ? 'Unavailable account data' : storyPicker ? 'Unavailable selected story' : lyricsPicker ? 'Unavailable selected lyrics' : 'Unavailable selected playlist';
              const detail = accountPicker ? id+' · Remove this selection to continue.' : storyPicker ? 'Remove this selection or choose All Stories.' : lyricsPicker ? 'Remove these lyrics or choose another song.' : 'Previously selected reference';
              items.push({id,title,detail,
                search:id.toLocaleLowerCase(),unavailable:true,tracks:[]});
            }
          }
          if(options.kind==='playlists'&&options.signedIn===false)description.textContent='Sign in to choose your own playlists. Published artist playlists are available below. Selection does not play music or start a build.';
          ready = true;
          loading = false;
          render();
        } catch (error) {
          if (settled || request.signal.aborted || sequence!==loadSequence) return;
          status.textContent = error?.message || 'The selection list could not be loaded.';
          retry.hidden = false;
        } finally {
          if(sequence===loadSequence){loading=false;if(!settled)sync();}
        }
      }

      search.addEventListener('input',()=>{
        if(!paged){render();return;}
        ++loadSequence;ready=false;sync();clearTimeout(searchTimer);
        searchTimer=setTimeout(()=>load(),180);
      });
      allStoriesInput?.addEventListener('change', () => {
        if (settled || !ready) return;
        allStories = allStoriesInput.checked;
        if (allStories) selected.clear();
        sync();
      });
      clearTag?.addEventListener('click', () => {
        if (settled || !ready || options.storyTagLocked === true) return;
        storyTag = '';
        allStories = false;
        render();
        search.focus({preventScroll: true});
      });
      retry.addEventListener('click', () => void load());
      cancel.addEventListener('click', () => close());
      add.addEventListener('click', () => {
        if (!ready || loading || settled || add.disabled) return;
        const result = {ids: Array.from(selected)};
        if (options.kind==='playlists') result.items=Array.from(selected,ref=>({ref,version:items.find(item=>item.id===ref).version}));
        if (storyPicker) {
          result.all = allStories;
          result.tag = storyTag;
        }
        close(result);
      });
      dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
      dialog.addEventListener('close', () => close());
      dialog.addEventListener('click', event => { if (event.target === dialog) close(); });
      dialog.addEventListener('keydown', event => event.stopPropagation());
      options.signal?.addEventListener('abort', aborted, {once: true});
      window.addEventListener('pagehide', leaving, {once: true});
      sync();
      if (options.signal?.aborted) { close(); return; }
      document.body.append(dialog);
      try {
        dialog.showModal();
        search.focus({preventScroll: true});
        void load();
      } catch (_) {
        close();
      }
    });
  }

  window.SFCanvasResourcePicker = Object.freeze({open});
})();
