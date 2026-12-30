"""Move a disposable path-scoped Stoneward installation and its genuine issue register.
Run from two sibling checkouts with PHP 8.4/SQLite, FFmpeg and Node 24.
"""
import hashlib
import json
import os
from pathlib import Path
import runpy
import shutil
import sqlite3
import subprocess
import tempfile
from unittest.mock import patch

SITE = Path(__file__).resolve().parents[1]
WORKER = Path(os.environ.get('VP3_BUILDER_WORKER', SITE.parent/'software/tools/vp3m/build-edition.mjs'))
fixture = runpy.run_path(str(SITE/'tests/vp3-builder-stoneward.py'))
stream, action, update = (fixture[k] for k in ('stream', 'action', 'update'))


def admin(base, user='artist'):
    c = stream['Client'](base)
    c.login(user)
    return c


def merchant(site, *args, reject=False):
    p = subprocess.run(['php', site/'tools/vp3-builder-merchant.php', *args], capture_output=True, text=True)
    assert (p.returncode != 0) == reject, (args[0], p.stderr[:200])
    return None if reject else json.loads(p.stdout)


def change(site, *args):
    report = merchant(site, 'plan', *args)
    result = merchant(site, 'apply', report['review'], *args)
    assert result['applied'] and result['inventory'] == report['inventory']
    merchant(site, 'apply', report['review'], *args, reject=True)
    return result['inventory']


def open_gift(base, unit, saved, code='', preflight=False):
    # Only public keys and challenge replies travel to the issuer. The guest
    # profile stays in a disposable process outside both document roots.
    guest = stream['Client'](base)

    def post(data):
        status, _, raw = guest.get('vp3-claim.php', {'X-VP3-Claim':'private-test',
            'Content-Type':'application/json'}, 'POST', json.dumps(data).encode())
        assert status == 200, (status, raw[:96])
        return json.loads(raw)

    def node(js, stdin=''):
        return subprocess.run(['node', '--input-type=module', '-e', """
            import {createGuest,recoverGuest,answerGuest} from './assets/vp3m-guest.mjs';
            import {readFileSync as read,writeFileSync as write,existsSync as exists} from 'node:fs';
            const filename=process.argv[1]
            if(!exists(filename)){
                const g=await createGuest()
                write(filename,JSON.stringify([Array.from(g.backup),g.secret]),{mode:0o600})
            }
            const [backup,secret]=JSON.parse(read(filename))
            const guest=await recoverGuest(Uint8Array.from(backup),secret)
        """+js, saved], input=json.dumps(stdin), capture_output=True, text=True, cwd=SITE, check=True).stdout.strip()

    profile = json.loads(node('const {recipient,listener,version}=guest; console.log(JSON.stringify({recipient,listener,version}))'))
    ref = dict(unit=unit, code=code)
    request = post(dict(action='challenge', **ref, **profile))
    proof = node("console.log(await answerGuest(guest,JSON.parse(read(0,'utf8'))))", request['challenge'])
    delivery = post(dict(action='confirm', **ref, answer=proof, nonce=request['nonce'], confirmed=True, saved=True))
    if preflight:
        assert delivery['preflight']
        return
    status, _, raw = guest.get('vp3-claim.php?unit='+unit+'&name=media.vp3')
    assert status == 200 and hashlib.sha256(raw).hexdigest() == delivery['digest']
    return delivery['digest']


