"""Live admin reward configuration and an entirely read-only Storyboard projection."""
from pathlib import Path
import base64
import os
import runpy
import tempfile
from playwright.sync_api import expect,sync_playwright

d=runpy.run_path(str(Path(__file__).with_name('runway-director-ui.py')))
server,launch,m,check=[d[k] for k in ('server','launch','m','check')]
endpoint='admin/api/runway-surprises.php'
image=base64.b64decode(d['offs']['png'].split(',')[1])

def test_rewards(site,base,browser,admin,width):
    page,errors=d['open_director'](base,browser,width)
    page.set_default_timeout(22000)
    requests=[]
    page.on('request',lambda r:requests.append(r.method) if r.url.endswith(endpoint) else None)
    sd=lambda key:page.locator('#sd'+key)
    tab=lambda name:sd('Dialog').locator('[data-page="'+name+'"]')
    form=sd('GiftForm')
    field=lambda name:form.locator('[name="'+name+'"]')
    expect(sd('Voice')).to_contain_text('Alex',timeout=18000)
    tab('Surprises').click()
    expect(form).to_be_visible(timeout=12000)
    assert sd('Dialog').evaluate('d=>d.scrollWidth<=d.clientWidth+1')
    field('title').fill('Backstage print')
    field('occasion').select_option('birthday')
    field('limit').fill('12')
    field('budget').fill('150')
    field('file').set_input_files(dict(name='print.png',mimeType='image/png',buffer=image))
    sd('GiftPublish').click()
    assert 'POST' not in requests
    field('confirmed').check()
    sd('GiftPublish').click()
    expect(sd('GiftStatus')).to_contain_text('published')
    expect(sd('GiftName')).to_have_text('Backstage print')
    expect(sd('GiftStats')).to_contain_text('0 / 12')
    assert not field('confirmed').is_checked()
    if os.getenv('SF_DIRECTOR_CAPTURE'):page.screenshot(path=f'/tmp/sf-surprises-{width}.png')
    assert requests.count('POST')==1
    check(True,f'{width}px approval required, multipart upload and issuance counters')
    before=admin.json(endpoint)['reward']
    tab('Storyboard').click()
    expect(sd('Date')).to_contain_text('Day 1 of 7',timeout=12000)
    assert not page.locator('.sb-bonus').count()
    sd('Storyboard').locator('.sb-setup summary').click()
    sd('Event').select_option('birthday')
    expect(page.locator('.sb-bonus').first).to_contain_text('unsponsored')
    sd('BoardTime').select_option('night')
    expect(page.locator('.sb-bonus')).to_have_count(2)
    expect(page.locator('.sb-bonus').first).to_contain_text('Backstage print')
    assert requests.count('POST')==1
    assert before==admin.json(endpoint)['reward']
    check(True,f'{width}px matching birthday preview for each simulated path without spending credits or assigning bonuses')
    tab('Surprises').click()
    expect(sd('GiftDisable')).to_be_enabled()
    page.once('dialog',lambda d:d.dismiss())
    sd('GiftDisable').click()
    assert requests.count('POST')==1
    page.once('dialog',lambda d:d.accept())
    sd('GiftDisable').click()
    expect(sd('GiftStatus')).to_contain_text('deactivated')
    assert requests.count('POST')==2
    tab('Storyboard').click()
    expect(page.locator('.sb-bonus')).to_have_count(0)
    sd('Close').click()
    assert not errors,errors
    page.close()
    check(True,f'{width}px cancellation leaves the live reward alone, confirmed deactivation removes the forecast')

if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        site=Path(tmp)
        m['seed'](site)
        with server(site) as base:
            admin=d['seed'](site,base)
            before=d['providers'](site)
            with sync_playwright() as pw:
                browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
                try:
                    for width in (1440,375):
                        test_rewards(site,base,browser,admin,width)
                finally:browser.close()
            assert before==d['providers'](site)
            check(True,'no calls to rendering, writing or speech providers')
