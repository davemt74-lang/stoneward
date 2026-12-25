const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const read=file=>fs.readFileSync(path.join(__dirname,'..',file),'utf8');
const admin=read('admin/assets/admin.js');
const media=read('admin/assets/media.js');
const api=read('admin/api/media-catalog.php');
const core=read('api/media-catalog-intake.php');
assert(admin.includes('id="catalogQuickUpload"')&&admin.includes('function openCatalogQuickUpload()'),
  'Catalog provides a direct Upload Song flow');
const quick=admin.slice(admin.indexOf('function openCatalogQuickUpload()'),admin.indexOf('function metadataGaps('));
for(const name of ['audio','title','artist_display','words_by','music_by','master_owner','composition_owner','template_id']){
  assert(quick.includes('name="'+name+'"'),name+' can be collected on upload');
}
assert(admin.includes("uploadApi('media-upload.php',fd)")&&admin.includes("action:'intake_asset',simple_upload:true"),
  'Direct upload feeds the existing protected Catalog writer');
assert(quick.includes('Upload to Media Library')&&quick.includes('SFMediaAdmin.showUploadedSong(')
  &&!quick.includes('auto_publish')&&!quick.includes('rights_confirmed')&&!quick.includes("action:'publish"),
  'Upload sends the resulting file to Media Library and cannot trigger a publication.');
assert(media.includes("result.publication!=='published'||!result.track_id")&&media.includes('ctx.openCatalogPublishReview(draft')
  &&media.includes('data-media-review-song')&&api.includes("$publish=$action==='publish_asset'"),
  'Only explicit Add to Catalog can show a publication receipt and recoverable failures open review.');
assert(api.includes("'id'=>'quick-song'")&&api.includes("!empty($body['simple_upload'])"),
  'A single song does not require a preconfigured metadata template');
assert(media.includes('Quick song · no template needed')&&media.includes('simple_upload:!d.get'),
  'Media Library also routes songs through the simple Catalog path');
assert(core.includes('sf_media_catalog_remux_mp3_preview')&&core.includes('tagless-public-mp3-v1')
  &&core.includes('sf_media_protected_master_asset')
  &&core.includes('stream_copy_to_stream'),
  'Protected masters get a distinct tagless MP3 on hosts without FFmpeg');
assert(!admin.includes('window.confirm(\'Publish'),
  'New Catalog quick upload does not use a browser-native publish alert');
console.log('Section 90Z simple music publishing UI and privacy routes: PASS');
