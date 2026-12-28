"""Exercise project controls with real authenticated PHP routes and disposable SQLite content."""
import importlib.util
import json
import os
import shutil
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

def verify_brain_orders(browser, base, site):
    orders = site / 'storage/orders'
    orders.mkdir(exist_ok=True)
    for order_id, user_id in [('SF-OWNER', 1), ('SF-OTHER', 2), ('SF-CERT-TEST', 1), ('SF-PROBE', 2)]:
        (orders / (order_id + '.json')).write_text(json.dumps({
            'id': order_id, 'user_id': user_id, 'status': 'paid', 'certification_probe': order_id == 'SF-PROBE',
        }))
    for account in ('owner', 'other'):
        page = browser.new_page()
        endpoint = base + '/api/agent-brain.php'
        assert page.request.get(endpoint).status == 401
        fixture.login(page, base, account + '@example.invalid')
        response = page.request.get(endpoint)
        assert response.status == 200 and 'application/json' in response.headers.get('content-type', '')
        payload = response.json()
        assert payload['ok'] is True
        commerce = payload['brain']['commerce']
        assert commerce['scope'] == 'customer' and commerce['count'] == 1
        assert [order['id'] for order in commerce['orders']] == ['SF-' + account.upper()]
        page.close()
    print('PASS public Agent Brain requires sign-in and returns only visible orders for each account', flush=True)


