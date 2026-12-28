(() => {
  'use strict';
  const main = document.querySelector('main');
  const page = '/vp3-connections.php';
  const consent = document.querySelector('#consent');
  const issue = document.querySelector('#issue');
  const revoke = document.querySelector('#revoke');
  const code = document.querySelector('#code');
  const copy = document.querySelector('#copy');
  const timer = document.querySelector('#timer');
  const deadline = Date.now() + Number(main.dataset.remaining) * 1000;
  let checking = false, leaving = false;
  // A reload should display the current state instead of submitting a form again.
  history.replaceState(null, '', page);
  function reset() {
    leaving = true;
    if (code) code.textContent = '';
    location.replace(page);
  }
  if (consent) {
    consent.checked = false;
    issue.disabled = true;
    consent.addEventListener('change', () => { issue.disabled = !consent.checked; });
  }
  revoke?.form.addEventListener('submit', event => {
    if (!confirm('Stop VP3 from reading your listening history and cancel any pending code?')) event.preventDefault();
  });
  if (code) {
    copy.hidden = false;
    copy.addEventListener('click', async () => {
      if (Date.now() >= deadline) return reset();
      try {
        await navigator.clipboard.writeText(code.textContent);
        copy.textContent = 'Copied';
      } catch {
        const range = document.createRange();
        range.selectNodeContents(code);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        copy.textContent = 'Use your device’s Copy command';
      }
    });
  }
  async function refresh() {
    if (document.hidden || checking || leaving) return;
    if (timer && Date.now() >= deadline) return reset();
    checking = true;
    try {
      const result = await fetch(page + '?check=1', {cache:'no-store', redirect:'error'});
      if (result.status === 401 && !document.querySelector('#guest')) return reset();
      if (result.ok && (await result.json()).revision !== main.dataset.revision) reset();
    } catch { /* Leave the manual refresh link available when offline. */ }
    finally { checking = false; }
  }
  if (timer) {
    const tick = () => {
      if (leaving) return;
      const seconds = Math.ceil((deadline - Date.now()) / 1000);
      if (seconds <= 0) return reset();
      timer.textContent = 'Expires in ' + Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
    };
    tick();
    setInterval(tick, 1000);
    setInterval(refresh, 5000);
  }
  document.addEventListener('visibilitychange', refresh);
  window.addEventListener('pagehide', () => {
    leaving = true;
    if (code) code.textContent = '';
  });
  window.addEventListener('pageshow', event => { if (event.persisted) reset(); });
})();
