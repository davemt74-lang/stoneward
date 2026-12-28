const {test}=require('node:test'), assert=require('node:assert/strict');
const {chromium}=require('playwright');
const path=require('node:path');
test('Catalog inventory, exclusions, opt-in and stop on narrow and desktop screens',async()=>{
  const browser=await chromium.launch({executablePath:process.env.CHROMIUM_EXECUTABLE||undefined,args:['--no-sandbox']});
  try{
    for(const width of [360,1260]){
      const p=await browser.newPage({viewport:{width,height:900}});
      const errors=[];p.on('pageerror',err=>errors.push(err.message));
      await p.setContent('<main class="vpc"></main>');
      for(const file of ['vp3-connect.css','vp3-catalog-sync.css'])await p.addStyleTag({path:path.join(__dirname,'../admin/assets',file)});
      await p.evaluate(()=>{
        let version=0,mode='manual';
        window.last=[];
        window.STONEFELLOW_ADMIN_CONTEXT={
          esc:s=>s.replaceAll('<','&lt;'),
          api:async(url,body)=>{
            if(body.action!=='sync_inventory'&&body.version!==version)throw Error('stale UI');
            window.last.push(body.action);
            if(body.action==='sync_configure')mode=body.mode;
            return {mode,enabled:true,version:++version,review:body.action==='sync_preview'?'review':null,
              time:Date.now(),ready:0,selected:0,pending:0,failed:0,
              items:Array.from({length:32},(_,index)=>({id:'local'+index,title:'Demo '+index,
                mapping:{local_album:'Local release',local_number:32-index,local_key:'first',artist:'A sample artist',
                    album:'Provider release',album_id:9,artwork:'album',local_source:'song',track_number:32-index,changed:index===25},
                status:'Local only',eligible:true}))};
          }
        };
      });
      await p.addScriptTag({path:path.join(__dirname,'../admin/assets/vp3-catalog-sync.js')});
      await p.evaluate(()=>window.SFVP3CatalogSync.mount(document.querySelector('main'),{revision:2}));
      const click=k=>p.locator('[data-sync="'+k+'"]').first().click({timeout:2500});
      await click('refresh');await click('next');
      assert.equal(await p.locator('.vpsync-item').count(),12);
      await click('albums');
      assert.match(await p.locator('h4').first().innerText(),/Local release · 32 songs/);
      assert.match(await p.locator('.vpsync-item strong').first().innerText(),/Demo 31/);
      await p.locator('[data-filter]').selectOption('changed');
      assert.equal(await p.locator('.vpsync-item').count(),1);
      assert.match(await p.locator('.vpsync-item').first().innerText(),/VP3 album #9/);
      await p.locator('[data-filter]').selectOption('');
      await click('songs');
      await p.locator('[data-search]').fill('Demo 25');
      await click('inspect');assert.match(await p.locator('dialog').innerText(),/Demo 25/);await click('close');
      await p.locator('[data-mode]').selectOption('all');
      await p.locator('[data-exclude]').check();
      await click('preview');
      assert.equal(await p.locator('[data-sync=save]').isDisabled(),true);
      assert.match(await p.locator('[data-proposal]').innerText(),/31 eligible/);
      assert.ok(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
      await p.locator('[data-confirm]').check();
      for(const id of ['save','run','stop'])await click(id);
      assert.deepEqual(await p.evaluate(()=>window.last),['sync_inventory','sync_preview','sync_configure','sync_run','sync_configure']);
      assert.deepEqual(errors,[]);
      await p.close();
    }
  }finally{await browser.close()}
});
