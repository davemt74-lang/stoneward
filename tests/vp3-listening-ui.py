"""Local desktop and mobile checks. Fixture records, no network calls."""
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
import os

assets = Path(__file__).resolve().parents[1] / 'admin' / 'assets'


def run(engine, width):
    opts = {}
    if engine.name == 'chromium' and os.environ.get('CHROMIUM_EXECUTABLE'):
        opts['executable_path'] = os.environ['CHROMIUM_EXECUTABLE']
    browser = engine.launch(**opts)
    page = browser.new_page(viewport={'width': width, 'height': 844})
    page.set_default_timeout(3500)
    page.route('**/*', lambda route: route.fulfill(content_type='text/html',
               body='<meta name="viewport" content="width=device-width"><main class="vpc"></main>'))
    page.goto('https://example.invalid/')
    errors = []
    page.on('pageerror', lambda exc: errors.append(exc))
    page.on('dialog', lambda dialog: dialog.accept())
    page.add_style_tag(path=assets / 'vp3-connect.css')
    page.add_script_tag(path=assets / 'vp3-listening-report.js')
    page.evaluate("""()=>{
      let selected=false,enabled=false;
      window.calls=[];
      SFVP3Listening.mount(document.querySelector('main'),async payload=>{
        window.calls.push(payload);
        const song={id:'one',title:'One recording'};
        if(payload.action==='listening_report')return {until_ms:1000,next_cursor:payload.cursor?null:'20.1',
          tracks:[{...song,starts:1,accepted_ms:76000,known:1,qualified:1,matched:1,natural:0,
          completed:0,partial:1,site_ms:180000,observed_ms:180000,site_finishes:1}]};
        if(payload.action==='selection_patch'){
          selected=payload.selected??selected;
          return {count:Number(selected),selection_revision:3,next_offset:null,items:[{...song,ready:true,selected}]};
        }
        if(payload.action==='recovery_policy'){
          enabled=payload.enabled??enabled;
          return {options:[{...song,enabled}]};
        }
        throw Error('Unexpected request');
      });
    }""")
    expect(page.locator('.vpc-metrics strong')).to_have_text(['2', '6', '2', '2'])
    page.get_by_placeholder('Filter songs').fill('other')
    expect(page.get_by_text('No matching songs.')).to_be_visible()
    page.get_by_text('Streaming selection', exact=True).click()
    page.get_by_role('button', name='Select', exact=True).click()
    expect(page.get_by_role('button', name='Remove', exact=True)).to_be_visible()
    page.get_by_text('Local playback recovery', exact=True).click()
    page.get_by_role('button', name='Enable', exact=True).click()
    expect(page.get_by_role('button', name='Disable', exact=True)).to_be_visible()
    assert page.evaluate("calls.some(x=>x.confirmed&&x.enabled)&&calls.some(x=>x.selected&&x.request_id)")
    assert not errors, errors
    assert page.evaluate('document.documentElement.scrollWidth<=window.innerWidth')
    print('PASS', engine.name, width, 'report, selection, local recovery')
    browser.close()


if __name__ == '__main__':
    with sync_playwright() as p:
        run(p.chromium, 1440)
        run(p.webkit, 375)