def provision(base, owner):
    c = admin(base)
    ref = action(c, 'library')['items'][0]['id']
    draft = action(c, 'create', dict(request='1'*32, kind='single', title='Test'))['draft']
    draft = update(c, 'import', draft, ref=ref, name='Test')
    sid = draft['tracks'][0]['source']
    draft = update(c, 'prepare', draft, source=sid)
    draft = update(c, 'build', draft, rights=True, approved={sid:draft['files'][sid]['preview']['digest']})
    draft = update(c, 'freeze', draft, digest=draft['candidate']['digest'], confirm=True)
    ids = dict(id=draft['id'], edition=draft['editions'][0]['edition'])
    offer = action(c, 'dispatch', ids)
    assert not offer['productionSales'] and offer['sell'] and offer['manufacture']
    action(c, 'production', dict(**ids, action='create', kind='qr', quantity=4, request='2'*32, approved=True))
    order = action(c, 'orders', dict(**ids, action='reserve', request='3'*32,
        lines=[dict(quantity=1, recipient='gift', kind='digital')]))['order']
    gift = order['units'][0]
    open_gift(base, gift['id'], owner, gift['setup'].split('#')[1], True)
    order = action(c, 'orders', dict(**ids, action='simulate', order=order['id'], result='cleared'))['order']
    digest = open_gift(base, gift['id'], owner, order['units'][0]['code'])
    assert order['units'][0]['recipient']=='gift'
    return ids, offer['offer'], order['id'], gift['id'], digest


def identity(register):
    with sqlite3.connect(register/'dispatch-test.sqlite') as db:
        return [db.execute(q).fetchall() for q in [
            'SELECT store,edition,offer FROM sealed_offers ORDER BY store,edition',
            'SELECT * FROM test_orders ORDER BY id', 'SELECT * FROM units ORDER BY id',
            'SELECT * FROM file_ids ORDER BY file_id', 'SELECT * FROM deliveries ORDER BY unit',
            'SELECT * FROM test_positions ORDER BY unit']]


def verify(base, user, seeded, owner, register, snapshot):
    ids, offer, order, unit, digest = seeded
    c=admin(base,user)
    assert action(c, 'list')['drafts'][0]['id']==ids['id']
    actual=action(c,'dispatch',ids)
    assert not actual['productionSales'] and actual['offer']==offer
    if user=='listener':
        # Earlier grants and operator-private masters never transfer.
        assert not actual['sell'] and not actual['manufacture']
        assert not action(c, 'library')['items']
    row=action(c, 'orders', dict(action='get', order=order, **ids))['order']
    assert row['id']==order and row['settled'] and row['units'][0]['id']==unit
    assert row['units'][0]['recipient']=='gift' and row['units'][0]['state']=='claimed'
    assert open_gift(base, unit, owner)==digest
    assert identity(register)==snapshot


def move(site, target):
    shutil.copytree(site,target)
    (target/'config/database.php').write_text("<?php return ['driver'=>'sqlite','path'=>__DIR__.'/../fixture.sqlite'];")
    return target


