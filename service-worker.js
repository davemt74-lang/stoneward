/* Public assets have exact, content-stamped URLs. Only network failures
   can use the offline copy, and the full query string must match. */
const BUILD='1.3.394';
const CACHE='stonefellow-static-v1.3.394-hosted2';
// Install only the offline document and the script that restores this tab's draft.
// Other public assets enter the cache as their pages actually use them.
const SHELL=['offline.html','assets/js/canvas-edit-drafts.js'];
const scope=()=>self.registration.scope;
const abs=p=>new URL(p,scope()).href;
const shellUrl=p=>abs(p)+(p.endsWith('.js')?'?v='+BUILD:'');

async function usableAsset(url,response){
  if(!response || response.status!==200 || response.type!=='basic' || response.redirected ||
      /no-store/i.test(response.headers.get('Cache-Control')||''))return false;
  const mime=(response.headers.get('Content-Type')||'').split(';')[0].trim().toLowerCase();
  if(url.href===abs('offline.html')){
    return mime==='text/html' && (await response.clone().text()).includes('id="offlineEditDraft"');
  }
  if(url.pathname.endsWith('.js'))return /^(application|text)\/(x-)?(javascript|ecmascript)$/.test(mime);
  if(url.pathname.endsWith('.css'))return mime==='text/css';
  return mime.startsWith('image/');
}

self.addEventListener('install',event=>{event.waitUntil((async()=>{
  for(const path of SHELL){
    try{
      const req=new Request(shellUrl(path),{cache:'reload'});
      const response=await fetch(req);
      if(await usableAsset(new URL(req.url),response)){
        const cache=await caches.open(CACHE);
        await cache.put(req,response);
      }
    }catch(_){/* Offline support is optional. Do not retry failed requests on install. */}
  }
  await self.skipWaiting();
})())});
self.addEventListener('activate',event=>{event.waitUntil((async()=>{
  for(const k of await caches.keys())if(k!==CACHE&&k.startsWith('stonefellow-static-'))await caches.delete(k);
  await self.clients.claim();
})())});
self.addEventListener('message',event=>{if(event.data?.type==='SKIP_WAITING')self.skipWaiting()});

function jukeboxNotificationUrl(value) {
  if (typeof value !== 'string' || value.length > 300) return null;
  try {
    const url = new URL(value, scope());
    const page = new URL('jukebox.php', scope());
    const entries = [...url.searchParams];
    if (url.origin !== page.origin || url.pathname !== page.pathname || url.username || url.password || url.hash ||
        entries.length !== 1 || entries[0][0] !== 'id' || !/^[a-f0-9]{32}$/.test(entries[0][1])) return null;
    page.searchParams.set('id', entries[0][1]);
    return page;
  } catch {
    return null;
  }
}

function canvasNotificationUrl(value) {
  if (typeof value !== 'string' || value.length > 300) return null;
  try {
    const url = new URL(value, scope());
    const page = new URL('index.php', scope());
    const id = url.searchParams.get('id');
    if (url.origin !== page.origin || url.pathname !== page.pathname || url.username || url.password || url.hash ||
        [...url.searchParams].length !== 3 || url.searchParams.get('view') !== 'canvas-gallery' ||
        url.searchParams.get('open') !== '1' || !/^[a-f0-9]{32}$/.test(id ?? '')) return null;
    page.searchParams.set('view', 'canvas-gallery');
    page.searchParams.set('id', id);
    page.searchParams.set('open', '1');
    return page;
  } catch {
    return null;
  }
}

function notificationUrl(value, type) {
  if (type === 'canvas-app') return canvasNotificationUrl(value);
  return type === undefined ? jukeboxNotificationUrl(value) : null;
}

self.addEventListener('push', event => {
  let payload;
  try { payload = event.data?.json(); } catch { return; }
  const url = notificationUrl(payload?.url, payload?.type);
  if (!url || typeof payload.title !== 'string' || !payload.title.trim() || typeof payload.body !== 'string') return;
  const canvas = payload.type === 'canvas-app';
  const targetTag = (canvas ? 'canvas-app:' : 'jukebox:') + url.searchParams.get('id');
  const eventTag = !canvas && typeof payload.tag === 'string' && payload.tag.startsWith(targetTag + ':')
    && /^[a-z0-9:]{1,50}$/.test(payload.tag.slice(targetTag.length + 1)) ? payload.tag : targetTag;
  const data = {url: url.href};
  if (canvas) data.type = payload.type;
  event.waitUntil(self.registration.showNotification(payload.title.slice(0, 100), {
    body: payload.body.slice(0, 240),
    icon: abs('assets/icons/stonefellow-pwa-192.png'),
    tag: 'stonefellow-' + eventTag,
    data
  }));
});

