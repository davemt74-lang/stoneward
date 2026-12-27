"""Browse shows, merch and private listener tabs without a live store or video provider."""
from pathlib import Path
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

ui = runpy.run_path(str(Path(__file__).with_name('runway-library-ui.py')))
ticket_url = 'https://tickets.example.invalid/concert'
ticket_product = '?view=store&slug=mock-ticket'
shirt = '?view=store&slug=tour-shirt'
poster = 'assets/images/streaming-sunset.webp'
upcoming = dict(ok=True, currency='USD', shows=[
    dict(id='sunset', title='Sunset Sessions', venue='The Courtyard', location='Phoenix, AZ',
         date='2099-07-14T19:00', poster=poster, tour='Summer tour', links=[
             dict(label='General admission', type='external', url=ticket_url, price_cents=2500),
             dict(label='VIP', type='product', url=ticket_product, price_cents=6500),
             dict(label='Invalid', type='external', url='javascript:alert(1)', price_cents=None)]),
    dict(id='encore', title='Encore', venue='The Lawn', location='Tempe, AZ',
         date='2099-07-15', poster='', tour='', links=[]),
])
store = dict(ok=True, currency='USD', merch_status='available', products=[
    dict(id='record', kind='builder', label='Record builder', available=True, price_cents=5000),
    dict(id='tee', slug='tour-shirt', kind='merch', label='Tour shirt', category='Apparel',
         description='Cotton tee', image=poster, price_cents=2900, compare_at_price_cents=3400,
         available=True, featured=True, variants=[]),
    dict(id='print', slug='tour-print', kind='merch', label='Tour print', category='Art',
         image='', price_cents=900, available=True, variants=[
             dict(status='active', available=False, price_cents=900),
             dict(status='active', available=True, price_cents=1700),
             dict(status='active', available=True, price_cents=2300)]),
    dict(id='cap', slug='tour-cap', kind='merch', label='Tour cap', category='Accessories',
         description='Tour edition', image='', price_cents=1500, compare_at_price_cents=0,
         available=False, featured=False, variants=[]),
])


def selected(page, name, *, keyboard=False):
    tab = page.locator('#'+name+'-tab')
    expect(tab).to_have_attribute('aria-selected', 'true')
    if keyboard:
        expect(tab).to_be_focused()
    panel_id = 'voucher-inbox' if name == 'inbox' else name+'-panel'
    expect(tab).to_have_attribute('aria-controls', panel_id)
    panel = page.locator('#'+panel_id)
    expect(panel).to_be_visible()
    expect(panel).to_have_attribute('aria-labelledby', name+'-tab')
    expect(page.locator('.listener-tabs [role=tab][tabindex="0"]')).to_have_count(1)
    expect(page.locator('#content > [role=tabpanel]:visible')).to_have_count(1)
    return panel


def layout(page, name):
    assert page.evaluate("""() => {
        const tabs=document.querySelector('.listener-tabs');
        return document.documentElement.scrollWidth<=innerWidth+1 &&
            [...tabs.querySelectorAll('[role=tab]')].filter(t=>t.offsetWidth).every(t=>{
                const r=t.getBoundingClientRect();
                return r.left>=-1 && r.right<=innerWidth+1 && t.scrollWidth<=t.clientWidth+1;
            });
    }"""), name
    ui['capture'](page, name)


def purchase(panel, url):
    link = panel.locator('a[href="'+url+'"]')
    expect(link).to_be_visible()
    expect(link).to_have_attribute('target', '_blank')
    assert {'noopener','noreferrer'} <= set(link.get_attribute('rel').split()), url


