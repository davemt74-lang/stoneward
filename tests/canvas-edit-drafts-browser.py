"""A real mobile-to-desktop Canvas draft handoff between isolated authenticated sessions."""
import importlib.util
import json
import os
from pathlib import Path
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time

from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[1]
sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location('audio_fixture', ROOT / 'tests/canvas-audio-integration-browser.py')
fixture = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fixture)
SCENE = "['canvas_kind'=>'custom','track_id'=>'','title'=>'Draft handoff','html'=>'<p>Handoff</p>','css'=>'p{color:white}']"
SETUP = "require_once SF_ROOT.'/api/canvas-edit-drafts.php';require_once SF_ROOT.'/api/canvas-project-ideas.php';"
TEXT = '/edit Change  the heading to “Phoenix — tonight” 🎵'


def exercise(site, base, browser, desktop_browser, disconnect, reconnect, desktop_base):
    def cli(expression):
        return json.loads(fixture.cli(site, SETUP + 'echo json_encode(' + expression + ');'))

    def counts():
        return cli("[sf_token_balance(1),...array_map(fn($t)=>(int)sf_db()->query('SELECT COUNT(*) FROM '.$t)->fetchColumn(),"
                   "['ai_token_reservations','canvas_project_idea_requests','canvas_projects','agent_scene_history'])]")

    sessions = {}
    for width, engine, origin in ((375, browser, base), (1440, desktop_browser, desktop_base)):
        session = engine.new_context()
        fixture.login(session.new_page(), origin, 'owner@example.invalid')
        sessions[width] = session.storage_state()
        session.close()

    def device(width):
        mobile = width == 375
        engine = browser if mobile else desktop_browser
        origin = base if mobile else desktop_base
        context = engine.new_context(storage_state=sessions[width], viewport={'width': width, 'height': 900},
                                     has_touch=mobile, is_mobile=mobile)
        page = context.new_page()
        page.goto(origin + '/index.php', wait_until='domcontentloaded')
        return page

    def workspace(page):
        page.locator('#menuButton').click()
        page.locator('#menuMyCanvasProjects').click()
        return page.get_by_role('dialog', name='My Canvas Projects')

    def button(scope, name):
        return scope.get_by_role('button', name=name, exact=True)

    def open_card(page, action, title='Draft handoff'):
        dialog = workspace(page)
        card = dialog.get_by_role('article').filter(has=page.get_by_role('heading', name=title, exact=True))
        button(card, action).click()
        return dialog

    def resume(page):
        dialog = open_card(page, 'Resume draft')
        button(dialog, 'Continue editing').click()

    def save(page, text, conflict=False):
        page.locator('#chatInput').fill(text)
        control = button(page, 'Save edit draft')
        if page.viewport_size['width'] == 375:
            control.tap()
        else:
            control.click()
        if not conflict:
            expect(page.locator('#canvasEditDraftTools [role=status]')).to_have_text('Edit draft saved.')

    def post(page, data):
        csrf = page.request.get(base + '/api/auth.php').json()['csrf']
        return page.request.post(base + '/api/canvas-projects.php', data=data, headers={'X-CSRF-Token': csrf})

    orig = cli('sf_agent_scene_history_save(1,' + SCENE + ")['id']")
    fixture.cli(site, SETUP + "sf_ai_reservation_schema();sf_canvas_project_ideas_schema();"
                "sf_canvas_project_preferences_save(1,['ideas_enabled'=>false,'auto_approve'=>false]);")
    # Independent phone and desktop sessions use the ordinary editor and approval route.
    require_tools = "require_once SF_ROOT.'/api/canvas-feedback-edits.php';"
    seed = SCENE.replace("'Draft handoff'", "'Chorus review'").replace("'css'=>", "'music_inputs'=>['mode'=>'selected','track_ids'=>['song-1']],'css'=>")
    lineage = json.loads(fixture.cli(site, SETUP + require_tools + "$ids=[];for($v=1;$v<=4;$v++){$ids[]=sf_agent_scene_history_save(1,"+seed+",end($ids)?:null)['id'];}"
        "sf_canvas_workspace_mark(1,['action'=>'checkpoint','id'=>$ids[1],'name'=>'Before chorus edit','expected'=>null]);"
        "$key=sf_checkpoint_share(1,$ids[1],true)['key'];sf_checkpoint_add_note(['id'=>$ids[1],'key'=>$key,'text'=>'Move the artwork later','seconds'=>72,'track'=>'song-1','nonce'=>str_repeat('f',32)]);"
        "sf_canvas_edit_draft_change(1,$ids[3],'draft_save',['revision'=>0,'text'=>'/edit Keep the chorus heading']);echo json_encode($ids);"))
    v1, v2, v3, v4 = lineage
    before = counts()
    phone = device(375)
    dialog = open_card(phone, 'Checkpoint feedback', 'Chorus review')
    button(dialog, 'Version details').click()
    button(dialog, 'Create edit draft').click()
    expect(button(dialog,'Edit this checkpoint')).to_be_visible()
    button(dialog,'Apply to latest').click()
    preview = dialog.get_by_label('Edit draft preview')
    text = preview.input_value()
    assert 'Keep the chorus heading' in text and 'Move the artwork later' in text
    assert 'Before chorus edit (#'+str(v2)+')' in text and '1:12' in text
    preview.fill(text+' with the original colors')
    button(dialog,'Save edit draft').click()
    expect(dialog.locator('pre')).to_have_text(text+' with the original colors')
    button(dialog,'Projects').click()
    card = dialog.get_by_role('article').filter(has=phone.get_by_role('heading',name='Chorus review',exact=True))
    expect(card.get_by_text('1 open feedback comment',exact=True)).to_be_visible()

    desktop = device(1440)
    desk = open_card(desktop,'Resume draft','Chorus review')
    button(desk,'Continue editing').click()
    expect(desktop.locator('#chatInput')).to_have_value(text+' with the original colors')
    assert counts()==before
    button(desktop,'Send message').click()
    approval=desktop.locator('[data-project-id]').filter(has=button(desktop,'Approve project'))
    expect(button(approval,'Approve project')).to_be_visible()
    pid=int(approval.get_attribute('data-project-id'))
    # Generate the revision via the normal approved build service with a deterministic model response.
    fixture.cli(site, SETUP + "function sf_openai_call(array $p,string $s,array $h,string $m,int $o,int $t):array {return ['text'=>json_encode(['title'=>'Revised chorus','html'=>'<p>Revised artwork</p>','css'=>'p{color:white}']),'provider'=>'openai','model'=>'fixture','input_tokens'=>10,'output_tokens'=>20];}"
        "sf_ai_save_provider('openai',['enabled'=>true,'api_key'=>'fixture-only','model'=>'fixture']);sf_token_adjust(1,100000,'admin_grant','feedback-test');"
        f"$proposal=sf_canvas_project_approve(1,{pid});"
        "$result=sf_agent_scene_create(['id'=>1,'role'=>'user'],$proposal['project']+['project_managed'=>true,'proposal_id'=>$proposal['id'],'request_id'=>$proposal['request_id']]);"
        "if(empty($result['scene']['id']))throw new RuntimeException(json_encode($result));")
    v5 = cli(f"sf_canvas_project_get(1,{pid})['scene_id']")
    assert cli(f"sf_agent_scene_history_get(1,{v5})['previous_id']")==v4
    if desktop.locator('#agentChatClose').is_visible():
        desktop.locator('#agentChatClose').click()
    desk=open_card(desktop,'Checkpoint feedback','Chorus review')
    button(desk,'Version details').click()
    button(desk,'Review result').click()
    result=desk.get_by_role('article').filter(has_text=f'(#{v5})')
    button(result,'Review this version').click()
    expect(desk.get_by_text('Move the artwork later',exact=True)).to_be_visible()
    button(desk,'Mark resolved in this version').click()
    expect(desk.get_by_text(f'Resolved in version #{v5}')).to_be_visible()
    button(desk,'Projects').click()
    expect(desk.get_by_text('0 open feedback comments',exact=True).first).to_be_visible()
    expect(card.get_by_text('0 open feedback comments',exact=True)).to_be_visible(timeout=22000)
    stored=cli(f"sf_canvas_workspace_version(1,{v2})['notes'][0]")
    assert stored['track']=='song-1' and stored['seconds']==72 and stored['resolved_in']==v5
    phone.context.close()
    desktop.context.close()
    print('PASS feedback v2 at 1:12 → combined private v4 draft → approved v5 build and cross-device resolution',flush=True)

    before = counts()
    mobile = device(375)
    open_card(mobile, 'Continue editing')
    expect(mobile.locator('#chatInput')).to_have_value('/edit ')
    save(mobile, TEXT)
    mobile.context.close()

    desktop = device(1440)
    resume(desktop)
    expect(desktop.locator('#chatInput')).to_have_value(TEXT)
    assert counts() == before, 'Saving and resuming must not spend tokens, reserve credit, plan, or build.'
    sent = []
    desktop.on('request', lambda req: sent.append(req.post_data_json) if req.method == 'POST' and req.url.endswith('/canvas-projects.php') and req.post_data_json.get('action') == 'propose' else None)
    button(desktop, 'Send message').click()
    approval = desktop.locator('[data-project-id]').filter(has=button(desktop, 'Approve project'))
    expect(button(approval, 'Approve project')).to_be_visible()
    assert len(sent) == 1
    request = sent[0]
    assert request['draft_version'] == orig and request['project']['previous_id'] == orig
    assert request['project']['brief'] == TEXT[len('/edit '):]
    again = post(desktop, request)
    assert again.ok, again.text()
    result = again.json()['proposal']
    assert result['id'] == int(approval.get_attribute('data-project-id'))
    assert result['status'] == 'awaiting_approval' and result['project']['previous_id'] == orig
    after = counts()
    assert after == [before[0], before[1], before[2]+1, before[3]+1, before[4]], after
    assert cli(f"sf_canvas_edit_draft(1,{orig})['choices']") == []
    stale_save = post(desktop, dict(action='draft_save',id=orig,revision=1,text=TEXT,key=request['request_id']))
    assert stale_save.status == 409
    button(approval, 'Cancel').click()
    desktop.context.close()
    print('PASS phone save, closed session, exact desktop resume, zero cost, one approval and idempotent retry', flush=True)

    # Both browsers reopen the same persisted revision before either writes.
    phone = device(375)
    open_card(phone, 'Continue editing')
    save(phone, '/edit First outline')
    desktop = device(1440)
    resume(desktop)
    a, b = '/edit Phone wording', '/edit Desktop wording'
    save(phone, a)
    save(desktop, b, conflict=True)
    dialog = desktop.get_by_role('dialog', name='My Canvas Projects')
    expect(dialog.locator('pre')).to_have_text([a, b])
    stale = cli(f'sf_canvas_edit_draft(1,{orig})')
    phone.context.close()
    desktop.reload()
    dialog = open_card(desktop, 'Resume draft')
    expect(dialog.locator('pre')).to_have_text([a, b])
    button(dialog.get_by_role('article').filter(has_text=b), 'Keep this text').click()
    expect(dialog.locator('pre')).to_have_text([b])
    rejected = post(desktop, dict(action='draft_resolve', id=orig, revision=stale['revision'], key=stale['choices'][0]['key']))
    assert rejected.status == 409
    latest = cli('sf_agent_scene_history_save(1,' + SCENE + ',' + str(orig) + ")['id']")
    button(dialog, 'Back to projects').click()
    button(dialog, 'Resume draft').click()
    button(dialog, 'Continue on original').click()
    expect(desktop.locator('#chatInput')).to_have_value(b)
    rejected_text = '/edit Move the chorus earlier'
    desktop.locator('#chatInput').fill(rejected_text)
    button(desktop, 'Send message').click()
    expect(desktop.get_by_text('Start a new canvas for that song to use its lyrics. A revision keeps the original song.', exact=True)).to_be_attached()
    expect(desktop.locator('#chatInput')).to_have_value(rejected_text)
    assert cli(f"sf_canvas_edit_draft(1,{orig})['choices'][0]['text']") == rejected_text
    save(desktop, b)
    dialog = open_card(desktop, 'Resume draft')
    button(dialog, 'Copy draft to latest').click()
    expect(dialog).to_have_count(0)
    expect(desktop.locator('#chatInput')).to_be_editable()
    expect(desktop.locator('#chatInput')).to_have_value(b)
    save(desktop, '/edit New version text')
    assert cli(f"sf_canvas_edit_draft(1,{orig})['choices'][0]['text']") == b
    assert cli(f"sf_canvas_edit_draft(1,{latest})['choices'][0]['text']") == '/edit New version text'
    dialog = open_card(desktop, 'Resume draft')
    rows = dialog.get_by_role('article')
    expect(rows).to_have_count(2)
    button(rows.last, 'Resume draft').click()
    button(dialog, 'Copy draft to latest').click()
    expect(dialog.locator('pre')).to_have_text(['/edit New version text', b])
    for suffix in ('?tab=projects', '?version='+str(orig), '?report=proposal&target='+str(result['id'])):
        response = desktop.request.get(base+'/api/canvas-projects.php'+suffix)
        assert response.ok, response.text()
        assert b not in response.text()
    other = browser.new_page()
    assert not other.request.get(base+'/api/canvas-projects.php?edit_draft='+str(orig)).ok
    fixture.login(other, base, 'other@example.invalid')
    assert not other.request.get(base+'/api/canvas-projects.php?edit_draft='+str(orig)).ok
    assert not post(other, dict(action='draft_save', id=orig, text='/edit foreign', revision=0)).ok
    assert not desktop.request.post(base+'/api/canvas-projects.php', data=dict(action='draft_discard',id=orig)).ok
    other.context.close()
    desktop.context.close()
    print('PASS concurrent texts survive reload, stale resolution rejected, version copy preserves both branches, owner and report boundaries', flush=True)

    title = 'Phone recovery'
    recovery_id = cli('sf_agent_scene_history_save(1,' + SCENE.replace('Draft handoff', title) + ")['id']")
    before = counts()
    phone = device(375)
    field = phone.locator('#chatInput')
    state = phone.locator('#canvasEditDraftTools [role=status]')
    open_card(phone, 'Continue editing', title)
    expect(field).to_have_value('/edit ')
    first = '/edit Keep  the café sign 🎵'
    field.fill(first)
    expect(state).to_have_text('Edit draft saved.')
    first += ' exactly here'
    field.fill(first)
    phone.reload(wait_until='domcontentloaded')
    expect(field).to_have_value(first)
    expect(state).to_have_text('Edit draft saved.')
    desktop = device(1440)
    dialog = open_card(desktop, 'Resume draft', title)
    button(dialog, 'Continue editing').click()
    expect(desktop.locator('#chatInput')).to_have_value(first)

    # Install the production worker on the loopback fixture before going offline.
    shutil.copy2(ROOT / 'service-worker.js',site / 'service-worker.js')
    phone.evaluate("""async () => {
        await navigator.serviceWorker.register('service-worker.js');
        await navigator.serviceWorker.ready;
        if (!navigator.serviceWorker.controller) await new Promise(resolve =>
            navigator.serviceWorker.addEventListener('controllerchange', resolve, {once:true}));
    }""")
    disconnect()
    phone_text = '/edit Put the moon above the café'
    desktop_text = '/edit Put the moon below the title'
    field.fill(phone_text)
    expect(state).to_have_text('Saved on this device')
    assert cli(f"sf_canvas_edit_draft(1,{recovery_id})['choices'][0]['text']") == first
    desktop.locator('#chatInput').fill(desktop_text)
    expect(desktop.locator('#canvasEditDraftTools [role=status]')).to_have_text('Edit draft saved.')
    # Drop the origin itself so the production service worker sees a real connection
    # failure, including in WebKit where protocol offline mode can block navigation.
    phone.reload(wait_until='domcontentloaded')
    offline = phone.locator('#pendingEdit')
    expect(offline).to_have_value(phone_text)
    phone_text += ' 🌙'
    offline.fill(phone_text)
    reconnect()
    phone.wait_for_selector('#chatInput', state='attached')
    def choices():
        return cli(f"sf_canvas_edit_draft(1,{recovery_id})['choices']")
    for _ in range(100):
        if len(choices()) == 2:
            break
        phone.wait_for_timeout(100)
    assert {c['text'] for c in choices()} == {phone_text, desktop_text}, choices()
    assert counts() == before
    dialog = open_card(desktop, 'Resume draft', title)
    expect(dialog.locator('pre')).to_have_text([desktop_text, phone_text])
    button(dialog.get_by_role('article').filter(has_text=desktop_text), 'Keep this text').click()
    button(dialog, 'Continue editing').click()
    expect(desktop.locator('#chatInput')).to_have_value(desktop_text)
    phone.reload(wait_until='domcontentloaded')
    expect(field).to_have_value(desktop_text)
    disconnect()
    field.fill('/edit Stale offline update after send')
    expect(state).to_have_text('Saved on this device')
    button(desktop, 'Send message').click()
    approval = desktop.locator('[data-project-id]').filter(has=button(desktop, 'Approve project'))
    expect(button(approval, 'Approve project')).to_be_visible()
    reconnect()
    expect(field).to_have_value('',timeout=20000)
    assert choices() == []
    assert counts() == [before[0], before[1], before[2]+1, before[3]+1, before[4]]
    button(approval,'Cancel').click()

    # A delayed device must also respect discard, even after a new draft exists.
    field.fill('/edit Fresh after submission')
    expect(state).to_have_text('Edit draft saved.')
    disconnect()
    field.fill('/edit Stale offline update after discard')
    if desktop.locator('#agentChatClose').is_visible():
        desktop.locator('#agentChatClose').click()
    dialog = open_card(desktop, 'Resume draft', title)
    desktop.once('dialog', lambda prompt: prompt.accept())
    button(dialog, 'Discard this text').click()
    expect(dialog.get_by_text('There is no saved edit draft for this version.')).to_be_visible()
    button(dialog,'Close').click()
    open_card(desktop,'Continue editing',title)
    expect(desktop.locator('#chatInput')).to_have_value('/edit ')
    desktop.locator('#chatInput').fill('/edit A new draft')
    expect(desktop.locator('#canvasEditDraftTools [role=status]')).to_have_text('Edit draft saved.')
    assert [c['text'] for c in choices()] == ['/edit A new draft'], choices()
    reconnect()
    expect(field).to_have_value('',timeout=20000)
    assert [c['text'] for c in choices()] == ['/edit A new draft'], choices()
    print('PASS automatic save, interrupted reload, real offline shell edits, reconciliation, zero-cost recovery and stale send/discard protection', flush=True)
    phone.context.close()
    desktop.context.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory(prefix='canvas-edit-drafts-') as temp:
        site = Path(temp)
        fixture.seed(site)
        with sqlite3.connect(site / 'fixture.sqlite') as db:
            db.execute('PRAGMA journal_mode=WAL')
        for directory in ('vendor','icons','images'):
            (site / 'assets' / directory).symlink_to(ROOT / 'assets' / directory, target_is_directory=True)
        for entry in ('stonefellow-v120.php', 'index.php', 'version.php', 'offline.html'):
            shutil.copy2(ROOT / entry, site / entry)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        base = f'http://127.0.0.1:{port}'
        with (site/'server.log').open('w+') as log:
            server = None

            def disconnect():
                global server
                if server is not None:
                    server.terminate()
                    server.wait()
                    server = None

            def reconnect():
                global server
                server = subprocess.Popen([fixture.PHP, '-d', f'session.save_path={site}/sessions', '-S',
                                           f'127.0.0.1:{port}', '-t', str(site)], stdout=log, stderr=log)
                for _ in range(100):
                    try:
                        with socket.create_connection(('127.0.0.1', port), timeout=.1):
                            return
                    except OSError:
                        time.sleep(.03)
                raise RuntimeError('Fixture server did not start')

            with socket.socket() as sock:
                sock.bind(('127.0.0.1',0))
                desktop_port=sock.getsockname()[1]
            desktop_base=f'http://127.0.0.1:{desktop_port}'
            desktop_server=subprocess.Popen([fixture.PHP,'-d',f'session.save_path={site}/sessions','-S',
                                             f'127.0.0.1:{desktop_port}','-t',str(site)],stdout=log,stderr=log)
            try:
                reconnect()
                with sync_playwright() as pw:
                    engine = os.environ.get('SF_AUDIO_BROWSER', 'chromium')
                    path = os.environ.get('CHROMIUM_BIN') if engine == 'chromium' else None
                    browser = getattr(pw, engine).launch(executable_path=path)
                    desktop_browser = pw.chromium.launch(executable_path=os.environ.get('CHROMIUM_BIN'))
                    exercise(site, base, browser, desktop_browser, disconnect, reconnect, desktop_base)
                    desktop_browser.close()
                    browser.close()
            finally:
                disconnect()
                desktop_server.terminate()
                desktop_server.wait()