with tempfile.TemporaryDirectory(prefix='canvas-workspace-') as temp:
    site = Path(temp)
    saved, *_ = gallery.seed_gallery(site)
    # PHP's development server serves static MP3s without HTTP byte ranges.
    # Use Stoneward's actual published media route for the timestamp seek.
    catalog_path = site / 'data/catalog.json'
    catalog = json.loads(catalog_path.read_text())
    asset = json.loads((site / 'managed.json').read_text())
    fixture.cli(site, f"sf_media_attach({int(asset['id'])},'track','song-1','primary_audio',['public_visible'=>true]);")
    next(t for t in catalog if t['id']=='song-1')['audio'] = 'api/media.php?id='+asset['uuid']
    catalog_path.write_text(json.dumps(catalog))
    for entry in ('stonefellow-v120.php', 'index.php', 'version.php', 'checkpoint-review.php'):
        shutil.copy2(ROOT / entry, site / entry)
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
                verify_brain_orders(browser, base, site)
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
                    expect(dialog.locator('article')).to_have_count(1)
                    dialog.get_by_role('button', name='Version history').click()
                    dialog.get_by_role('button', name='Version details').last.click()
                    label = 'Tested at ' + str(width)
                    dialog.get_by_label('Checkpoint name').fill(label)
                    dialog.get_by_role('button', name='Save checkpoint').click()
                    expect(dialog.get_by_role('status')).to_contain_text('Checkpoint saved')
                    dialog.get_by_role('button', name='Close', exact=True).click()
                    page.reload()
                    page.get_by_role('button', name='My Canvas Projects').click()
                    dialog.get_by_placeholder('Search projects').fill(label)
                    dialog.get_by_role('button', name='Search', exact=True).click()
                    expect(dialog.locator('article')).to_have_count(1)
                    dialog.get_by_role('button', name='Named checkpoints').click()
                    expect(dialog.get_by_text('Checkpoint · ' + label, exact=True)).to_be_visible()
                    dialog.get_by_role('button', name='Version details').click()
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
                    page.goto(base + '/index.php', wait_until='domcontentloaded')
                    page.locator('#menuButton').click()
                    page.locator('#menuMyCanvasProjects').click()
                    card = page.get_by_role('article').filter(has=page.get_by_role('heading', name='Private native source', exact=True))
                    with page.expect_response(lambda res: '/api/agent-scene.php?' in res.url and 'id=' in res.url) as opened:
                        card.get_by_role('button', name='Continue editing').click()
                    reopened = opened.value.json()['scene']['id']
                    assert reopened != saved['source_id']
                    expect(page.locator('#chatInput')).to_have_value('/edit ')
                    page.get_by_role('button', name='Continue without personal data').click()
                    scoped = json.loads(fixture.cli(site, "require_once SF_ROOT.'/api/canvas-projects-core.php';"
                        + "$p=sf_canvas_project_propose(['id'=>1],['project'=>['brief'=>'Use my earlier edit','previous_id'=>"
                        + str(saved['source_id']) + "]]);echo json_encode($p);"))
                    page.locator('#chatInput').fill('/projects')
                    page.locator('#chatInput').press('Enter')
                    expect(card.get_by_role('button', name='Review approval')).to_be_visible()
                    page.get_by_role('dialog', name='My Canvas Projects').get_by_role('button', name='Close', exact=True).click()
                    if width == 375:
                        page.locator('#chatFooterHide').click()
                    page.locator('#menuButton').click()
                    page.locator('#menuMyCanvasProjects').click()
                    card.get_by_role('button', name='Review approval').click()
                    approval = page.locator('[data-project-id="' + str(scoped['id']) + '"]')
                    expect(approval.get_by_role('button', name='Approve project')).to_be_focused()
                    expect(approval.get_by_role('button', name='Cancel')).to_be_visible()
                    actual = page.request.get(base + '/api/canvas-projects.php?id=' + str(scoped['id'])).json()['proposal']
                    assert actual['status'] == 'awaiting_approval' and actual['request_id'] is None
                    approval.get_by_role('button', name='Cancel').click()
                    expect(approval.get_by_role('status').first).to_contain_text('canceled')
                    decline = page.get_by_role('button', name='Continue without personal data')
                    page.add_locator_handler(decline, lambda: decline.click())
                    page.goto(base + '/index.php', wait_until='domcontentloaded')
                    page.locator('#menuButton').click()
                    page.locator('#menuMyCanvasProjects').click()
                    workspace = page.get_by_role('dialog', name='My Canvas Projects')
                    card.locator('summary').click()
                    name = 'Winter release ' + str(width)
                    card.get_by_label('Project name').fill(name)
                    card.get_by_role('button', name='Rename project').click()
                    renamed = workspace.get_by_role('article').filter(has=page.get_by_role('heading', name=name, exact=True))
                    renamed.locator('summary').click()
                    renamed.get_by_role('button', name='Pin project').click()
                    expect(renamed.get_by_text('Unpin project',exact=True)).to_be_attached()
                    expect(workspace.get_by_role('article').first.get_by_role('heading')).to_have_text(name)
                    renamed.locator('summary').click()
                    renamed.get_by_role('button', name='Archive project').click()
                    expect(renamed).to_have_count(0)
                    workspace.get_by_role('button', name='Archived', exact=True).click()
                    renamed.locator('summary').click()
                    renamed.get_by_role('button', name='Return to projects').click()
                    workspace.get_by_role('button', name='Projects', exact=True).click()
                    renamed.get_by_role('button', name='Test playback').click()
                    workspace.get_by_role('button', name='Test stream').click()
                    expect(workspace.get_by_text('Stream checked',exact=False)).to_be_visible()
                    workspace.get_by_role('button', name='Play as playlist').click()
                    expect(workspace.get_by_text('Playlist advanced',exact=False)).to_be_visible(timeout=20000)
                    workspace.get_by_role('button', name='Back to projects').click()
                    renamed.get_by_role('button', name='Named checkpoints').click()
                    workspace.get_by_role('button', name='Version details').click()
                    page.evaluate("Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async value=>{window.copied=value}}})")
                    workspace.get_by_role('button', name='Copy checkpoint review link').click()
                    page.wait_for_function("window.copied?.includes('checkpoint-review.php#')")
                    url = page.evaluate('window.copied')
                    guest = browser.new_page(viewport={'width':width,'height':900})
                    guest.goto(url)
                    expect(guest.get_by_label('Feedback',exact=True)).to_be_visible()
                    expect(guest.locator('iframe')).to_have_count(1)
                    assert guest.locator('iframe').get_attribute('sandbox') == 'allow-scripts'
                    public_payload = guest.request.post(base+'/api/checkpoint-review.php',data={'id':saved['source_id'],'key':url.split('.')[-1]}).json()
                    assert 'Private original' not in json.dumps(public_payload)
                    assert len(public_payload['scene']['image_assets']) == 1
                    guest.get_by_label('Playback time',exact=False).fill('0:02')
                    guest.get_by_label('Feedback',exact=True).fill('Move artwork after the chorus '+str(width))
                    guest.get_by_role('button',name='Send feedback').click()
                    expect(guest.get_by_role('status')).to_have_text('Feedback saved to this checkpoint.')
                    workspace.get_by_role('button',name='Close review link').click()
                    guest.reload()
                    expect(guest.get_by_role('status')).to_contain_text('unavailable')
                    guest.context.close()
                    expect(workspace.get_by_text('Move artwork after the chorus '+str(width))).to_be_visible()
                    workspace.get_by_role('button',name='Projects',exact=True).click()
                    renamed.get_by_role('button',name='Checkpoint feedback').click()
                    workspace.get_by_role('button',name='Version details').click()
                    page.evaluate("""() => {
                        const media=document.getElementById('persistentAudio');
                        window.reviewStarts=[];
                        media.addEventListener('playing',()=>window.reviewStarts.push(media.currentTime));
                    }""")
                    with page.expect_response(lambda r:r.url.endswith('/api/agent-scene.php?id='+str(saved['source_id']))) as version_response:
                        workspace.get_by_role('button',name='Open version at 0:02').first.click()
                    assert int(version_response.value.json()['scene']['id']) == int(saved['source_id'])
                    try:
                        page.wait_for_function("window.reviewStarts.some(seconds=>Math.abs(seconds-2)<0.5)",timeout=12000)
                    except Exception:
                        print(page.evaluate("""() => ({starts:reviewStarts,time:persistentAudio.currentTime,paused:persistentAudio.paused,track:playerTitle.textContent,status:playerPlaybackStatus.textContent})"""),flush=True)
                        raise
                    expect(workspace).to_have_count(0)
                    # Restore the display name for the next viewport.
                    page.reload()
                    page.locator('#menuButton').click()
                    page.locator('#menuMyCanvasProjects').click()
                    renamed.locator('summary').click()
                    renamed.get_by_label('Project name').fill('')
                    renamed.get_by_role('button',name='Rename project').click()
                    expect(card.get_by_role('heading')).to_have_text('Private native source')
                    card.locator('summary').click()
                    card.get_by_role('button',name='Unpin project').click()
                    expect(card.get_by_text('Pin project',exact=True)).to_be_attached()
                    assert not errors, errors
                    print(f'PASS {engine}/{width}: rename, pin, archive, return, scoped stream probe, full queue transition, guest review and revocation',flush=True)
                    page.close()
                    print(f'PASS {engine}/{width}: project grouping, named checkpoint after reload, isolated preview, restore, comparison, exact edit and approval in the production composer')
                browser.close()
        finally:
            server.terminate()
            server.wait()