def verify(browser, base, engine, member):
    page, actions, errors = ui['session'](browser, base, mobile=member, reduced=True,
                                           account='listener' if member else None)
    page.set_default_timeout(9000)
    if member:
        page.set_viewport_size({'width':320,'height':640})
    requests = []

    def catalog(route):
        assert route.request.method == 'GET'
        kind = 'tickets' if 'ticketing.php' in route.request.url else 'merch'
        requests.append(kind)
        if not member and requests.count(kind)==2:
            return route.fulfill(json={**upcoming, 'shows':[]} if kind=='tickets'
                                 else {**store, 'merch_status':'unavailable'})
        route.fulfill(json=upcoming if kind=='tickets' else store)

    page.route('**/api/ticketing.php?upcoming=1', catalog)
    page.route('**/api/storefront.php', catalog)
    page.goto(base)
    prefix = engine+('-mobile' if member else '-guest')
    visible = page.locator('.listener-tabs [role=tab]:visible')
    ids = ['library', 'inbox', 'tickets', 'merch', 'videos'] if member else ['library', 'tickets', 'merch']
    expect(visible).to_have_count(len(ids))
    assert visible.evaluate_all('nodes=>nodes.map(n=>n.id)') == [name+'-tab' for name in ids]
    selected(page, 'library')
    assert not requests and 'collection' not in actions and 'library' not in actions
    ui['start_song'](page)
    point = ui['hold_point'](page)
    # Keep the 14-second fixture playing through screenshots even on slower CI hosts.
    page.evaluate("window.tabSong=document.querySelector('#persistentAudio'); tabSong.playbackRate=.5")
    page.locator('#library-tab').focus()
    if member:
        page.keyboard.press('ArrowRight')
        selected(page, 'inbox', keyboard=True)
    page.keyboard.press('ArrowRight')
    tickets = selected(page, 'tickets', keyboard=True)
    expect(tickets).to_contain_text('Sunset Sessions')
    expect(tickets).to_contain_text('The Courtyard')
    expect(tickets).to_contain_text('Phoenix')
    expect(tickets).to_contain_text('Encore')
    expect(tickets).to_contain_text('Tickets not available yet')
    purchase(tickets, ticket_url)
    purchase(tickets, ticket_product)
    expect(tickets.locator('a[href^="javascript:"]')).to_have_count(0)
    assert requests == ['tickets'], requests
    layout(page, prefix+'-tickets')
    page.keyboard.press('ArrowRight')
    merch = selected(page, 'merch', keyboard=True)
    expect(merch).to_contain_text('Tour shirt')
    expect(merch).to_contain_text('29')
    expect(merch.locator('a[href*="tour-print"]')).to_contain_text('From $17')
    expect(merch).to_contain_text('Tour cap')
    expect(merch).to_contain_text('Sold out', ignore_case=True)
    expect(merch).not_to_contain_text('Record builder')
    expect(merch.locator('a[href*="tour-cap"]')).to_have_count(0)
    purchase(merch, shirt)
    purchase(merch, '?view=cart')
    assert requests == ['tickets','merch'] and 'collection' not in actions, (requests,actions)
    if member:
        # A library refresh replaces the surrounding content while the tab has focus.
        page.evaluate("""() => {
            window.beforeRefresh=document.querySelector('#library-panel');
            document.dispatchEvent(new Event('visibilitychange'));
        }""")
        page.wait_for_function('!beforeRefresh.isConnected')
        selected(page, 'merch', keyboard=True)
    layout(page, prefix+'-merch')
    page.keyboard.press('Home')
    selected(page, 'library', keyboard=True)
    page.keyboard.press('End')
    if member:
        videos = selected(page, 'videos', keyboard=True)
        expect(videos.locator('.collection-settings')).to_be_visible()
        expect(videos.locator('.saved-videos')).to_contain_text('Save video', timeout=9000)
        expect(videos.locator('.my-collection')).to_contain_text('Music films', timeout=9000)
        assert 'library' in actions and 'collection' in actions, actions
        layout(page, prefix+'-videos')
        page.locator('#inbox-tab').tap()
        inbox = selected(page, 'inbox')
        expect(inbox).to_contain_text('Digital vouchers')
        expect(inbox.locator('.my-collection,[data-film],[data-clip-id],[data-keepsake]')).to_have_count(0)
        expect(videos).to_be_hidden()
        layout(page, prefix+'-inbox')
    else:
        selected(page, 'merch', keyboard=True)
        merch.get_by_role('button', name='Try again').click()
        purchase(merch, shirt)
        page.locator('#merch-tab').press('ArrowLeft')
        selected(page, 'tickets', keyboard=True)
        expect(tickets).to_contain_text('No upcoming shows')
        expect(tickets.locator('a')).to_have_count(0)
        assert not actions, actions
    assert page.evaluate("""([src,at])=>tabSong===document.querySelector('#persistentAudio') &&
        tabSong.src===src && !tabSong.paused && tabSong.currentTime>at && musicEvents.length===0""", point)
    assert not errors and 'prepare' not in actions, (errors,actions)
    page.close()
    ui['check'](True, prefix+' public shows and merch, private tabs, safe links, keyboard and continuous music')


if __name__ == '__main__':
    with tempfile.TemporaryDirectory() as temp, sync_playwright() as pw:
        site = Path(temp)
        ui['messages']['seed'](site)
        before = ui['costs'](site)
        with ui['server'](site) as base:
            for engine in ('chromium','webkit'):
                browser = ui['launch'](pw, engine)
                try:
                    for member in (False, True):
                        verify(browser, base, engine, member)
                finally:
                    browser.close()
        ui['check'](ui['costs'](site)==before, 'tab browsing never generates video or spends credits')
