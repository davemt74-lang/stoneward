<?php
declare(strict_types=1); require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/song-lyrics-editor.php';

function sf_admin_editor_track(array $track): array {
    $track['edit_revision']=hash('sha256',json_encode($track,JSON_THROW_ON_ERROR));
    // Keep editor fields and revisions bound to the original catalog, expose only a typed stream for playback.
    if(sf_track_is_vp3_hosted($track)){
        $projection=sf_public_track_projection($track);
        $track['audio_source']=$projection['audio_source'];
        $track['vp3_availability']=$projection['vp3_availability'];
        $track['private_master_audio']=!empty($track['private_master_audio']);
        $track['audio']='';
        $track['vp3_hosted']=true;
    }
    foreach($track['lyrics_translations']??[] as $i=>$row){
        $track['lyrics_translations'][$i]['approved']=sf_songbook_approved_version($track,$row);
    }
    return $track;
}

if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
    sf_admin_require_auth(false);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();

    sf_json_response(['ok'=>true,'catalog'=>array_map('sf_admin_editor_track',sf_catalog())]);
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST') sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
$me=sf_admin_require_auth(true);$body=sf_request_json();$id=(string)($body['id']??'');$rawCatalog=file_get_contents(SF_ROOT.'/data/catalog.json');
$catalog=is_string($rawCatalog)?json_decode($rawCatalog,true):null;
if(!is_array($catalog))sf_json_response(['ok'=>false,'message'=>'Catalog unavailable.'],503);
$idx=null;foreach($catalog as $i=>$t)if((string)($t['id']??'')===$id){$idx=$i;break;}if($idx===null)sf_json_response(['ok'=>false,'message'=>'Track not found.'],404);
$track=$catalog[$idx];$patch=is_array($body['track']??null)?$body['track']:[];
if(isset($body['edit_revision'])&&!hash_equals(sf_admin_editor_track($track)['edit_revision'],(string)$body['edit_revision']))
    sf_json_response(['ok'=>false,'message'=>'This song changed in another editor. Copy your edits and reopen the song before saving.'],409);
if(sf_track_is_vp3_source($track)&&(!empty($patch['digital_purchase_enabled'])||!empty($patch['podEligible'])||!empty($patch['vinyl_license_packages'])))
  sf_json_response(['ok'=>false,'message'=>'VP3 imports provide streaming access only. Publish separately authorized local masters for sales or manufacturing.'],422);
