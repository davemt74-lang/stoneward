"""Upcoming public shows and real checkout handoffs against a disposable local installation."""
import json
import os
from pathlib import Path
import runpy
import tempfile

from playwright.sync_api import expect, sync_playwright

stream = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
cli, server, Client, launch, check = [stream[k] for k in ('cli', 'server', 'Client', 'launch', 'check')]
upcoming = 'api/ticketing.php?upcoming=1'


def seed(site):
    stream['seed'](site)
    def show(key, date='2099-03-05', **fields):
        return dict(id=key, title=key.title(), date=date, venue='The Stage', city='Phoenix', region='AZ',
                    country='US', archive_notes='Private editing notes', **fields)
    shows = [
        show('west', '2099-03-07', ticket_url='?view=store&slug=admission'),
        show('early', '2099-01-15T19:30', ticket_url='https://provider.example/shows/early', ticket_product_id='pass'),
        show('only-cart', '2099-02-01', ticket_url='?view=cart'),
        show('unavailable', '2099-03-06', ticket_url='store/sold-out', ticket_product_id='private'),
        show('invalid', ticket_url='javascript:alert(1)'),
        show('private', public_visible=False), show('unlisted', public_visible=0),
        show('past', '2000-03-02'), show('never', '2099-02-30'),
        *[show(state, status=state) for state in ['completed', 'cancelled', 'deleted', 'hidden', 'archived', 'postponed']]
    ]
    (site/'data/shows.json').write_text(json.dumps(shows))
    cli(site, """
        sf_campaign_ensure_schema();sf_membership_ensure_schema();
        sf_commerce_save_product(['id'=>'pass','slug'=>'admission','title'=>'Admission pass',
            'base_price_cents'=>1200,'status'=>'active','physical'=>false],1);
        sf_commerce_save_product(['id'=>'sold-out','title'=>'No stock','status'=>'active',
            'variants'=>[['title'=>'Balcony','inventory_mode'=>'finite','inventory_qty'=>0]]],1);
        sf_commerce_save_product(['id'=>'private','title'=>'Hidden product','status'=>'draft'],1);
        foreach(['Guest list'=>[], 'Published'=>['fulfillment_type'=>'external','price_cents'=>2400,
                  'external_url'=>'https://provider.example/shows/early'],
                 'Restricted'=>['requires_membership'=>true,'fulfillment_type'=>'external',
                  'external_url'=>'https://provider.example/restricted'],
                 'Sold'=>['capacity'=>1],'Draft'=>['status'=>'draft'],'Expired'=>['ends_at'=>'2000-01-01'],
                 'Later'=>['starts_at'=>'2099-01-01'],'Hidden'=>['show_id'=>'private']] as $name=>$extra)
            sf_ticket_offer_save($extra+['title'=>$name,'show_id'=>'early','status'=>'published'],1);
        sf_db()->exec("UPDATE ticket_offers SET claimed_qty=1 WHERE title='Sold'");
    """)


def verify(site, base):
    guest = Client(base)
    signed = Client(base)
    signed.login('listener')
    results = guest.json(upcoming)
    rows = results['shows']
    assert [r['id'] for r in rows]==['early','only-cart','invalid','unavailable','west'], rows
    assert rows[0]['location']=='Phoenix, AZ, US' and rows[0]['date']=='2099-01-15T19:30'
    assert not rows[2]['links'] and not rows[3]['links']
    assert all(secret not in json.dumps(results) for secret in
               ['Private editing notes', 'javascript:', 'Hidden product', 'restricted', 'membership', 'reservations'])
    check(True, 'only published upcoming shows in calendar order with safe and available destinations')
    links = {item['type']:item for item in rows[0]['links']}
    assert set(links)=={'external','product','reservation'} and len(rows[0]['links'])==3, links
    assert links['external']['price_cents']==2400 and links['external']['url']=='https://provider.example/shows/early'
    assert links['product']['price_cents']==1200 and links['product']['url']=='?view=store&slug=admission'
    assert rows[-1]['links']==[links['product']] and rows[1]['links'][0]['url']=='?view=cart'
    assert links['reservation']['label']=='Sign in to reserve'
    assert signed.json(upcoming)['shows'][0]['links'][-1]['label']=='Reserve'
    assert guest.json(upcoming)==results
    assert not signed.json('api/ticketing.php?show_id=early')['reservations']
    check(True, 'ticket provider, active product, RSVP, deduplication, access checks and unmodified reservation list')
    values = json.loads(cli(site, """
        require SF_ROOT.'/api/streaming-tickets.php';
        $now=strtotime('2026-07-11T03:00:00Z');
        $base='https://artist.example/music';
        $west=['id'=>'event','timezone'=>'America/Phoenix'];
        echo json_encode([sf_stream_show_is_upcoming($west+['date'=>'2026-07-10'],$now),
            sf_stream_show_is_upcoming($west+['date'=>'2026-07-10T19:59'],$now),
            sf_stream_show_is_upcoming($west+['date'=>'2026-07-10T20:01'],$now),
            sf_stream_ticket_link($base.'/store/admission',$base)['url'],
            sf_stream_ticket_link('store/pass',$base)['url'],
            sf_stream_ticket_link('//other.example/unsafe',$base),sf_stream_ticket_link('data:text/plain,x',$base),
            sf_stream_ticket_link('https://user:pass@provider.example/sale',$base)]);
    """))
    assert values==[True,False,True]+['?view=store&slug=admission']*2+[None]*3,values
    check(True, 'venue-local calendar and start times, configured subdirectory, public link validation')
    return links


def handoff(browser, base, links):
    page = browser.new_page(service_workers='block', viewport={'width':390,'height':844})
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.goto(base+'/?view=show&id=early')
    expect(page.locator('.show-detail-module h2')).to_have_text('Early',timeout=10000)
    page.goto(base+'/'+links['reservation']['url'])
    expect(page.locator('.tickets-module')).to_contain_text('Guest list',timeout=10000)
    expect(page.locator('.tickets-module [data-view=login]').first).to_be_visible()
    page.goto(base+'/'+links['product']['url'])
    add = page.locator('.merch-detail-module [data-merch-add=pass]')
    expect(add).to_be_visible(timeout=10000)
    add.click()
    page.wait_for_function("JSON.parse(localStorage.getItem('stonefellow.cart.v03'))?.[0]?.product_id==='pass'")
    page.goto(base+'/?view=cart')
    expect(page.locator('.cart-module .cart-lines')).to_contain_text('Admission pass',timeout=10000)
    page.close()
    check(True, 'streaming-site show, RSVP and store links open the intended screen, selected pass reaches the cart')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        seed(site)
        with server(site) as base, sync_playwright() as pw:
            links=verify(site,base)
            browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
            try:
                handoff(browser,base,links)
            finally:
                browser.close()
