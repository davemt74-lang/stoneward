"""Exercise the actual admin views and persistence on a temporary install. No provider credentials or network."""
import json, os, runpy, sqlite3, tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

fixture=runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,cli,server,Client,launch,check=[fixture[k] for k in ('seed','cli','server','Client','launch','check')]

def setup(site):
    seed(site)
    catalog=site/'data/catalog.json'
    tracks=json.loads(catalog.read_text())
    tracks[0]['metadata']={'isrc':'USABC2600001','words_by':'Local writer','source':{'batch_id':'first'}}
    catalog.write_text(json.dumps(tracks))
    cli(site,"""require_once SF_ROOT.'/api/agent-runtime.php';require_once SF_ROOT.'/api/song-lyrics-editor.php';
        sf_ai_save_provider('openai',['enabled'=>true,'api_key'=>'sk-fixture-no-network','model'=>'fixture-model']);
        $job=sf_song_lyrics_import_enqueue(1,'song-0');
        sf_song_lyrics_import_advance(1,$job['id'],static fn()=>['text'=>"First block\\nTest data"],true);
        sf_song_lyrics_import_set_state($job['id'],'paused','daily_import_budget');
    """)
    # Isolate both provider boundaries in this disposable copy. Leave the HTTP handlers and accounting intact.
    for filename,signature,reply in [
        ('agent-song-catalog-core.php','function sf_song_catalog_transport(', """return ['text'=>"Last block\\nEnd marker"];"""),
        ('agent-runtime.php','function sf_openai_call(', """
            $input=json_decode($message,true);
            $out=array_map(static fn($s)=>$input['target_language'].' '.$s,$input['lines']);
            return ['text'=>json_encode($out),'input_tokens'=>6,'output_tokens'=>9];""")]:
        path=site/'api'/filename
        source=path.read_text()
        offset=source.index('{',source.index(signature))+1
        path.write_text(source[:offset]+reply+source[offset:])

