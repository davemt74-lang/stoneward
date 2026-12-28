(() => {
  'use strict';
  // The index is generated from the fixed asset list in the authenticated shell.
  // Each group preserves dependency order without blocking other groups' scripts.
  const features = JSON.parse(document.getElementById('adminFeatureIndex').textContent);
  const loaded = new Map();
  const build = document.currentScript.dataset.build;
  function loadAsset(asset) {
    if (loaded.has(asset.url)) return loaded.get(asset.url);
    const pending = new Promise((resolve, reject) => {
      const node = document.createElement(asset.css ? 'link' : 'script');
      const name = asset.url.split('?')[0].split('/').pop();
      node.dataset.build = build;
      if (asset.integrity) node.integrity = asset.integrity;
      if (asset.css) {
        node.rel = 'stylesheet';
        node.href = asset.url;
      } else {
        node.src = asset.url;
        node.async = true;
      }
      const fail = () => {
        clearTimeout(timer);
        node.onload = node.onerror = null;
        node.remove();
        loaded.delete(asset.url);
        reject(new Error('Could not load '+name+'. Check the connection or reload Admin after an update.'));
      };
      const timer = setTimeout(fail, 15000);
      node.onerror = fail;
      node.onload = () => {
        clearTimeout(timer);
        node.onload = node.onerror = null;
        resolve();
      };
      // Keep global responsive rules after feature-specific CSS.
      const anchor = document.querySelector('style[data-source="assets/unified-ui.css"]');
      if (asset.css && anchor) anchor.before(node);
      else document.head.appendChild(node);
    });
    loaded.set(asset.url, pending);
    return pending;
  }

  async function group(key) {
    const files = features[key];
    if (!Array.isArray(files)) throw new Error('This feature is missing from the Admin installation.');
    const styles = files.filter(f => f.css).map(loadAsset);
    const scripts = async () => {
      for (const asset of files) if (!asset.css) await loadAsset(asset);
    };
    await Promise.all([...styles, scripts()]);
  }
  window.SFAdminModules = Object.freeze({load: (...keys) => Promise.all(keys.map(group))});
})();
