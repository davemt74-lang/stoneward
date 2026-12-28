"""Offline browser verification for AI Providers navigation, draft preservation and access."""
import os
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright
from streaming_phase_three import login

f=runpy.run_path(str(Path(__file__).with_name('runway-hero.py')))
seed,cli,server,launch,check,calls=[f[k] for k in ('prepare','cli','server','launch','check','calls')]


def verify(site,base,browser):
    page=browser.new_page(viewport={'width':1440,'height':960},service_workers='block')
    page.set_default_timeout(10000)
    errors,reads=[],[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.on('request',lambda r:reads.append(r.url) if r.method=='GET' and r.url.endswith('/ai-providers.php') else None)
    page.route('**/*',lambda route:route.continue_() if route.request.url.startswith(base+'/') else route.abort())
    login(page,base,'artist')
    page.goto(base+'/admin/?view=ai')
    page.wait_for_selector('#runwayPersonalTitle',state='attached')
    page.wait_for_selector('[data-admin-speech-engine]')
    def tab(name):
        return page.locator('[data-ai-tab="'+name+'"]')
    def active(name):
        item=tab(name)
        expect(item).to_have_attribute('aria-selected','true')
        expect(page.locator('#'+item.get_attribute('aria-controls'))).to_be_visible()
        expect(page.locator('#aiProviders [role=tabpanel]:visible')).to_have_count(1)
        expect(page.locator('[data-ai-tab][tabindex="0"]')).to_have_count(1)
    def shot(name):
        if os.getenv('SF_AI_SHOTS'):
            page.screenshot(path=os.environ['SF_AI_SHOTS']+'-'+name+'.png',animations='disabled')
    active('providers')
    expect(page.locator('#adminCanvas h1')).to_have_count(1)
    shot('landing')
    page.locator('[data-ai-jump="test"]').click()
    active('test')
    expect(page.locator('[data-ai-jump="test"]')).to_be_hidden()
    tab('providers').click()
    tab('providers').focus()
    for key,selected in [('ArrowLeft','samples'),('Home','providers'),('End','samples'),('ArrowRight','providers')]:
        page.keyboard.press(key)
        active(selected)
        expect(tab(selected)).to_be_focused()
    check(True,'six mounted provider panels, one active tab, keyboard wrap and Home/End')
    key=page.locator('[data-ai-key=openai]')
    key.fill('unsubmitted-fixture')
    tab('routing').click()
    page.locator('[name="preferred_llm"]').select_option('anthropic')
    tab('models').click()
    models=page.locator('[name=coding_models_openai]')
    models.fill('unpublished-model')
    tab('runway').click()
    daily=page.locator('#runwaySettings [name=daily]')
    daily.fill('9')
    page.locator('[data-ai-key=runway]').fill('unsaved-credential')
    tab('test').click()
    expect(page.locator('#aiKeyWarning')).to_be_visible()
    page.locator('#aiKeyWarning button').click()
    active('runway')
    expect(daily).to_have_value('9')
    page.locator('[data-ai-key=runway]').fill('')
    for width in (1440,390,320):
        page.set_viewport_size({'width':width,'height':920})
        for name in ['providers','routing','models','runway','test','samples']:
            tab(name).click()
            active(name)
            page.evaluate("window.scrollTo(0,0)")
            shot(name+'-'+str(width))
            outside=page.evaluate("""()=>Array.from(document.querySelectorAll('#aiProviders :is(input,select,textarea,button)'))
                .filter(el=>el.offsetWidth>0 && (el.getBoundingClientRect().right>innerWidth+1||el.getBoundingClientRect().left<0))
                .map(el=>el.outerHTML.slice(0,100))""")
            assert not outside,(width,name,outside)
            if width==320:
                page.evaluate("window.scrollTo(0,document.documentElement.scrollHeight)")
                assert page.evaluate('''()=>document.getElementById('aiProviders').getBoundingClientRect().bottom<=
                    document.querySelector('.admin-chat-footer').getBoundingClientRect().top'''),name
                if name=='test':shot('bottom-320')
                page.evaluate("window.scrollTo(0,0)")
    tab('models').click()
    expect(models).to_have_value('unpublished-model')
    tab('routing').click()
    expect(page.locator('[name="preferred_llm"]')).to_have_value('anthropic')
    tab('providers').click()
    expect(key).to_have_value('unsubmitted-fixture')
    page.evaluate("document.dispatchEvent(new CustomEvent('runway-open-test'))")
    active('test')
    expect(page.locator('[data-admin-speech-engine]')).to_have_count(1)
    assert not calls(site) and not errors and len(reads)<=3,(calls(site),errors,len(reads))
    check(True,'desktop and narrow layouts, unsaved fields and one speech pilot, DDD navigation without a paid call')
    page.close()


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as temp,sync_playwright() as pw:
        site=Path(temp)
        seed(site)
        cli(site,"sf_ai_save_provider('runway',['enabled'=>true,'api_key'=>'key_'.str_repeat('a',128)]);")
        with server(site) as base:
            browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
            try:verify(site,base,browser)
            finally:browser.close()
