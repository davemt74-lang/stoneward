import os,runpy,tempfile,json
from pathlib import Path
from playwright.sync_api import expect,sync_playwright
ui=runpy.run_path(str(Path(__file__).with_name('runway-library-ui.py')))
m=ui['messages']
with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
    site=Path(tmp);m['seed'](site)
    with m['server'](site) as base:
        for engine in ('chromium','webkit'):
            browser=m['launch'](pw,engine)
            page,actions,errors=ui['session'](browser,base,account='listener',mobile=True)
            page.set_default_timeout(11000)
            def stage(route):
                if route.request.post_data_json['action']!='collection':return route.continue_()
                def item(kind,id):
                    return dict(id=id,name='Show ticket print',palette=1,type='ticket',title='Private test',chapter=1,place='Studio',track='song-0',received='2026-12-24T14:10:00Z',bonus=dict(title='A bonus '+kind,kind=kind,url='api/runway-media.php?bonus=1&id='+id))
                return route.fulfill(json=dict(ok=True,owner=2,films=[],keepsakes=[item('art','1'*32),item('audio','2'*32)]))
            page.route('**/api/streaming-stage.php',stage)
            page.route('**/api/runway-media.php?bonus=1&id=*',lambda route:route.fulfill(path=site/('assets/images/streaming-sunset.webp' if route.request.url.endswith('1') else 'storage/media/fixture.mp3')))
            page.goto(base)
            page.locator('#hero [data-action=toggle]').click()
            page.wait_for_function('!document.querySelector("#persistentAudio").paused')
            page.locator('#videos-tab').click()
            page.locator('[data-keepsake]').first.click()
            expect(page.locator('.bonus-detail [download]')).to_have_attribute('href','api/runway-media.php?bonus=1&id='+'1'*32)
            page.wait_for_function('document.querySelector(".bonus-detail img").naturalWidth>0')
            page.locator('#sheet [data-action=close]').click()
            page.locator('[data-keepsake]').last.click()
            page.evaluate('window.bonus=document.querySelector(".bonus-detail audio");window.main=document.querySelector("#persistentAudio")')
            assert page.evaluate('bonus.paused&&!main.paused&&!bonus.src')
            page.locator('.play-bonus').click()
            page.wait_for_function('!bonus.paused&&main.paused&&bonus.currentTime>0')
            page.evaluate('main.play()')
            page.wait_for_function('bonus.paused&&!main.paused')
            page.evaluate('bonus.play()')
            page.wait_for_function('!bonus.paused&&main.paused')
            page.locator('#sheet [data-action=close]').click()
            page.wait_for_function('bonus.paused&&!bonus.src')
            assert 'prepare' not in actions and not errors,(actions,errors)
            print('PASS',engine,'art, private audio, no autoplay, pause main, queue priority, close, no render')
            browser.close()