if(($body['action']??'')==='lifecycle'){
  $next=(string)($body['state']??'');
  if(!in_array($next,['published','hidden','archived','deleted'],true))sf_json_response(['ok'=>false,'message'=>'Invalid song lifecycle state.'],422);
  if(empty($body['confirmed']))sf_json_response(['ok'=>false,'message'=>'Confirm this song lifecycle change.'],422);
  $before=(string)($track['state']??'published');
  $track['state']=$next;
  $track['public_visible']=$next==='published';
  $track['lifecycle_updated_at']=gmdate('c');
  $track['lifecycle_updated_by']=(int)$me['id'];
  if($next==='deleted')$track['deleted_at']=gmdate('c');else unset($track['deleted_at']);
  $catalog[$idx]=$track;
  // Keep the canonical ID, media, downloads and listening history intact.
  // "Delete" is a recoverable Trash state, never an unguarded file removal.
  sf_admin_write_catalog($catalog);
  sf_log_admin_action((int)$me['id'],'song_lifecycle_changed','track',$id,['from'=>$before,'to'=>$next]);
  sf_json_response(['ok'=>true,'track'=>sf_admin_editor_track($track)]);
}
try{
    if(array_key_exists('lyrics',$patch)){
        $lyrics=sf_song_editor_text($patch['lyrics']);
        if(isset($body['lyrics_job_id']))sf_song_editor_draft((int)$me['id'],$id,(int)$body['lyrics_job_id']);
        if($lyrics!==($track['lyrics']??''))unset($track['metadata']['lyrics_source']);
        $track['lyrics']=$lyrics;
    }
    if(array_key_exists('lyrics_translations',$patch)){
        $versions=sf_song_editor_translations($patch['lyrics_translations']);
        $previous=array_column($track['lyrics_translations']??[],null,'language');
        foreach($versions as $i=>$version){
            $publish=$patch['lyrics_translations'][$i]['publish']??null;
            $prior=$previous[$version['language']]??[];
            $key=sf_songbook_version_key($track,$version);
            if($publish===true){
                if(!isset($body['edit_revision'])||trim((string)($track['lyrics']??''))==='')
                    throw new InvalidArgumentException('Check the original lyrics and reopen this song before approving a translation.');
                $versions[$i]['approved_for']=$key;
            }elseif($publish===null&&($prior['approved_for']??null)===$key){
                $versions[$i]['approved_for']=$key;
            }
        }
        $track['lyrics_translations']=$versions;
    }
}catch(InvalidArgumentException|SFSongCatalogError $e){
    sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);
}
foreach(['title','release','story','artwork'] as $k)if(array_key_exists($k,$patch))$track[$k]=sf_clean_text($patch[$k],$k==='story'?10000:240);
if(array_key_exists('duration',$patch))$track['duration']=max(0,(int)$patch['duration']);
if(array_key_exists('year',$patch))$track['year']=max(0,(int)$patch['year']);
if(array_key_exists('price',$patch))$track['price']=max(0,(float)$patch['price']);
if(array_key_exists('digital_purchase_enabled',$patch)){
  if(!empty($patch['digital_purchase_enabled'])&&(($track['audio_publishing_mode']??'')==='preview_only'||empty($track['private_master_audio'])))
    sf_json_response(['ok'=>false,'message'=>'Attach a distinct private source master before enabling paid downloads.'],422);
  $track['digital_purchase_enabled']=sf_admin_bool($patch['digital_purchase_enabled']);
}
if(array_key_exists('podEligible',$patch))$track['podEligible']=sf_admin_bool($patch['podEligible']);
if(!empty($track['podEligible'])&&($track['audio_publishing_mode']??'')==='preview_only')
  sf_json_response(['ok'=>false,'message'=>'Vinyl printing needs a distinct private production master.'],422);
