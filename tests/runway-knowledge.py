"""Artist-authored facts and timecodes in an isolated Admin and browser. No provider calls."""
import json, os, re, runpy, sqlite3, tempfile
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

fixture = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed,cli,server,Client,launch,check=[fixture[k] for k in ('seed','cli','server','Client','launch','check')]
api='admin/api/artist-knowledge.php'


def request(k, action='publish', **kwargs):
    return dict(id=k['track'],revision=k['revision'],trackRevision=k['trackRevision'],action=action,**kwargs)


def view(site):
    return json.loads(cli(site, """require_once SF_ROOT.'/api/runway-knowledge.php';
        $tracks=sf_streaming_catalog(false)['tracks'];
        $tracks[]=['id'=>'hidden','story'=>'forged'];
        echo json_encode([sf_runway_knowledge_map($tracks),sf_runway_knowledge(['id'=>'hidden-release'])]);"""))


def verify(site,base):
    admin,user=Client(base),Client(base)
    admin.login('artist')
    user.login('listener')
    get=lambda id:admin.json(api+'?id='+id)['knowledge']
    user.json(api+'?id=song-0',expected=403)
    user.json(api,dict(id='song-0'),403)
    assert Client(base).get(api+'?id=song-0')[0] in (401,403)
    bad=Client(base);bad.login('artist');bad.csrf=''
    bad.json(api,dict(id='song-0',action='draft'),403)
    check(True,'artist note reads and writes require Admin and writes require CSRF')
    cue=dict(label='A second guitar joins',seconds=45,question='Where would you add a third voice?')
    notes=dict(story='We recorded the final take outdoors.',production='One microphone on the porch.',
               meaning='The weather marks the passing of time.',inspiration='A storm rolling in.',
               versions='The first demo was instrumental.',recordedOn='2022-11-30',recordedAt='Phoenix',
               moments=[cue,dict(cue,seconds=2,label='Start of the intro')])
    for id in ('hidden','hidden-release','private-master'):
        k=get(id)
        assert not k['available'] and not k['audio']
        admin.json(api,request(k,notes=notes,confirmed=True),422)
        admin.json(api,request(k,'draft',notes=notes))
    assert view(site)==[[],dict(story='',moments=[],details=[])]
    k=get('song-0')
    assert k['available'] and k['duration']==76
    post=request(k,notes=notes,confirmed=True)
    admin.json(api,dict(post,confirmed=False),422)
    for fields in [dict(unknown='leak'),dict(recordedOn='2026-02-30'),dict(story='private@example.invalid'),
                   dict(story='<img>'),dict(story='https://example.org'),dict(story='word '*80),
                   dict(moments=[cue,cue]),dict(moments=[dict(cue,seconds=76)]),
                   dict(moments=[dict(cue,seconds=-1)]),dict(moments=[dict(cue,seconds=8.5)]),
                   dict(moments=[dict(cue,question='')]),dict(moments=[dict(cue,lyrics='hidden')])]:
        admin.json(api,dict(post,notes=dict(notes,**fields)),422)
    check(True,'hidden songs, draft releases, masters, invalid cues, unapproved fields and contact details are excluded')
    draft=admin.json(api,dict(post,action='draft'))['knowledge']
    assert not draft['live'] and view(site)[0]==[]
    admin.json(api,post,409)
    saved=admin.json(api,request(draft,notes=notes,confirmed=True))['knowledge']
    assert saved['current'] and saved['revision']==2
    first=view(site)[0]['song-0']
    assert first['story']==notes['story'] and first['moments']==notes['moments'][::-1]
    assert first['details']=={key:value for key,value in notes.items() if key not in ['story','moments']}
    k=admin.json(api,request(saved,'draft',notes=dict(story='Still private')))['knowledge']
    assert view(site)[0]['song-0']==first
    assert 'Still private' not in (site/'data/catalog.json').read_text()+str(Client(base).json('api/site-data.php'))
    catalog=site/'data/catalog.json'
    old=catalog.read_bytes()
    raw=json.loads(old);raw[0]['audio']='assets/audio/variable.mp3'
    catalog.write_text(json.dumps(raw))
    assert view(site)[0]==[] and not get('song-0')['current']
    admin.json(api,request(k,notes=notes,confirmed=True),409)
    catalog.write_bytes(old)
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("UPDATE media_links SET public_visible=0 WHERE entity_id='song-0'")
    assert view(site)[0]==[]
    with sqlite3.connect(site/'fixture.sqlite') as db:
        db.execute("UPDATE media_links SET public_visible=1 WHERE entity_id='song-0'")
    assert view(site)[0]['song-0']==first
    admin.json(api,request(k,'withdraw',confirmed=True))
    assert view(site)[0]==[] and get('song-0')['draft']['story']=='Still private'
    check(True,'public notes match the approved recording, stale edits conflict, later drafts stay private and unpublish takes effect immediately')


