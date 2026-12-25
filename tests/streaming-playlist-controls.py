"""Verify the public wordmark and playlist actions using an isolated streaming site."""
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright
from streaming_phase_three import login

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed, cli, server, Client, launch, check = [fixture[k] for k in ('seed','cli','server','Client','launch','check')]
library = 'api/streaming-library.php'
menu = '[data-action=playlist-options]'


def snap(page, name):
    if os.getenv('SF_PLAYLIST_SHOTS'):
        page.screenshot(path=str(Path(os.environ['SF_PLAYLIST_SHOTS'])/(name+'.png')))


def header(site, base, page, editor):
    login(editor,base,'artist')
    editor.on('dialog',lambda dialog: dialog.accept())
    editor.set_default_timeout(15000)
    editor.goto(base+'/admin/?view=settings')
    editor.click('#settings-tab-media')
    with editor.expect_file_chooser() as chooser:
        editor.click('[data-entity-media-upload=logo]')
    chooser.value.set_files(os.getenv('SF_TEST_WORDMARK') or site/'assets/images/streaming-sunset.webp')
    publish = editor.locator('[data-publish-role=logo]')
    expect(publish).to_have_text('Publish Logo',timeout=10000)
    page.goto(base)
    expect(page.locator('.brand')).to_have_text('Stonefellow')
    expect(page.locator('.brand img, .disc, .mast .appearance')).to_have_count(0)
    with editor.expect_response(lambda r: '/admin/api/media.php' in r.url and r.request.method=='POST') as result:
        publish.click()
    assert result.value.ok
    url = result.value.json()['url']
    editor.close()
    page.reload()
    expect(page.locator('.brand img')).to_have_attribute('src',url)
    page.wait_for_function("document.querySelector('.brand img')?.naturalWidth>0")
    expect(page.locator('.brand span')).to_be_hidden()
    for width in [320, 375, 390, 414, 701, 970, 1024, 1440]:
        page.set_viewport_size({'width':width, 'height':844})
        assert page.evaluate("""() => {
            const rect = s => document.querySelector(s).getBoundingClientRect();
            const logo = rect('.brand img'), button = rect('.brand'), next = rect(innerWidth>700?'.search':'.account');
            const clipped = getComputedStyle(document.querySelector('.brand')).overflow==='hidden';
            return logo.width>0 && button.top>=0 && button.bottom<=rect('.mast').bottom &&
                (clipped || (logo.top>=0 && logo.bottom<=rect('.mast').bottom)) &&
                button.right<=next.left && document.documentElement.scrollWidth<=innerWidth;
        }"""), width
    if page.context.browser.browser_type.name=='chromium':
        fixture['verify_header'](page)
    if not os.getenv('SF_TEST_WORDMARK'):
        expect(page.locator('.brand')).to_have_css('mix-blend-mode','normal')
    page.click('#rail [data-go=songs]')
    page.click('.brand')
    expect(page.locator('#hero')).to_be_visible()
    check(True,'only the published logo appears and it links home at desktop and phone widths')
    page.route('**/api/media.php?*',lambda route: route.abort())
    page.reload()
    expect(page.locator('.brand span')).to_be_visible()
    expect(page.locator('.brand img, .disc')).to_have_count(0)
    page.unroute('**/api/media.php?*')
    page.reload()
    check(True,'failed logo falls back to the text wordmark without a record')


