(() => {
  'use strict';

  const channel = 'stonefellow-canvas-audio';
  const version = 1;
  const maxBlobBytes = 128 * 1024 * 1024;
  const diagnosticLimit = 40;
  const diagnosticEvents = new Set(['session_ready', 'play_requested', 'rpc_error', 'local_playback_error', 'local_media_error', 'media_csp_violation', 'unhandled_rejection']);
  const diagnosticMethods = new Set(['catalog', 'getTrack', 'getAudio', 'play', 'pause', 'seek', 'setVolume', 'getState', 'createPlayer', 'playerPlay', 'playerPause', 'playerSeek', 'playerVolume', 'playerState', 'playerDispose', 'playerSetLoop', 'playerClearLoop', 'playerRate']);
  const diagnosticCodes = new Set(['audio_unavailable', 'audio_session_closed', 'audio_busy', 'audio_asset_released', 'invalid_audio_source',
    'invalid_catalog', 'invalid_audio_request', 'invalid_audio_state', 'invalid_track', 'track_unavailable', 'audio_gesture_required',
    'audio_source_unavailable', 'audio_network_error', 'audio_decode_error', 'audio_playback_interrupted', 'audio_seek_unavailable', 'audio_catalog_unavailable', 'audio_player_disposed']);
  const diagnosticNames = new Set(['Error', 'TypeError', 'ReferenceError', 'SyntaxError', 'RangeError', 'EvalError', 'URIError',
    'NotAllowedError', 'NotSupportedError', 'AbortError', 'InvalidStateError', 'SecurityError', 'NetworkError', 'EncodingError',
    'NotReadableError', 'NotFoundError', 'OperationError', 'DataError', 'QuotaExceededError', 'DOMException']);
  function safeDiagnostic(value) {
    if (!value || !diagnosticEvents.has(value.event)) return null;
    const result = { event: value.event };
    if (diagnosticMethods.has(value.method)) result.method = value.method;
    if (diagnosticCodes.has(value.code)) result.code = value.code;
    if (diagnosticNames.has(value.name)) result.name = value.name;
    if (['catalog', 'selection', 'site_catalog', 'source', 'playback', 'resume_seek', 'session'].includes(value.stage)) result.stage = value.stage;
    if (Number.isInteger(value.media_code) && value.media_code >= 1 && value.media_code <= 4) result.media_code = value.media_code;
    if (['host_reference', 'blob', 'other'].includes(value.source_kind)) result.source_kind = value.source_kind;
    return Object.freeze(result);
  }
  const source = String.raw`(() => {
  'use strict';
  const channel = 'stonefellow-canvas-audio';
  const version = 1;
  const documentId = Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join('');
  const pending = new Map();
  const readQueue = [];
  const controlQueue = [];
  const audioCache = new Map();
  const dataReads = new Map();
  const offlineData = typeof document !== 'undefined' && document.currentScript?.dataset.sfDataOffline === 'true';
  const players = new Map();
  const listeners = new Set();
  let nonce = null;
  let session = null;
  let ready = false;
  let closed = false;
  let sequence = 0;
  let activeReads = 0;
  let currentState = null;
  let diagnosticCount = 0;
  const diagnosticQueue = [];
  const observedMedia = new Map();
  const observedMediaErrors = new WeakSet();
  let mediaPrototype = null;
  let originalMediaPlay = null;
  let observedMediaPlay = null;
  const diagnosticNames = new Set(['Error', 'TypeError', 'ReferenceError', 'SyntaxError', 'RangeError', 'EvalError', 'URIError',
    'NotAllowedError', 'NotSupportedError', 'AbortError', 'InvalidStateError', 'SecurityError', 'NetworkError', 'EncodingError',
    'NotReadableError', 'NotFoundError', 'OperationError', 'DataError', 'QuotaExceededError', 'DOMException']);
  const diagnosticCodes = new Set(['audio_unavailable', 'audio_session_closed', 'audio_busy', 'audio_asset_released', 'invalid_audio_source',
    'invalid_catalog', 'invalid_audio_request', 'invalid_audio_state', 'invalid_track', 'track_unavailable', 'audio_gesture_required',
    'audio_source_unavailable', 'audio_network_error', 'audio_decode_error', 'audio_playback_interrupted', 'audio_seek_unavailable', 'audio_catalog_unavailable', 'audio_player_disposed']);
  function sourceKind(value) {
    if (typeof value !== 'string' || !value) return 'other';
    if (/^blob:/i.test(value)) return 'blob';
    if (/^(?:https?:\/\/[^/]+\/)?(?:[^?#]*\/)?api\/(?:canvas-audio|media)\.php(?:[?#]|$)/i.test(value) ||
      /^(?:https?:\/\/[^/]+\/)?(?:assets|uploads)\/[^?#]*\.mp3(?:[?#]|$)/i.test(value)) return 'host_reference';
    return 'other';
  }
  function diagnostic(value) {
    if (closed || diagnosticCount >= 40) return;
    diagnosticCount++;
    if (!ready) diagnosticQueue.push(value);
    else post({ type: 'diagnostic', diagnostic: value });
  }
  function onLocalMediaError(event) {
    const media = event.target;
    if (typeof HTMLMediaElement === 'undefined' || !(media instanceof HTMLMediaElement)) return;
    if (observedMediaErrors.has(event)) return;
    observedMediaErrors.add(event);
    const code = media.error?.code;
    diagnostic({ event: 'local_media_error', ...(Number.isInteger(code) && code >= 1 && code <= 4 ? { media_code: code } : {}),
      source_kind: sourceKind(media.currentSrc || media.src) });
  }
  function onMediaCSP(event) {
    const directive = event.effectiveDirective || event.violatedDirective;
    if (typeof directive !== 'string' || directive.split(/\s/)[0] !== 'media-src') return;
    diagnostic({ event: 'media_csp_violation', source_kind: sourceKind(event.blockedURI) });
  }
  function onUnhandledRejection(event) {
    const reason = event.reason;
    diagnostic({ event: 'unhandled_rejection', ...(diagnosticNames.has(reason?.name) ? { name: reason.name } : {}),
      ...(diagnosticCodes.has(reason?.code) ? { code: reason.code } : {}) });
  }
  function localPlaybackFailure(media, reason) {
    diagnostic({ event: 'local_playback_error', ...(diagnosticNames.has(reason?.name) ? { name: reason.name } : {}),
      ...(diagnosticCodes.has(reason?.code) ? { code: reason.code } : {}),
      ...(Number.isInteger(media?.error?.code) && media.error.code >= 1 && media.error.code <= 4 ? { media_code: media.error.code } : {}),
      source_kind: sourceKind(media?.currentSrc || media?.src) });
  }
  function observeLocalPlayback() {
    if (typeof HTMLMediaElement === 'undefined') return;
    mediaPrototype = HTMLMediaElement.prototype;
    originalMediaPlay = mediaPrototype.play;
    if (typeof originalMediaPlay !== 'function') return;
    observedMediaPlay = function(...args) {
      const media = this;
      if (!closed && media instanceof HTMLMediaElement && !observedMedia.has(media) && observedMedia.size < 40) {
        media.addEventListener('error', onLocalMediaError);
        observedMedia.set(media, onLocalMediaError);
      }
      let result;
      try { result = originalMediaPlay.apply(media, args); }
      catch (reason) { localPlaybackFailure(media, reason); throw reason; }
      // Observe failures only; retain the exact native return value, sources,
      // timing and authored handlers. No retry or playback mutation occurs.
      try { if (result && typeof result.then === 'function') result.then(undefined, reason => { localPlaybackFailure(media, reason); }); } catch (_) {}
      return result;
    };
    try { mediaPrototype.play = observedMediaPlay; } catch (_) {}
  }
  function clearDiagnostics() {
    diagnosticQueue.length = 0;
    for (const [media, listener] of observedMedia) media.removeEventListener('error', listener);
    observedMedia.clear();
    if (mediaPrototype && mediaPrototype.play === observedMediaPlay) {
      try { mediaPrototype.play = originalMediaPlay; } catch (_) {}
    }
    removeEventListener('error', onLocalMediaError, true);
    removeEventListener('securitypolicyviolation', onMediaCSP);
    removeEventListener('unhandledrejection', onUnhandledRejection);
  }

  function failure(message, code = 'audio_unavailable') {
    const error = new Error(message);
    error.code = code;
    return error;
  }
  function validToken(value) {
    return typeof value === 'string' && /^[a-f0-9]{32}$/.test(value);
  }
  function trackId(value) {
    if (value && typeof value === 'object' && !Array.isArray(value)) {
      const hasCanonical = Object.prototype.hasOwnProperty.call(value, 'track_id');
      const hasAlias = Object.prototype.hasOwnProperty.call(value, 'id');
      const canonical = hasCanonical ? value.track_id : undefined;
      const alias = hasAlias ? value.id : undefined;
      if (hasCanonical && hasAlias && canonical !== alias) throw failure('Choose one catalog track.', 'invalid_track');
      value = hasCanonical ? canonical : alias;
    }
    if (typeof value !== 'string' || !/^[A-Za-z0-9_-]{1,180}$/.test(value)) throw failure('Choose a track from the catalog.', 'invalid_track');
    return value;
  }
  function post(message) {
    parent.postMessage({ channel, version, documentId, nonce, session, ...message }, '*');
  }
  function clearPlayers() {
    for (const player of players.values()) { player.disposed = true; player.listeners.clear(); }
    players.clear();
  }
  function playerState(player, state) {
    player.state = Object.freeze({ ...state, loop: state.loop ? Object.freeze({ ...state.loop }) : null });
    for (const listener of [...player.listeners]) { try { listener(player.state); } catch (_) {} }
  }
  function playerHandle(result) {
    if (!result || !/^p-[a-f0-9]{32}$/.test(result.playerId || '') || closed)
      throw failure('The independent player is unavailable.', 'audio_session_closed');
    const player = { id: result.playerId, disposed: false, listeners: new Set(), state: null };
    players.set(player.id, player);
    playerState(player, result.state);
    const run = (method, args = []) => player.disposed
      ? Promise.reject(failure('This independent player was released.', 'audio_player_disposed'))
      : request(method, [player.id, ...args]).then(state => { if (!player.disposed) playerState(player, state); return player.state; });
    return Object.freeze({
      play: () => run('playerPlay'), pause: () => run('playerPause'),
      seek: seconds => run('playerSeek', [seconds]), setVolume: value => run('playerVolume', [value]),
      setLoop: (startSeconds, endSeconds) => run('playerSetLoop', [startSeconds, endSeconds]),
      clearLoop: () => run('playerClearLoop'),
      setPlaybackRate: rate => run('playerRate', [rate]),
      getState: () => run('playerState'),
      subscribe(listener) {
        if (typeof listener !== 'function') throw new TypeError('Audio state subscribers must be functions.');
        if (player.disposed) return () => {};
        player.listeners.add(listener); if (player.state) listener(player.state);
        return () => player.listeners.delete(listener);
      },
      dispose() {
        if (player.disposed) return Promise.resolve(false);
        player.disposed = true; player.listeners.clear(); players.delete(player.id);
        return request('playerDispose', [player.id]);
      }
    });
  }
  function clearAudio() {
    for (const entry of audioCache.values()) if (entry.url) URL.revokeObjectURL(entry.url);
    audioCache.clear();
    clearPlayers();
  }
  function rejectPending(message) {
    for (const entry of pending.values()) entry.reject(failure(message, 'audio_session_closed'));
    for (const entry of readQueue) entry.reject(failure(message, 'audio_session_closed'));
    for (const entry of controlQueue) entry.reject(failure(message, 'audio_session_closed'));
    pending.clear();
    dataReads.clear();
    readQueue.length = 0;
    controlQueue.length = 0;
    activeReads = 0;
  }
  function updateState(state) {
    if (!state || typeof state !== 'object') return;
    currentState = Object.freeze({ ...state });
    for (const listener of listeners) {
      try { listener(currentState); } catch (_) {}
    }
  }
  function send(entry) {
    if (!ready || closed) return;
    entry.id = 'r-' + (++sequence);
    pending.set(entry.id, entry);
    if (entry.media) activeReads++;
    post({ type: 'request', id: entry.id, method: entry.method, args: entry.args });
  }
  function pumpReads() {
    while (ready && !closed && activeReads < 4 && readQueue.length) send(readQueue.shift());
  }
  function request(method, args = []) {
    if (closed) return Promise.reject(failure('Canvas audio is no longer available.', 'audio_session_closed'));
    const media = ['catalog', 'getTrack', 'getAudio', 'createPlayer', 'getData'].includes(method);
    const controls = controlQueue.length + Array.from(pending.values()).filter(entry => !entry.media).length;
    if (!media && controls >= 16) return Promise.reject(failure('Too many audio controls are pending.', 'audio_busy'));
    return new Promise((resolve, reject) => {
      const entry = { method, args, resolve, reject, media };
      if (media) { readQueue.push(entry); pumpReads(); }
      else if (ready) send(entry);
      else controlQueue.push(entry);
    });
  }
  function onMessage(event) {
    const message = event.data;
    if (event.source !== parent || !message || message.channel !== channel || message.version !== version || closed) return;
    if (message.type === 'disconnect' && (!message.documentId || message.documentId === documentId)) {
      if (nonce && message.nonce !== nonce) return;
      if (session && message.session && message.session !== session) return;
      closed = true;
      ready = false;
      rejectPending('Canvas audio access ended.');
      clearAudio();
      listeners.clear();
      clearDiagnostics();
      return;
    }
    if (message.type === 'probe' && validToken(message.nonce)) {
      if (nonce && nonce !== message.nonce) {
        rejectPending('The canvas audio session changed.');
        clearAudio();
        currentState = null;
        session = null;
        ready = false;
      }
      nonce = message.nonce;
      post({ type: 'connect' });
      return;
    }
    if (message.documentId !== documentId || message.nonce !== nonce) return;
    if (message.type === 'hello' && validToken(message.session)) {
      if (session && session !== message.session) {
        rejectPending('The canvas audio session changed.');
        clearAudio();
      }
      session = message.session;
      ready = true;
      updateState(message.state);
      post({ type: 'ready' });
      while (diagnosticQueue.length) post({ type: 'diagnostic', diagnostic: diagnosticQueue.shift() });
      while (controlQueue.length) send(controlQueue.shift());
      pumpReads();
      return;
    }
    if (!ready || message.session !== session) return;
    if (message.type === 'state') {
      updateState(message.state);
      return;
    }
    if (message.type === 'player-state') {
      const player = players.get(message.playerId);
      if (player && !player.disposed) playerState(player, message.state);
      return;
    }
    if (message.type !== 'response' || typeof message.id !== 'string') return;
    const entry = pending.get(message.id);
    if (!entry) return;
    pending.delete(message.id);
    if (entry.media) activeReads--;
    if (message.ok === true) entry.resolve(message.value);
    else entry.reject(failure(message.error?.message || 'The audio request did not complete.', message.error?.code || 'audio_unavailable'));
    pumpReads();
  }
  function close() {
    if (closed) return;
    post({ type: 'unload' });
    closed = true;
    ready = false;
    rejectPending('The canvas audio session ended.');
    clearAudio();
    listeners.clear();
    clearDiagnostics();
    removeEventListener('message', onMessage);
  }

  const api = {
    catalog(filters = {}) {
      try {
        const captured = filters && typeof filters === 'object' && !Array.isArray(filters) ? { ...filters } : filters;
        return request('catalog', [captured]);
      } catch (error) { return Promise.reject(error); }
    },
    getTrack(id) {
      try { return request('getTrack', [trackId(id)]); }
      catch (error) { return Promise.reject(error); }
    },
    getAudio(id) {
      try { id = trackId(id); } catch (error) { return Promise.reject(error); }
      if (closed) return Promise.reject(failure('Canvas audio is no longer available.', 'audio_session_closed'));
      const cached = audioCache.get(id);
      if (cached) return cached.promise;
      const entry = { url: null, promise: null };
      entry.promise = request('getAudio', [id]).then(result => {
        if (closed || audioCache.get(id) !== entry) throw failure('The audio asset was released.', 'audio_asset_released');
        if (!(result?.blob instanceof Blob) || result.blob.size < 1 || result.blob.size > 128 * 1024 * 1024)
          throw failure('The audio source is unavailable or too large.', 'invalid_audio_source');
        entry.url = URL.createObjectURL(result.blob);
        return Object.freeze({ track: result.track, blob: result.blob, url: entry.url });
      }).catch(error => {
        if (audioCache.get(id) === entry) audioCache.delete(id);
        throw error;
      });
      audioCache.set(id, entry);
      return entry.promise;
    },
    createPlayer(id) {
      try { return request('createPlayer', [trackId(id)]).then(playerHandle); }
      catch (error) { return Promise.reject(error); }
    },
    play(id) {
      try { return request('play', arguments.length === 0 ? [] : [trackId(id)]); }
      catch (error) { diagnostic({ event: 'rpc_error', method: 'play', code: 'invalid_track', name: 'Error' }); return Promise.reject(error); }
    },
    pause() { return request('pause'); },
    seek(seconds) { return request('seek', [seconds]); },
    setVolume(value) { return request('setVolume', [value]); },
    getState() { return request('getState'); },
    releaseAudio(id) {
      try { id = trackId(id); } catch (error) { return Promise.reject(error); }
      const entry = audioCache.get(id);
      if (entry?.url) URL.revokeObjectURL(entry.url);
      audioCache.delete(id);
      return Promise.resolve(!!entry);
    },
    subscribe(listener) {
      if (typeof listener !== 'function') throw new TypeError('Audio state subscribers must be functions.');
      if (closed) return () => {};
      listeners.add(listener);
      if (currentState) listener(currentState);
      return () => listeners.delete(listener);
    }
  };
  Object.defineProperty(window, 'StonefellowAudio', { value: Object.freeze(api), configurable: false, writable: false });
  Object.defineProperty(window, 'StonefellowData', { value: Object.freeze({
    get(alias, options) {
      if (typeof alias !== 'string' || !/^[a-z][a-z0-9-]{0,31}$/.test(alias))
        return Promise.reject(failure('Choose a named canvas data source.', 'invalid_data_source'));
      let locationId;
      if (options !== undefined) {
        if (!options || typeof options !== 'object' || Array.isArray(options) ||
            Object.keys(options).some(key => key !== 'location_id'))
          return Promise.reject(failure('Choose a published show location.', 'invalid_data_source'));
        if (Object.prototype.hasOwnProperty.call(options, 'location_id')) {
          locationId = options.location_id;
          if (typeof locationId !== 'string' || !/^show-[a-z0-9][a-z0-9-]{0,79}$/.test(locationId))
            return Promise.reject(failure('Choose a published show location.', 'invalid_data_source'));
        }
      }
      if (offlineData) return Promise.resolve(Object.freeze({ status: 'unavailable',
        fetched_at: null, expires_at: null, source: null, timezone: null, rows: Object.freeze([]) }));
      const key = locationId === undefined ? alias : alias + ':' + locationId;
      if (dataReads.has(key)) return dataReads.get(key);
      const args = locationId === undefined ? [alias] : [alias, locationId];
      // Reauthorize each completed read. Coalesce only requests for the same source and location in flight.
      const read = request('getData', args).then(result => {
        const expired = result.status === 'fresh' && Date.parse(result.expires_at) <= Date.now();
        return Object.freeze({ ...result, status: expired ? 'stale' : result.status,
          rows: Object.freeze(result.rows.map(row => Object.freeze(row))) });
      }).finally(() => { if (dataReads.get(key) === read) dataReads.delete(key); });
      dataReads.set(key, read);
      return read;
    },
    async checkProximity(alias) {
      let status = 'unavailable';
      if (!offlineData && typeof alias === 'string' && /^[a-z][a-z0-9-]{0,31}$/.test(alias)) {
        try {
          const value = await request('checkProximity', [alias]);
          if (['inside', 'outside', 'uncertain', 'denied'].includes(value?.status)) status = value.status;
        } catch (_) {}
      }
      return Object.freeze({ status });
    }
  }), configurable: false, writable: false });
  observeLocalPlayback();
  addEventListener('message', onMessage);
  addEventListener('error', onLocalMediaError, true);
  addEventListener('securitypolicyviolation', onMediaCSP);
  addEventListener('unhandledrejection', onUnhandledRejection);
  addEventListener('pagehide', close, { once: true });
  addEventListener('unload', close, { once: true });
  post({ type: 'connect' });
})();`;

  const hash = "'sha256-flyd8H1yhNYizs4fDsZYXCw/vBqLgyZyp0KjvHbOxKk='";

  function token() {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join('');
  }
  function record(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
  }
  function validTrackId(value) {
    return typeof value === 'string' && /^[A-Za-z0-9_-]{1,180}$/.test(value);
  }
  function error(message, code = 'audio_unavailable') {
    const result = new Error(message);
    result.code = code;
    return result;
  }
  function text(value, maximum = 300) {
    return typeof value === 'string' ? value.slice(0, maximum) : '';
  }
  function number(value, fallback = 0) {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0 ? value : fallback;
  }
  function normalizeTrack(track) {
    if (!record(track) || !validTrackId(track.track_id)) throw error('The catalog returned an invalid track.', 'invalid_catalog');
    return {
      track_id: track.track_id,
      id: track.track_id,
      title: text(track.title),
      duration_seconds: number(track.duration_seconds),
      release_ids: Array.isArray(track.release_ids) ? track.release_ids.filter(validTrackId) : [],
      audio_url: text(track.audio_url, 2048),
      source_available: track.source_available === true,
      source_reason: text(track.source_reason),
      source_url: text(track.source_url, 2048),
      ...(track.vp3_hosted===true?{vp3_hosted:true}:{}),
      ...(track.source_kind==='vp3'?{source_kind:'vp3',raw_audio_available:false,audio_source:window.SFVP3Music?.reference(track)}:{})
    };
  }
  function normalizePlaylists(value) {
    if (value === undefined) return [];
    if (!Array.isArray(value)) throw error('The playlist catalog is unavailable.', 'invalid_catalog');
    return value.map(playlist => {
      if (!record(playlist) || typeof playlist.ref !== 'string' || !/^(own|artist)-[1-9][0-9]*$/.test(playlist.ref) ||
          !['own', 'artist'].includes(playlist.source) || !playlist.ref.startsWith(playlist.source + '-') ||
          typeof playlist.revision_hash !== 'string' || !/^[a-f0-9]{64}$/.test(playlist.revision_hash) || !Array.isArray(playlist.items))
        throw error('The playlist catalog returned an invalid resource.', 'invalid_catalog');
      const seen = new Set();
      return { ref: playlist.ref, source: playlist.source, title: text(playlist.title, 120), description: text(playlist.description, 1000),
        revision_hash: playlist.revision_hash, items: playlist.items.map(item => {
          if (!record(item) || !Number.isSafeInteger(item.item_id) || item.item_id < 1 || seen.has(item.item_id) ||
              !Number.isSafeInteger(item.position) || item.position < 0 || typeof item.available !== 'boolean' ||
              !['available', 'unavailable', 'source_unavailable'].includes(item.reason) ||
              (item.track_id !== null && !validTrackId(item.track_id)) || (item.available && (item.track_id === null || item.reason !== 'available')) ||
              (!item.available && item.reason === 'available')) throw error('The playlist contains an invalid entry.', 'invalid_catalog');
          seen.add(item.item_id);
          if (item.reason === 'unavailable') return { item_id: item.item_id, position: item.position, track_id: null, title: 'Unavailable track', duration_seconds: 0, available: false, reason: 'unavailable' };
          if (item.track_id === null) throw error('The playlist contains an invalid entry.', 'invalid_catalog');
          return { item_id: item.item_id, position: item.position, track_id: item.track_id, title: text(item.title),
            duration_seconds: number(item.duration_seconds), available: item.available, reason: item.reason };
        }) };
    });
  }
  function normalizeCatalog(result) {
    if (!record(result) || !Array.isArray(result.tracks) || !Array.isArray(result.releases)) throw error('The audio catalog is unavailable.', 'invalid_catalog');
    return {
      tracks: result.tracks.map(normalizeTrack),
      playlists: normalizePlaylists(result.playlists),
      releases: result.releases.map(release => {
        if (!record(release) || !validTrackId(release.release_id)) throw error('The catalog returned an invalid album.', 'invalid_catalog');
        return { release_id: release.release_id, id: release.release_id, title: text(release.title), track_ids: Array.isArray(release.track_ids) ? release.track_ids.filter(validTrackId) : [] };
      })
    };
  }
  function unavailableData() {
    return { status: 'unavailable', fetched_at: null, expires_at: null, source: null, timezone: null, rows: [] };
  }
  function normalizeData(result) {
    if (!record(result) || !['fresh', 'stale'].includes(result.status) ||
        !Array.isArray(result.rows) || result.rows.length > 120) return unavailableData();
    const fetched = text(result.fetched_at, 40), expires = text(result.expires_at, 40);
    const fetchedAt = Date.parse(fetched), expiresAt = Date.parse(expires);
    if (!Number.isFinite(fetchedAt) || !Number.isFinite(expiresAt)) return unavailableData();
    const rows = [];
    let characters = 0;
    for (const row of result.rows) {
      if (!record(row)) return unavailableData();
      const fields = Object.entries(row);
      if (fields.length > 32) return unavailableData();
      for (const [key, value] of fields) {
        if (!/^[a-z][a-z0-9_]{0,63}$/.test(key) || (value !== null && typeof value !== 'boolean' &&
            !(typeof value === 'number' && Number.isFinite(value)) &&
            !(typeof value === 'string' && value.length <= 4000))) return unavailableData();
        characters += key.length + (typeof value === 'string' ? value.length : 32);
      }
      if (characters > 256 * 1024) return unavailableData();
      rows.push(Object.fromEntries(fields));
    }
    return { status: result.status === 'fresh' && expiresAt <= Date.now() ? 'stale' : result.status,
      fetched_at: fetched, expires_at: expires, source: text(result.source, 120) || null,
      timezone: text(result.timezone, 80) || null, rows };
  }
  function proximityPoint(id) {
    const match = typeof id === 'string' && /^point-(0|-?[1-9][0-9]{0,8})_(0|-?[1-9][0-9]{0,8})_([1-9][0-9]{0,4})$/.exec(id);
    if (!match) return null;
    const lat = Number(match[1]) / 1000000, lon = Number(match[2]) / 1000000, radius_m = Number(match[3]);
    return Math.abs(lat) <= 90 && Math.abs(lon) <= 180 && radius_m >= 10 && radius_m <= 10000
      ? { id, lat, lon, radius_m } : null;
  }
  function confirmedPoint(result, alias, point) {
    const row = Array.isArray(result?.rows) && result.rows.length === 1 ? result.rows[0] : null;
    return result?.status === 'fresh' && result.product === 'location.proximity' && result.alias === alias &&
      Date.parse(result.expires_at) > Date.now() && result.location?.kind === 'point' && result.location.id === point.id &&
      row?.lat === point.lat && row.lon === point.lon && row.radius_m === point.radius_m;
  }
  function validateArgs(method, args) {
    if (!Array.isArray(args)) throw error('Invalid audio request arguments.', 'invalid_audio_request');
    switch (method) {
      case 'catalog': {
        if (args.length !== 1 || !record(args[0]) || Object.keys(args[0]).some(key => !['track_id', 'release_id'].includes(key)))
          throw error('Use track_id or release_id to filter the catalog.', 'invalid_audio_request');
        const filters = {};
        for (const key of Object.keys(args[0])) {
          if (!validTrackId(args[0][key])) throw error('Choose a track or album from the catalog.', 'invalid_track');
          filters[key] = args[0][key];
        }
        return [filters];
      }
      case 'getData':
        if (args.length < 1 || args.length > 2 || typeof args[0] !== 'string' || !/^[a-z][a-z0-9-]{0,31}$/.test(args[0]) ||
            (args.length === 2 && (typeof args[1] !== 'string' || !/^show-[a-z0-9][a-z0-9-]{0,79}$/.test(args[1]))))
          throw error('Choose a named canvas data source and an allowed show location.', 'invalid_audio_request');
        return args;
      case 'checkProximity':
        if (args.length !== 1 || typeof args[0] !== 'string' || !/^[a-z][a-z0-9-]{0,31}$/.test(args[0]))
          throw error('Choose a named canvas proximity source.', 'invalid_audio_request');
        return args;
      case 'getTrack':
      case 'getAudio':
      case 'createPlayer':
        if (args.length !== 1 || !validTrackId(args[0])) throw error('Choose a track from the catalog.', 'invalid_track');
        return args;
      case 'play':
        if (args.length > 1 || (args.length === 1 && !validTrackId(args[0]))) throw error('Choose a track from the catalog.', 'invalid_track');
        return args;
      case 'pause':
      case 'getState':
        if (args.length !== 0) throw error('Invalid audio control arguments.', 'invalid_audio_request');
        return args;
      case 'seek':
        if (args.length !== 1 || !Number.isFinite(args[0]) || args[0] < 0) throw error('Seek to a valid number of seconds.', 'invalid_audio_request');
        return args;
      case 'setVolume':
        if (args.length !== 1 || !Number.isFinite(args[0]) || args[0] < 0 || args[0] > 1) throw error('Volume must be between zero and one.', 'invalid_audio_request');
        return args;
      case 'playerPlay':
      case 'playerPause':
      case 'playerState':
      case 'playerDispose':
      case 'playerClearLoop':
        if (args.length !== 1 || !/^p-[a-f0-9]{32}$/.test(args[0])) throw error('Choose an active independent player.', 'invalid_audio_request');
        return args;
      case 'playerSetLoop':
        if (args.length !== 3 || !/^p-[a-f0-9]{32}$/.test(args[0]) ||
          !Number.isFinite(args[1]) || !Number.isFinite(args[2]) || args[1] < 0 || args[2] - args[1] + 1e-9 < .5)
          throw error('Choose a loop at least half a second long.', 'invalid_audio_request');
        return args;
      case 'playerRate':
        if (args.length !== 2 || !/^p-[a-f0-9]{32}$/.test(args[0]) || !Number.isFinite(args[1]) || args[1] < .5 || args[1] > 2)
          throw error('Playback rate must be between 0.5 and 2.', 'invalid_audio_request');
        return args;
      case 'playerSeek':
      case 'playerVolume':
        if (args.length !== 2 || !/^p-[a-f0-9]{32}$/.test(args[0]) || !Number.isFinite(args[1]) || args[1] < 0 ||
          (method === 'playerVolume' && args[1] > 1)) throw error('Use a valid independent audio control.', 'invalid_audio_request');
        return args;
      default: throw error('This audio operation is unavailable.', 'invalid_audio_request');
    }
  }

  function createHost(options) {
    const { frame, audio, getOwner, canUse, loadCatalog, loadAudio, play, pause, seek, setVolume, getState, onDiagnostic, observeIndependent, createStreamPlayer, loadData } = options;
    const dataAliases = new Set(Array.isArray(options.dataAliases) ? options.dataAliases : []);
    const dataLocationAliases = new Set(Array.isArray(options.dataLocationAliases) ? options.dataLocationAliases : []);
    const proximityPoints = new Map();
    for (const source of Array.isArray(options.dataProximitySources) ? options.dataProximitySources : []) {
      const point = source?.product === 'location.proximity' ? proximityPoint(source.location_id) : null;
      if (point) proximityPoints.set(source.alias, point);
    }
    if (!frame || !audio || [getOwner, canUse, loadCatalog, loadAudio, play, pause, seek, setVolume].some(callback => typeof callback !== 'function'))
      throw new TypeError('Canvas audio requires a frame, the canonical audio element and host callbacks.');
    const owner = getOwner();
    const nonce = token();
    let current = null;
    let destroyed = false;
    let revoked = false;
    let diagnosticCount = 0;
    const events = ['play', 'pause', 'timeupdate', 'seeking', 'seeked', 'durationchange', 'loadedmetadata', 'volumechange', 'emptied', 'ended'];
    const playerEvents = [...events, 'ratechange', 'playing', 'waiting', 'error'];

    function post(message) {
      try { frame.contentWindow?.postMessage({ channel, version, nonce, ...message }, '*'); } catch (_) {}
    }
    function abortSession(session, notify) {
      if (!session || session.closed) return;
      session.closed = true;
      for (const job of session.jobs.values()) job.controller.abort();
      session.jobs.clear();
      session.queue.length = 0;
      session.tracks.clear();
      for (const player of [...session.players.values()]) releasePlayer(session, player);
      if (notify) post({ type: 'disconnect', documentId: session.documentId, session: session.id });
      if (current === session) current = null;
    }
    function authorized() {
      if (destroyed || revoked) return false;
      let allowed = false;
      try { allowed = Object.is(owner, getOwner()) && canUse() === true; } catch (_) {}
      if (!allowed) {
        revoked = true;
        abortSession(current, true);
        post({ type: 'disconnect' });
      }
      return allowed;
    }
    function active(session) {
      return authorized() && current === session && !session.closed;
    }
    function snapshot() {
      const supplied = typeof getState === 'function' ? getState() : {};
      if (supplied && typeof supplied.then === 'function') throw error('The host audio state must be synchronous.', 'invalid_audio_state');
      const state = record(supplied) ? supplied : {};
      return {
        trackId: validTrackId(state.trackId) ? state.trackId : null,
        title: text(state.title),
        currentTime: number(state.currentTime, number(audio.currentTime)),
        duration: number(state.duration, number(audio.duration)),
        playing: typeof state.playing === 'boolean' ? state.playing : !audio.paused && !audio.ended,
        volume: Math.min(1, number(state.volume, number(audio.volume, 1))),
        muted: typeof state.muted === 'boolean' ? state.muted : !!audio.muted,
        ended: typeof state.ended === 'boolean' ? state.ended : !!audio.ended
      };
    }
    function independentState(player) {
      const media = player.media;
      return { trackId: player.track.track_id, title: player.track.title, currentTime: number(media.currentTime),
        duration: number(media.duration, player.track.duration_seconds), playing: !media.paused && !media.ended,
        volume: Math.min(1, number(media.volume, 1)), muted: !!media.muted, ended: !!media.ended,
        seekable: Number.isFinite(media.duration), playbackRate: media.playbackRate,
        preservesPitch: player.pitchProperty !== null && media[player.pitchProperty] === true,
        loop: player.loop };
    }
    function stopLoopTimer(player) {
      if (player.loopTimer !== null) clearTimeout(player.loopTimer);
      player.loopTimer = null;
    }
    function scheduleLoop(session, player, endedEvent = false) {
      stopLoopTimer(player);
      const { media, loop } = player;
      if (!loop || player.disposed || !player.playRequested || !active(session) || media.seeking) return;
      if (player.stream?.state()?.confirmation_required || player.stream?.state()?.terminal) return;
      const reachedTrackEnd = endedEvent && media.ended;
      if (!reachedTrackEnd && (media.paused || media.ended || media.readyState < 3)) return;
      if (reachedTrackEnd || media.currentTime >= loop.endSeconds) {
        try {
          media.currentTime = loop.startSeconds;
          if (reachedTrackEnd) void media.play().catch(() => { player.publish(); });
        } catch (_) { media.pause(); }
        return;
      }
      // Schedule against media time, then recheck it after stalls, seeks or rate changes.
      const delay = Math.min(2147483647, Math.max(25, (loop.endSeconds - media.currentTime) * 1000 / media.playbackRate));
      player.loopTimer = setTimeout(() => scheduleLoop(session, player), delay);
    }
    function releasePlayer(session, player) {
      if (player.disposed) return;
      player.disposed = true;
      for (const controller of player.pendingPlays) controller.abort();
      session.players.delete(player.id);
      stopLoopTimer(player);
      for (const event of playerEvents) player.media.removeEventListener(event, player.mediaChanged);
      // Stop the host observer before clearing the element so it can finalize actual playback.
      try { player.observer?.dispose(); } catch (_) {}
      try { player.stream?.dispose(); } catch (_) {}
      try { player.media.pause(); player.media.removeAttribute('src'); player.media.load(); } catch (_) {}
      if(player.url)URL.revokeObjectURL(player.url);
    }
    async function freshTrack(session, id, signal) {
      const result = await catalog(session, { track_id: id }, signal);
      const track = result.tracks.find(item => item.track_id === id);
      if (!track?.source_available) throw error('This track source is unavailable.', 'track_unavailable');
      return track;
    }
    async function createPlayer(session, id, signal) {
      if (session.players.size + session.creating >= 32) throw error('Too many independent players are active.', 'audio_busy');
      session.creating++;
      try {
        const track = await freshTrack(session, id, signal);
        const provider = track.source_kind === 'vp3';
        if(provider && (!track.audio_source || typeof createStreamPlayer !== 'function'))
          throw error('This streamed player is unavailable.', 'audio_source_unavailable');
        let blob = null;
        if(!provider){
          const result = await loadAudio(id, signal);
          if (!active(session)) throw error('Canvas audio access ended.', 'audio_session_closed');
          blob = result instanceof Blob ? result : result?.blob;
          if (!(blob instanceof Blob) || blob.size < 1 || blob.size > maxBlobBytes ||
            (result?.track && (result.track.track_id !== id || result.track.source_available !== true)))
            throw error('The audio source is unavailable.', 'invalid_audio_source');
        }
        const media = new Audio();
        const pitchProperty = ['preservesPitch', 'webkitPreservesPitch'].find(name => name in media) ?? null;
        const player = { id: 'p-' + token(), track, media, url: provider ? null : URL.createObjectURL(blob), disposed: false, observer: null, stream: null,
          pendingPlays: new Set(), loop: null, loopTimer: null, playRequested: false, pitchProperty };
        if (pitchProperty !== null) { try { media[pitchProperty] = true; } catch (_) {} }
        player.publish = () => {
          if (!active(session) || player.disposed) return;
          post({ type: 'player-state', documentId: session.documentId, session: session.id, playerId: player.id, state: independentState(player) });
        };
        player.mediaChanged = event => {
          scheduleLoop(session, player, event.type === 'ended');
          player.publish();
          if(event.type==='error'&&player.stream&&player.playRequested&&!player.recovery&&!player.stream.isRenewing()&&!player.stream.state()?.terminal&&!player.stream.state()?.confirmation_required){
            player.recovery=player.stream.recover().catch(()=>{player.playRequested=false;}).finally(()=>{player.recovery=null;player.publish();});
          }
        };
        session.players.set(player.id, player);
        try {
          for (const event of playerEvents) media.addEventListener(event, player.mediaChanged);
          player.observer = typeof observeIndependent === 'function' ? observeIndependent(media, Object.freeze({ ...track }), {
            isActive: () => active(session) && !player.disposed,
            isRecovering: () => player.stream?.isRenewing() === true,
            canComplete: () => {
              const actual = number(media.duration), position = number(media.currentTime), published = track.duration_seconds;
              if (player.loop || !media.ended || (actual >= 10 && position < actual - Math.max(5, actual * .02))) return false;
              return !(published >= 40 && position >= 2 && Math.max(position, actual) < published - Math.max(15, published * .08));
            }
          }) : null;
          if(provider){
            player.stream=createStreamPlayer(media,Object.freeze({...track}),{isActive:()=>active(session)&&!player.disposed,isLooping:()=>!!player.loop});
            if(!player.stream||typeof player.stream.play!=='function')throw error('This streamed player is unavailable.','audio_source_unavailable');
          }else{media.preload = 'metadata'; media.src = player.url; media.load();}
        } catch (failure) { releasePlayer(session, player); throw failure; }
        return { playerId: player.id, state: independentState(player) };
      } finally { session.creating--; }
    }
    function interruptedPlay(player) {
      return player.disposed ? error('This independent player was released.', 'audio_player_disposed') :
        error('Independent playback was interrupted.', 'audio_playback_interrupted');
    }
    function untilPlaybackInterrupted(player, promise, signal) {
      return new Promise((resolve, reject) => {
        const aborted = () => reject(interruptedPlay(player));
        if (signal.aborted) aborted();
        else signal.addEventListener('abort', aborted, { once: true });
        Promise.resolve(promise).then(resolve, reject).finally(() => signal.removeEventListener('abort', aborted));
      });
    }
    async function independentOperation(session, job) {
      const player = session.players.get(job.args[0]);
      if (!player || player.disposed) throw error('This independent player was released.', 'audio_player_disposed');
      const { media } = player;
      switch (job.method) {
        case 'playerPlay': {
          const { controller } = job;
          const { signal } = controller;
          player.pendingPlays.add(controller);
          try {
            await untilPlaybackInterrupted(player, freshTrack(session, player.track.track_id, signal), signal);
            if (!active(session) || player.disposed || signal.aborted) throw interruptedPlay(player);
            if (player.loop && (media.currentTime < player.loop.startSeconds || media.currentTime >= player.loop.endSeconds))
              media.currentTime = player.loop.startSeconds;
            player.playRequested = true;
            try { await untilPlaybackInterrupted(player, player.stream ? player.stream.play(player.track,{position:number(media.currentTime),signal,isCurrent:()=>active(session)&&!player.disposed&&!signal.aborted,sourceSurface:'canvas'}) : media.play(), signal); }
            catch (failure) {
              if (player.disposed || signal.aborted) throw interruptedPlay(player);
              if (media.paused) player.playRequested = false;
              throw error('Independent playback could not start.', failure?.name === 'NotAllowedError' ? 'audio_gesture_required' :
                failure?.name === 'NotSupportedError' ? 'audio_decode_error' : failure?.name === 'AbortError' ? 'audio_playback_interrupted' : 'audio_unavailable');
            }
            if (signal.aborted) throw interruptedPlay(player);
          } finally { player.pendingPlays.delete(controller); }
          break;
        }
        case 'playerPause':
          player.playRequested = false;
          for (const controller of player.pendingPlays) controller.abort();
          if(player.stream)player.stream.pause();else media.pause();
          break;
        case 'playerSeek': {
          const position = job.args[1], loop = player.loop;
          if (!Number.isFinite(media.duration) || position > media.duration ||
            (loop && (position < loop.startSeconds || position >= loop.endSeconds)))
            throw error('This seek is unavailable.', 'audio_seek_unavailable');
          media.currentTime = position; break;
        }
        case 'playerVolume': media.volume = job.args[1]; break;
        case 'playerSetLoop': {
          const [, startSeconds, endSeconds] = job.args;
          if (!Number.isFinite(media.duration) || endSeconds > media.duration)
            throw error('This loop is outside the loaded track duration.', 'audio_seek_unavailable');
          if (media.currentTime < startSeconds || media.currentTime >= endSeconds) media.currentTime = startSeconds;
          player.loop = { startSeconds, endSeconds };
          break;
        }
        case 'playerClearLoop': player.loop = null; break;
        case 'playerRate': media.playbackRate = job.args[1]; break;
        case 'playerDispose': releasePlayer(session, player); return true;
      }
      if (!active(session) || player.disposed) throw error('Canvas audio access ended.', 'audio_session_closed');
      scheduleLoop(session, player);
      player.publish();
      return independentState(player);
    }
    function refresh() {
      if (!authorized()) return;
      if (!current) { post({ type: 'probe' }); return; }
      try { post({ type: 'state', documentId: current.documentId, session: current.id, state: snapshot() }); } catch (_) {}
    }
    function bootstrap() {
      if (destroyed) return;
      if (!authorized()) { post({ type: 'disconnect' }); return; }
      post({ type: 'probe' });
    }
    function reportDiagnostic(session, value) {
      if (!active(session) || diagnosticCount >= diagnosticLimit || typeof onDiagnostic !== 'function') return;
      const safe = safeDiagnostic(value);
      if (!safe) return;
      diagnosticCount++;
      try { onDiagnostic(safe); } catch (_) { /* Diagnostics cannot interrupt playback. */ }
    }
    function response(session, id, value, failure, method) {
      if (!active(session)) return;
      const code = failure && diagnosticCodes.has(failure.code) ? failure.code : 'audio_unavailable';
      if (failure) reportDiagnostic(session, { event: 'rpc_error', method, code, name: failure.name,
        media_code: failure.media_code, source_kind: failure.source_kind, stage: failure.stage });
      post({ type: 'response', documentId: session.documentId, session: session.id, id,
        ok: !failure, ...(failure ? { error: { code, message: 'The audio request could not be completed.' } } : { value }) });
    }
    async function catalog(session, filters, signal) {
      const received = await loadCatalog(filters, signal);
      if (!active(session)) throw error('Canvas audio access ended.', 'audio_session_closed');
      const result = normalizeCatalog(received);
      for (const track of result.tracks) session.tracks.set(track.track_id, track);
      return result;
    }
    async function checkProximity(session, job, alias) {
      const point = proximityPoints.get(alias);
      const location = window.SFCanvasLocation;
      if (!point || typeof loadData !== 'function' || typeof location?.check !== 'function' || session.proximityActive)
        return { status: 'unavailable' };
      if (!job.activated) return { status: 'denied' };
      session.proximityActive = true;
      const { signal } = job.controller;
      try {
        const data = await loadData(alias, signal);
        if (!active(session) || !confirmedPoint(data, alias, point)) return { status: 'unavailable' };
        const result = await location.check({ lat: point.lat, lon: point.lon, radius_m: point.radius_m }, signal, job.activated);
        if (!active(session)) return { status: 'unavailable' };
        const status = result?.status;
        if (!['inside', 'outside', 'uncertain'].includes(status))
          return { status: status === 'denied' ? status : 'unavailable' };
        const currentTarget = await loadData(alias, signal);
        return { status: active(session) && confirmedPoint(currentTarget, alias, point) ? status : 'unavailable' };
      } catch (_) {
        return { status: 'unavailable' };
      } finally {
        session.proximityActive = false;
      }
    }
    async function operation(session, job) {
      if (!active(session)) throw error('Canvas audio access ended.', 'audio_session_closed');
      const [argument] = job.args;
      if (job.method.startsWith('player')) return independentOperation(session, job);
      switch (job.method) {
        case 'getData': {
          // Detached previews have no data loader. A live loader is scoped to saved aliases.
          const locationId = job.args[1];
          if (!dataAliases.has(argument) || proximityPoints.has(argument) || dataLocationAliases.has(argument) !== (locationId !== undefined) ||
              typeof loadData !== 'function') return unavailableData();
          try {
            const result = await loadData(argument, job.controller.signal, locationId);
            return active(session) && result?.product !== 'location.proximity' ? normalizeData(result) : unavailableData();
          } catch (_) {
            return unavailableData();
          }
        }
        case 'checkProximity': return checkProximity(session, job, argument);
        case 'catalog': return catalog(session, argument, job.controller.signal);
        case 'createPlayer': return createPlayer(session, argument, job.controller.signal);
        case 'getTrack': {
          const result = await catalog(session, { track_id: argument }, job.controller.signal);
          const track = result.tracks.find(item => item.track_id === argument);
          if (!track) throw error('This track is unavailable.', 'track_unavailable');
          return track;
        }
        case 'getAudio': {
          const result = await loadAudio(argument, job.controller.signal);
          if (!active(session)) throw error('Canvas audio access ended.', 'audio_session_closed');
          const blob = result instanceof Blob ? result : result?.blob;
          if (!(blob instanceof Blob) || blob.size < 1 || blob.size > maxBlobBytes) throw error('The audio source is unavailable or too large.', 'invalid_audio_source');
          let track = result?.track ? normalizeTrack(result.track) : session.tracks.get(argument);
          if (!track) track = (await catalog(session, { track_id: argument }, job.controller.signal)).tracks.find(item => item.track_id === argument);
          if (!track || track.track_id !== argument || !track.source_available) throw error('This track source is unavailable.', 'track_unavailable');
          if(track.source_kind==='vp3')throw error('This recording supports parent-owned playback, not raw audio export.','audio_source_unavailable');
          return { track, blob };
        }
        case 'play': await play(argument); break;
        case 'pause': await pause(); break;
        case 'seek': await seek(argument); break;
        case 'setVolume': await setVolume(argument); break;
        case 'getState': return snapshot();
      }
      if (!active(session)) throw error('Canvas audio access ended.', 'audio_session_closed');
      refresh();
      return snapshot();
    }
    function pump(session) {
      while (active(session) && session.mediaActive < 4 && session.queue.length) execute(session, session.queue.shift(), true);
    }
    function execute(session, job, media) {
      if (media) session.mediaActive++;
      else session.controlsActive++;
      Promise.resolve().then(() => operation(session, job)).then(
        value => response(session, job.id, value),
        failure => response(session, job.id, null, failure || error('The audio request did not complete.'), job.method)
      ).finally(() => {
        session.jobs.delete(job.id);
        if (media) session.mediaActive--;
        else session.controlsActive--;
        pump(session);
      });
    }
    function onMessage(event) {
      const message = event.data;
      if (destroyed || event.origin !== 'null' || event.source !== frame.contentWindow || !record(message) || message.channel !== channel || message.version !== version) return;
      if (message.type === 'connect') {
        if (!/^[a-f0-9]{32}$/.test(message.documentId || '')) return;
        if (!authorized()) { post({ type: 'disconnect', documentId: message.documentId }); return; }
        if (message.nonce !== nonce) { bootstrap(); return; }
        if (!current || current.documentId !== message.documentId) {
          abortSession(current, true);
          current = { id: token(), documentId: message.documentId, closed: false, lastRequest: 0,
            jobs: new Map(), queue: [], mediaActive: 0, controlsActive: 0, tracks: new Map(), players: new Map(), creating: 0,
            readyReported: false, proximityActive: false };
        }
        try { post({ type: 'hello', documentId: current.documentId, session: current.id, state: snapshot() }); }
        catch (_) { abortSession(current, true); }
        return;
      }
      const session = current;
      if (!session || !active(session) || message.nonce !== nonce || message.session !== session.id || message.documentId !== session.documentId) return;
      if (message.type === 'diagnostic') { reportDiagnostic(session, message.diagnostic); return; }
      if (message.type === 'ready') {
        if (!session.readyReported) { session.readyReported = true; reportDiagnostic(session, { event: 'session_ready' }); }
        refresh(); return;
      }
      if (message.type === 'unload') { abortSession(session, false); return; }
      if (message.type !== 'request' || typeof message.id !== 'string' || !/^r-[1-9][0-9]{0,15}$/.test(message.id)) return;
      const sequence = Number(message.id.slice(2));
      if (!Number.isSafeInteger(sequence) || sequence <= session.lastRequest) return;
      session.lastRequest = sequence;
      let args;
      try { args = validateArgs(message.method, message.args); }
      catch (failure) { response(session, message.id, null, failure, message.method); return; }
      if (message.method === 'play' || message.method === 'playerPlay') reportDiagnostic(session, { event: 'play_requested', method: message.method });
      const media = ['catalog', 'getTrack', 'getAudio', 'createPlayer', 'getData'].includes(message.method);
      if ((media && session.queue.length >= 32) || (!media && session.controlsActive >= 16)) {
        response(session, message.id, null, error('Too many audio requests are pending.', 'audio_busy'), message.method);
        return;
      }
      const job = { id: message.id, method: message.method, args, controller: new AbortController() };
      if (message.method === 'checkProximity') {
        // Authored message fields cannot assert browser activation.
        job.activated = event.isTrusted === true && window.navigator?.userActivation?.isActive === true &&
          window.document?.activeElement === frame;
      }
      session.jobs.set(job.id, job);
      if (media) { session.queue.push(job); pump(session); }
      else execute(session, job, false);
    }
    function destroy() {
      if (destroyed) return;
      abortSession(current, true);
      post({ type: 'disconnect' });
      destroyed = true;
      window.removeEventListener('message', onMessage);
      frame.removeEventListener('load', bootstrap);
      for (const event of events) audio.removeEventListener(event, refresh);
    }

    window.addEventListener('message', onMessage);
    frame.addEventListener('load', bootstrap);
    for (const event of events) audio.addEventListener(event, refresh);
    bootstrap();
    return Object.freeze({ destroy, refresh });
  }

  window.SFCanvasAudioSDK = Object.freeze({ source, hash, createHost });
})();