def run(site,base,page):
    admin=Client(base);admin.login('artist')
    listener=Client(base);listener.login('listener')
    target='admin/api/song-lyrics-translate.php'
    data={'track_id':'song-0','language':'Spanish','lyrics':'test','index':0}
    for api,body in [(target,data),('admin/api/song-lyrics-import.php',{'action':'prepare','track_id':'song-0'}),
        ('admin/api/catalog.php',{'id':'song-0','track':{'lyrics_translations':[{'language':'Spanish','text':'test'}]}}),
        ('admin/api/settings.php',{'action':'save_site','lyrics_budget_override':True})]:
        listener.json(api,body,403)
    check(Client(base).get(target,method='POST',data=b'{}')[0] in (401,403),'guests and listeners cannot generate, save, or enable the override')
    bad=Client(base);bad.login('artist');bad.csrf=''
    bad.json(target,data,403)
    admin.json('admin/api/settings.php',{'action':'save_site','lyrics_budget_override':'false'},422)
    admin.json('admin/api/templates.php',{'template':{'name':'Test publishing','defaults':{'words_by':'Template writer',
        'music_by':'Composer','publisher':'Publisher','producer':'Producer','language':'English',
        'co_writers':[{'name':'Collaborator'}],'genre':'Rock','price':10,'pod_eligible':True}}})
    first=admin.json('admin/api/catalog.php')['catalog']
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    login=page.request.post(base+'/api/auth.php',data={'action':'login','email':'artist@example.invalid','password':'fixture-only-password'},headers={'X-CSRF-Token':csrf})
    assert login.ok
    page.goto(base+'/admin/?view=settings')
    toggle=page.locator('[name=lyrics_budget_override]')
    expect(toggle).to_be_visible()
    check(not toggle.is_checked() and not page.locator('[data-view="song-moments"]').count(),'daily override defaults off and the Song Moments shortcut is hidden')
    toggle.check()
    page.locator('#siteSettingsForm [type=submit]').click()
    expect(page.locator('#siteSettingsStatus')).to_contain_text('settings saved')
    page.reload()
    expect(toggle).to_be_checked()
    check(admin.json('admin/api/settings.php')['site']['lyrics_budget_override'],'admin override persists across reloads')
    page.goto(base+'/admin/?view=catalog')
    page.locator('#catalogTable [data-track-id="song-0"] td').first.click()
    expect(page.locator('#trackLyrics')).to_be_attached()
    check(not page.locator('#sfCatalogLyricsImport').count() and not page.locator('#songbookForm').is_visible(),'song editor uses Lyrics, with publication controls collapsed')
    page.locator('#songTemplate').select_option('test-publishing')
    page.click('#applyTemplate')
    expect(page.locator('[data-m=words_by]')).to_have_value('Local writer')
    expect(page.locator('[data-m=music_by]')).to_have_value('Composer')
    page.select_option('#templateMode','replace');page.click('#applyTemplate')
    expect(page.locator('[data-m=words_by]')).to_have_value('Template writer')
    page.fill('[data-m=producer]','Individual producer')
    check(page.input_value('[data-m=isrc]')=='USABC2600001','template supports fill and replace without changing the ISRC')
    page.click('#translateLyrics')
    expect(page.locator('#lyricsStatus')).to_contain_text('All 2 parts processed',timeout=15000)
    original="First block\nTest data\n\nLast block\nEnd marker"
    expect(page.locator('[data-p=lyrics]')).to_have_value(original)
    check(not admin.json('admin/api/catalog.php')['catalog'][0].get('lyrics'),'a completed draft leaves the saved song unchanged before review')
    for name in ('Spanish','French','German'):
        page.fill('#lyricsLanguage',name);page.click('#addLanguage')
        expect(page.locator('#translatedText')).to_have_value(original.replace('First',name+' First').replace('Test',name+' Test').replace('Last',name+' Last').replace('End',name+' End'))
    page.select_option('#lyricsVersion','0');page.fill('#translatedText','Edited translation\n\nFinal marker')
    page.fill('#lyricsLanguage','spanish');page.click('#addLanguage')
    expect(page.locator('#languageStatus')).to_contain_text('already')
    expect(page.locator('#translatedText')).to_have_value('Edited translation\n\nFinal marker')
    check(page.locator('#lyricsVersion option').count()==3,'three languages remain independent with editable text and no duplicate language')
    if os.environ.get('SF_EDITOR_SCREEN'):
        page.locator('#trackLyrics').screenshot(path=os.environ['SF_EDITOR_SCREEN']+'-lyrics.png')
        page.locator('#trackTemplate').screenshot(path=os.environ['SF_EDITOR_SCREEN']+'-template.png')
    page.click('#saveWithLyrics')
    expect(page.locator('#lyricsSaveError')).to_contain_text('Saved lyrics')
    after=admin.json('admin/api/catalog.php')['catalog']
    saved=after[0];meta=saved['metadata']
    check(saved['lyrics']==original and saved['lyrics_translations'][0]['text']=='Edited translation\n\nFinal marker'
        and len(saved['lyrics_translations'])==3,'original and three versions persist on the intended song')
    check(meta['template']['version']==1 and meta['template']['id']=='test-publishing' and meta['source']==first[0]['metadata']['source']
        and meta['co_writers'][0]['name']=='Collaborator' and meta['genre']=='Rock' and meta['producer']=='Individual producer'
        and meta['words_by']=='Template writer' and saved.get('price')==first[0].get('price') and not saved.get('podEligible')
        and saved.get('digital_purchase_enabled')==first[0].get('digital_purchase_enabled')
        and first[1:]==after[1:],'applying a template preserves per-song corrections, identity, commerce and all other tracks')
    admin.json('admin/api/catalog.php',{'id':'song-0','edit_revision':first[0]['edit_revision'],'track':{'lyrics':'stale'}},409)
    admin.json('admin/api/catalog.php',{'id':'song-0','track':{'template':{'id':'test-publishing','version':2},'metadata':{}}},409)
    check(admin.json('admin/api/templates.php')['templates'][0]['defaults']['producer']=='Producer','template stays unchanged and stale saves are rejected')
    public=Client(base).json('api/site-data.php')['catalog'][0]
    check('lyrics' not in public and 'lyrics_translations' not in public and 'Edited translation' not in (site/'assets/js/catalog.js').read_text(),'no original or translations leak through public catalogs')
    page.set_viewport_size({'width':390,'height':844})
    page.goto(base+'/admin/?view=catalog&track=song-0')
    expect(page.locator('[data-p=lyrics]')).to_have_value(original)
    expect(page.locator('#translatedText')).to_have_value('Edited translation\n\nFinal marker')
    expect(page.locator('#songTemplate')).to_have_value('test-publishing')
    expect(page.locator('#lyricsStatus')).to_contain_text('complete')
    check(page.evaluate("""['#trackLyrics','#trackTemplate'].every(s=>{const e=document.querySelector(s);return e.scrollWidth<=e.clientWidth+1&&e.getBoundingClientRect().right<=innerWidth})"""),'mobile editor fits the viewport after reopening')
    if os.environ.get('SF_EDITOR_SCREEN'):
        page.locator('#trackLyrics').screenshot(path=os.environ['SF_EDITOR_SCREEN']+'-mobile.png')
    page.once('dialog',lambda d:d.accept());page.click('#translateLyrics')
    expect(page.locator('#lyricsStatus')).to_contain_text('All 2 parts processed')
    page.once('dialog',lambda d:d.accept());page.click('#removeLanguage')
    page.locator('#trackForm button[type=submit]').last.click()
    expect(page.locator('#lyricsVersion option')).to_have_count(2)
    check(len(admin.json('admin/api/catalog.php')['catalog'][0]['lyrics_translations'])==2,'remove one language and save via the regular Save track button')
    with sqlite3.connect(site/'fixture.sqlite') as db:
        assert db.execute("SELECT COUNT(*) FROM token_ledger WHERE source LIKE 'song-import:%'").fetchone()[0]==2
        assert db.execute("SELECT COUNT(*) FROM token_ledger WHERE source='lyrics-translation'").fetchone()[0]==3
    check(True,'reopening and reloading completed lyrics makes no extra provider calls')

    for state,action in [('hidden','Hide'),('published','Restore and publish')]:
        submitted=page.locator('#trackForm').element_handle()
        page.click(f'[data-track-lifecycle="{state}"]')
        page.click('.sf-admin-confirm [data-accept]')
        page.wait_for_function('form=>!form.isConnected',arg=submitted)
        expect(page.locator('#trackLifecycleStatus')).to_have_text(f'Saved: {action}.')
        expect(page.locator('[data-p=lyrics]')).to_have_value(original)
    check(True,'visibility changes leave a confirmation and the saved lyrics in the refreshed editor')

    release_artwork(site,base,page,admin)

