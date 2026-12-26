"""Private likeness controls and voucher inbox using local images, a real session and silent music."""
import base64
import json
import os
from pathlib import Path
import runpy
import subprocess
import tempfile

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed, Client, server, cli, check, launch = [fixture[k] for k in ('seed', 'Client', 'server', 'cli', 'check', 'launch')]


def capture(page, name):
    if os.getenv('SF_LISTENER_SHOTS'):
        page.screenshot(path=str(Path(os.environ['SF_LISTENER_SHOTS'])/(name+'.png')))
    assert page.evaluate("""()=>document.documentElement.scrollWidth<=innerWidth&&
        (!document.querySelector('#sheet').open||document.querySelector('#sheet').scrollWidth<=document.querySelector('#sheet').clientWidth)""")


def art(page, label, color, size=1200):
    return page.evaluate("""([label,color,size])=>{
        const canvas=document.createElement('canvas');
        canvas.width=canvas.height=size;
        const ctx=canvas.getContext('2d');
        ctx.fillStyle=color;ctx.fillRect(0,0,size,size);ctx.fillStyle='#fff';
        ctx.textAlign='center';ctx.font='bold '+size/3+'px sans-serif';ctx.fillText(label,size/2,size*.6);
        return canvas.toDataURL();
    }""", [label, color, size])


def partnership(page, base):
    admin = Client(base)
    admin.login('artist')
    partner = dict(brand='Valley Roasters', description='A small batch of locally roasted coffee.',
                   reward='Save 10%', product='Sunrise blend', mission='Offer a morning coffee.',
                   instructions='Show the code in store.', url='https://example.invalid/offer',
                   logoData=art(page, 'VR', '#381608'), photos=[art(page, '01', '#a44a1b'), art(page, '02', '#bb7c35')],
                   anySong=True, active=True)
    assert admin.json('admin/api/partnerships.php', dict(action='save', partner=partner))['partner']['active']


def issue(site):
    return json.loads(cli(site, """
        require_once SF_ROOT.'/api/partnerships.php';
        $p=sf_partner_match(2,'song-0');
        echo json_encode(sf_partner_issue(2,'song-0',$p['id'],$p['revision'],'testEpisode'));
    """))


