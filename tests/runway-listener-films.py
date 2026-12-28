"""Real listener preferences, My Videos and the site music-film switch without provider calls."""
import runpy
import tempfile
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

ui = runpy.run_path(str(Path(__file__).with_name('runway-library-ui.py')))
messages = ui['messages']


def verify(site, base, browser, engine):
    admin = ui['Client'](base)
    admin.login('artist')
    admin.json(messages['admin_api'], messages['settings'])
    before = ui['costs'](site)
    page, actions, errors = ui['session'](browser, base, account='listener', mobile=engine == 'webkit')
    page.set_default_timeout(12000)
    page.goto(base)
    videos = page.locator('#videos-tab')
    notes = page.locator('.my-collection .collection-note').first
    prefs = page.locator('#sheet[data-kind=experience]')
    films = prefs.get_by_role('checkbox', name='Make my music films')
    status = prefs.locator('#film-availability')

    def switch(enabled):
        admin.json('admin/api/runway-music-films.php', dict(action='save', enabled=enabled))

    def save():
        prefs.locator('.story-save').click()
        expect(prefs.locator('[role=status]')).to_contain_text('Preferences saved')
        prefs.locator('[data-action=close]').click()

    videos.click()
    expect(notes).to_contain_text('paused across the site')
    page.locator('.collection-settings').click()
    expect(films).to_be_checked()
    expect(films).to_be_enabled()
    expect(status).to_contain_text('paused across the site')
    expect(prefs.locator('#film-info')).to_contain_text('Photos are optional')
    expect(prefs.locator('[name=review]')).not_to_be_checked()
    assert prefs.evaluate('s => s.scrollWidth <= s.clientWidth + 1')
    ui['capture'](page, engine+'-film-preferences')
    films.uncheck()
    save()
    expect(videos).to_have_count(0)
    expect(page.locator('#library-tab')).to_have_attribute('aria-selected', 'true')
    switch(True)
    page.reload()
    page.locator('#profile').click()
    page.locator('#sheet [data-action=experience]').click()
    expect(films).not_to_be_checked()
    expect(status).to_contain_text('hidden')
    films.check()
    expect(status).to_contain_text('Eligible listens')
    prefs.locator('[name=enabled]').uncheck()
    expect(status).to_contain_text('Remember my story')
    prefs.locator('[name=enabled]').check()
    prefs.locator('[name=frequency]').select_option('off')
    expect(status).to_contain_text('Allow videos')
    prefs.locator('[name=frequency]').select_option('auto')
    save()
    videos.click()
    expect(notes).to_contain_text('eligible listen')
    switch(False)
    page.locator('.videos-refresh').click()
    expect(notes).to_contain_text('paused across the site')
    page.locator('.collection-settings').click()
    expect(films).to_be_checked()
    prefs.locator('[data-action=account]').click()
    page.locator('#sheet [data-action=likeness]').click()
    expect(page.locator('.photo-count')).to_contain_text('0 of 3 photos')
    expect(page.locator('.photo-count')).to_contain_text('Off')
    assert not errors and 'prepare' not in actions and before == ui['costs'](site), (actions, errors)
    ui['check'](True, engine+' default-on listener, independent opt-out, global pause, optional photos, no spend')


if __name__ == '__main__':
    with sync_playwright() as pw:
        for engine in ('chromium', 'webkit'):
            with tempfile.TemporaryDirectory() as tmp:
                site = Path(tmp)
                messages['seed'](site)
                with ui['server'](site) as base:
                    browser = ui['launch'](pw, engine)
                    try:
                        verify(site, base, browser, engine)
                    finally:
                        browser.close()
