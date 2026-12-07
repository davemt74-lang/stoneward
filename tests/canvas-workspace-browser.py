"""Exercise project controls with real authenticated PHP routes and disposable SQLite content."""
import importlib.util
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile
import time
from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1]
sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location('gallery_fixture', ROOT / 'tests/canvas-gallery-integration-browser.py')
gallery = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gallery)
fixture = gallery.fixture
source = (ROOT / 'assets/js/app.js').read_text()
adapter = source[source.index('  function openCanvasWorkspace('):source.index('  function canvasProjects(){')]
shell = """<meta name="viewport" content="width=device-width"><button id="menuMyCanvasProjects">My Canvas Projects</button>
<script src="assets/js/canvas-workspace.js?v=fixture"></script><script src="assets/js/public-agent-canvas.js"></script>
<script src="assets/js/canvas-gallery.js"></script><script src="assets/js/vendor/acorn.js"></script><script src="assets/js/canvas-preview-guard.js"></script>
<script src="assets/js/canvas-audio-sdk.js"></script><link rel="stylesheet" href="assets/css/canvas-projects.css">
<script>
const closeMenu=()=>{}, canvasOwner=()=>1, galleryQuery=v=>new URLSearchParams(v);
const api=async(path,opts,signal)=>{const res=await fetch('api/'+path,{...opts,signal});const v=await res.json();if(!res.ok)throw Error(v.message||v.error);return v};
const secureJsonPost=async(path,data,_,signal)=>api(path,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':(await api('auth.php')).csrf},body:JSON.stringify(data)},signal);
const deleteSavedCanvas=(id,signal)=>secureJsonPost('agent-scene.php',{action:'delete',id},false,signal);
</script>"""

with tempfile.TemporaryDirectory(prefix='canvas-workspace-') as temp:
    site = Path(temp)
    saved, *_ = gallery.seed_gallery(site)
    (site / 'workspace.html').write_text(shell + '<script>' + adapter + '</script>')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    base = f'http://127.0.0.1:{port}'
    with (site / 'server.log').open('w+') as log:
        server = subprocess.Popen([fixture.PHP, '-d', f'session.save_path={site}/sessions', '-S',
                                   f'127.0.0.1:{port}', '-t', str(site)], stdout=log, stderr=log)
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1', port), timeout=.1):
                        break
                except OSError:
                    time.sleep(.03)
            with sync_playwright() as pw:
                engine = os.environ.get('SF_WORKSPACE_ENGINE', 'chromium')
                options = {}
                if engine == 'chromium' and os.environ.get('CHROMIUM_BIN'):
                    options['executable_path'] = os.environ['CHROMIUM_BIN']
                browser = getattr(pw, engine).launch(**options)
                for width in (375, 1440):
                    page = browser.new_page(viewport={'width': width, 'height': 900}, has_touch=width==375)
                    errors = []
                    page.on('pageerror', lambda error: errors.append(str(error)))
                    fixture.login(page, base, 'owner@example.invalid')
                    page.goto(base + '/workspace.html')
                    page.get_by_role('button', name='My Canvas Projects').click()
                    dialog = page.get_by_role('dialog')
                    dialog.get_by_placeholder('Search projects').fill('Private native source')
                    dialog.get_by_role('button', name='Search', exact=True).click()
                    dialog.get_by_role('button', name='Version details').last.click()
                    expect(dialog.get_by_text('Private original prompt must remain private.', exact=True)).to_be_visible()
                    dialog.get_by_role('button', name='Preview as guest').click()
                    expect(dialog.locator('iframe')).to_have_count(1)
                    assert dialog.locator('iframe').get_attribute('sandbox') == 'allow-scripts'
                    assert page.evaluate('document.querySelector("dialog").scrollWidth <= document.querySelector("dialog").clientWidth + 1')
                    dialog.get_by_role('button', name='Restore as a new version').click()
                    expect(dialog.get_by_role('status')).to_contain_text('Restored')
                    dialog.get_by_role('button', name='Compare', exact=True).first.click()
                    expect(dialog.get_by_text('No recorded differences', exact=False)).to_be_visible()
                    page.evaluate("Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async value=>{window.report=value}}})")
                    dialog.get_by_role('button', name='Copy project report').click()
                    report = page.evaluate('JSON.parse(window.report)')
                    assert report['image_count'] == 1 and 'Private original' not in str(report)
                    assert not errors, errors
                    page.close()
                    print(f'PASS {engine}/{width}: search, private version, isolated publication preview, restore, compare and redacted report')
                browser.close()
        finally:
            server.terminate()
            server.wait()
