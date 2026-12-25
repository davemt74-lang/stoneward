"""Exercise the desktop stage against real player state and disposable banner assets."""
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
    page.mouse.wheel(0, 100)
    state(True)
    check(abs(top()-initial['y']) < 2 and hero.bounding_box()['height'] > initial['height'] * 1.5,
          'the first scroll reveals the fallback hero below the fixed header')
    assert hero.evaluate("e=>new DOMMatrix(getComputedStyle(e,'::after').transform).a === 1")
    assert page.evaluate("!document.querySelector('audio').getAttribute('src')")
    page.evaluate('window.scrollTo(0,800)')
    page.wait_for_function("document.querySelector('#hero').getBoundingClientRect().bottom < 50")
    page.evaluate('window.scrollTo(0,0)')
    state(False)
    check(abs(hero.bounding_box()['height']-initial['height']) < 2, 'catalog scrolls freely and the top resets the automatic stage')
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
    page.emulate_media(reduced_motion='no-preference')
    for width in [970,390]:
        page.set_viewport_size({'width': width, 'height': 844})
        expect(button).to_be_hidden()
        page.evaluate('scrollTo(0,100)')
        page.wait_for_function("document.querySelector('#hero').getBoundingClientRect().top<0")
        assert image.evaluate("e=>getComputedStyle(e).transform==='none'")
        page.evaluate('scrollTo(0,0)')
    check(not errors, 'tablet and mobile keep the original scroll and crop without browser errors')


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
