"""Exercise the streaming enrollment path on an isolated site. No external payment or email."""
import hashlib
import hmac
import json
import os
from pathlib import Path
import re
import runpy
import shutil
import sqlite3
import tempfile
import time

from playwright.sync_api import expect, sync_playwright

f = runpy.run_path(str(Path(__file__).with_name('live-streaming.py')))
seed, cli, server, Client, launch, check = (f[k] for k in ('seed','cli','server','Client','launch','check'))
catalog = 'api/plans.php?entry=live_streaming'
user_email = 'plans@example.invalid'
password = 'only-for-testing'
provider = 'https://checkout.example.invalid/'
secret = 'local-fixture-webhook'


def shot(page, name):
    if os.getenv('SF_PLAN_SHOTS'):
        page.screenshot(path=str(Path(os.environ['SF_PLAN_SHOTS'])/(name+'.png')))


def setup(site, base):
    # Replace only outbound HTTP in the throwaway copy. The production checkout,
    # session handling, Stripe field construction, signature check and ledger run.
    billing = site/'api/billing.php'
    source = billing.read_text()
    start = source.index('$body=http_build_query(', source.index('function sf_http_form_request('))
    end = source.index('function sf_stripe_request(', start)
    billing.write_text(source[:start]+"""
    if($method==='GET'&&str_ends_with($url,'/prices/price_club')){
        return ['active'=>true,'livemode'=>false,'id'=>'price_club','currency'=>'usd',
            'unit_amount'=>995,'recurring'=>['interval'=>sf_meta_get('mock_interval','month'),
            'interval_count'=>1,'usage_type'=>'licensed']];
    }
    if($method==='POST'&&in_array($url,['https://api.stripe.com/v1/checkout/sessions','https://api.stripe.com/v1/billing_portal/sessions'],true)){
        $type=isset($fields['customer'])?'portal':'checkout';
        $keys=array_values(array_filter($headers,fn($h)=>str_starts_with($h,'Idempotency-Key: ')));
        file_put_contents(SF_ROOT.'/'.$type.'.json',json_encode([$fields,$keys]));
        return ['id'=>'session_fixture','url'=>'https://checkout.example.invalid/'.$type];
    }
    throw new RuntimeException('Unexpected outbound provider call.');
}
"""+source[end:])
    admin = Client(base)
    admin.login('artist')
    cli(site, "sf_db()->exec('UPDATE subscription_packages SET is_public=0');")
    if os.getenv('SF_TEST_WORDMARK'):
        shutil.copy(os.environ['SF_TEST_WORDMARK'], site/'assets/images/wordmark.png')
        cli(site,"sf_meta_set('site.media_logo','assets/images/wordmark.png');")
    guest = Client(base)
    check(guest.json(catalog)['plans']==[], 'empty public plan catalog supported')
    def create(name,cents,**fields):
        body={'name':name,'slug':name.lower().replace(' ','-'),'monthly_price_cents':cents,
              'is_public':True,'is_active':True,**fields}
        return int(admin.json('admin/api/packages.php',body)['package']['id'])
    free=create('Listener',0,description='Save favorites and listen on any device.',features=['Personal playlists','Listening history'])
    paid=create('Backstage',995,monthly_tokens=30000,is_featured=True,provider_price_id='price_club',
                description='Go behind the songs and explore the archive.',features=['Behind the music'],
                membership_enabled=True,membership_benefits={'vip_access':True,'merch_discount_percent':15})
    higher=create('Studio',1995,monthly_tokens=75000,trial_days=7,trial_tokens=1200,
                  description='Dive into studio sessions and unreleased work.',features=['Studio notes','Early mixes'])
    hidden=create('Hidden',100,is_public=False)
    create('Paused',100,is_active=False)
    response=guest.json(catalog)
    check([x['id'] for x in response['plans']]==[free,paid,higher] and 'provider_price_id' not in str(response)
          and response['account'] is None, 'Admin publication rules and no provider identifiers on streaming plan cards')
    guest.json('api/subscription.php',{'action':'choose_package','package_id':paid},401)
    for key,cents in [(hidden,100),(paid,999)]:
        guest.json('api/auth.php',{'action':'register','entry':'streaming_plans','plan_id':key,
                   'monthly_price_cents':cents,'display_name':'Guest','email':user_email,'password':password,'confirm':password},409)
    check(True,'guest checkout, hidden plan and stale registration blocked')
    return free,paid,higher


