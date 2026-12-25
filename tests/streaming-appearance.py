"""Exercise the public palette with real player controls on an isolated streaming site."""
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
check = fixture['check']


def mode(page, name):
    expect(page.locator('html')).to_have_attribute('data-stream-mode', name)
    expect(page.locator('.mast .appearance')).to_have_count(0)
    if page.locator('#sheet[open]').count():
        expect(page.locator('#sheet .appearance button[aria-pressed=true]')).to_have_attribute('data-mode', name)
        expect(page.locator('#sheet .appearance button[aria-pressed=false]')).to_have_count(1)
    expect(page.locator('html')).to_have_css('color-scheme', 'light' if name == 'day' else 'dark')


def palette(page, name):
    mode(page, name)
    page.hover('#hero .outline')
    ok = page.evaluate(r"""day => {
        const style = s => getComputedStyle(document.querySelector(s));
        const gray = rgb => {
            const [r,g,b] = rgb.match(/\d+/g).map(Number);
            return r === g && g === b ? r : NaN;
        };
        const luminance = v => v <= 10 ? v / 3294.6 : ((v / 255 + .055) / 1.055) ** 2.4;
        const contrast = (a,b) => (luminance(Math.max(a,b))+.05) / (luminance(Math.min(a,b))+.05);
        const base = gray(style('html').backgroundColor);
        const header = style('.mast').backgroundColor;
        const tint = document.querySelector('meta[name="theme-color"]').content;
        const swatch = document.createElement('div');
        swatch.style.color = tint;
        document.body.append(swatch);
        const matches = getComputedStyle(swatch).color === header;
        swatch.remove();
        return matches && header === style('#player').backgroundColor && (day ? base >= 240 : base < 32)
            && ['body','.summary small','.summary strong','.section-title h2'].every(s =>
                contrast(base,gray(style(s).color)) >= 4.5)
            && ['#play','#hero .accent','#hero .outline','.highlights .row-play'].every(s => {
                const fill = gray(style(s).backgroundColor);
                return fill >= 200 && fill < 255 && contrast(fill,gray(style(s).color)) >= 7;
            });
    }""", name == 'day')
    check(ok, name+' has matching browser chrome, readable titles and light gray playback buttons')
    page.click('#hero [data-action=add]')
    expect(page.locator('#playlist input[name=title]')).to_be_visible()
    check(page.evaluate(r"""day => {
        const style = getComputedStyle(document.querySelector('#sheet'));
        const level = css => Number(css.match(/\d+/)[0]);
        return day ? level(style.backgroundColor) > 235 && level(style.color) < 50 :
            level(style.backgroundColor) < 50 && level(style.color) > 235;
    }""", name == 'day'), name+' playlist dialog follows the selected mode')
    page.keyboard.press('Escape')


def layout(page):
    for width in (320, 360, 375, 390, 414, 421, 700, 701, 768, 971, 1151, 1440):
        page.set_viewport_size({'width': width, 'height': 844})
        fits = page.evaluate("""() => {
            const buttons = [...document.querySelectorAll('.mast button,.mast input')];
            const box = s => document.querySelector(s).getBoundingClientRect();
            return document.documentElement.scrollWidth <= innerWidth &&
                box('#player').bottom === innerHeight && box('.brand').right <= box('.account').left &&
                buttons.every(el => {
                    const r = el.getBoundingClientRect();
                    if (!r.width) return true;
                    const hit = document.elementFromPoint(r.x+r.width/2,r.y+r.height/2);
                    return r.left >= 0 && r.right <= innerWidth && el.contains(hit);
                });
        }""")
        assert fits, width
    check(True, 'header targets, search, account and player fit from 320 to 1440 pixels')


def desktop_spacing(page):
    for width, height in [(971, 700), (1366, 768), (1440, 900), (1920, 1080)]:
        page.set_viewport_size({'width': width, 'height': height})
        assert page.evaluate("""() => {
            const box = node => node.getBoundingClientRect();
            const links = [...document.querySelectorAll('#rail nav > *')];
            const sections = [...document.querySelectorAll('#content > .pad > .section-title')];
            const label = getComputedStyle(links[0]);
            const player = box(document.querySelector('#player'));
            return parseFloat(label.fontSize) === 11 && parseFloat(label.lineHeight) <= 14 &&
                links.every(n => n.scrollWidth <= n.clientWidth && box(n).height >= 36 && box(n).height < 40) &&
                box(document.querySelector('#rail')).bottom === player.top && player.bottom === innerHeight &&
                sections.length >= 4 && sections.every(n => {
                    const prev = n.previousElementSibling;
                    const gap = box(n).top - box(prev || document.querySelector('#hero')).bottom;
                    return gap >= (prev ? 23 : 15) && box(n.nextElementSibling).top - box(n).bottom >= 9;
                });
        }"""), (width, height)
    page.set_viewport_size({'width': 390, 'height': 844})
    page.tap('.mast [data-action=menu]')
    link = page.locator('#sheet nav > button').first
    expect(link).to_have_css('font-size', '12px')
    assert link.bounding_box()['height'] >= 44
    page.tap('#sheet [data-action=close]')
    page.set_viewport_size({'width': 1440, 'height': 844})
    check(True, 'Compact desktop links and spaced music sections preserve the larger mobile menu')