def browse(site,base,browser):
    page=browser.new_page(viewport={'width':1366,'height':940},service_workers='block')
    page.route('**/*',lambda r:r.continue_() if r.request.url.startswith(base+'/') else r.abort())
    page.set_default_timeout(9000)
    errors=[]
    page.on('pageerror',lambda e:errors.append(str(e)))
    csrf=page.request.get(base+'/api/auth.php').json()['csrf']
    assert page.request.post(base+'/api/auth.php',headers={'X-CSRF-Token':csrf},
        data={'action':'login','email':'artist@example.invalid','password':'fixture-only-password'}).ok
    page.goto(base+'/admin/?view=catalog&track=song-1')
    header=page.locator('#artistKnowledge summary')
    header.click()
    expect(page.locator('#akStatus')).to_have_text('No published notes')
    page.locator('[data-fact=story]').fill('Our first outdoor take.')
    page.locator('[data-fact=meaning]').fill('The storm represents change.')
    page.locator('#akMark').click()
    page.locator('[data-time]').fill('0:12')
    page.locator('[data-label]').fill('Percussion enters')
    page.locator('[data-question]').fill('How does the pulse change?')
    page.locator('#akDraft').click()
    expect(page.locator('#akMessage')).to_contain_text('Private draft saved')
    assert view(site)[0]==[]
    page.reload()
    header.click()
    expect(page.locator('[data-time]')).to_have_value('0:12')
    page.locator('[data-audition]').click()
    page.wait_for_function("()=>{const a=document.querySelector('#akAudio');return !a.paused&&a.currentTime>=12}")
    page.locator('#akAudio').evaluate('a=>a.pause()')
    expect(page.locator('#akPublish')).to_be_disabled()
    page.locator('#akApprove').check()
    page.locator('[data-fact=recordedAt]').fill('Arizona')
    expect(page.locator('#akApprove')).not_to_be_checked()
    page.locator('#akApprove').check()
    page.locator('#akPublish').click()
    expect(page.locator('#akMessage')).to_contain_text('Published for future')
    assert view(site)[0]['song-1']['moments'][0]['seconds']==12
    check(True,'Admin can save a private draft, audition a real timestamp and approve the edited notes for future messages')
    for width in (1366,390,320):
        page.set_viewport_size({'width':width,'height':860})
        assert page.evaluate("""()=>{
            const box=document.querySelector('#artistKnowledge');
            return box.scrollWidth<=box.clientWidth+1&&box.getBoundingClientRect().right<=innerWidth+1;
        }"""),width
        if os.getenv('SF_RUNWAY_CAPTURE'):
            page.locator('#artistKnowledge').screenshot(path=os.environ['SF_RUNWAY_CAPTURE']+'-artist-'+str(width)+'.png')
    page.once('dialog',lambda d:d.accept())
    page.locator('#akWithdraw').click()
    expect(page.locator('#akMessage')).to_contain_text('Unpublished')
    assert view(site)[0]==[] and not errors,errors
    check(True,'published notes withdraw without deleting the private draft and the mobile editor fits at 320px')
    page.close()


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp,sync_playwright() as pw:
        site=Path(tmp);seed(site)
        with server(site) as base:
            verify(site,base)
            browser=launch(pw,os.getenv('SF_BROWSER','chromium'))
            try:browse(site,base,browser)
            finally:browser.close()
        assert not re.search(r'PHP (?:Warning|Notice|Fatal error)',(site/'php.log').read_text())