def webhook(base,key,name,body):
    stamp=str(int(time.time()))
    payload=json.dumps({'id':key,'type':name,'data':{'object':body}}).encode()
    sig=hmac.new(secret.encode(), stamp.encode()+b'.'+payload,hashlib.sha256).hexdigest()
    code,_,data=Client(base).get('api/billing-webhook.php',
        {'Stripe-Signature':'t='+stamp+',v1='+sig,'Content-Type':'application/json'},'POST',payload)
    assert code==200, data[:120]


def confirm_payment(base,uid,pid):
    meta={'stonefellow_user_id':str(uid),'stonefellow_package_id':str(pid)}
    binding={'customer':'cus_fixture','subscription':'sub_fixture','metadata':meta}
    webhook(base,'evt_checkout','checkout.session.completed',
            {**binding,'id':'cs_fixture','mode':'subscription','payment_status':'paid'})
    start=int(time.time())-120
    invoice={**binding,'id':'in_fixture','status':'paid','amount_paid':995,'currency':'usd',
             'billing_reason':'subscription_create','lines':{'data':[{'type':'subscription',
             'price':{'id':'price_club'},'period':{'start':start,'end':start+2592000}}]}}
    for _ in range(2):
        webhook(base,'evt_paid','invoice.paid',invoice)
    webhook(base,'evt_alias','invoice.payment_succeeded',invoice)


