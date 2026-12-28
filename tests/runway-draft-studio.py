"""Exercise approved narration, draft edits, catalog reuse and privacy with local providers."""
import json
import runpy
import tempfile
from pathlib import Path

formats = runpy.run_path(str(Path(__file__).with_name('runway-formats.py')))
studio, check, cli, Client, server, calls, script, poll = [
    formats[k] for k in ('studio','check','cli','Client','server','calls','script','poll_admin')]
accounting = formats['accounting']
catalog = 'admin/api/runway-catalog.php'
draft = dict(action='personal_draft',source='default',track='song-0')
new = dict(topic='question', tone='curious', intensity='expressive', camera='arc', variety='high', sourcing='new')
name = formats['first'] + ', '
short = 'which moment would you play again for a friend?'
long = ('draw a line in the water and it disappears almost as soon as you lift your hand. '
        'Would you like to keep it there for a while, or let it go?')
motion = 'A camera tracks sideways past the ripples, coming to rest on the far shore.'
assert len(long.split()) == 31


def start(j, action='personal_start'):
    return dict(action=action, id=j['id'], revision=j['revision'], take=j['take'], confirmed=True)


def edit(j, **updates):
    return dict(action='personal_edit', id=j['id'], revision=j['revision'], line=j['line'], prompt=j['prompt']) | updates


def verify(site, base):
    admin, other = Client(base), Client(base)
    admin.login('artist')
    other.login('listener')
    admin.json(studio, formats['messages']['settings'])
    def job(body):
        return admin.json(studio, body)['job']
    def usage():
        return admin.json(studio)['studio']['reserved']
    def paid():
        return [(p,b) for p,b in calls(site) if b]
    script['answer'](site,openai=dict(lines=[long,long.replace('almost','just')],topic='humor'))
    old = job(dict(**draft,format='fifteen',direction=new))
    assert old['performance']['topic']=='question' and old['line']==name+long
    assert old['seconds']==10 and old['loop'] and old['estimatedSeconds']==14 and old['stages']
    for updates in (dict(line='Wrong, invalid name'),dict(line=name+'a'*300),dict(prompt='https://remote.invalid'),
                    dict(prompt='short'),dict(revision=-1)):
        admin.json(studio,edit(old,**updates),422)
    other.json(studio,edit(old),403)
    revised = job(edit(old, line=old['line'].replace('almost','just'),prompt=motion))
    assert revised['revision']==1 and revised['line']!=old['line'] and revised['prompt']==motion
    for request in [start(old),edit(old),start(old,'personal_voice'),dict(start(revised,'personal_voice'),take=1)]:
        admin.json(studio, request, 422)
    assert not calls(site) and usage()==0
    check(True,'private edits validate identity, bounds and exact revisions without any Runway requests')
    preview = start(revised,'personal_voice')
    pending = job(preview)
    assert pending['previewing'] and pending['state']=='pending'
    admin.json(studio,edit(revised),422)
    assert job(preview)['state']=='pending'
    ready=poll(site,admin,pending)
    assert ready['state']=='draft' and ready['cost']==50 and ready['previewAudio']
    url=ready['previewAudio'].removeprefix('../')
    code, headers, data = admin.get(url)
    assert code==200 and data and 'no-store' in headers['Cache-Control'] and other.get(url)[0]==404
    assert len(paid())==1 and paid()[0][0]=='text_to_speech' and paid()[0][1]['promptText']==revised['line']
    assert usage()==revised['voiceCost']
    admin.json(studio,preview,422)
    current=job(edit(ready,prompt=motion+' Clouds move.'))
    assert current['cost']==50 and current['previewAudio']!=ready['previewAudio'] and admin.get(url)[0]==404
    request=start(current)
    final=poll(site,admin,job(request))
    assert final['state']=='ready' and final['line']==current['line'] and admin.get(final['audio'][3:])[2]==data
    assert job(request)==final and usage()==revised['voiceCost']+50
    assert len(paid())==2 and paid()[1][0]=='image_to_video' and paid()[1][1]['promptText']==current['prompt']
    assert old['line'] not in json.dumps(admin.json(accounting['debug'])['report'])
    check(True,'a voice-only preview is private and a prompt edit preserves the reviewed recording for the final video')
    admin.json(studio,dict(action='personal_remove',id=final['id']))
    script['answer'](site, openai=dict(lines=[short,long],topic='question'))
    j=job(dict(**draft,format='dynamic',direction=new))
    assert j['seconds']==5 and j['cost']==25+j['voiceCost'] and j['estimatedSeconds']<=5
    j=poll(site,admin,job(start(j,'personal_voice')))
    oldurl=j['previewAudio'][3:]
    admin.json(studio,dict(action='personal_take', id=j['id'],take=1),422)
    j=job(dict(action='personal_take', id=j['id'],take=1,revision=j['revision']))
    assert 'previewAudio' not in j and admin.get(oldurl)[0]==404 and j['line']==name+long
    assert j['seconds']==10 and j['cost']==50+j['voiceCost']
    j=poll(site,admin,job(start(j,'personal_voice')))
    j=poll(site,admin,job(start(j)))
    assert j['state']=='ready' and paid()[-1][1]['duration']==10 and paid()[-2][1]['promptText']==name+long
    admin.json(catalog,dict(action='save',id=j['id']))
    admin.json(studio,dict(action='personal_remove',id=j['id']))
    check(True,'a dynamic take change recalculates duration, revokes the old preview and renders the chosen script')
    script['answer'](site, openai=dict(lines=[long],topic='question'))
    j=job(dict(**draft,format='fifteen',direction=new | {'sourcing':'reuse'}))
    assert j['reused'] and j['canRender'] and j['cost']==j['voiceCost'],j
    admin.json(studio,edit(j,prompt=motion),422)
    j=poll(site,admin,job(start(j,'personal_voice')))
    assert j['cost']==0
    prior=(usage(),len(calls(site)))
    done=job(start(j))
    assert done['state']=='ready' and done['reused'] and prior==(usage(),len(calls(site)))
    assert admin.get(done['video'][3:])[0]==200 and other.get(done['video'][3:])[0]==404
    admin.json(catalog,dict(action='save',id=done['id']))
    assert len(admin.json(catalog)['studio']['catalog'])==2
    check(True,'a compatible private catalog shot and preview combine without a second charge or a new provider request')
    assert 'PHP Warning' not in (site/'php.log').read_text()


def verify_rejection(site, base):
    admin=Client(base)
    admin.login('artist')
    script['answer'](site,openai=dict(lines=[long],topic='question'))
    accounting['responses'](site,failure='text_to_speech',code=429)
    j=admin.json(studio,dict(**draft,format='fifteen',direction=new))['job']
    rejected=admin.json(studio,start(j,'personal_voice'))['job']
    assert rejected['state']=='failed' and 'previewAudio' not in rejected
    accounting['totals'](admin,0,0,j['voiceCost'])
    check(True,'rejected preview submission restores the daily slot and the exact speech reservation')


if __name__=='__main__':
    for test in (verify,verify_rejection):
        with tempfile.TemporaryDirectory() as tmp:
            path=Path(tmp)
            formats['prepare'](path,rejected=test is verify_rejection)
            with server(path) as base:
                test(path,base)
