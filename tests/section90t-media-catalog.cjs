'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const root=path.resolve(__dirname,'..');
const read=p=>fs.readFileSync(path.join(root,p),'utf8');
const gallery=read('admin/assets/media.js');
const scanner=read('admin/assets/admin.js');
const intake=read('admin/api/media-catalog.php');
const publish=read('api/media-catalog-intake.php');
const privateScan=read('admin/api/scan-private.php');
const quote=read('api/bootstrap.php');
const catalog=read('admin/api/catalog.php');
const publicPlayer=read('assets/js/app.js');
const vinyl=read('api/vinyl-print-licenses.php');
const transfer=read('api/kunaki-media-transfer.php');

assert(gallery.includes('data-media-add-catalog')&&gallery.includes('Add to Catalog')&&gallery.includes('In Catalog'),
  'Each MP3/WAV asset offers one Add to Catalog or existing Catalog action.');
assert(gallery.includes('name="template_id"')&&gallery.includes('name="digital_price"')&&!gallery.includes('name="auto_publish"'),
  'Library review supports a template and a digital price with no automatic publication.');
assert(gallery.includes('name="rights_confirmed" required')&&gallery.includes('[data-media-rights]')
  &&gallery.includes('consent?.checked')&&gallery.includes("action:'publish_asset'"),
  'Both raw files and complete songs require explicit rights approval.');
assert(scanner.includes('data-g-template=')&&scanner.includes('data-g-price=')&&!scanner.includes('data-g-auto=')&&!scanner.includes('data-g-rights='),
  'Scanned songs keep their template and price without publication controls.');
assert(scanner.includes('Upload to Media Library')&&scanner.includes('podEligible:false')&&scanner.includes("api('scan-private.php'")
  &&privateScan.includes("'publication'=>'not_published'")&&!privateScan.includes('sf_media_catalog_publish_draft('),
  'Folder import can only save to Media Library.');
assert(scanner.includes("api('media-catalog.php',{action:'review_publish_draft'")
  &&intake.includes("if($action==='review_publish_draft')")
  &&intake.includes('sf_media_catalog_publish_draft($owner,$key,')
  &&gallery.includes("api('media-catalog.php',input)"),
  'Both Media Library and folder intake use the same authoritative Catalog writer after review.');
assert(privateScan.includes("$metadata['price']=round")&&privateScan.includes("'payload_hash'=>$result['draft']['payload_hash']"),
  'Folder draft retains validated price and exact revision for optional publication.');
assert(intake.includes('sf_admin_require_auth(true)')&&intake.includes("($body['confirmed']??false)!==true")
  &&intake.includes("($body['rights_confirmed']??false)!==true")&&publish.includes('hash_equals'),
  'Only an authenticated administrator with explicit rights approval and verified file integrity may publish.');
assert(publish.includes("'audio_publishing_mode'=>$split?'preview_master_split':'preview_only'")
  &&publish.includes("'digital_purchase_enabled'=>$split")&&publish.includes("'podEligible'=>$split"),
  'One-file songs are streaming only; distinct private masters can activate paid and vinyl offers.');
assert(quote.includes("array_key_exists('digital_purchase_enabled',$t)")
  &&quote.includes('Album includes a streaming-only song')
  &&catalog.includes('Attach a distinct private source master'),
  'Checkout and admin updates cannot sell a one-file streaming-only song.');
const production=read('api/kunaki-publishing-jobs.php');
assert(vinyl.includes("==='preview_only'") && transfer.includes('sf_kunaki_production_master($catalogRow)')
  && production.includes("sf_track_is_vp3_source($row)||$mode==='preview_only')return ''")
  && production.includes("if($mode==='preview_master_split')return ''")
  && transfer.includes("if($productionMaster==='')throw new RuntimeException"),
  'Vinyl licensing and transfer refuse public-only audio.');
assert(publicPlayer.includes('Streaming only · digital downloads unavailable')
  &&publicPlayer.includes('t.digital_purchase_enabled===false'),
  'Public player explains streaming-only sales state.');
console.log('Section 90T single Add to Catalog flow, auto-publish consent and commerce isolation: PASS');