self.addEventListener('notificationclick', event => {
  const type = event.notification.data?.type;
  const url = notificationUrl(event.notification.data?.url, type);
  if (!url) return;
  event.notification.close();
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({type: 'window', includeUncontrolled: true});
    for (const client of windows) {
      if (notificationUrl(client.url, type)?.href === url.href) {
        try { await client.focus(); return; } catch { /* The tab may have closed. */ }
      }
    }
    await self.clients.openWindow(url.href);
  })());
});

function isStatic(url){
  if(url.origin!==self.location.origin)return false;
  const root=new URL(scope()).pathname;
  if(!url.pathname.startsWith(root))return false;
  const path='/'+url.pathname.slice(root.length);
  return ['/assets/js/vendor/acorn.js','/assets/js/canvas-preview-guard.js','/assets/js/canvas-scene-tester.js','/assets/js/canvas-build-workflow.js','/assets/js/canvas-gallery.js','/assets/js/canvas-app-notifications.js','/assets/css/canvas-gallery.css','/assets/js/canvas-resource-picker.js','/assets/js/canvas-data-picker.js','/assets/css/canvas-resource-picker.css','/assets/js/canvas-edit-drafts.js','/assets/js/canvas-workspace.js','/assets/js/canvas-projects-ui.js','/assets/css/canvas-projects.css','/assets/vendor/canvas/color-thief.js','/assets/js/media-artwork-palette.js','/assets/js/canvas-library-runtime.js','/assets/js/canvas-agent-theme.js','/assets/js/canvas-music-picker.js','/assets/css/canvas-music-picker.css','/assets/js/canvas-audio-sdk.js','/assets/js/canvas-location.js','/assets/js/canvas-image-analysis.js','/assets/css/canvas-image-analysis.css','/assets/js/canvas-image-review.js','/assets/css/canvas-image-review.css','/assets/css/site.css','/assets/css/agent-song-capture.css','/assets/css/public-agent-canvas.css','/assets/css/fan-vocal-studio.css','/assets/css/song-moments.css','/assets/css/turntable-builder.css','/assets/css/artist-world.css',
    '/assets/js/app.js','/assets/js/public-agent-canvas.js','/assets/js/fan-vocal-studio.js','/assets/js/song-moments.js','/assets/js/player-playback-lifecycle.js','/assets/js/conversation-barge-in.js','/assets/js/speech-segments.js','/assets/js/agent-audio-player-skill.js','/assets/js/agent-song-capture-skill.js','/assets/js/agent-song-catalog-listening.js','/assets/js/build-integrity.js','/assets/js/turntable-parts.js',
    '/assets/js/artist-home-renderer.js','/assets/js/library.js','/assets/js/owned-music.js',
    '/assets/js/agent-brain.js','/assets/js/agent-chat-canvas.js','/assets/js/agent-song-experience-ui.js',
    '/assets/images/agent-atmosphere-ember.webp','/assets/images/agent-atmosphere-lunar.webp'].includes(path)
    ||path.startsWith('/assets/icons/');
}
self.addEventListener('fetch',event=>{
  const req=event.request;if(req.method!=='GET')return;const url=new URL(req.url);
  // Private reader navigation and delivery requests must not become an
  // offline storefront or enter its cache, even when opened as a download.
  if(/\/vp3-(?:claim|player)\.php(?:\/|$)/i.test(url.pathname))return;
  // Never handle audio, byte ranges or provider tickets through the offline shell.
  if(req.destination==='audio'||req.headers?.has?.('Range'))return;
  if(req.mode==='navigate'){
    event.respondWith(fetch(req).catch(async()=>{
      try{
        const url=new URL(abs('offline.html'));
        const cache=await caches.open(CACHE);
        const offline=await cache.match(url.href);
        if(await usableAsset(url,offline))return offline;
      }catch(_){/* Storage is unavailable. */}
      return new Response('Stonefellow is offline. Reconnect and reload this page.',{status:503,headers:{'Content-Type':'text/plain'}});
    }));
    return;
  }
  if(!isStatic(url)||req.cache==='no-store')return;
  event.respondWith((async()=>{
    // Never replace an HTTP denial with a cached response. Only a network
    // failure can use an exact, validated version of a public static file.
    let response;
    try{
      // Leave cache directives, conditional requests and explicit refreshes to
      // the browser on content-stamped URLs. Older clients still revalidate.
      const stamped=/^[a-f0-9]{16}$/.test(url.searchParams.get('h')||'');
      response=await fetch(stamped?req:new Request(req,{cache:'reload'}));
    }catch(_){
      try{
        const c=await caches.open(CACHE);
        const cached=await c.match(req);
        if(await usableAsset(url,cached))return cached;
      }catch(_){/* Storage is unavailable. */}
      return new Response('Static asset unavailable offline.',{status:504,headers:{'Content-Type':'text/plain'}});
    }
    try{
      if(await usableAsset(url,response)){
        const c=await caches.open(CACHE);
        await c.put(req,response.clone());
      }
    }catch(_){/* A cache error must never discard a successful network response. */}
    return response;
  })());
});
