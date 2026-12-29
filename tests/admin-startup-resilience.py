"""Admin route isolation, settings concurrency and HTTP failures on a disposable site."""
import runpy
import tempfile
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright

app = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
RAY = '0123456789abcdef-LAX'


def exercise(browser, base, width):
    page = browser.new_page(viewport=dict(width=width, height=844), is_mobile=width < 600,
                            has_touch=width < 600, service_workers='block')
    page.set_default_timeout(9000)
    token = page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php', headers={'X-CSRF-Token': token}, data={
        'action':'login', 'email':'artist@example.invalid', 'password':'fixture-only-password'}).ok
    errors, requests, held = [], [], []
    blocked = set()
    posts, scenario = 0, ''
    page.on('pageerror', lambda error: errors.append(str(error)))
    admin = base+'/admin/'
    path = 'api/settings.php'

    def intercept(route):
        req = route.request
        if not req.url.startswith(base+'/'):
            return route.abort()
        name = urlsplit(req.url).path.removeprefix('/admin/')
        requests.append((req.method, name))
        if name in blocked:
            return route.fulfill(status=403, content_type='text/html', body='<h1>private-denial-body</h1>',
                                 headers={'Retry-After':'23', 'CF-Ray':RAY})
        if name == path and scenario == 'hold':
            held.append(route)
            return
        if name == path and scenario == 'incomplete':
            return route.fulfill(json=dict(ok=True, site={}, revision='f'*64))
        if name == 'api/crm.php':
            rows = [dict(id=i+1, body_text='Fixture message', status='published') for i in range(posts)]
            return route.fulfill(json=dict(ok=True, summary={}, contacts=[], community_posts=rows, agent_engagements=[]))
        if name == 'api/mock.php':
            if scenario == 'retry' and requests.count(('POST', name)) == 2:
                return route.fulfill(json={'ok':True})
            return route.fulfill(status=403, json={'ok':False, 'error':'csrf_failed'})
        if name == 'api/auth.php' and scenario == 'switched':
            return route.fulfill(json=dict(ok=True, authenticated=True, csrf='other-admin', user=dict(id=19,role='admin')))
        if name == 'login.php' and scenario == 'switched':
            return route.fulfill(content_type='text/html', body='Please sign in')
        return route.continue_()

    def navigate(view):
        page.evaluate("view=>window.STONEFELLOW_ADMIN_CONTEXT.openView(view)", view)

    page.route('**/*', intercept)
    canvas = page.locator('#adminCanvas')
    form = page.locator('#siteSettingsForm')
    retry = page.locator('#retryAdminView')
    blocked.update(['assets/admin.js','assets/admin.css','assets/runway-voices.css','assets/unified-ui.js',
                    'assets/commerce-ops.js','assets/video.js','api/crm.php','api/knowledge.php'])
    page.goto(admin)
    expect(page.locator('#dashboardRefresh')).to_be_visible()
    page.wait_for_function("performance.getEntriesByType('resource').some(x=>x.name.includes('activity-proof.php'))")
    assert len(requests) <= 6, requests
    print('PASS', width, 'Dashboard requests', requests)
    blocked.add('api/state.php')
    requests.clear()
    page.goto(admin+'?view=catalog')
    expect(page.locator('#catalogTable tbody tr')).to_have_count(12)
    expect(page.locator('#catalogDraftList')).not_to_contain_text('Loading')
    assert requests.count(('GET','api/catalog.php')) == requests.count(('GET','api/media-catalog.php')) == 1
    assert not any(name in blocked for _,name in requests)
    print('PASS', width, 'Catalog requests', requests)
    blocked.add('assets/vp3-music.js')
    navigate('vp3-music')
    expect(retry).to_be_visible()
    expect(canvas).to_contain_text('vp3-music.js')
    blocked.remove('assets/vp3-music.js')
    retry.click()
    expect(page.locator('#vp3PublishMode')).to_be_visible()

    # A slow or malformed settings read cannot expose a writable form.
    scenario = 'hold'
    page.goto(admin+'?view=settings')
    for _ in range(100):
        if held:
            break
        page.wait_for_timeout(30)
    assert held and not form.count()
    held.pop().fulfill(status=403,content_type='text/html',body='private-denial-body')
    expect(retry).to_be_visible()
    assert not form.count()
    scenario = 'incomplete'
    retry.click()
    expect(canvas).to_contain_text('incomplete')
    assert not form.count()
    scenario = ''
    retry.click()
    expect(form.locator('[name=seo_title]')).to_have_value('Custom test title')
    expect(form.locator('[name=homepage_template]')).to_have_value('live_streaming')
    expect(form.locator('[name=guest_song_previews]')).to_be_checked()

    token = page.request.get(admin+path).json()['csrf']
    def patch(**fields):
        return page.request.post(admin+path, headers={'X-CSRF-Token':token}, data={'action':'save_site', **fields})

    assert patch(seo_title='Missing revision').status == 428
    assert patch(expected_revision=form.get_attribute('data-revision'), seo_title='Other tab').ok
    submit = form.locator('[type=submit]')
    submit.click()
    expect(page.locator('#siteSettingsStatus')).to_contain_text('409')
    expect(submit).to_be_disabled()
    assert page.request.get(admin+path).json()['site']['seo_title'] == 'Other tab'
    form.get_by_text('Reload Settings').click()
    expect(form.locator('[name=seo_title]')).to_have_value('Other tab')
    form.locator('[name=seo_title]').fill('Custom test title')
    submit.click()
    expect(page.locator('#siteSettingsStatus')).to_contain_text('settings saved')
    print('PASS', width, 'verified settings only, held and incomplete reads, stale and missing revisions')

    for key,selector in [('theme','#themeForm'),('homepage','#homepageOpenDesigner'),
                         ('stories','#storytellingPanel .story-stats'),('media','[data-universal-media]')]:
        page.evaluate('key=>SFSettingsTabs.open(key)',key)
        expect(page.locator('#settings-panel-'+key+' '+selector).first).to_be_visible()
    print('PASS',width,'Settings editor hosts remain available after lazy activation')

    blocked.remove('api/crm.php')
    for posts in (0,1,3):
        requests.clear()
        page.goto(admin+'?view=crm')
        expect(page.locator('#inquiryRefresh')).to_be_attached()
        assert page.locator('#adminCanvas .crm-two-col > div:first-child .crm-feed-row').count() == posts
        assert page.evaluate("Array.from(document.querySelectorAll('[data-crm-post]')).every(b=>typeof b.onclick==='function')")
        assert requests.count(('GET','api/inquiries.php')) == 1
    print('PASS', width, 'CRM handles zero, one and multiple posts and loads inquiries once')

    navigate('automations')
    page.locator('[data-auto-tab=runs]').click()
    expect(page.locator('[data-auto-tab=runs]')).to_have_class('active')
    page.locator('[data-auto-tab=journey]').click()
    expect(page.locator('[data-journey-days]').first).to_be_attached()
    assert page.evaluate("Array.from(document.querySelectorAll('[data-journey-days]')).every(b=>typeof b.onclick==='function')")
    expect(page.locator('#journeyRecommendations')).not_to_contain_text('Loading')
    print('PASS',width,'CRM run history and journey filters')

    send = """async upload=>{
      const ctx=window.STONEFELLOW_ADMIN_CONTEXT;
      const form=new FormData();form.set('action','test');
      try {return upload?await ctx.uploadApi('mock.php',form):await ctx.api('mock.php',{action:'test'})}
      catch(e){return {status:e.status,retry:e.retryAfter,ray:e.rayId,type:e.contentType,message:e.message}}
    }"""
    for upload in (False,True):
        requests.clear()
        blocked.add('api/mock.php')
        result=page.evaluate(send,upload)
        assert result['status']==403 and result['type']=='text/html' and result['ray']==RAY and result['retry']==23
        assert 'private-denial-body' not in result['message'] and '403' in result['message']
        assert requests==[('POST','api/mock.php')],requests
        blocked.remove('api/mock.php')
        scenario='retry'
        requests.clear()
        assert page.evaluate(send,upload)['ok']
        assert requests==[('POST','api/mock.php'),('GET','api/auth.php'),('POST','api/mock.php')],requests
    requests.clear()
    scenario='switched'
    page.evaluate("()=>{void window.STONEFELLOW_ADMIN_CONTEXT.api('mock.php',{action:'test'}).catch(()=>{})}")
    page.wait_for_url(admin+'login.php')
    assert requests.count(('POST','api/mock.php'))==1
    assert not errors, errors
    print('PASS',width,'HTML errors preserve HTTP status, Ray ID and Retry-After. Only confirmed same-user CSRF failures replay.')
    page.close()


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp, sync_playwright() as pw:
        site=Path(tmp)
        app['seed'](site)
        app['cli'](site,"sf_site_settings_update(['seo_title'=>'Custom test title']);")
        with app['server'](site) as base:
            for engine,width in [('chromium',1440),('webkit',375)]:
                browser=app['launch'](pw,engine)
                try:
                    exercise(browser,base,width)
                finally:
                    browser.close()
