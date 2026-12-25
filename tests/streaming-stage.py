"""Exercise the desktop and mobile stage with real player state and disposable banners."""
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
check = fixture['check']


def publish(site):
    fixture['cli'](site, """require_once SF_ROOT.'/api/streaming-banners.php';
        $items=[];
        foreach(['ember'=>0,'lunar'=>67] as $name=>$focus){
            copy(SF_ROOT.'/assets/images/agent-atmosphere-'.$name.'.webp',SF_ROOT.'/storage/media/'.$name.'.webp');
            $a=sf_media_register_existing_file('storage/media/'.$name.'.webp',$name.'.webp',1);
            $items[]=['id'=>(int)$a['id'],'uuid'=>$a['uuid'],'focus'=>$focus,'enabled'=>true,'keywords'=>[]];
        }
        sf_banner_save(['seconds'=>60,'match'=>false,'revision'=>sf_banner_options()['revision'],
            'confirmed'=>true,'images'=>$items]);""")


def verify(site, base, browser):
    errors = []
    page = browser.new_page(viewport={'width': 1440, 'height': 900}, service_workers='block')
    page.set_default_timeout(9000)
    page.on('pageerror', lambda error: errors.append(str(error)))
    hero = page.locator('#hero')
    button = hero.locator('[data-action=stage]')

    def state(opened):
        expect(button).to_have_attribute('aria-expanded', str(opened).lower())
        expect(button).to_have_accessible_name('Close stage' if opened else 'Open stage', ignore_case=True)
        page.wait_for_function("""() => !document.querySelector('#hero').getAnimations({subtree:true})
            .some(a=>a.playState==='running')""")

    def top():
        return hero.bounding_box()['y']

    page.goto(base)
    state(False)
    initial = hero.bounding_box()
    page.mouse.move(700, 200)
    page.mouse.wheel(0, 900)
    state(True)
    check(page.evaluate("scrollY===0") and abs(top()-initial['y']) < 2 and hero.bounding_box()['height'] > initial['height'] * 1.5,
          'a large first wheel movement reveals the fallback hero in place')
    assert hero.evaluate("e=>new DOMMatrix(getComputedStyle(e,'::after').transform).a === 1")
    assert page.evaluate("!document.querySelector('audio').getAttribute('src')")
    page.mouse.wheel(0, 800)
    page.wait_for_function("document.querySelector('#hero').getBoundingClientRect().bottom < 50")
    page.evaluate('window.scrollTo(0,0)')
    state(False)
    check(abs(hero.bounding_box()['height']-initial['height']) < 2, 'catalog scrolls freely and the top resets the automatic stage')
    for delta in (100, 110, 175, 240, 110):
        page.mouse.wheel(0, delta)
    state(True)
    check(page.evaluate("scrollY===0"), 'the opening trackpad gesture keeps the stage in view')
    page.mouse.wheel(0,-100)
    state(False)
    assert page.evaluate("""() => {
        const hero=document.querySelector('#hero');
        return [{deltaY:50,ctrlKey:true},{deltaX:100,deltaY:1}].every(options=>
            hero.dispatchEvent(new WheelEvent('wheel',{...options,bubbles:true,cancelable:true})));
    }""")
    state(False)
    page.keyboard.press('ArrowDown')
    state(True)
    button.press('Enter')
    state(False)
    start = page.evaluate('scrollY')
    page.mouse.wheel(0, 70)
    page.wait_for_function('y=>scrollY > y + 20', arg=start)
    assert top() < initial['y'] - 20
    state(False)
    check(True, 'manual close releases the page and survives another scroll')

    page.set_viewport_size({'width':390,'height':844})
    page.goto(base)
    state(False)
    assert hero.evaluate("e=>new DOMMatrix(getComputedStyle(e,'::after').transform).a>1")
    button.click()
    state(True)
    assert hero.evaluate("e=>new DOMMatrix(getComputedStyle(e,'::after').transform).a===1")
    page.set_viewport_size({'width':1440,'height':900})
    check(True, 'the built-in image also zooms out on a narrow screen')
    publish(site)
    page.goto(base)
    page.locator('.stream-backdrop img').first.wait_for()
    page.click('[aria-label="Pause banners"]')
    image = page.locator('.stream-backdrop img').last
    scale = 'img=>new DOMMatrix(getComputedStyle(img).transform).a'
    assert image.evaluate(scale) > 1.2
    page.click('#hero [data-action=toggle]')
    page.wait_for_function("document.querySelector('audio').currentTime>0")
    page.evaluate("""() => {
        window.original = document.querySelector('audio');
        window.before = original.currentTime;
        window.interrupted = false;
        for(const e of ['pause','seeking','loadstart','emptied'])original.addEventListener(e,()=>{window.interrupted=true;});
    }""")
    button.click()
    state(True)
    assert image.evaluate(scale) == 1
    first = image.get_attribute('src')
    page.click('[aria-label="Next banner"]')
    expect(image).not_to_have_attribute('src', first)
    page.click('#hero [data-action=like]')
    state(True)
    check(page.evaluate("!interrupted && original===document.querySelector('audio') && original.currentTime>before"),
          'zoom, banner changes and like refresh retain the stage and uninterrupted audio')
    page.click('#hero [data-action=toggle]')
    page.wait_for_function('original.paused')
    page.click('#rail [data-go=albums]')
    expect(hero).to_have_count(0)
    page.click('.brand')
    state(False)
    check(True, 'hero playback controls work and returning Home starts compact')

    page.emulate_media(reduced_motion='reduce')
    page.evaluate('scrollTo(0,60)')
    page.wait_for_function("document.querySelector('#hero').getBoundingClientRect().top<10")
    state(False)
    page.evaluate('scrollTo(0,0)')
    button.click()
    state(True)
    assert hero.evaluate("e=>getComputedStyle(e).transitionDuration==='0s'")
    check(True, 'reduced motion honors manual controls with no automatic reveal or animation')
    for width in [971, 1024, 1111, 1280, 1440, 1920]:
        page.set_viewport_size({'width': width, 'height': 840})
        for _ in range(2):
            assert page.evaluate("""() => {
                const box = s=>document.querySelector(s).getBoundingClientRect();
                const row = box('#hero .hero-actions'), p=box('.banner-transport');
                return row.height<=42 && document.body.scrollWidth<=innerWidth &&
                    (row.right<p.left || row.bottom<p.top || row.top>p.bottom);
            }"""), width
            button.click()
    check(True, 'one desktop action row clears banner controls from 971 to 1920 pixels')
    page.close()
    page = browser.new_page(viewport={'width':390,'height':844}, has_touch=True, is_mobile=True, service_workers='block')
    page.set_default_timeout(9000)
    page.on('pageerror',lambda error:errors.append(str(error)))
    page.goto(base)
    hero = page.locator('#hero')
    button = hero.locator('[data-action=stage]')
    image = hero.locator('.stream-backdrop img').last
    image.wait_for()
    state(False)
    assert image.evaluate(scale)>1
    hero.locator('[data-action=toggle]').tap()
    page.wait_for_function("document.querySelector('audio').currentTime>0")
    page.evaluate("""() => {
        window.original=document.querySelector('audio');
        window.before=original.currentTime;
        window.interrupted=false;
        for(const name of ['pause','seeking','loadstart','emptied']) original.addEventListener(name,()=>window.interrupted=true);
    }""")
    for opened in (False,True):
        page.evaluate('scrollTo(0,140)')
        page.wait_for_function('scrollY>=130')
        state(opened)
        page.evaluate('scrollTo(0,0)')
        page.wait_for_function('scrollY===0')
        state(opened)
        button.tap()
        state(not opened)
        assert (image.evaluate(scale)>1)==opened
    check(page.evaluate("!interrupted && original===document.querySelector('audio') && original.currentTime>before"),
          'phone scrolling preserves the chosen stage and both taps leave the song playing')

    page.emulate_media(reduced_motion='reduce')
    for width,height in [(320,568),(360,720),(390,844),(414,896),(568,320),(667,375),
                         (844,390),(896,414),(768,1024),(970,844)]:
        page.set_viewport_size({'width':width,'height':height})
        page.evaluate("scrollTo(0,0)")
        compact=hero.bounding_box()['height']
        for opened in (False,True):
            state(opened)
            assert page.evaluate("""() => {
                const box = s=>document.querySelector(s).getBoundingClientRect();
                const row=box('#hero .hero-actions'), p=box('.banner-transport'), b=box('#hero .stage-toggle');
                return row.height<=42 && b.height>=40 && document.body.scrollWidth<=innerWidth &&
                    b.bottom<=box('#player').top && row.top>=p.bottom &&
                    document.elementFromPoint(b.x+b.width/2,b.y+b.height/2)?.closest('button')?.dataset.action==='stage';
            }"""), (width,height,opened)
            if opened:
                assert hero.bounding_box()['height']>compact+60,(width,height)
            button.tap()
        state(False)
    check(not errors, 'Open and Close stay reachable on phones and tablets in portrait and landscape')
    page.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site = Path(tmp)
        fixture['seed'](site)
        with fixture['server'](site) as base:
            browser = fixture['launch'](pw, os.getenv('SF_BROWSER', 'chromium'))
            try:
                verify(site, base, browser)
            finally:
                browser.close()