def guest_actions(page):
    for title in ['First list', 'Second <mix>']:
        page.click('#content [data-action=create]')
        page.fill('#playlist [name=title]', title)
        page.locator('#playlist .pick label').first.click()
        page.click('#playlist [type=submit]')
    page.click('#content .list-tile:has-text("First list")')
    page.click('[data-action=all]')
    page.wait_for_function("document.querySelector('audio').currentTime>.1")
    page.evaluate("""window.playing=document.querySelector('audio');window.start=playing.currentTime;
        window.stopped=false;playing.addEventListener('pause',()=>{window.stopped=true})""")
    target = '#rail .playlist-row:has-text("Second <mix>") '+menu
    page.click(target)
    page.click('#sheet [data-action=delete]')
    expect(page.locator('#sheet')).to_contain_text('Second <mix>')
    page.get_by_role('button',name='Cancel').click()
    expect(page.locator('#rail .playlist-row')).to_have_count(3)
    page.click(target)
    page.click('#sheet [data-action=delete]')
    page.click('#sheet [data-action=confirm]')
    expect(page.locator('#content h1')).to_have_text('First list')
    expect(page.locator(target)).to_have_count(0)
    page.wait_for_function("playing.currentTime>window.start+.1")
    check(page.evaluate("!window.stopped && playing===document.querySelector('audio')"),
          'cancel preserves the list and sidebar deletion targets the named device list without interrupting playback')
    page.reload()
    expect(page.locator('#rail .playlist-row')).to_have_count(2)
    page.set_viewport_size({'width':390,'height':844})
    page.tap('.brand')
    expect(page.locator('#hero')).to_be_visible()
    snap(page,'phone')
    page.tap('#profile')
    page.tap('[data-mode=night]')
    snap(page,'guest-popup')
    page.tap('#sheet [data-action=close]')
    snap(page,'phone-night')
    page.tap('.mast [data-action=menu]')
    page.tap('#sheet .playlist-row:has-text("First list") '+menu)
    snap(page,'menu')
    page.tap('#sheet [data-action=edit]')
    page.fill('#playlist [name=title]','New name')
    page.tap('#playlist [type=submit]')
    page.tap('.mast [data-action=search]')
    page.fill('#find','New name')
    page.tap('#content '+menu)
    page.tap('#sheet [data-action=delete]')
    snap(page,'confirm')
    page.tap('#sheet [data-action=confirm]')
    expect(page.locator('#find')).to_have_value('New name')
    expect(page.locator('#content '+menu)).to_have_count(0)
    page.tap('.mast [data-action=search]')
    page.reload()
    expect(page.locator('#content .playlist-row')).to_have_count(1)
    check(True,'guest edit from mobile navigation and delete from search persist across reloads')
    page.tap('#content '+menu)
    expect(page.locator('#sheet [data-action=edit], #sheet [data-action=delete]')).to_have_count(0)
    page.tap('#sheet [data-action=play-list]')
    page.wait_for_function("!document.querySelector('audio').paused")
    expect(page.locator('#playing')).to_contain_text('Earth Girl')
    check(True,'artist playlist has play actions and no listener edit or delete actions')


def guest_conflict(browser, base):
    context = browser.new_context(service_workers='block')
    first = context.new_page()
    first.goto(base)
    first.click('#content [data-action=create]')
    first.fill('#playlist [name=title]', 'Device draft')
    first.click('#playlist [type=submit]')
    target = '#content .playlist-row:has-text("Device draft") '+menu
    first.click(target)
    first.click('#sheet [data-action=delete]')
    other = context.new_page()
    other.goto(base)
    other.click(target)
    other.click('#sheet [data-action=edit]')
    other.fill('#playlist [name=title]', 'Revised draft')
    other.click('#playlist [type=submit]')
    first.click('#sheet [data-action=confirm]')
    expect(first.locator('#content .playlist-row:has-text("Revised draft")')).to_have_count(1)
    first.reload()
    expect(first.locator('#content .playlist-row:has-text("Revised draft")')).to_have_count(1)
    context.close()
    check(True,'a stale guest confirmation preserves a playlist edited in another tab')


def menu_during_refresh(page, selector):
    # A background sync can finish between pressing and releasing the same button.
    target = page.locator(selector)
    target.hover()
    page.mouse.down()
    try:
        with page.expect_response(lambda r: r.url.endswith(library) and r.request.method=='GET') as refresh:
            page.evaluate("document.dispatchEvent(new Event('visibilitychange'))")
        assert refresh.value.ok and refresh.value.json()['ok']
        page.evaluate("new Promise(done => requestAnimationFrame(() => requestAnimationFrame(() => done())))")
    finally:
        page.mouse.up()
    expect(page.locator('#sheet [data-action=delete]')).to_be_visible()