def verify(browser, site, base, mobile):
    width = 'mobile' if mobile else 'desktop'
    size = {'width': 390, 'height': 844} if mobile else {'width': 1366, 'height': 900}
    page = browser.new_page(viewport=size, is_mobile=mobile, has_touch=mobile, service_workers='block')
    page.set_default_timeout(6000)
    page.route('**/*', lambda r: r.continue_() if r.request.url.startswith((base+'/', 'blob:'+base+'/')) else r.abort())
    # Only the paid video pipeline is replaced. Play a local silent picture and let
    # the real partnership service create a voucher when the stage reports playback.
    job = dict(id='testEpisode', title='Daily Delusions', personal=True, gift=True,
               line='Your coffee voucher is in the inbox.', audio='', video='gift.mp4',
               poster='assets/images/streaming-sunset.webp')
    errors, reads, grants = [], [], []

    def stage(route):
        body = route.request.post_data_json
        if body.get('action') == 'library':
            reads.append(body)
            return route.fulfill(json=dict(ok=True, items=[job]))
        if body.get('action') == 'played':
            return route.fulfill(json=dict(ok=True))
        if body.get('action') == 'gift':
            assert body == dict(id=job['id'], action='gift', owner=2)
            grants.append(issue(site))
            return route.fulfill(json=dict(ok=True, voucher=grants[-1]))
        route.continue_()

    page.route('**/api/streaming-stage.php', stage)
    page.on('pageerror', lambda e: errors.append(str(e)))
    csrf = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': csrf},
                             data={'action': 'login', 'email': 'listener@example.invalid',
                                   'password': 'fixture-only-password'}).ok
    page.goto(base+'/')
    library = page.locator('#library-tab')
    inbox = page.locator('#inbox-tab')
    badge = inbox.locator('.listener-count')
    expect(library).to_have_attribute('aria-selected', 'true')
    expect(page.locator('#voucher-inbox')).to_be_hidden()
    capture(page, width+'-streaming')
    open_stage = page.locator('#hero [data-action=stage]')
    tile = page.locator('#hero [data-clip-id]')
    open_stage.click()
    expect(tile).to_have_count(1)
    page.locator('#profile').click()
    page.locator('#sheet [data-action=likeness]').click()
    sheet = page.locator('#sheet[data-kind=likeness]')
    expect(sheet.locator('.likeness-upload')).to_have_count(3)
    consent = sheet.locator('input[type=checkbox]')
    toggle = sheet.locator('.photo-permission')
    expect(consent).to_be_disabled()
    expect(toggle).to_be_disabled()
    capture(page, width+'-empty')

    def choose(index, picture):
        with page.expect_file_chooser() as select:
            sheet.locator(f'[data-slot="{index}"]').click()
        select.value.set_files(dict(name='local.png', mimeType='image/png', buffer=base64.b64decode(picture.split(',')[1])))

    choose(1, art(page, '!', '#333333', 64))
    expect(sheet.locator('[role=alert]')).to_contain_text('larger')
    for index, color in enumerate(['#914069', '#ac684a', '#875e28'], start=1):
        choose(index, art(page, str(index), color))
        expect(sheet.locator('.likeness-upload img')).to_have_count(index)
        page.wait_for_function("""()=>[...document.querySelectorAll('.likeness-upload img')].every(img=>img.naturalWidth===1024)""")
        if index == 1:
            expect(toggle).to_be_disabled()
            consent.check()
            toggle.click()
            expect(toggle).to_have_text('Turn off likeness')
        if index == 3:
            capture(page, width+'-photos')
    toggle.click()
    expect(toggle).to_have_text('Enable likeness')
    expect(consent).not_to_be_checked()
    page.once('dialog', lambda dialog: dialog.accept())
    sheet.locator('[data-remove="2"]').click()
    expect(sheet.locator('.likeness-upload img')).to_have_count(2)
    page.wait_for_function("""()=>[...document.querySelectorAll('.likeness-upload img')].every(img=>img.naturalWidth===1024)""")
    capture(page, width+'-consent')
    sheet.locator('[data-action=close]').click()
    expect(tile).to_have_count(1)
    assert len(reads) >= 7 and not grants, (reads, grants)
    open_stage.click()
    check(True, width+' camera resizing, invalid file, one-photo opt-in, three slots, disabling and deletion')

    page.locator('#hero [data-action=toggle]').click()
    page.wait_for_function('!document.querySelector("#persistentAudio").paused')
    library.focus()
    page.keyboard.press('ArrowRight')
    expect(inbox).to_have_attribute('aria-selected', 'true')
    expect(page.locator('.inbox-empty')).to_be_visible()
    page.locator('.inbox-empty button').click()
    partnership(page, base)
    open_stage.click()
    tile.click()
    page.wait_for_function("document.querySelector('#hero video')?.currentTime>.15")
    assert not grants
    open_stage.click()
    page.wait_for_function('!document.querySelector("#persistentAudio").paused')
    assert not grants
    open_stage.click()
    tile.click()
    expect(badge).to_have_text('1')
    voucher, = grants
    page.locator('#notice .open-inbox').click()
    open_stage.click()
    page.wait_for_function('!document.querySelector("#persistentAudio").paused')
    send = """detail=>window.dispatchEvent(new CustomEvent('sf-voucher-delivered',{detail}))"""
    with page.expect_response(lambda r: 'streaming-vouchers.php' in r.url):
        page.evaluate(send, dict(owner=2, voucher=voucher))
    expect(page.locator('#voucher-inbox')).not_to_have_attribute('aria-busy', 'true')
    expect(page.locator('#notice')).to_be_hidden()
    expect(badge).to_have_text('1')
    expect(page.locator('#library-panel')).to_be_hidden()
    card = page.locator('.voucher-card')
    expect(card).to_contain_text('Sunrise blend')
    expect(card).to_contain_text('Valley Roasters')
    expect(card).to_contain_text('Save 10%')
    expect(card.locator('img')).to_have_count(2)
    page.wait_for_function("""()=>[...document.querySelectorAll('.voucher-card img')].every(img=>img.naturalWidth)""")
    capture(page, width+'-inbox')
    card.click()
    detail = page.locator('#sheet[data-kind=voucher]')
    expect(detail.locator('code')).to_have_text(voucher['code'])
    expect(detail).to_contain_text('Show the code in store.')
    expect(detail.locator('.voucher-photos img')).to_have_count(2)
    expect(detail.locator('a')).to_have_attribute('href', 'https://example.invalid/offer')
    expect(badge).to_be_hidden()
    detail.locator('.voucher-stub button').click()
    expect(detail.locator('.voucher-stub [role=status]')).to_contain_text('cop')
    capture(page, width+'-voucher')
    detail.locator('[data-action=close]').click()
    library.click()
    open_stage.click()
    tile.click()
    page.wait_for_function("document.querySelector('#hero video')?.currentTime>2")
    assert len(grants) == 1
    expect(badge).to_be_hidden()
    open_stage.click()
    page.wait_for_function('!document.querySelector("#persistentAudio").paused')
    expect(page.locator('#library-panel')).to_be_visible()
    assert page.evaluate('!document.querySelector("#persistentAudio").paused')
    check(True, width+' live private Inbox, reward photos, code, read status, keyboard and continuous playback')
    page.locator('#profile').click()
    page.locator('#sheet [data-action=logout]').click()
    expect(inbox).to_have_count(0)
    expect(page.locator('.voucher-card')).to_have_count(0)
    assert voucher['code'] not in page.content() and not errors, errors
    page.close()