def run(site,base,browser,engine):
    free,paid,higher=setup(site,base)
    errors=[]
    p=browser.new_page(service_workers='block',has_touch=True,viewport={'width':1536,'height':960},color_scheme='dark')
    p.set_default_timeout(9000)
    p.on('pageerror',lambda e:errors.append(str(e)))
    p.route(provider+'**',lambda r:r.fulfill(content_type='text/html',body='Fixture checkout'))
    p.goto(base)
    p.wait_for_selector('#hero')
    expect(p.locator('#rail [data-action=create]')).to_have_count(1)
    assert p.locator('#rail [data-action=create]').inner_text().strip()==''
    if os.getenv('SF_TEST_WORDMARK'):
        p.wait_for_selector('.brand.mono-wordmark')
        assert p.evaluate("""() => {
          const el=document.querySelector('.brand img'),box=el.getBoundingClientRect();
          const c=document.createElement('canvas'); c.width=el.naturalWidth;c.height=el.naturalHeight;
          const ctx=c.getContext('2d');ctx.drawImage(el,0,0);
          const d=ctx.getImageData(0,0,c.width,c.height).data;
          let first=c.width;
          for(let n=0;n<d.length;n+=4)if(d[n]>150)first=Math.min(first,(n/4)%c.width);
          return Math.abs(box.left+box.width*first/c.width-document.querySelector('#rail .i-home').getBoundingClientRect().left-2)<3;
        }""")
    p.click('#rail [data-go=albums]')
    p.locator('#content [data-go=album]').first.click()
    shot(p,engine+'-album')
    p.click('#rail [data-action=create]')
    expect(p.locator('#playlist')).to_be_visible()
    p.click('#sheet [data-action=close]')
    p.click('#play')
    p.wait_for_function("document.querySelector('audio').currentTime>0.1")
    p.evaluate("""window.song=document.querySelector('audio');window.restarted=false;
        for(const key of ['pause','emptied','loadstart'])song.addEventListener(key,()=>window.restarted=true);""")
    p.click('#rail a[href="?view=plans"]')
    expect(p.locator('.plan-grid .plan-card')).to_have_count(3)
    expect(p.locator('#pricing')).to_contain_text('$9.95')
    expect(p.locator('#pricing')).to_contain_text('30,000')
    expect(p.locator('#pricing')).to_contain_text('15% off')
    shot(p,engine+'-plans')
    p.go_back()
    expect(p.locator('#content .detail')).to_be_visible()
    p.go_forward()
    expect(p.locator('.plan-grid')).to_be_visible()
    check(p.evaluate("song===document.querySelector('audio')&&!song.paused&&!window.restarted"),
          engine+' sidebar +, public price and perks, back and forward retain current playback')
    p.set_viewport_size({'width':390,'height':844})
    p.tap('#profile')
    p.tap('#sheet [data-mode=day]')
    p.locator('#sheet a.plans-link[data-go="plans"]').tap()
    expect(p.locator('.plan-grid')).to_be_visible()
    p.tap('[data-action=menu]')
    expect(p.locator('#sheet [data-action=create]')).to_have_count(1)
    p.locator('#sheet a.plans-link[data-go="plans"]').tap()
    expect(p.locator('.plan-grid')).to_be_visible()
    shot(p,engine+'-phone')
    for width in [320,390,414,768,971,1024,1440]:
        p.set_viewport_size({'width':width,'height':844})
        assert p.evaluate("document.documentElement.scrollWidth<=innerWidth"), width
    p.set_viewport_size({'width':390,'height':844})
    p.tap(f'[data-plan="{paid}"] .accent')
    expect(p.locator('.plan-step')).to_contain_text('Create your account')
    assert p.url.endswith('?view=plans&plan='+str(paid))
    shot(p,engine+'-review')
    p.tap('[data-plan-action=register]')
    expect(p.locator('#auth')).to_contain_text('Backstage')
    p.fill('#auth [name=display_name]','Listener')
    p.fill('#auth [name=email]',user_email)
    for name in ('password','confirm'):
        p.fill('#auth [name='+name+']',password)
    p.tap('#auth [type=submit]')
    expect(p.locator('.plan-step')).to_contain_text('Verify your email')
    expect(p.locator('.plan-step')).to_contain_text('Email delivery is unavailable')
    p.tap('[data-plan-action=resend]')
    expect(p.locator('.plan-status')).to_contain_text('wait')
    def row(sql):
        with sqlite3.connect(site/'fixture.sqlite') as conn:
            return conn.execute(sql).fetchone()
    uid=row("SELECT id FROM users WHERE email='plans@example.invalid'")[0]
    unconfirmed=row(f'SELECT package_id,status FROM user_subscriptions WHERE user_id={uid}')
    assert unconfirmed==(paid,'pending_payment')
    assert row(f'SELECT count(*) FROM token_ledger WHERE user_id={uid}')[0]==0
    link=re.search(r'https?://[^\s]+',row(f"SELECT body_text FROM transactional_email_outbox WHERE user_id={uid} AND kind='email_verification'")[0]).group()
    assert link.startswith(base+'/?view=plans&plan='+str(paid)+'#verify=')
    check(True,engine+' mobile registration retained package, respected resend cooldown and granted no paid tokens')
    def post(amount):
        return p.evaluate("""async ([pid,cents])=>{
           const info=await fetch('api/plans.php?entry=live_streaming').then(r=>r.json());
           const response=await fetch('api/subscription.php',{method:'POST',headers:{
              'Content-Type':'application/json','X-CSRF-Token':info.csrf},body:JSON.stringify({
                entry:'live_streaming',action:'choose_package',package_id:pid,monthly_price_cents:cents})});
           return [response.status,await response.json()];
        }""",[paid,amount])
    assert post(995)[0]==422
    if engine=='webkit':
        # Open the email on an independent device, with no cookies from registration.
        p.close()
        p=browser.new_page(service_workers='block',has_touch=True,viewport={'width':414,'height':896})
        p.set_default_timeout(9000)
        p.on('pageerror',lambda e:errors.append(str(e)))
        p.route(provider+'**',lambda r:r.fulfill(content_type='text/html',body='Fixture checkout'))
        p.goto(link)
        expect(p.locator('.plan-step')).to_contain_text('Email verified')
        p.tap('[data-plan-action=login]')
        p.fill('#auth [name=email]',user_email)
        p.fill('#auth [name=password]',password)
        p.tap('#auth [type=submit]')
        check(True,'email opened on a second device and sign-in resumed the same plan')
    else:
        p.goto(link)
    expect(p.locator('.plan-step')).to_contain_text('Checkout unavailable')
    assert '#' not in p.url and post(995)[0]==422
    assert row(f'SELECT count(*) FROM token_ledger WHERE user_id={uid}')[0]==0
    check(True,engine+' verified link returns to selected package, no silent simulated subscription')
    cli(site,"""sf_billing_settings_save(['provider'=>'stripe','mode'=>'test','stripe_enabled'=>true,
        'stripe_secret_key'=>'local-fixture','stripe_webhook_secret'=>'local-fixture-webhook']);""")
    p.reload()
    expect(p.locator('.plan-step')).to_contain_text('Stripe test mode')
    assert post(1)[0]==422
    cli(site,"sf_meta_set('mock_interval','year');")
    p.tap('[data-plan-action=checkout]')
    expect(p.locator('.plan-status')).to_contain_text('does not match')
    assert not (site/'checkout.json').exists()
    cli(site,"sf_meta_set('mock_interval','month');")
    p.tap('[data-plan-action=checkout]')
    p.wait_for_url(provider+'checkout')
    fields,headers=json.loads((site/'checkout.json').read_text())
    assert fields['mode']=='subscription' and fields['line_items[0][price]']=='price_club'
    assert fields['metadata[stonefellow_package_id]']==str(paid) and fields['client_reference_id']==str(uid)
    assert headers[0].startswith('Idempotency-Key: sf-plan-')
    check(True,engine+' mismatched amount and annual price rejected, matching monthly offer creates a hosted checkout')
    p.goto(fields['cancel_url'])
    expect(p.locator('.plan-status')).to_contain_text('Checkout canceled')
    p.goto(fields['success_url'])
    expect(p.locator('.plan-step')).to_contain_text('Waiting for confirmation')
    assert row(f'SELECT count(*) FROM token_ledger WHERE user_id={uid}')[0]==0
    expect(p.locator('#rail .agent-link')).to_have_count(0)
    confirm_payment(base,uid,paid)
    if engine=='webkit':
        p.tap('[data-plan-action=refresh]')
    expect(p.locator('.plan-step')).to_contain_text('Your plan is active',timeout=11000)
    expect(p.locator('#rail .agent-link')).to_have_count(1)
    assert row(f"SELECT COUNT(*),SUM(delta) FROM token_ledger WHERE user_id={uid} AND entry_type='monthly_grant'")==(1,30000)
    check(True,engine+' payment return grants nothing, signed test invoice and duplicate deliveries credit exactly one month')
    p.tap('#profile')
    p.locator('#sheet a.plans-link[data-go="plans"]').tap()
    p.tap('[data-plan-action=portal]')
    p.wait_for_url(provider+'portal')
    portal,_=json.loads((site/'portal.json').read_text())
    assert portal['customer']=='cus_fixture' and portal['return_url']==base+'/?view=plans'
    check(not errors,engine+' existing customer routes to the billing portal without a new subscription')
    p.close()
    for pid,expected,title in [(free,'active','Listener'),(higher,'trialing','Studio')]:
        guest=browser.new_page(service_workers='block')
        guest.set_default_timeout(8500)
        guest.goto(base+'/?view=plans&plan='+str(pid))
        expect(guest.locator('.plan-step')).to_contain_text('Create your account')
        guest.click('#profile')
        guest.click('#auth [data-action=register]')
        expect(guest.locator('#auth')).to_contain_text(title)
        guest.fill('#auth [name=display_name]','Member')
        guest.fill('#auth [name=email]',title.lower()+'-new@example.invalid')
        for name in ('password','confirm'):
            guest.fill('#auth [name='+name+']',password)
        guest.click('#auth [type=submit]')
        expect(guest.locator('.plan-card small')).to_contain_text('Current plan' if expected=='active' else 'Your trial')
        account=guest.request.get(base+'/'+catalog).json()['account']
        assert (account['plan'],account['status'])==(pid,expected)
        expect(guest.locator('#rail .agent-link')).to_have_count(int(expected=='trialing'))
        if expected=='trialing':
            assert row("SELECT sum(delta) FROM token_ledger WHERE user_id="+str(account['id']))[0]==1200
        guest.close()
    check(True,engine+' free signup and configured trial via profile carry the right plan and grant only trial tokens')


if __name__=='__main__':
    with sync_playwright() as pw:
        for engine in (['chromium','webkit'] if os.getenv('SF_WEBKIT')=='1' else ['chromium']):
            with tempfile.TemporaryDirectory() as tmp:
                site=Path(tmp)
                seed(site)
                with server(site) as base:
                    b=launch(pw,engine)
                    try:
                        run(site,base,b,engine)
                    finally:
                        b.close()
