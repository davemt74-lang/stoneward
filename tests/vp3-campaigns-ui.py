"""Campaign rehearsal in the real DDD shell, with local fixtures only."""
from pathlib import Path
import os, tempfile, runpy
from playwright.sync_api import sync_playwright,expect
d=runpy.run_path(str(Path(__file__).with_name('runway-debug.py')))
with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
    site=Path(tmp)
    d['seed'](site,intercept_request=d['accounting']['keys']['intercept'])
    with d['server'](site) as base:
        listener=d['Client'](base)
        listener.login('listener')
        listener.json('admin/api/vp3-campaigns.php',dict(action='rehearse',case='ready'),403)
        browser=d['launch'](pw,os.environ.get('SF_BROWSER','chromium'))
        page=browser.new_page(viewport={'width':380,'height':810},service_workers='block')
        page.set_default_timeout(8000)
        errors=[]
        page.on('pageerror',lambda e: errors.append(str(e)))
        page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
        page.route('**/admin/api/ai-providers.php?coding_catalog=*',lambda r:r.fulfill(json={'ok':True,'models':[]}))
        csrf=page.request.get(base+'/api/auth.php').json()['csrf']
        assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},data={
            'action':'login','email':'artist@example.invalid','password':'fixture-only-password'}).ok
        page.goto(base+'/admin/?view=dashboard')
        page.locator('#adminProfileToggle').focus()
        page.keyboard.type('ddd')
        page.locator('#runwayDebug [data-vp3-campaigns]').click()
        dialog=page.locator('dialog[aria-labelledby=campaign-title]')
        expect(dialog).to_be_visible()
        for case,text in [('ready','$0.95 charged'),('review','$1.20 held'),('partial','850 tokens'),('replay','1 redeemed')]:
            dialog.locator('select').select_option(case)
            dialog.get_by_text('Run rehearsal').click()
            expect(dialog).to_contain_text(text)
        dialog.get_by_text('Production allocations and receipts').click()
        expect(dialog).to_contain_text('Create a partnership first.')
        assert dialog.evaluate('d=>d.scrollWidth<=d.clientWidth+2')
        dialog.get_by_role('button',name='Close',exact=True).click()
        expect(dialog).to_have_count(0)
        assert not errors,errors
        browser.close()
        print('PASS DDD campaign rehearsals, access control, no production allocation and mobile width')