def timing(browser, base, site):
    """The same client plays automatic messages and DDD's private catalog rehearsal."""
    (site/'gift-test.html').write_text("""<!doctype html>
        <script src="assets/js/runway-video.js"></script>
        <script src="assets/js/streaming-stage.js"></script>
        <button id="start">Start</button><audio id="music"></audio><div id="hero"></div>""")
    page = browser.new_page(service_workers='block')
    page.set_default_timeout(6000)
    page.goto(base+'/gift-test.html')
    page.evaluate("""()=>{
        window.owner=2;window.claims=[];window.notifications=[];
        window.mode='rehearsal';
        const job=id=>({id,gift:true,state:'ready',video:'gift.mp4',audio:'',line:'An offer.'});
        window.stage=SFRunwayStage.create(null,async body=>{
            if(body.action==='prepare')return {job:job(body.play)};
            if(body.action!=='gift')return {};
            const image=document.querySelector('video');
            claims.push({id:body.id,at:image.currentTime/image.duration});
            if(body.id==='stale')await new Promise(resolve=>{window.release=resolve;});
            return {voucher:{id:body.id}};
        },{owner:()=>owner,available:()=>true,audio:document.querySelector('audio'),
           expand(){},collapse(){}});
        addEventListener('sf-voucher-delivered',e=>notifications.push(e.detail.voucher.id));
        document.addEventListener('playing',e=>{if(e.target.tagName==='VIDEO')e.target.playbackRate=2;},true);
        document.querySelector('#start').onclick=()=>{
            const signal=new AbortController().signal;
            if(mode==='rehearsal'){stage.playSaved(job(mode),signal);return;}
            const event={play_id:mode,duration_seconds:60};
            stage.listen({...event,event_type:'progress',position_seconds:30},{...event,state:'playing',listened_seconds:30},owner);
            stage.listen({...event,event_type:'complete'},{...event,state:'ended',listened_seconds:60},owner);
            stage.afterSong(mode,signal);
        };
    }""")
    start = page.locator('#start')
    start.click()
    page.wait_for_function("document.querySelector('video')?.currentTime>2")
    page.evaluate('stage.skip()')
    assert page.evaluate('!claims.length && !notifications.length')
    page.evaluate("mode='automatic'")
    start.click()
    page.wait_for_function("notifications[0]==='automatic'")
    page.wait_for_function('!stage.showing()')
    assert page.evaluate("claims.length===1 && claims[0].at>=.4 && claims[0].at<.8"), page.evaluate('claims')
    page.evaluate("mode='stale'")
    start.click()
    page.wait_for_function("typeof release==='function'")
    page.evaluate('stage.reset();owner=1;release()')
    assert page.evaluate('notifications') == ['automatic']
    page.close()
    check(True, 'automatic delivery follows visible playback once, with no DDD claims or stale account notification')


if __name__ == '__main__':
    with sync_playwright() as pw:
        browser = launch(pw, os.getenv('SF_BROWSER', 'chromium'))
        for mobile in (True, False):
            with tempfile.TemporaryDirectory() as tmp:
                site = Path(tmp)
                seed(site)
                subprocess.run(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i',
                                'testsrc2=size=384x216:rate=16:duration=4', '-threads', '1',
                                '-c:v', 'libx264', '-movflags', '+faststart', str(site/'gift.mp4')], check=True)
                with server(site) as base:
                    verify(browser, site, base, mobile)
                    if not mobile:
                        timing(browser, base, site)
        browser.close()