def account_actions(browser, base, user):
    entry = user.json(library, {'action':'create','title':'Shared list','ids':['song-0'],'owner':2})['playlist']
    entry = user.json(library, {'action':'visibility','visibility':'public','confirmed':True,
        'owner':2,'revision':entry['revision'],'id':entry['id']})['playlist']
    url = base+'/?view=music&playlist='+entry['id']
    visitor = browser.new_page(service_workers='block')
    visitor.goto(url)
    visitor.click('.detail '+menu)
    expect(visitor.locator('#sheet [data-action=share]')).to_be_visible()
    expect(visitor.locator('#sheet [data-action=delete], #sheet [data-action=edit]')).to_have_count(0)
    visitor.close()
    page = browser.new_page(service_workers='block',viewport={'width':1440,'height':900})
    page.set_default_timeout(10000)
    login(page,base,'listener')
    page.goto(base)
    target = '#content .playlist-row:has-text("Shared list") '+menu
    page.wait_for_selector(target)
    snap(page,'desktop')
    menu_during_refresh(page, '#rail .playlist-row:has-text("Shared list") '+menu)
    page.keyboard.press('Escape')
    page.click('#profile')
    snap(page,'account')
    page.click('#sheet [data-mode=night]')
    page.click('#sheet [data-go=playlists]')
    page.click(target)
    page.click('#sheet [data-action=delete]')
    expect(page.locator('#sheet')).to_contain_text('Shared links will stop working')
    user.json(library, {'action':'edit','owner':2,'title':'Renamed elsewhere',
        'ids':['song-1'],'revision':entry['revision'],'id':entry['id']})
    with page.expect_response(lambda r: library in r.url and r.request.method=='POST') as response:
        page.click('#sheet [data-action=confirm]')
    assert response.value.status==409
    assert [p['title'] for p in user.json(library)['lists']]==['Renamed elsewhere']
    check(True,'shared visitors have no delete control and stale account confirmations cannot remove a changed playlist')
    page.reload()
    page.click('#content .list-tile:has-text("Renamed elsewhere")')
    menu_during_refresh(page, '.detail '+menu)
    check(True, 'sidebar and playlist menu clicks survive a library refresh during the click')
    page.click('#sheet [data-action=delete]')
    page.click('#sheet [data-action=confirm]')
    expect(page.locator('#content h2').first).to_have_text('Playlists')
    assert not user.json(library)['lists']
    assert Client(base).get(library+'?public_id='+entry['id'].split('-')[1])[0]==404
    page.reload()
    expect(page.locator('#content .list-tile')).to_have_count(1)
    expect(page.locator('#content .list-tile strong')).to_have_text('Artist picks')
    check(True,'owner deletion revokes the shared link and preserves artist lists')
    page.close()


def run(pw, engine):
    with tempfile.TemporaryDirectory() as folder:
        site = Path(folder)
        seed(site)
        cli(site,"""require_once SF_ROOT.'/api/canvas-playlists-core.php';
            $actor=['id'=>1,'role'=>'admin'];
            sf_playlist_create(1,'Artist picks','','public','user',['song-1','song-0']);
            foreach(sf_canvas_playlists_admin_inventory($actor) as $p)
              if($p['title']==='Artist picks')sf_canvas_playlists_moderate($actor,$p['playlist_id'],'publish',$p['revision_hash']);""")
        with server(site) as base:
            user = Client(base)
            user.login('listener')
            browser = launch(pw,engine)
            try:
                page = browser.new_page(service_workers='block',has_touch=True)
                page.set_default_timeout(10000)
                errors = []
                page.on('pageerror',lambda err:errors.append(str(err)))
                header(site,base,page,browser.new_page(service_workers='block'))
                guest_actions(page)
                page.close()
                guest_conflict(browser,base)
                account_actions(browser,base,user)
                assert not errors,errors
            finally:
                browser.close()


if __name__ == '__main__':
    with sync_playwright() as pw:
        run(pw,'chromium')
        if os.getenv('SF_WEBKIT')=='1':
            run(pw,'webkit')