def test(home):
    owner=home/'owner'
    register=home/'issuer'
    env=dict(VP3_DISPATCH_STORAGE=str(register),VP3_DISPATCH_SITE='stoneward-smoke',
        VP3_DISPATCH_MODE='private-test',VP3_DISPATCH_ORIGIN='http://127.0.0.1',
        VP3_DISPATCH_SELLERS='stoneward:1', VP3_DISPATCH_MAKERS='stoneward:1',
        VP3_DISPATCH_WORKER=str(WORKER.with_name('dispatch.mjs')))
    with patch.dict(os.environ,env),fixture['serve'](publishers='1,2') as (site,base):
        # Rehearse upgrading the historical host. The real Builder, issuer,
        # worker, recipient proof, orders and payment simulator stay intact.
        adapter=site/'includes/vp3-builder-host.php'
        current=adapter.read_text()
        legacy=current.replace('$merchant=sf_builder_merchant($user);',
            "$merchant=['scope'=>sf_builder_hash([SF_ROOT,$owner,$user['created_at']]),'sellerActor'=>(string)$owner];")
        legacy=legacy.replace(" && sf_builder_merchant_current($user,$merchant)",'')
        assert legacy!=current
        adapter.write_text(legacy)
        seeded=provision(base,owner)
        snapshot=identity(register)
        assert len(snapshot[1])==1 and len(snapshot[2])==5 and len(snapshot[4])==1
        adapter.write_text(current)
        old=admin(base)
        action(old,'list',expect=409)
        args=['adopt','1',str(site)]
        merchant(site,'plan','adopt','1',str(home),reject=True)
        merchant(site,'apply','0'*64,*args,reject=True)
        inventory=change(site,*args)
        assert inventory['orders']==1 and inventory['units']==5 and inventory['offers']==1
        assert inventory['seller']==seeded[1]['seller']
        verify(base,'artist',seeded,owner,register,snapshot)
        print('PASS one-time legacy enrollment, exact frozen seller and issued gift, four QR slots')
        change(site,'rollback')
        action(old,'list',expect=409)
        assert identity(register)==snapshot
        change(site,*args)
        # Copy a quiescent site, vault and test issuer. The old host receives no further traffic.
        target=move(site,home/'moved')
        new_register=home/'restored-issuer'
        shutil.copytree(register,new_register)
        vault=home/'restored-vault'
        shutil.copytree(Path(os.environ['VP3_BUILDER_STORAGE']),vault)
        with patch.dict(os.environ,VP3_DISPATCH_STORAGE=str(new_register),VP3_BUILDER_STORAGE=str(vault)):
            with stream['server'](target) as url:
                verify(url,'artist',seeded,owner,new_register,snapshot)
                merchant(target,'plan','transfer','1','2',reject=True)
                with sqlite3.connect(target/'fixture.sqlite') as db:
                    db.execute("UPDATE users SET role='admin' WHERE id=2")
                assert merchant(target,'status','1')['inventory']==inventory
                first=admin(url)
                incoming=admin(url,'listener')
                assert not action(incoming,'list')['drafts']
                action(incoming,'open&id='+seeded[0]['id'],expect=404)
                plan=merchant(target,'plan','transfer','1','2')
                with sqlite3.connect(target/'fixture.sqlite') as db:
                    db.execute("UPDATE users SET created_at='different' WHERE id=2")
                merchant(target,'apply',plan['review'],'transfer','1','2',reject=True)
                with sqlite3.connect(target/'fixture.sqlite') as db:
                    db.execute("UPDATE users SET created_at='now' WHERE id=2")
                handover=change(target,'transfer','1','2')
                assert handover==inventory
                assert merchant(target,'status','2')['inventory']==inventory
                action(first,'list',expect=403)
                verify(url,'listener',seeded,owner,new_register,snapshot)
                second=admin(url,'listener')
                with sqlite3.connect(target/'fixture.sqlite') as db:
                    db.execute("UPDATE users SET role='user' WHERE id=2")
                action(second,'list',expect=403)
                assert open_gift(url,seeded[3],owner)==seeded[4]
                change(target,'rollback')
                verify(url,'artist',seeded,owner,new_register,snapshot)
                print('PASS relocated site, separate authorized admin change, role loss, rollback and owner redelivery')
            again=move(target,home/'twice')
            for single in [dict(VP3_DISPATCH_SITE='another'),dict(VP3_DISPATCH_STORAGE=str(home/'wrong-register')),
                           dict(VP3_BUILDER_STORAGE=str(home/'wrong-vault'))]:
                with patch.dict(os.environ,single),stream['server'](again) as url:
                    action(admin(url),'list',expect=409)
            with stream['server'](again) as url:
                verify(url,'artist',seeded,owner,new_register,snapshot)
                with sqlite3.connect(again/'fixture.sqlite') as db:
                    db.execute("UPDATE users SET role='admin' WHERE id=2")
                prior=admin(url,'listener')
                assert not action(prior,'list')['drafts']
                action(prior,'create',dict(request='c'*32,kind='single',title='Unrelated'))
                merchant(again,'plan','transfer','1','2',reject=True)
                assert action(prior,'list')['drafts'][0]['title']=='Unrelated'
                final=move(again,home/'fresh-relocated')
                with stream['server'](final) as later:
                    assert action(admin(later,'listener'),'list')['drafts']==action(prior,'list')['drafts']
                    verify(later,'artist',seeded,owner,new_register,snapshot)
            assert identity(register)==snapshot
            print('PASS second relocation, wrong vault/site/issuer rejected, same order, stock, files and recipient')


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as home:
        test(Path(home))
