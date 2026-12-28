/* VP3 public music transport. Credentials, tickets and receipt queues stay in
 * this parent-owned closure; catalog rows contain stable references only. */
(function (root) {
  'use strict';
  const protocol = 'vp3_music_provider_v1';
  const uuidPattern = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
  const maximumMs = 86400000;
  const publicPaths = new Set(['/', '/index.php', '/music', '/music/', '/music.php', '/listen', '/listen/', '/listen.php', '/track.php', '/song.php', '/album.php', '/albums.php', '/discography.php']);
  const number = value => Number.isFinite(Number(value)) ? Math.max(0, Number(value)) : 0;
  const milliseconds = value => Math.min(maximumMs, Math.floor(number(value)));
  const failure = (code = 'audio_source_unavailable', retryable = false) => Object.assign(new Error(
    retryable ? 'The music connection could not be confirmed. Try Play again.' : 'This VP3 recording is currently unavailable.'), { code, retryable });
  const interrupted = () => Object.assign(new Error('Playback was interrupted.'), { name: 'AbortError', code: 'audio_playback_interrupted' });
  function busy(status, retryAt, now) {
    const error = failure('audio_network_error', true);
    error.message = 'VP3 is busy. Try Play again in ' + Math.max(1, Math.ceil((retryAt - now) / 1000)) + ' seconds.';
    return Object.assign(error, { status, retryAt });
  }
  // Both the same-origin grant resolver and the CORS transport may receive
  // HTML from the host. A readable denial is final regardless of the body.
  async function readResponse(response, now = Date.now) {
    const status = response.status;
    if ([401,403,404,406,410].includes(status)) throw Object.assign(failure(), { status });
    let result;
    try { result = await response.json(); } catch (_) {
      if (!status || response.ok) throw failure('audio_network_error', true);
    }
    if (response.ok && result?.ok === true) return result;
    const retryable = result?.retryable !== false && (status === 429 || status >= 500 || result?.retryable === true);
    if (retryable) {
      const header = response.headers?.get?.('Retry-After')?.trim() || '';
      const stamp = now();
      const seconds = /^\d{1,10}$/.test(header) ? Number(header) : Math.ceil((Date.parse(header) - stamp) / 1000);
      const hint = result?.details?.retry_after_seconds;
      const wait = Math.max(Number.isFinite(seconds) ? seconds : 0, Number.isSafeInteger(hint) && hint <= 9999999999 ? hint : 0);
      if (status === 429 || wait > 0) throw busy(status, stamp + (wait > 0 ? wait : 60) * 1000, stamp);
    }
    throw Object.assign(failure(retryable ? 'audio_network_error' : 'audio_source_unavailable', retryable), { status,
      outage: status === 503 && result?.protocol === protocol && result.ok === false && result.retryable === true && result.code === 'temporarily_unavailable' });
  }
  function reference(track) {
    const value = track?.audio_source;
    return value?.kind === 'vp3' && ['installation_id', 'site_id', 'recording_id'].every(key => typeof value[key] === 'string' && uuidPattern.test(value[key]))
      ? { kind: 'vp3', installation_id: value.installation_id, site_id: value.site_id, recording_id: value.recording_id } : null;
  }
  function supports(track) { return reference(track) !== null; }
  function isProviderSource(track) { return track?.vp3_hosted === true || track?.audio_source?.kind === 'vp3' || track?.audio_publishing_mode === 'vp3_stream_only'; }
  function hasPlayableSource(track) { return isProviderSource(track) ? supports(track) : !!track && typeof track.audio === 'string' && track.audio.trim() !== ''; }
  function sourceDescriptor(value, expected) {
    const supplied = reference({ audio_source: value });
    if (!supplied || !expected || ['installation_id', 'site_id', 'recording_id'].some(key => supplied[key] !== expected[key])) throw failure();
    let url;
    try { url = new URL(value.provider_api); } catch (_) { throw failure(); }
    if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash ||
        !/\/api\/music-provider-v1\.php$/.test(url.pathname)) throw failure();
    if ('hosted_grant' in value || 'mode' in value) {
      if (!/^mhg1\.[A-Za-z0-9_-]{1,1600}\.[a-f0-9]{64}$/.test(value.hosted_grant || '') ||
          !uuidPattern.test(value.play_id || '') || !uuidPattern.test(value.asset_id || '') ||
          !['preview','full'].includes(value.mode) || !/^[a-f0-9]{64}$/.test(value.sha256 || '') ||
          !Number.isSafeInteger(value.byte_size) || value.byte_size < 1 || value.byte_size > 64 * 1024 * 1024 ||
          !['audio/mpeg','audio/wav','audio/x-wav','audio/vnd.wave'].includes(value.mime)) throw failure();
      return Object.freeze({ ...supplied, provider_api:url.href, play_id:value.play_id, asset_id:value.asset_id,
        hosted_grant:value.hosted_grant, mode:value.mode, sha256:value.sha256, byte_size:value.byte_size, mime:value.mime });
    }
    const digest=value.recovery_sha256;
    return Object.freeze({ ...supplied, provider_api: url.href,
      ...(typeof digest==='string'&&/^[a-f0-9]{64}$/.test(digest)?{recovery_sha256:digest}:{}) });
  }
  function page(value, expectedOrigin = root.location?.origin) {
    try {
      const raw = value || root.location?.href || '';
      if (typeof raw !== 'string' || raw.length > 2048 || /[\x00-\x20\x7f\\]/.test(raw)) return '';
      // Inspect the original path before URL normalizes dot segments or encoded
      // separators. Only the real public music routes may leave this browser.
      const parts = /^https:\/\/[^/?#]+([^?#]*)/i.exec(raw);
      if (!parts) return '';
      const path = parts[1] || '/';
      const publicPath = publicPaths.has(path) || path === '/stonefellow-v120.php'
        || /^\/(?:track|release)\/[A-Za-z0-9_-]{1,160}\/?$/.test(path);
      const url = new URL(raw);
      return publicPath && url.protocol === 'https:' && !url.username && !url.password && url.pathname === path
        && (!expectedOrigin || url.origin === expectedOrigin) ? url.origin + path : '';
    } catch (_) { return ''; }
  }
  function readDuration(audio,url,signal) {
    return new Promise((resolve,reject)=>{
      function cleanup(){
        audio.removeEventListener('loadedmetadata',loaded);
        audio.removeEventListener('error',failed);
        signal.removeEventListener('abort',failed);
      }
      function loaded(){
        cleanup();
        if(Number.isFinite(audio.duration)&&audio.duration>0)resolve(audio.duration);
        else reject(failure());
      }
      function failed(){cleanup();reject(failure());}
      if(signal.aborted){failed();return}
      audio.addEventListener('loadedmetadata',loaded);
      audio.addEventListener('error',failed);
      signal.addEventListener('abort',failed,{once:true});
      audio.crossOrigin='anonymous';audio.preload='metadata';audio.src=url;audio.load();
    });
  }
  function create(options) {
    const audio = options?.audio;
    if (!audio?.addEventListener || typeof options.resolveSource !== 'function') throw new TypeError('VP3 playback requires owned media and a source resolver.');
    const fetcher = options.fetch || root.fetch.bind(root);
    const clock = options.now || (() => root.performance.now());
    const wallClock = options.wallNow || (() => Date.now());
    const schedule = options.setTimeout || root.setTimeout.bind(root), unschedule = options.clearTimeout || root.clearTimeout.bind(root);
    const random = options.crypto || root.crypto;
    const uuid = () => typeof random.randomUUID === 'function' ? random.randomUUID() : (() => {
      const b = random.getRandomValues(new Uint8Array(16)); b[6] = b[6] & 15 | 64; b[8] = b[8] & 63 | 128;
      const h = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
      return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
    })();
    const key = () => 'mps1_' + Array.from(random.getRandomValues(new Uint8Array(32)), x => x.toString(16).padStart(2, '0')).join('');
    let current = null, disposed = false, operation = 0, activeOperation = null, draining = false, renewTimer = null;
    let wantsAudio = false, renewing = false, mediaChanges = 0;
    let backoff = null;
    function checkBackoff() {
      if (backoff?.retryAt > wallClock()) throw busy(backoff.status, backoff.retryAt, wallClock());
      backoff = null;
    }
    function rememberBackoff(error) {
      if (error?.retryAt > (backoff?.retryAt || 0)) backoff = { status:error.status, retryAt:error.retryAt };
    }
    const queue = [];
    const rate = () => Math.max(.25, Math.min(4, number(audio.playbackRate) || 1));
    const position = () => milliseconds(number(audio.currentTime) * 1000);
    const looping = () => !!audio.loop || options.isLooping?.() === true;
    const active = () => !disposed && options.isActive?.() !== false;
    const same = (p, track) => p && p.trackId === String(track?.id ?? track?.track_id ?? '') &&
      (!track?.vp3_hosted || !!p.source?.hosted_grant) && JSON.stringify(p.reference) === JSON.stringify(reference(track));
    const clearRenew = () => { if (renewTimer !== null) unschedule(renewTimer); renewTimer = null; };
    function safeState() {
      const p = current;
      return p ? { kind: p.local?'local':'vp3', track_id: p.trackId, play_id: p.playId, session_id: p.sessionId || null,
        recording_id: p.reference.recording_id, asset_id: p.assetId || null, state: p.failed ? 'unavailable' : p.confirmationRequired ? 'confirmation_required' : p.state,
        duration_ms: p.durationMs || null, accepted_seq: p.acceptedSeq, accepted_played_ms: p.acceptedMs, reported_played_ms: milliseconds(p.played),
        source_ms: p.sourceMs, begin_ms: p.beginMs ?? null, first_play_ms: p.firstPlayMs ?? null, first_progress_ms:p.firstProgressMs ?? null, stall_resumes:p.stallResumes || 0,
        pending_events: queue.filter(entry => entry.play === p).length, renewing: renewing || mediaChanges > 0,
        confirmation_required: !!p.confirmationRequired, terminal: !!p.failed } : null;
    }
    function publish() { try { options.onStatus?.(safeState()); } catch (_) {} }
    // Optional first-party measurements. Never include a playback ticket, URL,
    // listener or song identifier. A blocked report cannot delay or retry play.
    function observe(p,event,ms=0) {
      if (!p?.observation || !options.qualityEndpoint || p.local || p.closed) return;
      if (event==='stall' ? p.stallObserved : p.outcomeObserved) return;
      if (event==='stall') p.stallObserved=true; else p.outcomeObserved=true;
      try {
        const target=new URL(options.qualityEndpoint,root.document.baseURI);
        if(target.origin!==root.location.origin || target.search || target.hash) return;
        void fetcher(target.href,{method:'POST',mode:'same-origin',credentials:'omit',cache:'no-store',
          redirect:'error',referrerPolicy:'no-referrer',keepalive:true,headers:{'Content-Type':'application/json'},
          body:JSON.stringify({receipt:p.observation,event,ms})}).catch(()=>{});
      }catch(_){}
    }
    function terminal(p, error) {
      if (p.failed) return;
      if(current===p && !p.firstProgressMs)observe(p,'failed');
      p.failed = error || failure();
      for (let i = queue.length - 1; i >= 0; i--) if (queue[i].play === p) queue.splice(i, 1);
      if (current === p) {
        wantsAudio = false; clearRenew(); cancelPending();
        try { audio.pause(); } catch (_) {}
        try { options.onError?.(p.failed); } catch (_) {}
        publish();
      }
    }
    function requireConfirmation(p, error) {
      if (p.failed) return;
      p.confirmationRequired = true; p.partial = true;
      if (current !== p || p.closed) {
        // A bounded final send for an abandoned play must not block the next
        // track's independent sequence indefinitely.
        for (let i = queue.length - 1; i >= 0; i--) if (queue[i].play === p) queue.splice(i, 1);
        return;
      }
      // A denied request can be opaque when authorization precedes CORS.
      // We cannot name the reason, but buffered bytes cannot keep playing
      // after this grant can no longer be confirmed. Explicit Play retries
      // the same session and frozen requests; it never allocates a new grant.
      cancelPending();
      try { audio.pause(); } catch (_) {}
      try { options.onError?.(error); } catch (_) {}
      publish();
    }
    async function post(p, body, signal) {
      const endpoint = new URL(p.source.provider_api); endpoint.searchParams.set('site_id', p.source.site_id);
      const serialized = JSON.stringify(body);
      // One budget for all begin attempts. A manual retry retains the frozen
      // play identity. Renewal and analytics keep their independent policies.
      const deadline=body.action==='playback.begin' ? clock()+15000 : Infinity;
      let outage=true, last = failure('audio_network_error', true);
      for (let attempt = 0; attempt < 3; attempt++) {
        if (signal?.aborted) throw interrupted();
        checkBackoff();
        const request = new AbortController(), abort = () => request.abort();
        signal?.addEventListener('abort', abort, { once: true });
        const timeout = schedule(abort, Math.min(options.requestTimeoutMs ?? 12000,Math.max(1,deadline-clock())));
        try {
          const response = await fetcher(endpoint.href, { method: 'POST', mode: 'cors', credentials: 'omit',
            cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer', keepalive: true,
            headers: { 'Content-Type': 'application/json', ...(body.action === 'playback.begin' ? {} : { Authorization: 'Bearer ' + p.key }) },
            body: serialized, signal: request.signal });
          const result = await readResponse(response, wallClock);
          if (result.protocol !== protocol) throw failure();
          return result;
        } catch (error) {
          if (signal?.aborted) throw interrupted();
          last = typeof error?.retryable === 'boolean' ? error : failure('audio_network_error', true);
          rememberBackoff(last);
          if (!last.retryable || last.retryAt) throw last;
          if (!last.outage) outage=false;
        } finally { unschedule(timeout); signal?.removeEventListener('abort', abort); }
        const delay = options.retryDelayMs ?? 300 * (attempt + 1);
        if(clock()+delay>=deadline)break;
        if(attempt<2)await new Promise((resolve,reject)=>{
          const done=()=>{signal?.removeEventListener('abort',cancel);resolve();};
          const cancel=()=>{unschedule(id);reject(interrupted());};
          const id=schedule(done,delay);
          signal?.addEventListener('abort',cancel,{once:true});
        });
      }
      last.outage=outage; throw last;
    }
    function receipt(p, result, seq = null) {
      if (result?.protocol !== protocol || result?.ok !== true || !uuidPattern.test(result.session_id || '') ||
          result.play_id !== p.playId || result.site_id !== p.reference.site_id || result.recording_id !== p.reference.recording_id ||
          !uuidPattern.test(result.asset_id || '') || result.identity?.provider_id !== p.reference.installation_id ||
          (p.source.hosted_grant && (result.asset_id !== p.source.asset_id || result.mode !== p.source.mode)) ||
          (p.sessionId && result.session_id !== p.sessionId) || (p.assetId && result.asset_id !== p.assetId) ||
          !Number.isInteger(result.accepted_seq) || result.accepted_seq < 0 || result.accepted_seq > 10000 ||
          !Number.isInteger(result.accepted_played_ms) || result.accepted_played_ms < 0 || result.accepted_played_ms > maximumMs ||
          (result.accepted_seq >= p.acceptedSeq && result.accepted_played_ms < p.acceptedMs) ||
          (seq !== null && result.accepted_seq !== seq)) throw failure();
      if (['server_mp3_probe','server_preview','server_wave_samples'].includes(result.coverage?.duration) && Number.isInteger(result.duration_ms) && result.duration_ms > 0) p.durationMs = result.duration_ms;
      p.sessionId = result.session_id; p.assetId = result.asset_id;
      if (result.accepted_seq >= p.acceptedSeq) { p.acceptedSeq = result.accepted_seq; p.acceptedMs = result.accepted_played_ms; }
      publish();
    }
    function mediaTicket(p, result) {
      const value = result?.media; let url;
      try { url = new URL(value.url); } catch (_) { throw failure(); }
      const provider = new URL(p.source.provider_api);
      const expectedPath = provider.pathname.replace(/music-provider-v1\.php$/, 'music-provider-media-v1.php');
      if (url.origin !== provider.origin || url.pathname !== expectedPath || url.username || url.password || url.hash ||
          [...url.searchParams.keys()].length !== 1 || !url.searchParams.get('ticket')?.startsWith('mpd1.') ||
          !Number.isInteger(value.ticket_expires_ms) || !Number.isInteger(value.byte_size) || value.byte_size < 1 || value.byte_size > 64 * 1024 * 1024 ||
          typeof value.etag !== 'string' || !/^"sha256-[0-9a-f]{64}"$/.test(value.etag) ||
          !['audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/wav', 'audio/x-wav', 'audio/vnd.wave', 'audio/ogg', 'application/ogg'].includes(value.mime) ||
          (p.source.hosted_grant && (value.etag !== '"sha256-'+p.source.sha256+'"' ||
            value.byte_size !== p.source.byte_size || value.mime !== p.source.mime)) ||
          (p.media && (p.media.etag !== value.etag || p.media.byte_size !== value.byte_size || p.media.mime !== value.mime))) throw failure();
      p.media = { url: url.href, ticket_expires_ms: value.ticket_expires_ms, byte_size: value.byte_size, mime: value.mime, etag: value.etag };
    }
    function sample(p, allowPaused = false) {
      if (!p || !p.started || p.closed || p.failed) return;
      const now = clock(), at = position(), interval = Math.max(0, now - p.lastClock), advance = at - p.lastPosition;
      if (interval > 30000) p.partial = true;
      if (p.state === 'playing' && !audio.seeking && (!audio.paused || allowPaused) && advance > 0) {
        if (advance <= interval * Math.max(p.lastRate, rate()) + 500) p.played += Math.min(30000, interval, advance / Math.max(p.lastRate, rate()));
        else p.partial = true;
      }
      p.lastClock = now; p.lastPosition = at; p.lastRate = rate();
    }
    function enqueue(p, type, state, at = position()) {
      if (!p?.sessionId || p.failed || p.closed || !p.started || p.local || p.switching) return;
      if (queue.length >= 256 || p.seq >= 10000) { terminal(p, failure()); return; }
      const elapsed = milliseconds(Math.max(p.lastElapsed, clock() - p.created)); p.lastElapsed = elapsed;
      const body = Object.freeze({ protocol, action: 'playback.events', site_id: p.source.site_id, session_id: p.sessionId,
        event_id: uuid(), seq: ++p.seq, event_type: type, state, position_ms: at, elapsed_ms: elapsed,
        cumulative_played_ms: Math.min(elapsed, milliseconds(p.played)), playback_rate: rate(), muted: !!audio.muted,
        loop: looping(), observation_partial: p.partial || queue.some(entry => entry.play === p) });
      p.reported = body.cumulative_played_ms;
      p.state = state; p.lastReport = clock(); queue.push({ play: p, body }); void drain(); publish();
    }
    // Fallback can only continue an already authorized play. A network
    // exception, blocked response or explicit denial is never permission.
    async function useLocal(p,error,checkpoint=0) {
      if (p.track.vp3_hosted || p.source.hosted_grant) return false;
      const digest=p.source.recovery_sha256;
      if (!error?.outage||!digest||!p.started||p.closed||p.failed||p.local||!wantsAudio||
          p!==current||!active()||p.media?.etag!=='"sha256-'+digest+'"'||typeof options.recoveryUrl!=='function')return false;
      if (p.switching) return p.switching;
      const epoch=operation;
      const valid=()=>active()&&p===current&&operation===epoch&&!p.closed&&!p.failed&&wantsAudio;
      clearRenew();
      p.switching=(async()=>{
        const fresh=await resolveBounded(p.track);
        const source=sourceDescriptor(fresh?.source||fresh,p.reference);
        if(!valid()||source.provider_api!==p.source.provider_api||digest!==source.recovery_sha256)return false;
        const local=options.recoveryUrl(p.trackId,digest,p.reference.recording_id);
        if (!local) return false;
        const at=number(audio.currentTime)||number(checkpoint)||p.lastPosition/1000;
        if(audio.ended||audio.seeking)return false;
        sample(p,true);
        for(let i=queue.length-1;i>=0;i--)if(queue[i].play===p)queue.splice(i,1);
        p.partial=p.local=true;
        p.media={...p.media,url:local};
        options.onTransport?.('local_recovery');
        await applyMedia(p,at,valid,null,true);
        publish();return true;
      })();
      try{return await p.switching;}
      finally{p.switching=null;}
    }
    async function drain() {
      if (draining) return;
      draining = true;
      try {
        while (queue.length) {
          const task = queue[0], p = task.play;
          if (p.failed) { queue.shift(); continue; }
          if (p.confirmationRequired) break;
          try { const result = await post(p, task.body); if(!p.local)receipt(p, result, task.body.seq); if (queue[0] === task) queue.shift(); }
          catch (error) {
            if(p.local)continue;
            if (!error.retryable) { terminal(p, error); continue; }
            const epoch=operation;
            try{if(await useLocal(p,error)) continue;}
            catch(e){if(p.local){if(current===p&&epoch===operation){wantsAudio=false;audio.pause();options.onError?.(e);}continue;}}
            if(p===current&&epoch!==operation)break;
            requireConfirmation(p, error);
            // The current play's exact frozen event stays first. A user retry
            // must confirm its authority before this sequence can continue.
            if (current === p && !p.closed) break;
          }
        }
      } finally { draining = false; publish(); }
    }
    function playing() {
      const p = current;
      if (!p?.sessionId) return;
      if(p.local){p.state='playing';publish();return;}
      if (!active() || p.failed || p.closed || !wantsAudio || p.confirmationRequired) { if (!audio.paused) audio.pause(); return; }
      if (audio.paused || audio.seeking) return;
      if (!p.started) { p.firstPlayMs=milliseconds(clock()-p.requested); p.started = true; p.played = 0; p.lastClock = clock(); p.lastPosition = position(); p.lastRate = rate(); enqueue(p, 'resume', 'playing'); }
      else if (p.state !== 'playing') { sample(p); p.lastClock = clock(); p.lastPosition = position(); enqueue(p, 'resume', 'playing'); }
      scheduleRenew();
    }
    function progress() {
      const p = current; if (!active() || !p?.started || p.failed || p.closed || p.confirmationRequired || audio.seeking) return;
      // WebKit can resume decoding after a stall without firing playing.
      // Re-anchor only on real forward progress. Never bill the stalled gap.
      if (p.state === 'buffering' && !p.local && !renewing && !mediaChanges && !p.switching &&
          wantsAudio && !audio.error && !audio.paused && !audio.ended && audio.readyState >= 2) {
        const elapsed = clock()-p.lastClock, delta = position()-p.lastPosition;
        if (elapsed > 0 && delta > 0 && delta <= elapsed*Math.max(rate(),p.lastRate)+500) {
          p.stallResumes = (p.stallResumes || 0)+1;
          playing(); return;
        }
      }
      const heard=p.played;
      sample(p);
      if(!p.firstProgressMs && !p.local && p.played>heard && wantsAudio && !audio.error){
        p.firstProgressMs=Math.max(1,milliseconds(clock()-p.requested));
        observe(p,'progress',Math.min(60000,p.firstProgressMs));
        publish();
      }
      if (p.state === 'playing' && clock() - p.lastReport >= 10000) enqueue(p, 'heartbeat', 'playing');
    }
    function paused() {
      const p = current; if (!p?.started || p.failed || p.closed || audio.ended) return;
      if(p.local){p.state='paused';publish();return;}
      sample(p, true);
      if (mediaChanges > 0 || audio.error) { if (p.state !== 'buffering') enqueue(p, 'waiting', 'buffering'); }
      else { wantsAudio = false; clearRenew(); if (p.state !== 'paused') enqueue(p, 'pause', 'paused'); }
    }
    function buffer(event) {
      const p=current;
      if (!p?.started || p.failed || p.closed || p.state!=='playing') return;
      if(['waiting','stalled'].includes(event?.type) && wantsAudio && !audio.seeking && !audio.paused && !renewing && !mediaChanges)
        observe(p,'stall');
      sample(p); enqueue(p,'waiting','buffering');
    }
    function seeking() {
      const p = current;
      if (!p?.started || p.failed || p.closed || p.confirmationRequired) return;
      // currentTime is already the destination. Submit heard time at its last
      // observed sample first. A seek itself must always carry zero new time.
      if (p.state === 'playing' && milliseconds(p.played) > p.reported) enqueue(p, 'heartbeat', 'playing', p.lastPosition);
      p.lastClock = clock(); p.lastPosition = position();
      enqueue(p, 'seek', audio.paused ? 'paused' : 'seeking');
    }
    function seeked() { const p = current; if (!p?.started || p.failed || p.closed) return; p.lastClock = clock(); p.lastPosition = position(); if (!audio.paused && !audio.seeking) playing(); }
    function naturalEnd(p) {
      if (!audio.ended || looping()) return false;
      if (options.canComplete) return options.canComplete();
      const expected = Math.max(number(audio.duration), number(p.durationMs) / 1000);
      return expected === 0 || number(audio.currentTime) >= expected - Math.max(5, expected * .02);
    }
    function ended() {
      const p = current; if (!p?.started || p.failed || p.closed || !audio.ended) return;
      sample(p, true);
      // A host-owned loop handle retains this logical play. Its subsequent
      // native seek/resume supplies the next observed segment.
      if (looping()) { enqueue(p, 'seek', 'paused'); clearRenew(); return; }
      if (!naturalEnd(p)) { clearRenew(); buffer(); return; }
      enqueue(p, 'ended', 'ended'); p.closed = true; wantsAudio = false; clearRenew();
    }
    function finish() {
      const p = current;
      if (p?.confirmationRequired) {
        p.closed = true;
        for (let i = queue.length - 1; i >= 0; i--) if (queue[i].play === p) queue.splice(i, 1);
      }
      if (p?.started && !p.failed && !p.closed) {
        sample(p, true);
        // Queue controls may replace the track from an earlier ended listener.
        // Retain that real natural end before the parent clears the media.
        const natural = naturalEnd(p);
        enqueue(p, natural ? 'ended' : 'stop', natural ? 'ended' : 'stopped'); p.closed = true;
      }
      clearRenew();
    }
    function cancelPending() { wantsAudio = false; operation++; activeOperation?.abort(); activeOperation = null; clearRenew(); }
    function operationContext(settings = {}) {
      activeOperation?.abort(); const controller = new AbortController(), generation = ++operation; activeOperation = controller;
      const abort = () => controller.abort(); settings.signal?.addEventListener('abort', abort, { once: true });
      if (settings.signal?.aborted) controller.abort();
      const valid = () => active() && operation === generation && !controller.signal.aborted && settings.isCurrent?.() !== false;
      return { signal: controller.signal, valid, close() { settings.signal?.removeEventListener('abort', abort); if (activeOperation === controller) activeOperation = null; } };
    }
    function restore(at, valid, signal) {
      if (!valid()) return Promise.reject(interrupted());
      // Seeking to the current sample can put WebKit back into buffering and
      // delay play() confirmation even as the decoded clock keeps advancing.
      if (!audio.seeking && audio.currentTime === at) return Promise.resolve();
      if (at <= 0) { try { audio.currentTime = 0; } catch (_) {} return Promise.resolve(); }
      return new Promise((resolve, reject) => {
        let requested = false, complete = false, timeout;
        const events = ['loadedmetadata', 'durationchange', 'progress', 'canplay', 'seeked', 'timeupdate'];
        const done = error => { if (complete) return; complete = true; unschedule(timeout); events.forEach(name => audio.removeEventListener(name, check)); signal?.removeEventListener('abort', abort); error ? reject(error) : resolve(); };
        const abort = () => done(interrupted());
        const check = () => {
          if (!valid()) { abort(); return; }
          if (!Number.isFinite(audio.duration) || audio.duration <= 0 || at >= audio.duration) return;
          if (!requested) { try { audio.currentTime = at; requested = true; } catch (_) { return; } }
          if (!audio.seeking && Math.abs(number(audio.currentTime) - at) <= .35) done();
        };
        events.forEach(name => audio.addEventListener(name, check)); signal?.addEventListener('abort', abort, { once: true });
        timeout = schedule(() => done(failure('audio_seek_unavailable', true)), options.seekTimeoutMs ?? 10000); check();
      });
    }
    async function ensureBegin(p, signal) {
      while (!p.sessionId) {
        if (signal?.aborted) throw interrupted();
        if (!p.beginTask) p.beginTask = (async () => { const result = await post(p, p.beginBody, signal); receipt(p, result, 0); mediaTicket(p, result); })().finally(() => { p.beginTask = null; });
        try { await p.beginTask; }
        catch (error) {
          // A new Tap Play can arrive while the previous request is aborting.
          // Replay the same begin identity after that task settles.
          if (error?.name !== 'AbortError' || signal?.aborted) throw error;
        }
      }
    }
    async function fetchRenewal(p, signal) {
      for (;;) {
        if (signal?.aborted) throw interrupted();
        if (!p.ticketTask) p.ticketTask = (async () => {
          // A timer and an explicit resume may share this request. Only one
          // renewal body is in flight, and a lost reply retains that exact body.
          for (let attempt = 0; attempt < 2; attempt++) {
            const body = p.renewBody ||= Object.freeze({ protocol, action: 'playback.renew', site_id: p.source.site_id, session_id: p.sessionId, request_id: uuid() });
            const result = await post(p, body, signal);
            if (result.request_id !== body.request_id) throw failure();
            receipt(p, result); mediaTicket(p, result); p.renewBody = null;
            if (p.media.ticket_expires_ms > wallClock() + 1000) { p.confirmationRequired = false; return; }
            // An exact replay may return an expired ticket. A genuinely later
            // renewal gets a new ID while preserving this session and asset.
          }
          throw failure('audio_network_error', true);
        })().finally(() => { p.ticketTask = null; });
        try { await p.ticketTask; return; }
        catch (error) { if (error?.name !== 'AbortError' || signal?.aborted) throw error; }
      }
    }
    async function applyMedia(p, at, valid, signal, resume) {
      if (!valid() || current !== p || p.failed || p.confirmationRequired) throw interrupted();
      mediaChanges++;
      try {
        if (audio.getAttribute?.('src') !== p.media.url || audio.error) {
          const previousRate=audio.playbackRate;
          audio.pause(); audio.crossOrigin = 'anonymous'; audio.preload = 'auto'; audio.src = p.media.url; audio.load();
          if(audio.playbackRate!==previousRate)audio.playbackRate=previousRate;
        }
        await restore(at, valid, signal);
        if (!valid() || current !== p || p.failed) throw interrupted();
        if (resume && wantsAudio) {
          await audio.play();
          if (!valid() || current !== p) {
            if (current === p && !wantsAudio) audio.pause();
            throw interrupted();
          }
          playing();
        }
      } finally {
        mediaChanges--;
      }
    }
    async function resolveBounded(track, signal) {
      const request = new AbortController();
      if (signal?.aborted) throw interrupted();
      let timer, abort;
      try {
        const limit = new Promise((_, reject) => {
          abort = () => { reject(interrupted()); request.abort(); };
          signal?.addEventListener('abort', abort, {once:true});
          timer = schedule(() => { reject(failure('audio_source_timeout',true)); request.abort(); }, 15000);
        });
        return await Promise.race([options.resolveSource(track, request.signal), limit]);
      } finally {
        unschedule(timer);
        signal?.removeEventListener('abort', abort);
      }
    }
    async function prepare(track, settings, context, at) {
      checkBackoff();
      const expected = reference(track);
      const requested=clock();
      let result;
      try { result = await resolveBounded(track, context.signal); }
      catch (error) { rememberBackoff(error); throw error; }
      if (!context.valid()) throw interrupted();
      const source = sourceDescriptor(result?.source || result, expected);
      if (track.vp3_hosted && !source.hosted_grant) throw failure();
      const playId = source.play_id || uuid(), playbackKey = key();
      const surface = ['player', 'agent', 'embed', 'canvas'].includes(settings.sourceSurface || options.sourceSurface) ? settings.sourceSurface || options.sourceSurface : 'player';
      return { track, trackId: String(track.id ?? track.track_id), reference: expected, source, playId, key: playbackKey,
        observation:source.hosted_grant && /^[a-f0-9]{32}$/.test(result?.quality_receipt) ? result.quality_receipt : null,
        requested, sourceMs:milliseconds(clock()-requested), created: clock(), started: false, state: 'pending', closed: false, failed: null, played: 0, seq: 0,
        acceptedSeq: 0, acceptedMs: 0, lastElapsed: 0, lastClock: clock(), lastPosition: milliseconds(at * 1000), lastRate: rate(), lastReport: clock(), partial: false,
        beginBody: Object.freeze({ protocol, action: 'playback.begin', site_id: source.site_id, recording_id: source.recording_id,
          ...(source.hosted_grant ? {hosted_grant:source.hosted_grant} : {}),
          play_id: playId, playback_key: playbackKey, source_surface: surface, source_url: page((typeof options.sourceUrl==='function'?options.sourceUrl():options.sourceUrl) || root.location?.href),
          position_ms: milliseconds(at * 1000), playback_rate: rate(), muted: !!audio.muted, loop: looping() }) };
    }

    // A metadata-only probe never calls play() or sends listening events.
    async function inspect(track, onStage) {
      if (current || !supports(track)) throw failure();
      const context = operationContext();
      const timeout = schedule(() => activeOperation?.abort(), 25000);
      const stage = name => onStage?.(name);
      const range = async (media, start, end) => {
        const response = await fetcher(media.url, {mode:'cors', credentials:'omit', redirect:'error', cache:'no-store',
          referrerPolicy:'no-referrer', headers:{Range:'bytes='+start+'-'+end}, signal:context.signal});
        if (response.status !== 206 || response.headers.get('Content-Range') !== 'bytes '+start+'-'+end+'/'+media.byte_size ||
            response.headers.get('ETag') !== media.etag || Number(response.headers.get('Content-Length')) !== end-start+1) {
          await response.body?.cancel(); throw failure();
        }
        if ((await response.arrayBuffer()).byteLength !== end-start+1) throw failure();
      };
      try {
        stage('Resolve published source');
        const p = await prepare(track, {}, context, 0);
        stage('Open VP3 session'); await ensureBegin(p, context.signal);
        stage('Read first byte range'); await range(p.media,0,Math.min(1,p.media.byte_size-1));
        stage('Read audio duration');
        const duration = await readDuration(audio,p.media.url,context.signal);
        stage('Renew same asset'); await fetchRenewal(p, context.signal);
        stage('Read final byte range'); await range(p.media,p.media.byte_size-1,p.media.byte_size-1);
        return {duration,bytes:p.media.byte_size};
      } finally {
        unschedule(timeout);context.close();audio.removeAttribute('src');audio.load();
      }
    }
    async function play(track, settings = {}) {
      if (!supports(track) || !active()) throw failure();
      clearRenew(); const context = operationContext(settings); wantsAudio = true;
      const at = number(settings.position ?? audio.currentTime);
      try {
        if (!same(current, track) || current.closed || (settings.reauthorize === true && current.failed) ||
            (settings.restart === true && current.started && !current.confirmationRequired && !current.failed)) {
          finish(); audio.pause(); current = null;
          audio.removeAttribute?.('src'); audio.load();
          current = await prepare(track, settings, context, at);
        }
        const p = current; if (p.failed) throw p.failed;
        const beginAt = clock();
        await ensureBegin(p, context.signal);
        p.beginMs ??= milliseconds(clock()-beginAt);
        if (!context.valid() || current !== p) throw interrupted();
        if (!p.local && (p.confirmationRequired || p.media.ticket_expires_ms <= wallClock() + 15000)) {
          try { await fetchRenewal(p, context.signal); }
          catch (error) { if (error?.retryable === true) requireConfirmation(p, error); throw error; }
          await drain();
        }
        await applyMedia(p, at, context.valid, context.signal, true);
        scheduleRenew(); publish(); return safeState();
      } catch (error) {
        if(context.valid() && error?.name !== 'AbortError' && error?.name !== 'NotAllowedError' && current) {
          if(!current.firstProgressMs)observe(current,'failed');
          if(error?.retryable===false)terminal(current,error);
        }
        throw error;
      } finally { context.close(); }
    }
    function bufferedToEnd(){
      if(audio.error||audio.paused||audio.seeking||!Number.isFinite(audio.duration)||audio.duration<=0)return false;
      const ranges=audio.buffered,position=audio.currentTime;
      for(let i=0;i<(ranges?.length||0);i++){
        if(ranges.start(i)<=position && ranges.end(i)>=audio.duration-.1)return true;
      }
      return false;
    }
    async function renew(recovery = null, scheduled = false) {
      const p = current;
      if (!active() || !p?.sessionId || p.closed || p.failed) throw p?.failed || failure();
      if (p.local) throw failure('local_recovery_unavailable',true);
      // A network error may reset the decoder while a scheduled renewal is
      // already in flight. Reuse it with the last heard position and intent.
      if (recovery) p.recovery = recovery;
      if (p.renewTask) return p.renewTask;
      const epoch = operation, valid = () => active() && current === p && !p.failed && operation === epoch;
      renewing = true;
      p.renewTask = (async () => {
        try {
          options.onTransport?.('vp3_renew');
          await fetchRenewal(p);
          await drain();
          if (!valid()||p.local) return safeState();
          // Renew authority at the usual deadline even when all remaining
          // bytes are buffered. Reopening a healthy buffer would interrupt
          // iOS/Chromium playback to seek back to exactly the same position.
          if(scheduled && !p.recovery && bufferedToEnd()){
            options.onTransport?.('vp3_renew_buffered');scheduleRenew();return safeState();
          }
          const at = p.recovery ? p.recovery.position : number(audio.currentTime);
          const resume = wantsAudio && (p.recovery ? p.recovery.wanted : !audio.paused);
          sample(p); renewing = true; buffer();
          await applyMedia(p, at, valid, null, resume);
          scheduleRenew(); return safeState();
        } catch (error) {
          if(valid()&&!p.local){
            try{if(await useLocal(p,error,p.recovery?.position))return safeState();}catch(localError){if(p.local)throw localError;}
          }
          if(!valid()||p.local)throw interrupted();
          options.onTransport?.(error?.retryable === false?'vp3_denied':'vp3_renew_interrupted');
          if (error?.retryable === false) terminal(p, error);
          else if (error?.name !== 'AbortError') requireConfirmation(p, error);
          throw error;
        } finally { renewing = false; p.renewTask = null; p.recovery = null; publish(); }
      })();
      return p.renewTask;
    }
    function scheduleRenew() {
      clearRenew(); const p = current;
      if (!active() || !p?.media || p.local || p.switching || p.closed || p.failed || p.confirmationRequired || !wantsAudio || audio.paused) return;
      renewTimer = schedule(() => { renewTimer = null; void renew(null,true).catch(() => {}); }, Math.max(1000, p.media.ticket_expires_ms - wallClock() - 15000));
    }
    function pause() { cancelPending(); audio.pause(); publish(); }
    function stop() { cancelPending(); finish(); audio.pause(); current = null; publish(); }
    async function recover(checkpoint = 0) {
      if (!current || current.closed || current.failed) throw current?.failed || failure();
      const position = Math.max(number(checkpoint),number(audio.currentTime)) || current.lastPosition / 1000;
      return renew({position,wanted:wantsAudio});
    }
    const handlers = { playing, timeupdate: progress, pause: paused, waiting: buffer, stalled: buffer, seeking, seeked, ended,
      ratechange: () => { const p = current; if (!p?.started || p.closed || p.failed) return; sample(p); enqueue(p, 'ratechange', audio.paused ? 'paused' : p.state === 'buffering' ? 'buffering' : 'playing'); },
      emptied: buffer };
    for (const [name, handler] of Object.entries(handlers)) audio.addEventListener(name, handler);
    const flush = () => { const p = current; if (p?.started && !p.failed && !p.closed && !p.confirmationRequired) { sample(p); enqueue(p, 'heartbeat', audio.paused ? 'paused' : p.state === 'playing' ? 'playing' : 'buffering'); } };
    function foreground() {
      if(root.document?.hidden || !active() || !wantsAudio || audio.paused || renewing || mediaChanges) return;
      const p=current;
      if(!p?.started || p.local || p.failed || p.closed || p.confirmationRequired || !p.media) return;
      if(p.media.ticket_expires_ms <= wallClock()+15000) {clearRenew();void renew(null,true).catch(()=>{});}
      else scheduleRenew();
    }
    root.document?.addEventListener('visibilitychange',foreground);
    root.addEventListener?.('pageshow',foreground);
    root.addEventListener?.('pagehide', flush);
    return Object.freeze({ play, pause, stop, renew, recover, inspect, cancelPending, state: safeState, matches: track => same(current, track),
      isRenewing: () => renewing || mediaChanges > 0, flush,
      dispose() { if (disposed) return; stop(); disposed = true; clearRenew();
        root.document?.removeEventListener('visibilitychange',foreground);
        root.removeEventListener?.('pageshow',foreground);
        root.removeEventListener?.('pagehide', flush); for (const [name, handler] of Object.entries(handlers)) audio.removeEventListener(name, handler); }
    });
  }
  // A resumed tab may hold local song URLs from before the artist changed hosting.
  // Only upgrade routing. Missing metadata or an outage must never reverse the switch.
  async function refreshHosted(catalog) {
    const response = await root.fetch('api/site-data.php?playback=hosted',{cache:'no-store',credentials:'same-origin'});
    if (!response.ok) return new Set();
    const data=await response.json(), changed=new Set();
    if (!data.ok || !Array.isArray(data.hosted)) return changed;
    const byId=new Map(data.hosted.map(row=>[row.id,row]));
    for (const track of catalog) {
      const found=byId.get(track.id);
      if (!found || (track.vp3_hosted && JSON.stringify(reference(track))===JSON.stringify(reference(found)))) continue;
      track.audio='';
      track.vp3_hosted=true;
      track.audio_source=found.audio_source;
      changed.add(track.id);
    }
    return changed;
  }
  const exported = Object.freeze({ protocol, refreshHosted, supports, isProviderSource, hasPlayableSource, reference, sourceDescriptor, safeSourcePage: page, readDuration, readResponse, create });
  root.SFVP3Music = exported;
  if (typeof module !== 'undefined' && module.exports) module.exports = exported;
})(typeof window === 'undefined' ? globalThis : window);