def release_artwork(site,base,page,admin):
    """Publish an actual managed front cover after track publication, with two songs and a second release."""
    def artwork_link(name):
        return int(cli(site,"""
            $a=sf_media_register_local_copy(SF_ROOT.'/assets/images/"""+name+""".webp','cover.webp',1);
            $links=sf_media_attach((int)$a['id'],'release','release-0','cover');
            foreach($links as $link)if((int)$link['asset_id']===(int)$a['id'])echo $link['id'];
        """))
    def publish(link):
        return admin.json('admin/api/media.php',{'action':'publish_entity_image','entity_type':'release',
            'entity_id':'release-0','link_id':link,'role':'cover','confirmed':True})['url']
    def check_image(cover):
        url=base+'/'+cover
        expect(page.locator('#playing img')).to_have_attribute('src',url)
        page.wait_for_function("document.querySelector('#playing img')?.naturalWidth>0")
        page.wait_for_function("url=>navigator.mediaSession.metadata?.artwork[0]?.src===url",arg=url)
    individual='assets/images/agent-atmosphere-lunar.webp'
    other='assets/images/streaming-sunset.webp'
    # The shared track has no override, so both releases must supply their
    # own cover. A track with its own artwork keeps it inside the album.
    for song in ['song-6','song-2']:
        admin.json('admin/api/catalog.php',{'id':song,'track':{'artwork':individual}})
    alternate={'id':'compilation','title':'Second record','type':'album','state':'published','public_visible':True,
        'artwork':{'cover':other},'track_ids':['song-0','song-1']}
    admin.json('admin/api/releases.php',{'release':alternate})
    release={'id':'release-0','title':'First record','type':'album','state':'published','public_visible':True,
        'track_ids':['song-0','song-6','song-7']}
    admin.json('admin/api/releases.php',{'release':release})
    first=publish(artwork_link('agent-atmosphere-ember'))
    admin.json('admin/api/releases.php',{'release':release})
    admin.json('admin/api/settings.php',{'action':'save_site','homepage_template':'live_streaming'})
    page.add_init_script("""window.actions={};window.MediaMetadata=class {constructor(fields){Object.assign(this,fields)}};
        Object.defineProperty(navigator,'mediaSession',{configurable:true,value:{
          setActionHandler(k,h){window.actions[k]=h},setPositionState(){}
        }});""")
    page.goto(base+'/?view=release&id=release-0')
    page.wait_for_selector('[data-action=all]')
    data=page.evaluate("JSON.parse(document.querySelector('#library').textContent)")
    songs={r['id']:r for r in data['tracks']}
    check(all(songs[k]['artwork']==first for k in ['song-0','song-7']) and
          all(songs[k]['artwork']==individual for k in ['song-6','song-2']),
        'published front cover fills missing artwork and individual song art takes priority')
    page.click('[data-action=all]')
    check_image(first)
    page.evaluate('actions.nexttrack({})')
    expect(page.locator('#playing')).to_contain_text('Last Light')
    check_image(individual)
    page.click('#playing [data-action=expand]')
    expect(page.locator('#sheet img').first).to_have_attribute('src',base+'/'+individual)
    page.click('#sheet [data-action=close]')
    page.evaluate('actions.previoustrack({})')
    page.click('#content [data-go=albums]')
    page.click('[data-go=album][data-id=compilation]')
    page.click('[data-action=all]')
    check_image(other)
    check(page.evaluate("navigator.mediaSession.metadata.album")=='Second record',
        'same song uses the selected release in the sticky, expanded and system players')
    replacement=publish(artwork_link('streaming-sunset'))
    page.goto(base+'/?view=release&id=release-0')
    page.click('[data-action=all]')
    check_image(replacement)
    after={r['id']:r for r in admin.json('admin/api/catalog.php')['catalog']}
    check(first!=replacement and after['song-6']['artwork']==individual and
          all(not after[k].get('artwork') for k in ['song-0','song-7']),
          'replacing the front cover updates playback without overwriting individual song art')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as directory, sync_playwright() as pw:
        site=Path(directory);setup(site)
        with server(site) as base:
            browser=launch(pw,'chromium')
            page=browser.new_page(viewport={'width':1376,'height':940},service_workers='block')
            errors=[]
            page.on('pageerror',lambda error:errors.append(str(error)))
            page.set_default_timeout(10000)
            try:
                run(site,base,page)
                assert not errors,errors
            except Exception:
                print('Browser errors',errors)
                print(page.locator('body').inner_text()[-620:])
                raise
            finally:
                browser.close()