def verify(browser, base):
    errors = []
    context = browser.new_context(service_workers='block', color_scheme='dark', has_touch=True)
    page = context.new_page()
    page.on('pageerror', lambda err: errors.append(str(err)))
    page.set_default_timeout(9000)
    page.goto(base)
    day = page.get_by_role('button', name='Day mode')
    night = page.get_by_role('button', name='Night mode')
    palette(page, 'night')
    desktop_spacing(page)
    layout(page)
    page.emulate_media(color_scheme='light')
    palette(page, 'day')
    fixture['verify_header'](page)
    page.click('#play')
    page.wait_for_function('!document.querySelector("audio").paused && document.querySelector("audio").currentTime > .2')
    page.evaluate("""() => {
        window.playing = document.querySelector('audio');
        window.position = playing.currentTime;
        window.source = playing.currentSrc;
        window.interrupted = false;
        for (const e of ['pause','seeking','emptied','loadstart']) {
            playing.addEventListener(e, () => {window.interrupted = true;});
        }
    }""")
    page.click('#profile')
    mode(page, 'day')
    night.press('Space')
    mode(page, 'night')
    page.wait_for_function('playing.currentTime > window.position + .2')
    check(page.evaluate("""playing === document.querySelector('audio') && !playing.paused &&
        !window.interrupted && playing.currentSrc === window.source"""),
        'keyboard mode change keeps the same playing track, audio element and position')
    page.keyboard.press('Escape')
    page.click('#player [data-action=queue]')
    expect(page.locator('.queue-items [aria-current]')).to_contain_text('Daily Delusions')
    check(page.locator('.queue-items .song').count() > 1, 'current song and queue are still available')
    page.keyboard.press('Escape')
    page.reload()
    mode(page, 'night')
    page.emulate_media(color_scheme='dark')
    page.emulate_media(color_scheme='light')
    mode(page, 'night')
    check(True, 'manual choice takes precedence on reload and on a system change')
    page.set_viewport_size({'width': 320, 'height': 720})
    page.tap('[data-action=search]')
    page.fill('#find','Earth Girl')
    page.tap('#profile')
    page.fill('#auth [name=email]', 'draft@example.invalid')
    day.tap()
    mode(page, 'day')
    expect(page.locator('#auth [name=email]')).to_have_value('draft@example.invalid')
    page.tap('#sheet [data-action=close]')
    expect(page.locator('#find')).to_have_value('Earth Girl')
    expect(page.locator('#content [data-song]')).to_have_count(1)
    page.tap('[data-action=search]')
    page.tap('#profile')
    page.fill('#auth [name=email]', 'listener@example.invalid')
    page.fill('#auth [name=password]', 'fixture-only-password')
    page.tap('#auth button[type=submit]')
    expect(page.locator('#profile .initial')).to_be_visible()
    mode(page, 'day')
    desktop_spacing(page)
    layout(page)
    check(True, 'touch controls preserve search and appearance across sign-in')
    other = context.new_page()
    other.goto(base)
    other.click('#profile')
    mode(other, 'day')
    page.click('#profile')
    expect(page.locator('#sheet')).to_have_attribute('data-kind', 'account')
    night.click()
    mode(page, 'night')
    mode(other, 'night')
    page.keyboard.press('Escape')
    other.close()
    fixture['verify_header'](page)
    check(True, 'open streaming tabs share a device preference')
    context.close()

    private = browser.new_page(service_workers='block', color_scheme='light')
    private.on('pageerror', lambda err: errors.append(str(err)))
    private.add_init_script("""Object.defineProperty(window, 'localStorage', {
        get(){ throw new DOMException('No storage', 'SecurityError'); }
    })""")
    private.goto(base)
    mode(private, 'day')
    private.click('#profile')
    private.click('[data-mode=night]')
    mode(private, 'night')
    assert not errors, errors
    check(True, 'both modes work without local storage or browser errors')
    private.close()


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as folder, sync_playwright() as pw:
        site = Path(folder)
        fixture['seed'](site)
        with fixture['server'](site) as base:
            browser = fixture['launch'](pw, 'chromium')
            try:
                verify(browser, base)
            finally:
                browser.close()