if(array_key_exists('vinyl_license_packages',$patch))$track['vinyl_license_packages']=sf_vinyl_license_packages($patch['vinyl_license_packages']);
if(array_key_exists('mood',$patch))$track['mood']=sf_admin_array_strings($patch['mood']);
if(array_key_exists('themes',$patch))$track['themes']=sf_admin_array_strings($patch['themes']);
if(array_key_exists('energy',$patch))$track['energy']=max(1,min(5,(int)$patch['energy']));
if(array_key_exists('metadata',$patch)&&is_array($patch['metadata'])){
  $m=is_array($track['metadata']??null)?$track['metadata']:[];$incoming=$patch['metadata'];
  // Only copy reusable descriptive metadata. Keep recording identity, source,
  // artwork, prices and sales decisions. The edited fields below take precedence.
  if(isset($patch['template'])){
    $choice=$patch['template'];$template=sf_admin_template((string)($choice['id']??''));
    if(!$template||(int)($choice['version']??0)!==(int)$template['version'])
        sf_json_response(['ok'=>false,'message'=>'That template changed or was deleted. Reload and apply it again.'],409);
    $values=sf_admin_merge_metadata($template,[],'','',[]);
    foreach(['co_writers','performers'] as $key)
        if(!empty($values[$key])&&(empty($choice['fill_only'])||empty($m[$key])))$m[$key]=$values[$key];
    $m['template']=$values['template'];
  }
  foreach(['artist_display','artist_legal','words_by','music_by','performing_artist','pro_affiliation','ipi_cae','publisher','publisher_pro','publisher_ipi','producer','co_producer','executive_producer','recording_engineer','mixing_engineer','mastering_engineer','studio','recording_location','release_year','release_date','label','catalog_number','genre','subgenre','language','composition_copyright','master_copyright','rights_notes'] as $k)if(array_key_exists($k,$incoming))$m[$k]=sf_clean_text($incoming[$k],$k==='rights_notes'?1000:180);
  if(array_key_exists('isrc',$incoming)){$isrc=sf_admin_normalize_isrc($incoming['isrc']);if(!sf_admin_isrc_valid($isrc))sf_json_response(['ok'=>false,'message'=>'ISRC must be 12 characters, for example USABC2600001.'],422);foreach($catalog as $other)if(($other['id']??'')!==$id&&(($other['metadata']['isrc']??'')===$isrc)&&$isrc!=='')sf_json_response(['ok'=>false,'message'=>'That ISRC is already assigned to another track.'],409);$m['isrc']=$isrc;}
  $track['metadata']=$m;$track['credits']=sf_admin_public_credits($m);
}
if(array_key_exists('archive',$patch)&&is_array($patch['archive'])){
  $a=is_array($track['archive']??null)?$track['archive']:[];$incoming=$patch['archive'];
  foreach(['era','canonical_work_id','version_type','version_label','version_of','recorded_date','session','source_notes'] as $k)if(array_key_exists($k,$incoming))$a[$k]=sf_clean_text($incoming[$k],$k==='source_notes'?4000:180);
  if(array_key_exists('alternate_track_ids',$incoming)){
    $ids=[];foreach((array)$incoming['alternate_track_ids'] as $otherId){$otherId=sf_clean_text($otherId,100);if($otherId===''||$otherId===$id||in_array($otherId,$ids,true))continue;$exists=false;foreach($catalog as $candidate)if((string)($candidate['id']??'')===$otherId){$exists=true;break;}if(!$exists)sf_json_response(['ok'=>false,'message'=>'Unknown alternate track: '.$otherId],422);$ids[]=$otherId;}$a['alternate_track_ids']=$ids;
  }
  if(!empty($a['version_of'])){$exists=false;foreach($catalog as $candidate)if((string)($candidate['id']??'')===(string)$a['version_of']){$exists=true;break;}if(!$exists||$a['version_of']===$id)sf_json_response(['ok'=>false,'message'=>'Version of must reference another catalog track.'],422);}
  if(array_key_exists('personnel',$incoming)){$rows=[];foreach((array)$incoming['personnel'] as $p){if(!is_array($p))continue;$name=sf_clean_text($p['name']??'',140);if($name==='')continue;$rows[]=['name'=>$name,'instrument'=>sf_clean_text($p['instrument']??'',100),'role'=>sf_clean_text($p['role']??'',100)];if(count($rows)>=80)break;}$a['personnel']=$rows;}
  if(array_key_exists('media',$incoming)){$rows=[];foreach((array)$incoming['media'] as $mrow){if(!is_array($mrow))continue;$url=sf_clean_text($mrow['url']??'',500);if($url==='')continue;$rows[]=['type'=>sf_clean_text($mrow['type']??'link',40),'title'=>sf_clean_text($mrow['title']??'Archive item',180),'url'=>$url,'caption'=>sf_clean_text($mrow['caption']??'',500),'date'=>sf_clean_text($mrow['date']??'',20)];if(count($rows)>=80)break;}$a['media']=$rows;}
  $track['archive']=$a;
}
$catalog[$idx]=$track;
try{sf_admin_write_catalog($catalog,hash('sha256',$rawCatalog));}
catch(RuntimeException $e){sf_json_response(['ok'=>false,'message'=>'Unable to confirm this update. Reload the catalog and check the song before trying again.'],409);}
sf_log_admin_action((int)$me['id'],'song_metadata_updated','track',$id,['changed_fields'=>array_keys($patch)]);
sf_json_response(['ok'=>true,'track'=>sf_admin_editor_track($track)]);
