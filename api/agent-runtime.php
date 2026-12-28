<?php
declare(strict_types=1);
require_once __DIR__.'/agent-feedback-core.php';
require_once __DIR__.'/agent-customer-brain.php';
require_once __DIR__.'/agent-customer-context.php';
require_once __DIR__.'/agent-conversation-memory.php';
require_once __DIR__.'/fan-discovery-paths.php';
require_once __DIR__.'/fan-commerce-advisor.php';
require_once __DIR__.'/agent-navigation.php';
require_once __DIR__.'/agent-llm-orchestrator.php';
require_once __DIR__.'/agent-listening-insights.php';

final class SfProviderHttpError extends RuntimeException {}

function sf_http_json(string $url,array $headers,array $payload,int $timeout=45): array {
    $body=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if($body===false)throw new RuntimeException('Could not encode provider request.');
    if(function_exists('curl_init')){
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>array_merge(['Content-Type: application/json','Accept: application/json'],$headers),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_USERAGENT=>'Stonefellow/0.8']);
        $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$err=curl_error($ch);curl_close($ch);
        if($raw===false)throw new RuntimeException('Provider connection failed: '.$err);
    } else {
        $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",array_merge(['Content-Type: application/json','Accept: application/json','User-Agent: Stonefellow/0.8'],$headers)),'content'=>$body,'timeout'=>$timeout,'ignore_errors'=>true]]);
        $raw=@file_get_contents($url,false,$ctx);if($raw===false)throw new RuntimeException('Provider connection failed.');
        $status=200;foreach($http_response_header??[] as $line)if(preg_match('#^HTTP/\S+\s+(\d+)#',$line,$m))$status=(int)$m[1];
    }
    $json=json_decode((string)$raw,true);
    if($status>=400&&$status<=599){$message=(string)($json['error']['message']??$json['message']??('HTTP '.$status));throw new SfProviderHttpError($message,$status);}
    if(!is_array($json)||$status<200||$status>=300)throw new RuntimeException('Provider returned an invalid response.');
    return $json;
}
function sf_http_binary(string $url,array $headers,array $payload,int $timeout=45): string {
    $body=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);if($body===false)throw new RuntimeException('Could not encode voice request.');
    if(function_exists('curl_init')){
        $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>array_merge(['Content-Type: application/json','Accept: audio/mpeg'],$headers),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_USERAGENT=>'Stonefellow/0.8']);
        $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$err=curl_error($ch);curl_close($ch);
        if($raw===false)throw new RuntimeException('Voice provider connection failed: '.$err);
        if($status<200||$status>=300){$j=json_decode((string)$raw,true);throw new RuntimeException((string)($j['detail']['message']??$j['message']??('Voice HTTP '.$status)));}
        return (string)$raw;
    }
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",array_merge(['Content-Type: application/json','Accept: audio/mpeg','User-Agent: Stonefellow/0.8'],$headers)),'content'=>$body,'timeout'=>$timeout,'ignore_errors'=>true]]);
    $raw=@file_get_contents($url,false,$ctx);if($raw===false)throw new RuntimeException('Voice provider connection failed.');
    $status=200;foreach($http_response_header??[] as $line)if(preg_match('#^HTTP/\S+\s+(\d+)#',$line,$m))$status=(int)$m[1];
    if($status<200||$status>=300){$j=json_decode((string)$raw,true);throw new RuntimeException((string)($j['detail']['message']??$j['message']??('Voice HTTP '.$status)));}
    return (string)$raw;
}
function sf_agent_uuid(): string {$b=random_bytes(16);$b[6]=chr((ord($b[6])&0x0f)|0x40);$b[8]=chr((ord($b[8])&0x3f)|0x80);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);}
function sf_agent_excerpt(string $text,int $max=500): string {$text=preg_replace('/\s+/u',' ',trim($text))??trim($text);return function_exists('mb_substr')?mb_substr($text,0,$max):substr($text,0,$max);}

function sf_agent_brain_ensure_schema(): void { sf_entitlements_ensure_schema(); }
/**
 * Section 43H: minimize operational trace details without losing useful
 * route, provider, token-use, and action-status analytics.
 */
function sf_agent_brain_safe_details(array $details,int $depth=0): array {
    if($depth>4)return [];
    $safe=[];
    foreach(array_slice($details,0,64,true) as $key=>$value){
        $label=is_string($key)?substr($key,0,100):(string)$key;
        $metric=in_array($label,['input_tokens','output_tokens','active_tokens_used','active_tokens_remaining'],true);
        if(!$metric&&preg_match('/(?:secret|password|credential|api.?key|authorization|bearer|access.?token|refresh.?token|provider_error|error)/i',$label)){
            $safe[$label]='[redacted]';continue;
        }
        if(is_array($value))$safe[$label]=sf_agent_brain_safe_details($value,$depth+1);
        elseif(is_string($value))$safe[$label]=sf_agent_excerpt($value,500);
        elseif(is_int($value)||is_float($value)||is_bool($value)||$value===null)$safe[$label]=$value;
    }
    return $safe;
}

function sf_agent_brain_log(int $userId,string $conversationId,string $phase,array $data): void {
    sf_agent_brain_ensure_schema();$q=sf_db()->prepare('INSERT INTO agent_brain_decisions(user_id,conversation_id,phase,route,action,context_profile,needs_llm,requires_confirmation,request_excerpt,response_excerpt,provider_run_id,provider_status,input_tokens,output_tokens,details_json,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $details=$data;$request=(string)($details['request']??'');$response=(string)($details['response']??'');unset($details['request'],$details['response']);$details=sf_agent_brain_safe_details($details);
    $q->execute([$userId,$conversationId,$phase,(string)($data['route']??''),(string)($data['action']??''),(string)($data['context_profile']??''),!empty($data['needs_llm'])?1:0,!empty($data['requires_confirmation'])?1:0,sf_agent_excerpt($request),sf_agent_excerpt($response),(string)($data['run_id']??''),(string)($data['status']??''),(int)($data['input_tokens']??0),(int)($data['output_tokens']??0),json_encode($details,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)?:'{}',gmdate('c')]);
}

/**
 * Section 43C: only published, publicly eligible music may be offered
 * to the fan-facing Agent. Keep the canonical SEO visibility resolver authoritative.
 */
function sf_agent_public_catalog(): array {
    if(!function_exists('sf_seo_public_track'))return [];
    $tracks=[];
    foreach(sf_catalog() as $track) {
        $id=(string)($track['id']??'');
        if($id===''||!sf_seo_public_track($id))continue;
        unset($track['lyrics_translations']);
        $tracks[]=$track;
    }
    return $tracks;
}

/**
 * Exact full catalog enumeration, independent of LLM output-token limits.
 * This lists only the same published and public-discoverable tracks as the
 * audio player. Never add plausible or previously mentioned song titles.
 */
function sf_agent_catalog_list_requested(string $message): bool {
    $q=trim(preg_replace('/\s+/u',' ',strtolower($message))??strtolower($message));
    return (bool)(
        preg_match('/\b(?:list|name|enumerate)\s+(?:(?:all|every|the|my|published|available|current)\s+){0,4}(?:songs?|tracks?|titles?|catalog)\b/i',$q)
        ||preg_match('/\b(?:show|give|tell)\s+(?:me\s+)?(?:(?:all|every|the|full|complete|entire|available|published)\s+){0,4}(?:songs?|tracks?|titles?|catalog)\b/i',$q)
        ||preg_match('/\b(?:what|which)\s+(?:songs?|tracks?|titles?)\s+(?:do\s+(?:you|we)\s+(?:have|carry)|are\s+(?:there|available|in|on))\b/i',$q)
        ||preg_match('/\b(?:full|complete|entire)\s+(?:song\s+|music\s+|track\s+)?catalog\b/i',$q)
        ||preg_match('/\b(?:all|every)\s+(?:published\s+)?(?:songs?|tracks?)\s+(?:in|on)\s+(?:the\s+)?catalog\b/i',$q)
    );
}
function sf_agent_catalog_list_text(array $tracks): string {
    $titles=[];
    foreach($tracks as $track){
        $title=trim((string)($track['title']??''));
        if($title!=='')$titles[]=$title;
    }
    $count=count($titles);
    if(!$count)return 'No published songs are currently available in the Stonefellow catalog.';
    $lines=[];
    foreach($titles as $i=>$title)$lines[]=($i+1).'. '.$title;
    return 'Stonefellow currently has '.$count.' published song'.($count===1?'':'s').":\n".implode("\n",$lines);
}

function sf_agent_context(string $query,string $profile='catalog',int $userId=0): string {
    if($profile==='none')return '';
    $terms=array_values(array_filter(preg_split('/[^a-z0-9]+/i',strtolower($query))?:[],fn($x)=>strlen($x)>2));
    $score=function(string $text)use($terms){$t=strtolower($text);$n=0;foreach($terms as $w)if(str_contains($t,$w))$n++;return $n;};
    $sections=[];
    if(in_array($profile,['catalog','knowledge','recommendation','commerce'],true)){
        $tracks=sf_agent_public_catalog();$publicTrackHay=function(array $t): string {$safe=$t;unset($safe['lyrics']);return json_encode($safe)?:'';};usort($tracks,fn($a,$b)=>$score($publicTrackHay($b))<=>$score($publicTrackHay($a)));$tracks=array_slice($tracks,0,$profile==='knowledge'?6:10);
        $lines=[];foreach($tracks as $t){$m=(array)($t['metadata']??[]);$a=(array)($t['archive']??[]);$publicMedia=[];if(function_exists('sf_media_public_links')&&!empty($t['id'])){foreach(sf_media_public_links('track',(string)$t['id']) as $pm)$publicMedia[]=(string)($pm['role']??$pm['category']).':'.(string)($pm['title']??'media');}$lines[]='- id='.($t['id']??'').' | '.($t['title']??'').' | release '.($t['release']??'').' | moods '.implode(', ',(array)($t['mood']??[])).' | story '.substr((string)($t['story']??''),0,360).' | credits '.implode('; ',(array)($t['credits']??[])).' | writer '.($m['words_by']??'').' | music '.($m['music_by']??'').' | producer '.($m['producer']??'').' | ISRC '.($m['isrc']??'').' | era '.($a['era']??'').' | version '.($a['version_type']??'').' '.($a['version_label']??'').' | recorded '.($a['recorded_date']??'').' | session '.($a['session']??'').' | personnel '.json_encode($a['personnel']??[]).' | public media '.implode(', ',$publicMedia);}
        $sections[]="CATALOG\n".implode("\n",$lines);
        $releaseLines=[];$rp=SF_ROOT.'/data/releases.json';$rels=is_file($rp)?json_decode((string)file_get_contents($rp),true):[];
        foreach((array)$rels as $r){if(($r['state']??'published')!=='published'||isset($r['agent_discoverable'])&&!$r['agent_discoverable'])continue;$a=(array)($r['archive']??[]);$releaseLines[]='- '.($r['title']??'').' ('.($r['type']??'release').') '.substr((string)($r['description']??''),0,280).' | era '.($a['era']??'').' | edition '.($a['edition']??'').' | original date '.($a['original_release_date']??'').' | liner notes '.substr((string)($r['liner_notes']??''),0,220);if(count($releaseLines)>=6)break;}
        if($releaseLines)$sections[]="RELEASES\n".implode("\n",$releaseLines);
        $showLines=[];$trackMap=[];foreach(sf_catalog() as $ct)if(!empty($ct['id']))$trackMap[(string)$ct['id']]=$ct;
        foreach(sf_live_public_shows() as $show){$showLines[]='- id='.($show['id']??'').' | '.sf_live_summary($show,$trackMap);if(count($showLines)>=10)break;}
        if($showLines)$sections[]="SHOWS + LIVE ARCHIVE\n".implode("\n",$showLines);
        if(function_exists('sf_story_list')){
            $storyRows=sf_story_list(true,'',30);usort($storyRows,fn($a,$b)=>$score(implode(' ',[(string)($b['title']??''),(string)($b['summary']??''),(string)($b['body_text']??''),(string)($b['entity']['title']??'')]))<=>$score(implode(' ',[(string)($a['title']??''),(string)($a['summary']??''),(string)($a['body_text']??''),(string)($a['entity']['title']??'')])));
            $storyLines=[];foreach($storyRows as $story){$hay=implode(' ',[(string)($story['title']??''),(string)($story['summary']??''),(string)($story['body_text']??''),(string)($story['entity']['title']??'')]);if($terms&&$score($hay)<1&&($story['entry_type']??'')!=='artist_about')continue;$storyLines[]='- '.($story['entry_type']??'story').' | '.($story['title']??'').' | '.substr(preg_replace('/\\s+/u',' ',(string)($story['summary']?:$story['body_text']))??'',0,850).(!empty($story['entity']['title'])?' | connected to '.$story['entity']['title']:'');if(count($storyLines)>=6)break;}if($storyLines)$sections[]="PUBLISHED ARTIST STORIES\n".implode("\n",$storyLines);
        }
        if(function_exists('sf_songbook_agent_context')){$songbook=sf_songbook_agent_context($query,4);if($songbook!=='')$sections[]=$songbook;}
        if(function_exists('sf_video_agent_context')){$videos=sf_video_agent_context($query,5);if($videos!=='')$sections[]=$videos;}
        if(function_exists('sf_gallery_agent_context')){$photos=sf_gallery_agent_context($query,5);if($photos!=='')$sections[]=$photos;}
    }
    if($profile==='knowledge'){
        $kb=[];$kp=SF_ROOT.'/storage/knowledge/index.json';$kd=is_file($kp)?json_decode((string)file_get_contents($kp),true):[];
        foreach((array)($kd['files']??[]) as $f){if(empty($f['public_agent']))continue;$hay=(string)($f['name']??'').' '.(string)($f['notes']??'').' '.(string)($f['text']??'');if($score($hay)>0||!$terms){$kb[]='- '.($f['name']??'knowledge').': '.substr((string)($f['text']??$f['notes']??''),0,1100);}if(count($kb)>=6)break;}
        $sections[]="APPROVED KNOWLEDGE\n".implode("\n",$kb);
    }
    if(in_array($profile,['commerce','crm','recommendation','catalog'],true)&&function_exists('sf_campaign_live_summaries')){$campaignLines=[];foreach(sf_campaign_live_summaries(10) as $campaign){$campaignLines[]='- slug='.$campaign['slug'].' | '.$campaign['name'].' | goal '.$campaign['goal'].' | '.$campaign['headline'].' | offers '.implode(', ',$campaign['offers']);}if($campaignLines)$sections[]="ACTIVE CAMPAIGNS\n".implode("\n",$campaignLines);}
    if($profile==='commerce'){
        $mentioned=sf_agent_find_track($query,'');
        if($mentioned){
            try{
                $facts=sf_fan_commerce_agent_brief(sf_fan_commerce_decision(
                    $userId>0?$userId:null,(string)$mentioned['id'],
                    (bool)preg_match('/\\b(?:vinyl|record|pressing)\\b/i',$query)));
                $sections[]="FAN COMMERCE DECISION (READ ONLY, USER-BOUND)\n".
                    json_encode($facts,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            }catch(InvalidArgumentException){}
        }
    }
    if($profile==='commerce'&&function_exists('sf_commerce_agent_context')){$merch=sf_commerce_agent_context();if($merch!=='')$sections[]=$merch;}
    if(function_exists('sf_ticket_agent_context')&&in_array($profile,['catalog','commerce','account'],true)){$tickets=sf_ticket_agent_context($userId>0?$userId:null);if($tickets!=='')$sections[]=$tickets;}
    if($userId>0&&in_array($profile,['commerce','account','crm'],true)){
        require_once __DIR__.'/agent-commerce-bridge.php';
        $customerOrders=sf_agent_commerce_customer_context($userId);
        if($customerOrders!=='')$sections[]=$customerOrders;
    }
    if($userId>0&&function_exists('sf_fulfillment_agent_context')&&in_array($profile,['commerce','account','crm'],true)){$orders=sf_fulfillment_agent_context($userId);if($orders!=='')$sections[]=$orders;}
    if($profile==='commerce')$sections[]="COMMERCE POLICY\nThe agent may explain live merchandise availability, products, active campaigns, ticket/VIP offers, reservation eligibility, and the signed-in fan's own order/shipment/refund status, but it may not complete a purchase, reserve ticket capacity, check in guests, reserve inventory, ship an order, confirm/refuse a refund, restock a return, close a support case, or charge money. Checkout and reservations remain user-confirmed UI actions.";
    if($profile==='account')$sections[]="ACCOUNT POLICY\nThe agent may explain plans, membership benefits, VIP access, Active Tokens and account navigation, but must not expose other users or administrator-only data.";
    if($userId>0&&function_exists('sf_membership_agent_context')&&in_array($profile,['account','commerce','crm','recommendation'],true)&&($profile!=='recommendation'||(function_exists('sf_privacy_personalization_enabled')&&sf_privacy_personalization_enabled($userId))))$sections[]=sf_membership_agent_context($userId);
    if($userId>0&&in_array($profile,['account','crm','recommendation'],true) && ($profile!=='recommendation' || (function_exists('sf_privacy_personalization_enabled') && sf_privacy_personalization_enabled($userId)))){$crm=sf_crm_agent_context($userId);if($crm!=='')$sections[]=$crm;}
    return implode("\n\n",$sections);
}

function sf_agent_history(int $userId,string $conversationId,int $limit=10): array {
    // An action request is not an outcome. A missing/delayed browser receipt
    // must not become conversational evidence that playback failed or trigger
    // unsolicited corrections. Retain confirmed browser results in history.
    $limit=max(1,min(30,$limit));
    $q=sf_db()->prepare("SELECT role,content FROM agent_messages WHERE conversation_id=? AND user_id=? AND (provider IS NULL OR provider NOT LIKE 'agent-action-pending:%') ORDER BY id DESC LIMIT ".$limit);
    $q->execute([$conversationId,$userId]);return array_reverse($q->fetchAll());
}
/** Historical outcomes are opt-in, owner-scoped and never action authority. */
function sf_agent_recent_confirmed_actions(int $userId,string $conversationId,int $limit=6): string {
    if($userId<1||!function_exists('sf_privacy_personalization_enabled')||!sf_privacy_personalization_enabled($userId))return '';
    $limit=max(1,min(8,$limit));
    $q=sf_db()->prepare("SELECT content,created_at FROM agent_messages WHERE user_id=? AND conversation_id<>? AND role='assistant' AND provider LIKE 'agent-action-receipt:%' ORDER BY id DESC LIMIT ".$limit);
    $q->execute([$userId,$conversationId]);
    $lines=[];
    foreach($q->fetchAll() as $row){
        $result=trim(preg_replace('/\s+/u',' ',(string)($row['content']??''))??'');
        if($result==='')continue;
        $lines[]='- '.substr((string)($row['created_at']??''),0,24).' | '.substr($result,0,260);
    }
    return $lines?"RECENT CONFIRMED BROWSER ACTIONS (historical, not proof of current playback; account-owner consent enabled)\n".implode("\n",$lines):'';
}

/** Only request-relevant, owner-scoped notification headlines enter chat. */
function sf_agent_recent_notification_context(int $userId,string $message): string {
    if($userId<1||!preg_match('/\b(?:notifications?|alerts?|activity|reminders?|what did i miss|what.?s new|updates?)\b/i',$message)
        ||!function_exists('sf_smart_user_notifications'))return '';
    $rows=sf_smart_user_notifications($userId,5);$lines=[];
    foreach($rows as $row){
        $title=trim((string)($row['title']??''));if($title==='')continue;
        $lines[]='- '.substr((string)($row['created_at']??''),0,24).' | '.
            substr((string)($row['kind']??'activity'),0,40).' | '.substr($title,0,160).
            (!empty($row['is_read'])?' | read':' | unread');
    }
    return $lines?"RECENT ACCOUNT NOTIFICATIONS (verified, current owner; headlines only, no automatic action)\n".implode("\n",$lines):'';
}

/** Exact current song and queue context shared by text and voice. */
function sf_agent_browser_music_context(array $client): string {
    $byId=[];foreach(sf_agent_public_catalog() as $track){$id=(string)($track['id']??'');if($id!=='')$byId[$id]=$track;}
    $id=(string)($client['active_track_id']??'');$active=$byId[$id]??null;
    $sections=[];
    if($active){
        $m=(array)($active['metadata']??[]);
        $sections[]='LIVE BROWSER PLAYER (observed by the signed-in music player; track ID resolved against the published catalog): '.
            (!empty($client['player_is_playing'])?'playing':'paused').'; current song '.(string)$active['title'].
            '; catalog track ID '.(string)$active['id'].'; release '.(string)($active['release']??'').
            '; position '.(int)($client['player_position_seconds']??0).' seconds of '.(int)($client['player_duration_seconds']??0).
            ' seconds; player volume '.(int)($client['player_volume_percent']??0).' percent. This is valid evidence of the current player state, not authorization for a new action.';
        $fields=['words by'=>$m['words_by']??'','music by'=>$m['music_by']??'',
            'producer'=>$m['producer']??'','co-producer'=>$m['co_producer']??'',
            'ISRC'=>$m['isrc']??'','published story'=>$active['story']??''];
        $facts=[];foreach($fields as $label=>$value)if(is_scalar($value)&&trim((string)$value)!=='')$facts[]=$label.': '.substr(trim((string)$value),0,$label==='published story'?360:160);
        if($facts)$sections[]="EXACT CURRENT SONG FACTS (published catalog, not inferred from transcript)\n".implode("\n",$facts);
    }
    $playlist=[];foreach((array)($client['playlist_track_ids']??[]) as $trackId){
        if(is_string($trackId)&&isset($byId[$trackId]))$playlist[]=(string)$byId[$trackId]['title'].' ['.$trackId.']';
    }
    if($playlist){
        $index=min(count($playlist)-1,max(0,(int)($client['playlist_index']??0)));
        $sections[]='LIVE BROWSER PLAYLIST (temporary or saved; user/browser state, not proof of saved account ownership): '.
            substr((string)($client['playlist_name']??'Playlist'),0,100).'; '.count($playlist).' published songs; '.
            'position '.($index+1).'. Ordered titles: '.implode(' → ',$playlist).'.';
    }
    $queue=[];foreach((array)($client['queue_track_ids']??[]) as $trackId){
        if(is_string($trackId)&&isset($byId[$trackId]))$queue[]=(string)$byId[$trackId]['title'].' ['.$trackId.']';
    }
    if($queue)$sections[]='LIVE BROWSER UP NEXT (ordered, not a saved playlist): '.implode(' → ',$queue).'.';
    return implode("\n\n",$sections);
}
function sf_agent_save_message(int $userId,string $conversationId,string $role,string $content,array $usage=[]): int {
    $pdo=sf_db();$now=gmdate('c');$q=$pdo->prepare('SELECT id FROM agent_conversations WHERE id=? AND user_id=?');$q->execute([$conversationId,$userId]);
    if(!$q->fetchColumn()){$i=$pdo->prepare('INSERT INTO agent_conversations(id,user_id,title,created_at,updated_at) VALUES(?,?,?,?,?)');$i->execute([$conversationId,$userId,substr($content,0,120),$now,$now]);}
    else{$u=$pdo->prepare('UPDATE agent_conversations SET updated_at=? WHERE id=?');$u->execute([$now,$conversationId]);}
    $i=$pdo->prepare('INSERT INTO agent_messages(conversation_id,user_id,role,content,provider,model,input_tokens,output_tokens,created_at) VALUES(?,?,?,?,?,?,?,?,?)');
    $i->execute([$conversationId,$userId,$role,$content,(string)($usage['provider']??''),(string)($usage['model']??''),(int)($usage['input_tokens']??0),(int)($usage['output_tokens']??0),$now]);
    return (int)$pdo->lastInsertId();
}

/** Save only a browser-reported result against the exact pending assistant action. */
function sf_agent_apply_browser_action_receipt(int $userId,string $conversationId,int $messageId,string $actionType,string $result): bool {
    if($userId<=0||$messageId<=0||!preg_match('/^[a-z_]{2,60}$/D',$actionType))return false;
    $result=trim($result);
    if($result===''||strlen($result)>4000)return false;
    $pendingProvider='agent-action-pending:'.$actionType;
    $q=sf_db()->prepare('UPDATE agent_messages SET content=?,provider=? WHERE id=? AND conversation_id=? AND user_id=? AND role=? AND provider=?');
    $q->execute([$result,'agent-action-receipt:'.$actionType,$messageId,$conversationId,$userId,'assistant',$pendingProvider]);
    return $q->rowCount()===1;
}

function sf_agent_find_track(string $message,?string $activeId=null): ?array {
    $best=sf_agent_match_track_title($message,sf_agent_public_catalog());
    if($best)return $best;
    if($activeId)foreach(sf_agent_public_catalog() as $t)if((string)($t['id']??'')===$activeId)return $t;
    return null;
}

/** Normalize catalog titles and voice transcripts the same way. Never fuzzy-play an unrelated song. */
function sf_agent_track_words(string $text): string {
    return trim(preg_replace('/\s+/u',' ',strtolower(preg_replace('/[^a-z0-9]+/i',' ',$text)??$text))??'');
}
function sf_agent_track_matches(string $query,array $catalog,bool $exact=false): array {
    $words=sf_agent_track_words($query);if($words==='')return [];
    $matches=[];$longest=0;
    foreach($catalog as $track){
        $title=sf_agent_track_words((string)($track['title']??''));
        if($title===''||($exact?$title!==$words:!str_contains(' '.$words.' ',' '.$title.' ')))continue;
        $len=strlen($title);
        if($len>$longest){$matches=[];$longest=$len;}
        if($len===$longest)$matches[(string)($track['id']??count($matches))]=$track;
    }
    return array_values($matches);
}
function sf_agent_match_track_title(string $query,array $catalog): ?array {
    $matches=sf_agent_track_matches($query,$catalog);
    return count($matches)===1?$matches[0]:null;
}

/** Explicit, named player requests are actions even when a catalog match is absent. */
function sf_agent_named_playback_query(string $message): ?string {
    $q=sf_agent_track_words($message);
    $q=preg_replace('/^(?:(?:hey|hi|ok|okay) )?stone ?fellow /','',$q)??$q;
    $q=preg_replace('/^please /','',$q)??$q;
    if(preg_match('/^(?:change|switch) (?:the |this )?(?:songs?|tracks?|music) (?:to )?(.+)$/',$q,$m)
        || preg_match('/^switch to (.+)$/',$q,$m)
        || preg_match('/^(?:play|put on|listen to|start) (.+)$/',$q,$m)){
        $query=trim(preg_replace('/^(?:(?:the|this) )?(?:song|track|music) (?:called |named )?|^(?:the )?(?:song|track) /','',$m[1])??$m[1]);
        // Generic playback and discovery requests retain their existing routes.
        if($query===''||in_array($query,['music','some music','something','something new','me something','me a song','the album','album','release','a listening session'],true))return null;
        if(preg_match('/^(?:(?:a|an|the) )?(?:album|release|playlist|listening session)\b/',$query))return null;
        return $query;
    }
    return null;
}
/** Returned action is browser-local. Only exact published-catalog title identity may cause playback. */
function sf_agent_named_playback_plan(string $query,array $catalog,?string $activeId=null): array {
    $deictic=in_array($query,['it','this','this one','that','that one','current','current song','current track','this song','this track'],true);
    $matches=$deictic?array_values(array_filter($catalog,fn($t)=>(string)($t['id']??'')===$activeId)):sf_agent_track_matches($query,$catalog,true);
    if(count($matches)>1)return ['action'=>['type'=>'none'],'text'=>'More than one published song matches “'.$query.'.” Please specify the release.','track'=>null];
    if(!$matches)return ['action'=>['type'=>'none'],'text'=>'I could not identify a published song matching “'.$query.'.” I have not changed what is playing.','track'=>null];
    $track=$matches[0];
    return ['action'=>['type'=>'play_track','track_id'=>(string)$track['id']],'text'=>'Requesting “'.(string)($track['title']??'').'” from the browser player; playback is not yet confirmed.','track'=>$track];
}

/** Published releases only. A hidden draft may not become a deep-link target. */
function sf_agent_public_releases_for_navigation(): array {
    if(!function_exists('sf_release_rows')||!function_exists('sf_seo_public_release'))return [];
    $visible=[];
    foreach(sf_release_rows() as $release){
        $id=(string)($release['id']??'');
        if($id!==''&&sf_seo_public_release($id))$visible[]=$release;
    }
    return $visible;
}

function sf_agent_public_detail_target(string $message,array $client=[]): ?array {
    $request=sf_agent_detail_request($message);if($request===null)return null;
    $kind=$request['kind'];$records=$kind==='track'?sf_agent_public_catalog():sf_agent_public_releases_for_navigation();
    if(!empty($request['latest'])&&$kind==='release'){
        $matches=sf_agent_latest_release_matches($records);
    }elseif($request['relative']){
        $id=$kind==='track'
            ?((string)($client['view']??'')==='track'?(string)($client['route_id']??''):(string)($client['active_track_id']??''))
            :((string)($client['view']??'')==='release'?(string)($client['route_id']??''):'');
        $matches=array_values(array_filter($records,static fn($r)=>(string)($r['id']??'')===$id&&$id!==''));
    }else{$matches=sf_agent_exact_title_matches($request['title'],$records);}
    $count=count($matches);
    return ['status'=>$count===1?'found':($count>1?'ambiguous':'not_found'),
        'kind'=>$kind,'requested_title'=>$request['title'],
        'id'=>$count===1?(string)$matches[0]['id']:'',
        'title'=>$count===1?(string)$matches[0]['title']:''];
}
function sf_agent_track_score(array $t,string $message): int {
    $q=strtolower($message);$score=0;$hay=strtolower(implode(' ',array_merge([(string)($t['title']??''),(string)($t['release']??'')],(array)($t['mood']??[]),(array)($t['themes']??[]))));
    foreach(array_filter(preg_split('/[^a-z0-9]+/',$q)?:[],fn($w)=>strlen($w)>2) as $w)if(str_contains($hay,$w))$score+=2;
    $energy=(int)($t['energy']??3);if(preg_match('/quiet|mellow|soft|calm|reflective/',$q)&&$energy<=2)$score+=8;if(preg_match('/dark|heavy|loud|electric|intense/',$q)&&$energy>=4)$score+=8;if(preg_match('/drive|road|driving/',$q)&&str_contains($hay,'driv'))$score+=8;return $score;
}
function sf_agent_recommend_track(string $message,?string $excludeId=null,?int $userId=null,string $timezone='UTC'): ?array {
    $catalog=sf_agent_public_catalog();$exclude=$excludeId?[$excludeId]:[];
    $path=sf_fan_discovery_path_from_message($message);
    if($path!==null){
        $state=sf_fan_discovery_state($userId&&$userId>0?$userId:null,$path,12);
        $byId=[];foreach($catalog as $t)$byId[(string)$t['id']]=$t;
        foreach((array)$state['items'] as $row){
            $id=(string)($row['track_id']??'');
            if($id!==''&&!in_array($id,$exclude,true)&&isset($byId[$id]))return $byId[$id];
        }
        return null;
    }
    $preferenceTerms=$userId!==null?sf_agent_customer_preference_terms($userId):[];
    $timeInsights=$userId?sf_agent_listening_insights($userId,$timezone):[];
    $daypartCounts=(array)($timeInsights['daypart_counts'][$timeInsights['daypart']??'']??[]);
    $timeAffinity=static fn($t):float=>min(10.,3.*(float)($daypartCounts[(string)($t['id']??'')]??0));
    if($userId&&function_exists('sf_personalization_recommendation_profile')){
        $profile=sf_personalization_recommendation_profile($userId);$ranked=sf_personalization_rank_catalog($catalog,$profile,20,$exclude);
        $rows=[];foreach($ranked as $r){$t=null;foreach($catalog as $candidate)if((string)($candidate['id']??'')===(string)$r['track_id']){$t=$candidate;break;}if(!$t)continue;$rows[]=['t'=>$t,'s'=>(float)$r['score']+sf_agent_track_score($t,$message)*4+sf_agent_customer_track_affinity_score($t,$preferenceTerms)+$timeAffinity($t)];}
        if($rows){usort($rows,fn($a,$b)=>$b['s']<=>$a['s']);return $rows[0]['t']??null;}
    }
    $rows=[];foreach($catalog as $t){if($excludeId&&($t['id']??'')===$excludeId)continue;$rows[]=['t'=>$t,'s'=>sf_agent_track_score($t,$message)+sf_agent_customer_track_affinity_score($t,$preferenceTerms)+$timeAffinity($t)];}
    usort($rows,fn($a,$b)=>$b['s']<=>$a['s']);return $rows[0]['t']??null;
}
function sf_agent_playlist_name(string $message,string $fallback='Stonefellow Mix'): string {
    if(preg_match('/\b(?:called|named)\s+[“"\']?([^”"\']{2,80})[”"\']?/iu',$message,$m))return sf_clean_text(trim((string)$m[1]),80);
    if(preg_match('/\bplaylist\s+(?:for|about)\s+(.{2,60})$/iu',$message,$m))return sf_clean_text('Stonefellow — '.trim((string)$m[1]),80);
    return $fallback;
}
/** Transport instructions are resolved locally before advisory model routing. */
function sf_agent_explicit_song_capture_route(string $message,array $client=[]): ?string {
    $q=strtolower(trim(preg_replace('/\s+/u',' ',$message)??$message));
    $q=preg_replace('/^(?:(?:hey|hi|ok|okay)\s+)?stone\s*-?\s*fellow[,.:!?\s]*/i','',$q)??$q;
    // Live transcription is a distinct, user-authorized network action.
    // Check before ordinary 'transcribe this verse', which stays local.
    if(preg_match('/\b(?:live|real[- ]?time)\s+(?:song\s+|audio\s+|lyric\s+)?(?:transcription|transcribing|captions|lyrics)\b|\btranscrib(?:e|ing)\s+(?:the\s+)?(?:song\s+|lyrics?\s+)?(?:live|in\s+real[- ]?time)\b|\b(?:start|enable|show|turn\s+on)\s+(?:the\s+)?(?:live|real[- ]?time)\s+(?:captions|lyrics|transcription)\b/i',$q)
        ||preg_match('/\blisten(?:ing)?\b.*\b(?:transcrib\w*|interpret\w*|analy[sz]\w*|lyric\s+meaning)\b/i',$q))return 'song_capture_live_start';
    if(!empty($client['song_lyric_draft_available'])&&(
        preg_match('/\b(?:analy[sz]e|analysis|explain|interpret|research|report|summari[sz]e|translate|meaning|symbolism|themes?)\b.*\b(?:verse|chorus|lyrics?|transcript(?:ion)?|song|excerpt|line|words|section|that|it)\b/i',$q)
        ||preg_match('/\b(?:what\s+does\s+(?:(?:that|this|the)\s+(?:line|verse|lyric|section)|that|this|it)\s+mean|what\s+do\s+(?:those|these|the)\s+lyrics\s+mean|what\s+is\s+that\s+verse\s+about|tell\s+me\s+more\s+about\s+that\s+(?:verse|lyric|section))\b/i',$q)
    ))return 'song_capture_analyze';
    // A completed player clip requires a second, explicit command before any
    // audio leaves the device. This is never the live microphone transcript.
    if((!empty($client['song_capture_available'])||preg_match('/\b(?:captured|recorded|heard|hear|last|just)\b/i',$q))
        &&(preg_match('/\b(?:transcribe|transcription|write\s+down|show\s+me|tell\s+me|what\s+were|what\s+did\s+you\s+hear)\b.*\b(?:captured|recorded|heard|last|just|lyrics|words|section|verse|chorus|clip)\b/i',$q)
        ||preg_match('/\b(?:what\s+did\s+you\s+hear|transcribe\s+(?:it|that|what\s+you\s+heard)|get\s+the\s+lyrics\s+from\s+(?:that|the)\s+(?:clip|section))\b/i',$q)))
        return 'song_capture_transcribe';
    if(preg_match('/\b(?:stop|finish|end|complete)\s+(?:song\s+|audio\s+)?(?:listening|captur(?:e|ing)|transcrib(?:e|ing)|recording)(?:\s+(?:this|the)\s+(?:song|verse|chorus|section))?\b/i',$q))return 'song_capture_stop';
    if(!empty($client['song_capture_active'])&&preg_match('/^(?:(?:okay|ok|right|alright)[,.! ]*)?(?:that(?:\s+is|\x27s)?\s+enough|done|stop|finished)(?:[.! ]*)$/i',$q))return 'song_capture_stop';
    if(preg_match('/\b(?:are\s+you\s+)?(?:still\s+)?(?:listening|capturing|recording)\s+(?:to\s+)?(?:this\s+)?(?:song|music|audio|verse|chorus|section)\b/i',$q))return 'song_capture_status';
    if(preg_match('/\b(?:listen\s+(?:to|in\s+on)|capture|record|transcribe)\s+(?:this\s+|the\s+|to\s+the\s+)?(?:next\s+|current\s+)?(?:verse|chorus|bridge|lyrics|section|part\s+of\s+(?:this\s+)?song|song\s+section|music\s+section)\b/i',$q))return 'song_capture_start';
    if(preg_match('/\b(?:start|begin|turn\s+on|activate)\s+(?:song\s+|audio\s+|lyric\s+)?(?:listening|capture|transcription|recording)\s+mode\b/i',$q))return 'song_capture_start';
    return null;
}
function sf_agent_explicit_player_route(string $message): ?string {
    $q=strtolower(trim($message));
    if(preg_match('/\b(?:unmute|un-mute|turn (?:the )?(?:sound|volume) back on)\b/',$q))return 'player_volume';
    if(preg_match('/\b(?:mute|volume|louder|quieter|softer|turn (?:it|the music|the sound) (?:up|down)|turn (?:up|down) (?:the )?(?:music|sound)|lower (?:it|the sound)|raise (?:it|the sound))\b/',$q))return 'player_volume';
    if(preg_match('/\b(?:what(?:\'s| is) playing|which (?:song|track) is (?:this|playing)|what (?:song|track) is this|(?:what(?:\'s| is)|show me|tell me) (?:the )?current (?:song|track)|how (?:much|long) (?:time )?(?:is )?left|how far (?:into|through) (?:this|the) (?:song|track)|player status|is (?:the )?(?:music|song|track|player) playing)\b/',$q))return 'player_status';
    if(preg_match('/\b(?:resume|unpause|continue)\s*(?:the\s+)?(?:music|song|track|player|playback|it)?\s*[.!?]*$/',$q)||preg_match('/\b(?:play|start) (?:the |this )?(?:music|song|track|player|playback|current song|current track)\s*[.!?]*$/',$q))return 'player_resume';
    if(preg_match('/^(?:(?:hey|hi|okay|ok)\s+stonefellow[, ]+)?(?:please\s+)?stop\s*(?:the\s+)?(?:music|song|track|player|playback|audio|it|this)?\s*[.!?]*$/',$q))return 'player_stop';
    if(preg_match('/\bpause\s*(?:the\s+)?(?:music|song|track|player|playback|it|this)?\s*[.!?]*$/',$q))return 'player_pause';
    if(preg_match('/\b(?:next (?:song|track)|skip (?:this |the )?(?:song|track)|skip it|skip)\s*[.!?]*$/',$q))return 'player_next';
    if(preg_match('/\b(?:previous (?:song|track)|last (?:song|track)|go back (?:a|one) (?:song|track)|play (?:the )?previous (?:song|track))\s*[.!?]*$/',$q))return 'player_previous';
    if(sf_agent_release_request($message)!==null)return 'player_play_from_release';
    if(sf_agent_named_playback_query($message)!==null)return 'player_play_named';
    return null;
}
function sf_agent_random_playlist_requested(string $message): bool {
    $q=strtolower(trim($message));
    // Do not steal a request to save an existing playlist or an album.
    if(preg_match('/\b(?:save|persist|publish|permanent)\b|\b(?:don.t|do not|not)\b.*\b(?:create|make|random|shuffle)\b/',$q))return false;
    return (bool)(preg_match('/\b(?:random|shuffle|surprise me)\b.*\b(?:playlist|mix|queue|songs|tracks)\b|\b(?:playlist|mix|queue)\b.*\b(?:random|shuffled|surprise)\b/',$q)
        ||preg_match('/\b(?:create|make|build|give me|play|start)\s+(?:a\s+)?(?:temporary\s+)?(?:random|shuffled)\s+(?:music\s+)?(?:playlist|mix)\b/',$q));
}
function sf_agent_player_volume_action(string $message): array {
    $q=strtolower(trim($message));
    if(preg_match('/\b(?:unmute|un-mute|turn (?:the )?(?:sound|volume) back on)\b/',$q))return ['type'=>'set_player_volume','mode'=>'unmute'];
    if(preg_match('/\b(?:mute|silence)\b/',$q))return ['type'=>'set_player_volume','mode'=>'mute'];
    if(preg_match('/\b(\d{1,3})\s*(?:percent\b|%)/',$q,$m))return ['type'=>'set_player_volume','mode'=>'set','percent'=>max(0,min(100,(int)$m[1]))];
    if(preg_match('/\b(?:volume|sound)\s*(?:to|at|=)\s*(\d{1,3})\b/',$q,$m))return ['type'=>'set_player_volume','mode'=>'set','percent'=>max(0,min(100,(int)$m[1]))];
    if(preg_match('/\b(?:up|louder|raise|increase|higher)\b/',$q))return ['type'=>'set_player_volume','mode'=>'adjust','percent'=>10];
    if(preg_match('/\b(?:down|quieter|softer|lower|decrease)\b/',$q))return ['type'=>'set_player_volume','mode'=>'adjust','percent'=>-10];
    return ['type'=>'player_status'];
}
function sf_agent_local_route(string $message,array $client=[]): string {
    $q=strtolower(trim($message));
    if(($captureRoute=sf_agent_explicit_song_capture_route($message,$client))!==null)return $captureRoute;
    if(sf_agent_random_playlist_requested($message))return 'playlist_random';
    if(sf_agent_catalog_list_requested($message))return 'catalog_list';
    if(sf_agent_page_context_request($message))return 'page_context';
    if(sf_agent_detail_request($message)!==null)return 'page_detail';
    if(sf_agent_public_page_target($message)!==null)return 'page_navigate';
    if(($playerRoute=sf_agent_explicit_player_route($message))!==null)return $playerRoute;
    if(preg_match('/\\b(?:remove|unsave)\\b.*\\b(?:favorite|favorites)\\b|\\b(?:unfavorite|unlike)\\b/',$q))return 'favorite_remove';
    if(preg_match('/\\b(?:add|save|mark)\\b.*\\b(?:favorite|favorites)\\b|\\bfavorite (?:this|that|the)\\b/',$q))return 'favorite_save';
    if(preg_match('/\b(clear|empty) (?:the )?(?:queue|up next)\b/',$q))return 'queue_clear';
    if(preg_match('/\b(show|open|what.s in|what is in) (?:the )?(?:queue|up next)\b/',$q))return 'queue_open';
    if(preg_match('/\b(remove|delete) .* (?:from|off) (?:the )?(?:queue|up next)\b/',$q)&&sf_agent_find_track($message,(string)($client['active_track_id']??'')))return 'queue_remove';
    if(preg_match('/\b(play|put|queue) .* next\b/',$q)&&sf_agent_find_track($message,(string)($client['active_track_id']??'')))return 'queue_play_next';
    if(preg_match('/\b(add|queue|put) .* (?:to|on) (?:the )?(?:queue|up next)\b/',$q)&&sf_agent_find_track($message,(string)($client['active_track_id']??'')))return 'queue_add';
    if(preg_match('/\b(end|stop|close) (?:this |the )?(?:listening )?session\b/',$q))return 'listening_session_end';
    if(preg_match('/\b(i like this|like this|love this|this is good)\b/',$q))return 'listening_session_like';
    if(preg_match('/\b(i do not like this|i don.t like this|dislike this|not for me|skip this kind)\b/',$q))return 'listening_session_dislike';
    if(sf_fan_discovery_path_from_message($message)!==null&&preg_match('/\\b(?:session|guided listen|playlist)\\b/',$q))return 'listening_session_start';
    if(preg_match('/\b(play|listen to)\b/',$q)&&sf_agent_find_track($message,(string)($client['active_track_id']??'')))return 'player_play_named';
    if(preg_match('/guided (album|release)|listen through .*album|walk me through .*release/',$q))return 'listening_session_guided_release';
    if(preg_match('/play (?:the )?(?:album|release)|listen to (?:the )?(?:album|release)/',$q))return 'listening_session_release';
    if(preg_match('/play me something|listening session|keep the music going|give me a .* session|something (dark|quiet|mellow|heavy|warm|driving|acoustic|reflective)/',$q))return 'listening_session_start';
    if(preg_match('/what do you suggest today|what.s my suggestion|suggestion for today|what should i (?:do|listen to|hear) today|suggest (?:something|music) today|today.s suggestion/',$q))return 'home_suggestion';
    if(preg_match('/recommend|what should i (hear|listen)/',$q))return 'player_recommend';
    if(preg_match('/\\b(?:admin|my admin|management)\\b.*\\b(?:campaigns?|crm|newsletter|fan segments?)\\b|\\b(?:campaigns?|crm)\\b.*\\b(?:dashboard|overview|metrics|status)\\b/',$q))return 'admin_campaign_overview';
    if(preg_match('/\b(fan community|community feed|community posts?|open community)\b/',$q))return 'community_browse';
    if(preg_match('/\b(newsletter|mailing list|email list)\b/',$q))return 'newsletter_join';
    if(preg_match('/\b(campaign|offer|free download|free song|discount|vip|exclusive|presale|early access)\b/',$q))return 'campaign_offer';
    if(preg_match('/\b(my (?:record )?player (?:upgrades?|parts?|modules?)|what (?:player )?parts? do i own|which (?:player )?parts? (?:are|have been) unlocked|tonearm upgrades?|turntable upgrades?|player components?|upgrade (?:my|the) (?:record )?player)\b/',$q))return 'player_parts_support';
    if(preg_match('/\b(merch|merchandise|shop|store)\b/',$q))return 'store_browse';
    if(preg_match('/am i (?:on|subscribed)|my newsletter|my fan profile|fan status/',$q))return 'fan_profile';
    if(preg_match('/\b(search|find)\b.*\b(stonefellow|site|everything|anything|stories?|videos?|photos?|galleries|shows?|merch|products?|offers?)\b|\bsearch (?:the )?(?:whole )?(?:site|stonefellow)\b/',$q))return 'site_search';
    if(preg_match('/\b(find|search)\b.*\b(song|songs|track|tracks|music|release|releases)\b|\b(songs?|tracks?|music)\s+(?:about|with|for)\b|show (?:me )?.*(?:songs?|tracks?) (?:about|with)/',$q))return 'catalog_search';
    if(preg_match('/catalog|show (me )?(songs|music)|look around/',$q))return 'catalog_browse';
    if(preg_match('/\b(where is my order|where is my vinyl|my vinyl|my record order|order status|vinyl production|custom record|pressing status|artwork approval|tracking|shipment|shipped|delivery|refund|return|support case|customer support|order help)\b/',$q))return 'order_support';
    if(preg_match('/\b(tickets?|rsvp|guest list|check.?in|vip tickets?|meet.?greet|presale|reservation)\b/',$q))return 'ticketing_info';
    if(preg_match('/\b(book stonefellow|booking inquiry|booking request|hire stonefellow|contact stonefellow|professional inquiry|business inquiry|press inquiry|media inquiry|licen[sc](?:e|ing)|sync request|sync licensing|collaborat(?:e|ion))\b/',$q))return 'professional_contact';
    if(preg_match('/\b(videos?|music videos?|visualizers?|live sessions?|behind the scenes|short films?)\b/',$q))return 'videos_browse';
    if(preg_match('/\b(photos?|photo galleries?|gallery|galleries|photographs?|pictures?|visual archive)\b/',$q))return 'photos_browse';
    if(preg_match('/\b(open|show|browse)\b.*\b(shows?|concerts?|tour dates?|live archive)\b|\b(upcoming shows?|tour dates?)\b/',$q))return 'shows_browse';
    if(preg_match('/\b(setlist|concert|gig|show|tour)\b|played live|where did .* play|when did .* play/',$q))return 'show_info';
    if(preg_match('/\b(archive|timeline|eras?|chronolog(?:y|ical)|recording sessions?)\b/',$q))return 'archive_browse';
    if(preg_match('/album|release| ep |single/',$q))return 'release_browse';
    if(preg_match('/save (?:this |the )?(?:agent )?(?:listening )?session|save (?:these|those) songs/',$q)&&str_contains($q,'playlist'))return 'playlist_save_session';
    if(preg_match('/(?:make|create|build|curate).*playlist|playlist.*(?:make|create|build|curate)/',$q))return 'playlist_create';
    if(preg_match('/my playlists|show (?:me )?(?:my )?playlists|open playlists/',$q))return 'playlist_open';
    if(preg_match('/remove duplicates|dedupe .*?(record|build|mixtape)|duplicate tracks/',$q))return 'builder_dedupe';
    if(preg_match('/save (?:this |the |my )?(?:record|vinyl|cassette|mixtape|build)/',$q))return 'builder_save';
    if(preg_match('/move .* side [ab]|side [ab].*move/',$q))return 'builder_move';
    if(preg_match('/fill .*side [ab]|finish .*side [ab]/',$q))return 'builder_fill';
    if((string)($client['view']??'')==='builder'&&preg_match('/finish (?:this|the|my) (?:record|vinyl|cassette|mixtape|build)|fill (?:the )?(?:remaining )?(?:time|space)|finish it/',$q))return 'builder_fill';
    if(preg_match('/make|create|build/',$q)&&preg_match('/record|vinyl|cassette|mixtape/',$q))return 'builder_open';
    if(preg_match('/add .* (record|vinyl|cassette|side [ab])|put .* on/',$q))return 'builder_add';
    if(preg_match('/cart|checkout/',$q))return 'cart_open';
    if(preg_match('/\b(buy|purchase|order)\b/',$q))return 'purchase_request';
    if(preg_match('/notification preferences|notification settings|email reminders/',$q))return 'notification_preferences';
    if(preg_match('/notifications|my reminders|what did i miss|show my alerts/',$q))return 'notifications_open';
    if(preg_match('/my library|saved music|my collections|show (?:me )?(?:my )?(?:favorites|saved tracks|saved releases)|my purchases/',$q))return 'library_open';
    if(preg_match('/my account|profile/',$q))return 'account_open';
    if(preg_match('/membership|member benefits?|vip access|member content|exclusive downloads?|presale|early access|my tier/',$q))return 'membership_info';
    if(preg_match('/plan|package|subscription|free trial|active tokens?/',$q))return 'plans_open';
    if(preg_match('/lyrics?|credits?|who wrote|who produced|who played|personnel|isrc|bmi|ascap|story|about this song|other versions?|version of|when (?:was|did).*record|recording session/',$q))return 'track_info';
    if(preg_match('/knowledge|notes?|document|history|why did|what does|meaning/',$q))return 'knowledge_question';
    return 'general_conversation';
}
function sf_agent_policy(string $route,string $message,array $client=[],?int $userId=null): array {
    if($route==='song_capture_start'&&sf_agent_explicit_song_capture_route($message,$client)==='song_capture_live_start')
        $route='song_capture_live_start';
    $active=(string)($client['active_track_id']??'');
    // Player-owned capture actions operate on the browser's reported state.
    // They must not require a catalog lookup or a private DB read just to
    // start, stop, or submit a captured section; the upload endpoint later
    // checks the published catalog independently before provider processing.
    $captureAction=in_array($route,['song_capture_start','song_capture_live_start','song_capture_stop','song_capture_status','song_capture_transcribe','song_capture_analyze'],true);
    $track=($captureAction||in_array($route,['playlist_random','canvas_discuss'],true))?null:sf_agent_find_track($message,$active);
    $action=['type'=>'none'];$text='';$profile='none';$needs=false;$confirm=false;
    switch($route){
        case 'canvas_discuss':
            if(($userId??0)<1||($client['public_canvas_enabled']??0)!==1)$text='Open the signed-in canvas to discuss a design.';
            elseif(strlen($message)>4000)$text='Shorten this canvas message so I can discuss it with the design agent.';
            else{$action=['type'=>'canvas_discuss','brief'=>$message];$text='Let’s discuss the canvas idea.';}
            break;
        case 'song_capture_live_start':
            // A model-selected route must still be backed by an explicit
            // listener request before opening a saved lyric selection.
            $interpretAfter=(bool)preg_match('/\blisten(?:ing)?\b.*\b(?:interpret\w*|analy[sz]\w*|lyric\s+meaning)\b/i',$message);
            if(sf_agent_explicit_song_capture_route($message,$client)!=='song_capture_live_start'||
                (!preg_match('/\b(?:start|begin|enable|activate|turn\s+on|show|display|transcrib\w*|give|write)\b/i',$message)
                  &&!preg_match('/^\s*(?:live|real[- ]?time)\s+(?:lyric\s+|song\s+|audio\s+)?(?:captions|lyrics|transcription)\s*[.!?]*\s*$/i',$message)
                  &&!$interpretAfter))
                $text='Say “listen and interpret the lyrics” to start selecting a song section.';
            elseif($active===''||empty($client['player_is_playing']))$text='Play a published song first, then ask to listen to its lyrics.';
            elseif(!empty($client['song_capture_live_enabled']))$text='A lyric selection is already active.';
            else{$action=['type'=>'song_capture_live_start','interpret_on_stop'=>$interpretAfter];$text=$interpretAfter
                    ?'Starting lyric listening. Stop to review the transcript, then choose interpretation.'
                    :'Starting lyric listening for the current song. Stop to see the saved lyrics for your selection.';}
            break;
        case 'song_capture_analyze':
            if(empty($client['song_lyric_draft_available']))$text='First capture and transcribe a song section. Then I can analyze or research the lyrics you heard.';
            else{$action=['type'=>'song_capture_analyze','question'=>sf_clean_text($message,700)];$text='Analyzing the captured lyric draft using approved song context.';}
            break;
        case 'song_capture_transcribe':
            if(!empty($client['song_capture_active']))$text='Stop the song capture first, then I can transcribe the section you just heard.';
            elseif(empty($client['song_capture_available']))$text='There is no finished song section to transcribe. Ask me to listen to a verse first.';
            else{$action=['type'=>'song_capture_transcribe'];$text='Transcribing the captured song section as an unverified draft.';}
            break;
        case 'song_capture_start':
            if($active===''||empty($client['player_is_playing']))$text='Play a published song first, then ask me to listen to a verse or section.';
            elseif(!empty($client['song_capture_active']))$text='I am already listening to this song section.';
            else{$action=['type'=>'song_capture_start'];$text='I will capture the current song section using the player audio. Say stop listening to finish.';}
            break;
        case 'song_capture_stop':
            if(!empty($client['song_capture_active'])){$action=['type'=>'song_capture_stop'];$text='Stopping song capture.';}
            else $text='There is no song-section capture in progress.';
            break;
        case 'song_capture_status':
            $action=['type'=>'song_capture_status'];$text='Checking song capture status.';break;
        case 'page_context':
            $page=sf_agent_public_page_context($client,sf_agent_public_catalog(),sf_agent_public_releases_for_navigation());
            $text='You are viewing '.$page['label'].'. ';
            $tips=['track'=>'You can ask me to play or save this song, or add it to your record build.',
                'release'=>'You can browse its tracklist or ask me to open a particular song.',
                'music'=>'Search for a song or ask me to open a published track by name.',
                'library'=>'Browse your saved tracks, releases, collections and playlists.',
                'builder'=>'Add songs, arrange the two sides and save the record draft.',
                'store'=>'Review available music and merchandise; checkout always needs your confirmation.',
                'agent-chat'=>'Ask about music, playback, your collection or another installed page.'];
            $text.=$tips[$page['view']]??'Ask me to open an installed page or find a published song or release.';
            break;
        case 'page_detail':
            $detail=sf_agent_public_detail_target($message,$client);
            if(($detail['status']??'')==='found'){
                $action=['type'=>'open_view','view'=>$detail['kind'],'id'=>$detail['id']];
                $text='Opening '.$detail['kind'].' “'.$detail['title'].'”.';
            }elseif(($detail['status']??'')==='ambiguous'){
                $text='There is more than one published '.($detail['kind']??'record').' with that title. Please choose it from the catalog.';
            }else{$text='I could not find that published '.($detail['kind']??'record').'. Try its exact title in the catalog.';}
            break;
        case 'page_navigate':
            $page=sf_agent_public_page_target($message);
            if($page!==null){
                $destination=$page['view'];
                if($destination==='community'&&empty(sf_site_settings()['fan_community_enabled'])){
                    $destination='newsletter';
                    $text='The fan community is not open yet. I’ll open the newsletter page.';
                }else{$text='Opening '.$page['label'].'.';}
                $action=['type'=>'open_view','view'=>$destination];
            }else{$text='I can open an installed Stonefellow page. Which page would you like?';}
            break;
        case 'favorite_save':
        case 'favorite_remove':
            if($track){
                $desired=$route==='favorite_save';
                $action=['type'=>'set_favorite_track','track_id'=>(string)$track['id'],'favorite'=>$desired];
                $text=$desired?'I’ll add “'.($track['title']??'').'” to your favorites.':'I’ll remove “'.($track['title']??'').'” from your favorites.';
            }else{
                $action=['type'=>'open_library','tab'=>'tracks'];
                $text='Open My Library and select the track you want to change.';
            }
            break;

        case 'player_play_from_release':
            $request=sf_agent_release_request($message,$client);
            $album=sf_agent_release_play_plan((string)($request['title']??''),sf_agent_public_catalog(),$active,[],!empty($request['different']));
            $action=$album['action'];$text=$album['text'];$track=$album['track'];break;
        case 'player_play_named':
            $requested=sf_agent_named_playback_query($message);
            $plan=sf_agent_named_playback_plan($requested??'',sf_agent_public_catalog(),$active);
            $action=$plan['action'];$text=$plan['text'];$track=$plan['track'];
            break;
        case 'player_recommend':
            $track=sf_agent_recommend_track($message,$active,$userId,(string)($client['timezone']??'UTC'));if($track){$action=['type'=>'play_track','track_id'=>(string)$track['id']];$text='I’d start with “'.($track['title']??'').'.”';}$profile='recommendation';break;
        case 'admin_campaign_overview':
            if(empty($client['_authorized_admin'])){
                $route='campaign_offer';$action=['type'=>'open_view','view'=>'campaigns'];$text='See current public offers and campaigns.';$profile='commerce';
            }else{
                $c=sf_campaign_admin_summary();$f=sf_crm_admin_summary();
                $text='Stonefellow campaign overview: '.(int)($c['campaigns']??0).' total campaigns, '.(int)($c['active']??0).' published, '.(int)($c['participants']??0).' participants, and '.(int)($f['newsletter']??0).' opted-in newsletter contacts. Drafting, publishing, and outreach remain administrator-confirmed actions in Admin → Campaigns.';
                $action=['type'=>'none'];
                $profile='none';
            }
            break;
        case 'home_suggestion':
            if((int)$userId>0){$home=sf_home_state((int)$userId);$suggestion=(array)($home['suggestion']??[]);$action=['type'=>'open_view','view'=>'home'];$text=(string)($suggestion['title']??'I left you a suggestion on your home page.');if(!empty($suggestion['text']))$text.=' '.(string)$suggestion['text'];$profile='recommendation';}
            else{$action=['type'=>'open_view','view'=>'home'];$text='Open your Stonefellow home and I’ll give you a suggestion for today.';}
            break;
        case 'listening_session_start':
            $session=sf_agent_listening_session_create((int)$userId,$message,'mix',$active?:null);$action=['type'=>'start_listening_session','session'=>$session];$text='I built “'.$session['title'].'.” I’ll keep the music moving and adapt as you react.';$profile='recommendation';break;
        case 'listening_session_release':
            $session=sf_agent_listening_session_create((int)$userId,$message,'release',$active?:null);$action=['type'=>'start_listening_session','session'=>$session];$text='Starting “'.$session['title'].'” from the beginning.';$profile='catalog';break;
        case 'listening_session_guided_release':
            $session=sf_agent_listening_session_create((int)$userId,$message,'guided_release',$active?:null);$action=['type'=>'start_listening_session','session'=>$session];$text='Starting a guided listen to “'.$session['title'].'.” I’ll add context between tracks when it helps.';$profile='catalog';break;
        case 'queue_open':$action=['type'=>'open_queue'];$text='Here’s your Up Next queue.';break;
        case 'queue_clear':$action=['type'=>'queue_clear'];$text='I’ll clear your Up Next queue.';break;
        case 'queue_add':
        case 'queue_play_next':
        case 'queue_remove':
            if($track){$type=$route==='queue_add'?'queue_add_track':($route==='queue_play_next'?'queue_play_next':'queue_remove_track');$action=['type'=>$type,'track_id'=>(string)$track['id']];$text=$route==='queue_add'?'I’ll add “'.($track['title']??'').'” to Up Next.':($route==='queue_play_next'?'“'.($track['title']??'').'” will play next.':'I’ll remove “'.($track['title']??'').'” from Up Next.');}
            else{$action=['type'=>'open_queue'];$text='Open Up Next and choose the track you want.';}
            break;
        case 'player_pause':$action=['type'=>'pause_player'];$text='I’ll pause the player.';break;
        case 'player_stop':$action=['type'=>'stop_player'];$text='I’ll stop the music and return to the start.';break;
        case 'player_resume':$action=['type'=>'resume_player'];$text='I’ll resume the player.';break;
        case 'player_next':$action=['type'=>'next_track'];$text='I’ll skip to the next track.';break;
        case 'player_previous':$action=['type'=>'previous_track'];$text='I’ll go back one track.';break;
        case 'player_status':$action=['type'=>'player_status'];$text='Checking the player.';break;
        case 'player_volume':$action=sf_agent_player_volume_action($message);$text='I’ll adjust the Stonefellow player volume.';break;
        case 'site_search':
            $query=sf_search_extract_intent_query($message);$search=sf_site_search(['q'=>$query,'limit'=>8]);$count=(int)($search['result_count']??0);$top=(array)($search['results'][0]??[]);$action=['type'=>'open_site_search','query'=>$query,'result_type'=>'all'];$text=$count>0?'I found '.$count.' public Stonefellow result'.($count===1?'':'s').($top?' led by “'.(string)($top['title']??'').'.”':'')." I’ll open site search.":"I didn’t find a public Stonefellow match, but I’ll open site search with suggestions.";$profile='catalog';break;
        case 'catalog_list':
            $text=sf_agent_catalog_list_text(sf_agent_public_catalog());$profile='none';$needs=false;break;
        case 'catalog_search':
            $query=sf_search_extract_intent_query($message);$search=sf_catalog_search(['q'=>$query,'limit'=>6],$userId&&$userId>0?$userId:null);$count=(int)($search['result_count']??0);$top=(array)($search['results'][0]??[]);$action=['type'=>'open_search','query'=>$query];$text=$count>0?'I found '.$count.' catalog match'.($count===1?'':'es').($top?' led by “'.(string)($top['title']??'').'.”':'')." I’ll open the results.":"I didn’t find an exact catalog match, but I’ll open search with suggestions.";$profile='catalog';break;
        case 'catalog_browse':$action=['type'=>'open_view','view'=>'music'];$text='Here’s the Stonefellow catalog.';break;
        case 'community_browse':if(!empty(sf_site_settings()['fan_community_enabled'])){$action=['type'=>'open_view','view'=>'community'];$text='Here’s the Stonefellow fan community.';}else{$action=['type'=>'open_view','view'=>'newsletter'];$text='The fan community is not open yet. The fan CRM and newsletter are still active, and you can join the newsletter here.';}$profile='crm';break;
        case 'newsletter_join':$action=['type'=>'open_view','view'=>'newsletter'];$text='Here is the Stonefellow newsletter signup. You control whether Stonefellow can email you.';$profile='crm';break;
        case 'campaign_offer':$match=function_exists('sf_campaign_match_query')?sf_campaign_match_query($message):null;if($match){$action=['type'=>'open_view','view'=>'campaign','slug'=>$match['slug']];$text='There is an active Stonefellow campaign: “'.$match['name'].'.” I’ll open it.';$profile='commerce';}else{$action=['type'=>'open_view','view'=>'store'];$text='I do not see a matching active campaign right now. Here is the Stonefellow store.';$profile='commerce';}break;
        case 'store_browse':$action=['type'=>'open_view','view'=>'store'];$text='Here’s the Stonefellow store.';$profile='commerce';break;
        case 'membership_info':$action=['type'=>'open_view','view'=>'membership'];$text='Here is your Stonefellow membership and VIP access.';$profile='account';$needs=true;break;
        case 'fan_profile':$action=['type'=>'open_view','view'=>'community'];$profile='crm';$needs=true;break;
        case 'ticketing_info':$action=['type'=>'open_view','view'=>'tickets'];$text='Here are Stonefellow ticket, RSVP, presale and VIP offers. I can explain your access, but reservations and check-in require explicit user or Admin actions.';$profile='commerce';$needs=true;break;
        case 'professional_contact':$type=preg_match('/book|hire|booking/',$message)?'booking':(preg_match('/press|media|journalist|interview/',$message)?'press':(preg_match('/licen[sc]|sync/',$message)?'licensing':(preg_match('/collaborat/',$message)?'collaboration':'general')));$action=['type'=>'open_view','view'=>'contact','inquiry_type'=>$type];$text='Here is the Stonefellow professional contact form. Submitting it lets Stonefellow reply about that inquiry only; it does not subscribe you to marketing.';break;
        case 'videos_browse':$action=['type'=>'open_view','view'=>'videos'];$text='Here are Stonefellow’s published videos, live sessions, visualizers and films.';$profile='catalog';break;
        case 'photos_browse':$action=['type'=>'open_view','view'=>'photos'];$text='Here are Stonefellow’s published photo galleries and visual archive.';$profile='catalog';break;
        case 'shows_browse':$action=['type'=>'open_view','view'=>'shows'];$text='Here are Stonefellow’s upcoming shows and live archive.';$profile='catalog';break;
        case 'show_info':$action=['type'=>'open_view','view'=>'shows'];$profile='catalog';$needs=true;break;
        case 'archive_browse':$action=['type'=>'open_view','view'=>'archive'];$text='Here is the Stonefellow music archive — recordings, versions, sessions and releases in context.';$profile='catalog';break;
        case 'release_browse':$action=['type'=>'open_view','view'=>'releases'];$text='Here are the releases.';$profile='catalog';break;
        case 'playlist_open':$action=['type'=>'open_view','view'=>'account'];$text='Your playlists are in My Stonefellow.';$profile='account';break;
        case 'playlist_random':
            $ids=sf_agent_random_playlist_track_ids(sf_agent_public_catalog(),7);
            $action=$ids?['type'=>'load_temporary_playlist','name'=>'Stonefellow Random Mix','track_ids'=>$ids]:['type'=>'none'];
            $text=$ids?'I’ll load a temporary random mix into the player and open its song queue.':'There are no playable published songs available for a random mix.';
            $profile='recommendation';break;
        case 'playlist_create':
            $ids=sf_agent_playlist_track_ids($message,$active?:null,7,$userId);$name=sf_agent_playlist_name($message);$action=['type'=>'create_playlist','name'=>$name,'track_ids'=>$ids,'visibility'=>'private','source_type'=>'agent'];$text='I’ll create “'.$name.'” in your playlists.';$profile='recommendation';break;
        case 'playlist_save_session':
            $name=sf_agent_playlist_name($message,'Agent Listening Session');$sessionId=(string)($client['agent_listening_session_id']??'');$action=$sessionId!==''?['type'=>'save_current_listening_session','session_id'=>$sessionId,'name'=>$name]:['type'=>'save_agent_session','name'=>$name];$text=$sessionId!==''?'I’ll save this exact listening session as “'.$name.'”.':'I’ll save the recent songs I played for you as “'.$name.'”.';$profile='account';break;
        case 'listening_session_like':
        case 'listening_session_dislike':
            $sessionId=(string)($client['agent_listening_session_id']??'');if($sessionId!==''&&$active!==''){$sentiment=$route==='listening_session_like'?'like':'dislike';$action=['type'=>'session_feedback','session_id'=>$sessionId,'track_id'=>$active,'sentiment'=>$sentiment];$text=$sentiment==='like'?'Got it. I’ll remember that you like this direction.':'Got it. I’ll steer away from this direction.';$profile='recommendation';}else{$text='Start an Agent listening session first so I can attach that preference to the right track.';}break;
        case 'listening_session_end':
            $sessionId=(string)($client['agent_listening_session_id']??'');if($sessionId!==''){$action=['type'=>'end_listening_session','session_id'=>$sessionId];$text='Listening session ended.';}else{$text='There isn’t an active Agent listening session to end.';}break;
        case 'builder_open':$action=['type'=>'open_view','view'=>'builder'];$text='Let’s build your record.';break;
        case 'builder_add':
            $side=preg_match('/side\s*([ab])/i',$message,$m)?strtoupper((string)$m[1]):'';
            if($track){$action=['type'=>'builder_add_track','track_id'=>(string)$track['id']];if(in_array($side,['A','B'],true))$action['side']=$side;$text='I’ll add “'.($track['title']??'').'”'.($side!==''?' to Side '.$side:' to the current build').'.';}
            else {$action=['type'=>'open_view','view'=>'builder'];$text='Open the builder and tell me which track you want to add.';}
            break;
        case 'builder_move':
            $side=preg_match('/side\s*([ab])/i',$message,$m)?strtoupper((string)$m[1]):'';
            if($track&&in_array($side,['A','B'],true)){$action=['type'=>'builder_move_track','track_id'=>(string)$track['id'],'side'=>$side];$text='I’ll move “'.($track['title']??'').'” to Side '.$side.'.';}
            else{$action=['type'=>'open_view','view'=>'builder'];$text='Open the builder and tell me which track and side you want.';}
            break;
        case 'builder_fill':
            $side=preg_match('/side\s*([ab])/i',$message,$m)?strtoupper((string)$m[1]):'both';$action=['type'=>'builder_fill','side'=>$side];$text=$side==='both'?'I’ll fill the remaining time while preserving your current sequence.':'I’ll fill the remaining time on Side '.$side.'.';$profile='recommendation';break;
        case 'builder_dedupe':
            $action=['type'=>'builder_dedupe'];$text='I’ll remove duplicate tracks and keep the first occurrence of each song.';break;
        case 'builder_save':
            $action=['type'=>'builder_save'];$text='I’ll save the current build as a draft.';$profile='account';break;
        case 'cart_open':$action=['type'=>'open_view','view'=>'cart'];$text='Here’s your cart.';$profile='commerce';break;
        case 'player_parts_support':
            $action=['type'=>'open_view','view'=>'builder'];$profile='account';
            $text='You can explore record player components in the Builder → Edit Record Player. Paid parts unlock only after your own confirmed checkout.';
            if($userId!==null&&$userId>0){
                $ownedParts=array_fill_keys(sf_turntable_owned($userId),true);
                $premiumOwned=[];$availableParts=[];
                foreach(sf_turntable_catalog() as $part){
                    if((int)($part['price_cents']??0)<=0)continue;
                    if(isset($ownedParts[(string)$part['id']]))$premiumOwned[]=(string)$part['name'];
                    else $availableParts[]=(string)$part['name'];
                }
                $text='Your account has '.count($premiumOwned).' premium player upgrade'.(count($premiumOwned)===1?'':'s').' unlocked.'
                    .($premiumOwned?' Owned: '.implode(', ',array_slice($premiumOwned,0,5)).'.':'')
                    .($availableParts?' Available to preview: '.implode(', ',array_slice($availableParts,0,3)).'.':'')
                    .' Open Builder → Edit Record Player to preview upgrades. Purchasing still requires checkout confirmation.';
            }else{$text='Sign in to see your owned player upgrades. You can preview available components in Builder → Edit Record Player; purchases require checkout confirmation.';}
            break;
        case 'order_support':
            $action=['type'=>'open_view','view'=>'account'];$profile='account';
            $text='I can show your own Stonefellow order and shipment details in My Account. I cannot change production, shipping, or refunds.';
            if($userId!==null && $userId>0 && preg_match('/vinyl|custom record|production|pressing|artwork approval|where is my order|order status/i',$message)){
                require_once __DIR__.'/vinyl-customer-status.php';
                $q=sf_db()->prepare('SELECT email FROM users WHERE id=? LIMIT 1');$q->execute([$userId]);
                $owned=sf_vinyl_customer_status($userId,(string)($q->fetchColumn()?:''),3);
                if($owned){
                    $latest=$owned[0];
                    $details=[];
                    foreach($latest['lines'] as $line)$details[]='Item '.($line['item_index']+1).' ('.($line['type']==='album_vinyl'?'album':'custom').') is '.str_replace('_',' ',$line['status']);
                    $text='Your vinyl order '.(string)$latest['order_id'].'. '.implode('. ',$details).'. '
                        .'Shipping is '.str_replace('_',' ',(string)$latest['shipping_status']).'. '
                        .'I can open My Account for more information.';
                }else{$text='I could not find a vinyl production update associated with your account. You can check My Account for order details.';}
            }
            break;
        case 'purchase_request':
            // Existing Agent action is navigation ONLY. Verified paid music
            // belongs in My Library; never prompt the owner to buy it again.
            $profile='commerce';$confirm=true;
            $action=['type'=>'open_view','view'=>'cart'];
            $text='I can open the cart. You will review current prices and confirm any purchase at checkout.';
            if($track){
                try{
                    $vinyl=(bool)preg_match('/\\b(?:vinyl|record|pressing)\\b/i',$message);
                    $decision=sf_fan_commerce_decision($userId,$track['id'],$vinyl);
                    if($decision['next_view']==='open_library'){
                        $action=['type'=>'open_library','tab'=>'purchases'];
                        $text='You already own “'.$decision['title'].'” in your verified Stonefellow purchase library. I can open My Library.';
                    }elseif($decision['next_view']==='open_builder'){
                        $action=['type'=>'open_view','view'=>'builder'];
                        $text='“'.$decision['title'].'” is eligible for custom vinyl review. The Builder checks print licenses, exact pricing, and availability before any order.';
                    }else{
                        $action=['type'=>'open_view','view'=>'track','id'=>$decision['track_id']];
                        $text=$decision['reason'].' I can open the song. Any digital price comes from the cart quote and checkout.';
                    }
                }catch(InvalidArgumentException){
                    // Keep the canonical cart fallback without disclosing any
                    // unpublished or unknown catalog material.
                }
            }
            break;
        case 'notifications_open':$action=['type'=>'open_notifications'];$count=(int)($client['notification_unread']??0);$text=$count>0?'You have '.$count.' unread notification'.($count===1?'':'s').'. I’ll open them.':'You’re caught up. I’ll open your activity drawer.';$profile='account';break;
        case 'notification_preferences':$action=['type'=>'open_view','view'=>'account'];$text='Your notification preferences are in My account. You can control in-app and email reminders there.';$profile='account';break;
        case 'library_open':
            $tab='all';$mq=strtolower($message);if(str_contains($mq,'collection'))$tab='collections';elseif(str_contains($mq,'purchase'))$tab='purchases';elseif(str_contains($mq,'playlist'))$tab='playlists';elseif(str_contains($mq,'release'))$tab='releases';elseif(str_contains($mq,'track')||str_contains($mq,'saved music')||str_contains($mq,'favorite'))$tab='tracks';$action=['type'=>'open_library','tab'=>$tab];$text='Here’s your My Library'.($tab!=='all'?' — '.ucfirst($tab):'').'.';$profile='account';break;
        case 'account_open':$action=['type'=>'open_view','view'=>'account'];$text='Here’s your account.';$profile='account';break;
        case 'plans_open':$action=['type'=>'open_view','view'=>'plans'];$text='Here are the Stonefellow plans and Active Token options.';$profile='account';break;
        case 'track_info':
            $profile='catalog';$needs=true;if($track)$action=['type'=>'show_track','track_id'=>(string)$track['id']];break;
        case 'knowledge_question':$profile='knowledge';$needs=true;break;
        case 'general_conversation':default:$profile='catalog';$needs=true;break;
    }
    return ['route'=>$route,'action'=>$action,'action_name'=>(string)($action['type']??'none'),'context_profile'=>$profile,'needs_llm'=>$needs,'requires_confirmation'=>$confirm,'text'=>$text,'track'=>$track];
}
function sf_jev_endpoint(string $url): string {
    $url=rtrim(trim($url),'/');if($url==='')return '';
    if(preg_match('#/api/jev/run$#',$url))return $url;
    $parts=parse_url($url);$path=(string)($parts['path']??'');
    if($path===''||$path==='/')return $url.'/api/jev/run';
    return $url;
}
function sf_agent_jev_route(string $message,array $client=[]): ?array {
    $d=sf_ai_resolve_decision();if(!$d)return null;$url=sf_jev_endpoint((string)($d['endpoint_url']??''));if($url==='')return null;
    $model=trim((string)($d['model']??''))?:'typesafe/jev-1.13';
    $state=['message'=>$message,'current_view'=>(string)($client['view']??'home'),'active_track_id'=>(string)($client['active_track_id']??''),'player_is_playing'=>(int)($client['player_is_playing']??0),'player_volume_percent'=>(int)($client['player_volume_percent']??0),'player_position_seconds'=>(int)($client['player_position_seconds']??0),'player_duration_seconds'=>(int)($client['player_duration_seconds']??0),'builder_format'=>(string)($client['builder_format']??''),'builder_side_a_count'=>(int)($client['builder_side_a_count']??0),'builder_side_b_count'=>(int)($client['builder_side_b_count']??0),'builder_side_a_seconds'=>(int)($client['builder_side_a_seconds']??0),'builder_side_b_seconds'=>(int)($client['builder_side_b_seconds']??0),'builder_limit_seconds'=>(int)($client['builder_limit_seconds']??0),'builder_draft_id'=>(int)($client['builder_draft_id']??0),'queue_count'=>(int)($client['queue_count']??0),'home_suggestion_kind'=>(string)($client['home_suggestion_kind']??''),'home_suggestion_title'=>(string)($client['home_suggestion_title']??''),'notification_unread'=>(int)($client['notification_unread']??0),'latest_notification_title'=>(string)($client['latest_notification_title']??''),'current_search_query'=>(string)($client['search_query']??'')];
    $criteria=[
        'admin_campaign_overview'=>'Administrator asks for aggregate CRM or campaign dashboard status; never expose contact records.',
        'player_play_named'=>'Explicitly asks to play a named Stonefellow song or the current song.',
        'player_recommend'=>'Asks for one recommendation or one next song.',
        'home_suggestion'=>'Asks for today’s personalized Stonefellow home suggestion or what the Agent suggests today.',
        'listening_session_start'=>'Asks for play me something, a mood/theme session, or continuous agent listening.',
        'listening_session_release'=>'Asks to play through a named album/release.',
        'listening_session_guided_release'=>'Asks for a guided album/release listening experience with context between tracks.',
        'player_pause'=>'Asks to pause current music playback without rewinding.',
        'player_stop'=>'Asks to stop current music and reset its playback position.',
        'playlist_random'=>'Asks to build a temporary shuffled playlist and open its song queue.',
        'player_resume'=>'Asks to resume or unpause the current song.',
        'player_volume'=>'Asks to set, increase, decrease, mute or unmute the current music volume.',
        'player_status'=>'Asks what song is playing, whether the player is paused or what the playback progress is.',
        'player_next'=>'Asks for the next song or to skip.',
        'player_previous'=>'Asks to go back to the previous song.',
        'favorite_save'=>'Asks to add a specific or current song to personal favorites.',
        'favorite_remove'=>'Asks to remove a specific or current song from personal favorites.',
        'queue_open'=>'Asks to show/open the Up Next queue.',
        'queue_add'=>'Asks to add a named/current track to the end of Up Next.',
        'queue_play_next'=>'Asks to make a named/current track play next.',
        'queue_remove'=>'Asks to remove a named/current track from Up Next.',
        'queue_clear'=>'Asks to clear the Up Next queue.',
        'page_navigate'=>'Explicitly asks to switch to an installed Stonefellow page without modifying data.',
        'site_search'=>'Asks to search across the public Stonefellow site, including music, shows, stories, videos, photos, merch or offers.',
        'catalog_list'=>'Asks for every currently published catalog song title, without omissions or invented titles.',
        'catalog_search'=>'Asks to find/search Stonefellow tracks or releases by title, mood, theme, lyric, credit, story, or other catalog clue.',
        'catalog_browse'=>'Asks to browse or show the Stonefellow song catalog.',
        'community_browse'=>'Asks to open or browse the Stonefellow fan community or community posts.',
        'newsletter_join'=>'Asks about joining, leaving, or finding the Stonefellow newsletter or mailing list.',
        'campaign_offer'=>'Asks about an active Stonefellow campaign, free download, discount, VIP offer, exclusive, presale, or early-access offer.',
        'store_browse'=>'Asks to browse Stonefellow merchandise, products, shop, or store.',
        'fan_profile'=>'Asks about their own fan CRM state, newsletter subscription, or fan profile.',
        'professional_contact'=>'Asks to contact, book, hire, license/sync, collaborate with, or send a professional inquiry to Stonefellow.',
        'videos_browse'=>'Asks to browse Stonefellow videos, music videos, live sessions, visualizers, behind-the-scenes work, or short films.',
        'photos_browse'=>'Asks to browse Stonefellow photos, photo galleries, photographs, pictures, or the visual archive.',
        'shows_browse'=>'Asks to browse Stonefellow shows, concerts, tour dates, or the live archive.',
        'show_info'=>'Asks about a specific show, concert, tour, venue, date, setlist, or live performance.',
        'archive_browse'=>'Asks to browse the Stonefellow archive, chronology, eras, recording sessions, or version history.',
        'release_browse'=>'Asks to browse albums, EPs, singles, releases, or release pages.',
        'playlist_open'=>'Asks to see or open their playlists.',
        'playlist_create'=>'Asks the agent to create, curate, or build a playlist.',
        'playlist_save_session'=>'Asks to save the current/recent Agent listening session as a playlist.',
        'listening_session_like'=>'Says they like/love the current session track.',
        'listening_session_dislike'=>'Says they dislike the current session track or it is not for them.',
        'listening_session_end'=>'Asks to end/close the active listening session.',
        'track_info'=>'Asks factual questions about a track, lyrics, credits, writers, producers, personnel, recording session, alternate versions, ISRC, or song story.',
        'knowledge_question'=>'Asks a broader factual/history/meaning question that may require approved knowledge documents.',
        'builder_open'=>'Asks to create, build, or continue a custom record, vinyl, cassette, or mixtape.',
        'builder_add'=>'Asks to put a song onto the current custom-media build.',
        'builder_move'=>'Asks to move a song to Side A or Side B of the current build.',
        'builder_fill'=>'Asks to fill remaining time/space or finish a side/current build.',
        'builder_dedupe'=>'Asks to remove duplicate tracks from the current build.',
        'builder_save'=>'Asks to save the current build as a draft.',
        'cart_open'=>'Asks to view cart or checkout.',
        'purchase_request'=>'Asks to buy, purchase, or order something.',
        'notifications_open'=>'Asks to see notifications, reminders, alerts, or what they missed.',
        'notification_preferences'=>'Asks to manage notification or email reminder preferences.',
        'library_open'=>'Asks for My Library, saved music, collections, favorites, or purchases.',
        'account_open'=>'Asks for account/profile settings.',
        'plans_open'=>'Asks about plans, packages, subscriptions, free trial, or Active Tokens.',
        'general_conversation'=>'General conversation that should be answered by the language model.'
    ];
    $j=sf_http_json($url,['Authorization: Bearer '.$d['api_key']],['requestId'=>sf_agent_uuid(),'model'=>$model,'state'=>$state,'questions'=>['route'=>['type'=>'choice','instructions'=>'Choose exactly one Stonefellow route. Prefer a deterministic site/tool route whenever the request clearly maps to one; use general_conversation only when no tool or factual route fits.','criteria'=>$criteria]]],40);
    $data=(array)($j['data']??[]);$usage=(array)($data['result']['usage']??$j['usage']??[]);$route=(string)($data['result']['answers']['route']['choice']??$j['answers']['route']['choice']??'');
    if(!isset($criteria[$route]))$route='general_conversation';
    return ['route'=>$route,'provider'=>'jev','model'=>$model,'run_id'=>(string)($data['id']??''),'status'=>(string)($data['status']??''),'input_tokens'=>(int)($data['inputTokens']??$usage['input_tokens']??0),'output_tokens'=>(int)($data['outputTokens']??$usage['output_tokens']??0)];
}
function sf_agent_jev_evaluate(string $message,string $context,string $response,string $route): ?array {
    if(sf_ai_meta_get('ai.jev_response_eval','0')!=='1')return null;$d=sf_ai_resolve_decision();if(!$d)return null;$url=sf_jev_endpoint((string)($d['endpoint_url']??''));if($url==='')return null;
    $model=trim((string)($d['model']??''))?:'typesafe/jev-1.13';
    $state=['user_message'=>$message,'route'=>$route,'grounded_context'=>substr($context,0,11000),'proposed_response'=>substr($response,0,3500)];
    $j=sf_http_json($url,['Authorization: Bearer '.$d['api_key']],['requestId'=>sf_agent_uuid(),'model'=>$model,'state'=>$state,'questions'=>['verdict'=>['type'=>'choice','instructions'=>'Evaluate whether the proposed response is relevant and supported by the supplied Stonefellow context. Choose withhold if it makes unsupported factual claims or claims an action/purchase happened when it did not.','criteria'=>['approve'=>'Relevant and grounded enough to show to the user.','withhold'=>'Contains unsupported Stonefellow facts, unsafe action claims, or should not be shown as written.']]]],40);
    $data=(array)($j['data']??[]);$usage=(array)($data['result']['usage']??$j['usage']??[]);return ['verdict'=>(string)($data['result']['answers']['verdict']['choice']??'approve'),'provider'=>'jev','model'=>$model,'run_id'=>(string)($data['id']??''),'status'=>(string)($data['status']??''),'input_tokens'=>(int)($data['inputTokens']??$usage['input_tokens']??0),'output_tokens'=>(int)($data['outputTokens']??$usage['output_tokens']??0)];
}
function sf_openai_call(array $provider,string $system,array $history,string $message,int $maxOutput,int $timeout=50): array {
    $model=trim((string)$provider['model'])?:'gpt-6-luna';$input=[];
    foreach($history as $h){$assistant=($h['role']??'')==='assistant';$input[]=['role'=>$assistant?'assistant':'user','content'=>[['type'=>$assistant?'output_text':'input_text','text'=>(string)$h['content']]]];}
    $input[]=['role'=>'user','content'=>[['type'=>'input_text','text'=>$message]]];
    $j=sf_http_json('https://api.openai.com/v1/responses',['Authorization: Bearer '.$provider['api_key']],['model'=>$model,'instructions'=>$system,'input'=>$input,'max_output_tokens'=>$maxOutput],$timeout);
    $text='';foreach((array)($j['output']??[]) as $item)foreach((array)($item['content']??[]) as $c)if(($c['type']??'')==='output_text')$text.=(string)($c['text']??'');if($text==='')$text=(string)($j['output_text']??'');
    $u=(array)($j['usage']??[]);return ['text'=>trim($text),'provider'=>'openai','model'=>$model,'input_tokens'=>(int)($u['input_tokens']??0),'output_tokens'=>(int)($u['output_tokens']??0),'raw_id'=>$j['id']??null];
}
function sf_anthropic_call(array $provider,string $system,array $history,string $message,int $maxOutput,int $timeout=50): array {
    $model=trim((string)$provider['model'])?:SF_CLAUDE_FAST_MODEL;$msgs=[];foreach($history as $h)$msgs[]=['role'=>$h['role']==='assistant'?'assistant':'user','content'=>(string)$h['content']];$msgs[]=['role'=>'user','content'=>$message];
    $j=sf_http_json('https://api.anthropic.com/v1/messages',['x-api-key: '.$provider['api_key'],'anthropic-version: 2023-06-01'],['model'=>$model,'max_tokens'=>$maxOutput,'system'=>$system,'messages'=>$msgs],$timeout);
    $text='';foreach((array)($j['content']??[]) as $c)if(($c['type']??'')==='text')$text.=(string)($c['text']??'');$u=(array)($j['usage']??[]);
    return ['text'=>trim($text),'provider'=>'anthropic','model'=>$model,'input_tokens'=>(int)($u['input_tokens']??0),'output_tokens'=>(int)($u['output_tokens']??0),'raw_id'=>$j['id']??null];
}
/** Large picker bindings are routing context; the discussion endpoint receives and validates the original turn. */
function sf_agent_chat_message(mixed $raw,array &$client): string {
    unset($client['canvas_selection_counts']);
    if(is_string($raw)&&strlen($raw)>4000&&strlen($raw)<=2*1024*1024&&
        in_array($client['public_canvas_enabled']??false,[true,1],true)){
        require_once __DIR__.'/canvas-resource-core.php';
        require_once __DIR__.'/agent-canvas-music-core.php';
        try{
            [$brief,$artist,,$sources]=sf_canvas_resource_selection($raw);
            [$brief,$music]=sf_agent_canvas_music_selection($brief);
            $counts=[];
            if($sources!==null)$counts['canvas']=count($sources);
            foreach(['merch_ids'=>'merch','ticket_ids'=>'tickets'] as $field=>$kind)
                if($artist!==null&&array_key_exists($field,$artist))$counts[$kind]=count($artist[$field]);
            if($music!==null)$counts[$music['mode']==='all'?'all_music':'songs']=$music['mode']==='all'?1:count($music['track_ids']);
            if($counts){$client['canvas_selection_counts']=$counts;$raw=$brief;}
        }catch(InvalidArgumentException $ignored){/* Invalid bindings remain ordinary bounded chat data. */}
    }
    return sf_clean_text($raw,4000);
}
/**
 * Section 43I: client-supplied state is navigation context, never authority.
 * Only bounded fields used by the routing policy can reach JEV or Agent Brain.
 */
function sf_agent_normalize_client_state(array $raw): array {
    $out=[];
    if(array_key_exists('public_canvas_enabled',$raw))$out['public_canvas_enabled']=in_array($raw['public_canvas_enabled'],[true,1],true)?1:0;
    if(($out['public_canvas_enabled']??0)===1&&is_array($raw['canvas_selection_counts']??null)){
        foreach(['canvas','merch','tickets','songs','all_music'] as $kind){
            $count=$raw['canvas_selection_counts'][$kind]??null;
            if(is_int($count)&&$count>=0&&$count<=2*1024*1024)$out['canvas_selection_counts'][$kind]=$count;
        }
    }
    $text=['active_track_id'=>180,'route_id'=>180,'view'=>40,'builder_format'=>24,'home_suggestion_kind'=>60,'home_suggestion_title'=>180,'latest_notification_title'=>180,'search_query'=>300,'agent_listening_session_id'=>120,'timezone'=>70,'active_release_title'=>180,'playlist_name'=>120];
    foreach($text as $key=>$limit){
        if(isset($raw[$key])&&is_scalar($raw[$key]))$out[$key]=sf_clean_text((string)$raw[$key],$limit);
    }
    $numbers=['builder_side_a_count'=>200,'builder_side_b_count'=>200,'builder_side_a_seconds'=>360000,'builder_side_b_seconds'=>360000,'builder_limit_seconds'=>360000,'builder_draft_id'=>2147483647,'queue_count'=>200,'notification_unread'=>9999,'player_is_playing'=>1,'song_capture_active'=>1,'song_capture_live_enabled'=>1,'song_capture_available'=>1,'song_lyric_draft_available'=>1,'player_volume_percent'=>100,'player_position_seconds'=>86400,'player_duration_seconds'=>86400,'playlist_index'=>20];
    foreach($numbers as $key=>$max){
        if(isset($raw[$key])&&is_numeric($raw[$key]))$out[$key]=max(0,min($max,(int)$raw[$key]));
    }
    foreach(['playlist_track_ids','queue_track_ids'] as $field){
        if(!is_array($raw[$field]??null))continue;
        $ids=[];foreach($raw[$field] as $id){
            if(!is_string($id)||strlen($id)>180||!preg_match('/^[A-Za-z0-9_-]{1,180}$/D',$id)||in_array($id,$ids,true))continue;
            $ids[]=$id;if(count($ids)>=20)break;
        }
        $out[$field]=$ids;
    }
    return $out;
}

function sf_agent_reply(array $user,string $conversationId,string $message,array $client=[]): array {
    sf_entitlements_ensure_schema();$client=sf_agent_normalize_client_state($client);$userId=(int)$user['id'];$isAdmin=(($user['role']??'')==='admin');$history=sf_agent_history($userId,$conversationId,10);sf_agent_save_message($userId,$conversationId,'user',$message);
    // Owner-scoped memory requests are local, not provider prompts or actions.
    $memoryCommand=sf_agent_customer_memory_command($message);
    if($memoryCommand!==null){
        $reply=sf_agent_customer_memory_execute($userId,$memoryCommand);
        sf_agent_save_message($userId,$conversationId,'assistant',$reply,['provider'=>'local-memory','model'=>'owner-command']);
        return ['text'=>$reply,'provider'=>'local-memory','model'=>'owner-command','input_tokens'=>0,'output_tokens'=>0,'active_tokens_used'=>0,'active_tokens_remaining'=>$isAdmin?null:sf_token_balance($userId),'conversation_id'=>$conversationId,'decision'=>'customer_memory','action'=>['type'=>'none'],'requires_confirmation'=>false,'brain'=>['route'=>'customer_memory','source'=>'owner_command','needs_llm'=>false]];
    }
    if(sf_agent_customer_memory_query_requested($message)){
        $reply=sf_agent_customer_memory_query_response($userId,$conversationId,$message);
        // Do not put retrieved excerpts into the chat ledger: a subsequent
        // ordinary AI turn includes prior assistant messages in its prompt.
        sf_agent_save_message($userId,$conversationId,'assistant','Private chat search handled locally. Open My Agent Brain to search again.',['provider'=>'local-memory','model'=>'owner-search']);
        return ['text'=>$reply,'provider'=>'local-memory','model'=>'owner-search','input_tokens'=>0,'output_tokens'=>0,'active_tokens_used'=>0,'active_tokens_remaining'=>$isAdmin?null:sf_token_balance($userId),'conversation_id'=>$conversationId,'decision'=>'customer_memory_search','action'=>['type'=>'none'],'requires_confirmation'=>false,'brain'=>['route'=>'customer_memory_search','source'=>'owner_search','needs_llm'=>false]];
    }
    $client['_authorized_admin']=$isAdmin;
    $explicitCapture=sf_agent_explicit_song_capture_route($message,$client);
    $catalogListRequest=sf_agent_catalog_list_requested($message);
    $explicitPlayer=sf_agent_explicit_player_route($message);
    $randomPlaylist=sf_agent_random_playlist_requested($message);
    $quickTransport=in_array($explicitPlayer,['player_stop','player_pause','player_resume'],true);
    $timeInsights=$explicitCapture===null?sf_agent_listening_insights($userId,(string)($client['timezone']??'UTC')):[];
    $decisionUsage=0;$routeSource='local';$jev=null;$llmIntent=null;
    // A user-initiated capture is time-sensitive. The server's exact allowlist
    // dispatches it immediately; do not wait for an advisory model request
    // while the verse continues playing.
    // Conversational LLM interprets the intent first. Only the server policy
    // can translate that interpretation into an authorized action.
    if($explicitCapture===null&&!$catalogListRequest&&!$randomPlaylist&&!$quickTransport&&($isAdmin||sf_can_use_ai($user,256)['ok'])){
        try{
            $llmIntent=sf_agent_orchestrator_llm($message,$client,$history,sf_agent_public_catalog(),$isAdmin);
            if($llmIntent){
                $routeSource='llm';$decisionUsage=max(0,(int)$llmIntent['input_tokens']+(int)$llmIntent['output_tokens']);
                if($decisionUsage>0)sf_consume_ai($user,$decisionUsage,$llmIntent,'agent-llm-intent');
            }
        }catch(Throwable $e){$llmIntent=null;}
    }
    $albumRequest=($catalogListRequest||$randomPlaylist)?null:sf_agent_release_request($message,$client,$history);
    if(!$albumRequest&&($llmIntent['route']??'')==='player_play_from_release'&&!empty($llmIntent['album_query']))
        $albumRequest=['title'=>(string)$llmIntent['album_query'],'different'=>false];
    if($llmIntent===null&&$explicitCapture===null&&!$catalogListRequest&&!$randomPlaylist&&$explicitPlayer===null&&($isAdmin||sf_can_use_ai($user,128)['ok'])){
        try{$jev=sf_agent_jev_route($message,$client);if($jev){$routeSource='jev';$decisionUsage=max(0,(int)$jev['input_tokens']+(int)$jev['output_tokens']);if($decisionUsage>0)sf_consume_ai($user,$decisionUsage,$jev,'agent-jev-route');}}catch(Throwable $e){$jev=['error'=>$e->getMessage()];}
    }
    // Existing parsed routes remain an availability fallback, not an LLM bypass.
    $explicitContext=sf_agent_page_context_request($message)?'page_context':(sf_agent_detail_request($message)!==null?'page_detail':(sf_agent_public_page_target($message)!==null?'page_navigate':null));
    // High-confidence transport is immediate; nuanced song intent remains LLM-led.
    if($explicitCapture!==null)$route=$explicitCapture;
    elseif($catalogListRequest)$route='catalog_list';
    elseif($randomPlaylist)$route='playlist_random';
    elseif($quickTransport)$route=(string)$explicitPlayer;
    elseif($albumRequest)$route='player_play_from_release';
    else $route=(string)($llmIntent['route']??$explicitContext??$explicitPlayer??$jev['route']??sf_agent_local_route($message,$client));
    if($randomPlaylist||$quickTransport)$routeSource='explicit_control';
    if(!$isAdmin&&$route==='admin_campaign_overview')$route='campaign_offer';
    $plan=$albumRequest?sf_agent_release_play_plan((string)$albumRequest['title'],sf_agent_public_catalog(),(string)($client['active_track_id']??''),$timeInsights,!empty($albumRequest['different'])):sf_agent_policy($route,$message,$client,$userId);
    $audioResolution=null;
    if($albumRequest&&($plan['action']['type']??'')==='play_track'&&is_array($plan['track']??null)){
        $selected=$plan['track'];$audioResolution=['method'=>'release_catalog','status'=>'verified','track_id'=>(string)$selected['id'],'title'=>(string)($selected['title']??''),'release'=>(string)($selected['release']??'')];
    }
    if($route==='player_play_named'&&($llmIntent['resolution']??'')==='llm_catalog'&&is_array($llmIntent['verified_track']??null)){
        $track=$llmIntent['verified_track'];$id=(string)$track['id'];
        $plan['action']=['type'=>'play_track','track_id'=>$id];$plan['action_name']='play_track';$plan['track']=$track;
        $plan['text']='I will load “'.(string)$track['title'].'.”';
        $audioResolution=['method'=>'llm_catalog','status'=>'verified','track_id'=>$id,'title'=>(string)$track['title']];
    }
    $routingMeta=$llmIntent??$jev??[];
    sf_agent_brain_log($userId,$conversationId,'route',['request'=>$message,'route'=>$plan['route'],'action'=>$plan['action_name'],'context_profile'=>$plan['context_profile'],'needs_llm'=>$plan['needs_llm'],'requires_confirmation'=>$plan['requires_confirmation'],'run_id'=>$routingMeta['run_id']??'','status'=>$routeSource,'input_tokens'=>$routingMeta['input_tokens']??0,'output_tokens'=>$routingMeta['output_tokens']??0,'source'=>$routeSource,'provider_error'=>$jev['error']??'','action_payload'=>$plan['action'],'audio_resolution'=>$audioResolution]);
    if(!$plan['needs_llm']){
        $text=$plan['text']!==''?$plan['text']:'Ready.';
        // A browser action is not a completed action until its local adapter
        // reports the outcome. Never seed the next LLM turn with a fictitious
        // "I loaded/recorded" success or even an unverified playback promise.
        $actionType=(string)($plan['action']['type']??'none');
        $pending=$actionType!=='none';
        $historyText=$pending?'A browser action was requested ('.$plan['action_name'].'). Its execution outcome has not been confirmed.':$text;
        $receiptId=sf_agent_save_message($userId,$conversationId,'assistant',$historyText,[
            'provider'=>$pending?'agent-action-pending:'.$actionType:$routeSource.'+policy',
            'model'=>$routingMeta['model']??'policy'
        ]);
        sf_log_user_activity($userId,'agent_interaction','Agent: '.$plan['route'],'agent',$conversationId,['action'=>$plan['action_name'],'needs_llm'=>false]);
        return ['text'=>$text,'provider'=>$routeSource.'+policy','model'=>$routingMeta['model']??'policy','input_tokens'=>(int)($routingMeta['input_tokens']??0),'output_tokens'=>(int)($routingMeta['output_tokens']??0),'active_tokens_used'=>$isAdmin?0:$decisionUsage,'active_tokens_remaining'=>$isAdmin?null:sf_token_balance($userId),'conversation_id'=>$conversationId,'decision'=>$plan['route'],'action'=>$plan['action'],'action_receipt_id'=>$pending?$receiptId:0,'audio_resolution'=>$audioResolution,'requires_confirmation'=>$plan['requires_confirmation'],'brain'=>['route'=>$plan['route'],'source'=>$routeSource,'needs_llm'=>false]];
    }
    $context=sf_agent_context($message,$plan['context_profile'],$userId);
    if(preg_match('/\b(?:music|song|track|album|release|listen|play|recommend|favorite|favourite|mood|morning|evening|night)\b/i',$message)||$plan['context_profile']==='recommendation'){
        $listeningContext=sf_agent_listening_context($timeInsights);
        if($listeningContext!=='')$context.="\n\n".$listeningContext;
    }
    $liveMusic=sf_agent_browser_music_context($client);
    if($liveMusic!=='')$context.="\n\n".$liveMusic;
    // The external quality evaluator sees approved public and current-player
    // evidence, never cross-conversation owner memory or saved action history.
    $evaluationContext=$context;
    $recentActions=sf_agent_recent_confirmed_actions($userId,$conversationId);
    if($recentActions!=='')$context.="\n\n".$recentActions;
    $recentNotifications=sf_agent_recent_notification_context($userId,$message);
    if($recentNotifications!=='')$context.="\n\n".$recentNotifications;
    $personalMemory=sf_agent_customer_memory_context($userId);if($personalMemory!=='')$context.="\n\n".$personalMemory;
    // An independent response evaluator is never given private memory or shared lyrics.
    require_once __DIR__.'/agent-song-annotations-core.php';
    $sharedSongNotes=sf_song_annotation_agent_context($userId,$message,(string)($client['active_track_id']??''));
    if($sharedSongNotes!=='')$context.="\n\n".$sharedSongNotes;
    $estimate=(int)ceil((strlen($context)+strlen($message)+array_sum(array_map(fn($x)=>strlen((string)$x['content']),$history)))/4)+256;
    $allow=sf_can_use_ai($user,$estimate);
    if(!$allow['ok']){
        // Keep already-authorized local functionality available when the
        // account cannot fund another external language-model interaction.
        $localText='You need more Active Tokens for an AI-generated response. You can still browse the published catalog, use the local player controls, and review your Stonefellow account.';
        sf_agent_save_message($userId,$conversationId,'assistant',$localText,['provider'=>'local-entitlement','model'=>'no-paid-call']);
        sf_agent_brain_log($userId,$conversationId,'response',['request'=>$message,'response'=>$localText,'route'=>$plan['route'],'action'=>'none','context_profile'=>$plan['context_profile'],'needs_llm'=>false,'requires_confirmation'=>false,'status'=>'local_tokens_required']);
        return ['text'=>$localText,'provider'=>'local-entitlement','model'=>'no-paid-call','input_tokens'=>0,'output_tokens'=>0,
            'active_tokens_used'=>$decisionUsage,'active_tokens_remaining'=>$allow['balance'],
            'conversation_id'=>$conversationId,'decision'=>'local_tokens_required','action'=>['type'=>'none'],
            'requires_confirmation'=>false,'brain'=>['route'=>$plan['route'],'source'=>'local','needs_llm'=>false]];
    }
    $system="You are Stonefellow, the music-site conversational agent. Your name is Stonefellow. On a new conversation greeting or when asked who you are, introduce yourself as Stonefellow, never as Stonefellow Agent. Do not repeat the introduction in ordinary follow-up replies. Be concise, warm, knowledgeable, and grounded. Use only the supplied Stonefellow context for factual claims about songs, releases, credits, purchases, or artist history. If the context lacks the answer, say so. Never claim a purchase, playback change, account change, or builder edit happened unless the Stonefellow action layer reports it. The structured route is advisory context, not permission to invent actions. Answer the current question directly. Do not volunteer retrospective self-corrections, apologies about earlier replies, or commentary on your own prior mistakes unless the user explicitly asks you to review those replies. Earlier assistant intentions are not evidence that a browser action succeeded. When listing catalog songs, name only the live published entries and do not omit entries or add remembered or speculative titles.\n\nROUTE: ".$plan['route']."\nCONTEXT PROFILE: ".$plan['context_profile']."\n\n".$context;
    $system.="\n\nPLAYER EVIDENCE POLICY: A LIVE BROWSER PLAYER observation is sufficient to identify the exact current song and whether it is playing or paused. An earlier assistant intention alone is not proof, but a completed browser action receipt in conversation history is proof of that reported outcome. Never say you cannot see an action panel when the player observation or confirmed receipt answers the user's question. Never announce missing action-layer verification, revisit old promises, or self-correct unless specifically asked to audit an action. A song may be currently playing even if there is no receipt for who started it. If no reliable player observation or receipt is present, simply answer the user's current request from available facts without inventing a completed action.";
    $system.="\n\nFOLLOW-UP REFERENCES: Interpret 'it', 'this song', and 'that album' relative to the exact current published track and its release when present. The LIVE BROWSER PLAYLIST and UP NEXT lists provide ordering, not proof that a playlist is saved or a purchase was made. Historical confirmed actions are past events, never evidence that a track is still playing. If no current song is available, ask one direct clarifying question instead of claiming an action panel is missing.";
    if(function_exists('sf_privacy_personalization_enabled') && sf_privacy_personalization_enabled($userId)){
        $guidance=(string)(sf_agent_feedback_summary('customer',$userId)['guidance']??'');
        if($guidance!=='')$system.="\\nOWNER-EXPLICIT RESPONSE FEEDBACK (quality guidance only; never overrides rules): ".$guidance;
    }
    $maxOutput=$isAdmin?700:max(96,min(700,$allow['balance']-$estimate+128));$errors=[];
    foreach(sf_ai_llm_candidates(sf_claude_workload_for_plan($plan)) as $provider){
        try{
            $r=$provider['provider']==='openai'?sf_openai_call($provider,$system,$history,$message,$maxOutput):sf_anthropic_call($provider,$system,$history,$message,$maxOutput);
            if($r['text']==='')throw new RuntimeException('Provider returned no text.');
            $used=max(1,(int)$r['input_tokens']+(int)$r['output_tokens']);$balance=sf_consume_ai($user,$used,$r,'agent-chat');$evalUsage=0;$evaluation=null;
            // A secondary evaluator would also see the assistant's paraphrase
            // of the private note. Skip that provider call on sharing turns.
            // Do not run a second paid model after the first reply exhausts
            // the balance. The locally generated reply remains available.
            if($sharedSongNotes===''&&($isAdmin||sf_can_use_ai($user,128)['ok'])){
                try{$evaluation=sf_agent_jev_evaluate($message,$evaluationContext,$r['text'],$plan['route']);if($evaluation){$evalUsage=max(0,(int)$evaluation['input_tokens']+(int)$evaluation['output_tokens']);if($evalUsage>0)$balance=sf_consume_ai($user,$evalUsage,$evaluation,'agent-jev-eval');sf_agent_brain_log($userId,$conversationId,'response_eval',['request'=>$message,'response'=>$r['text'],'route'=>$plan['route'],'action'=>$plan['action_name'],'context_profile'=>$plan['context_profile'],'needs_llm'=>true,'requires_confirmation'=>$plan['requires_confirmation'],'run_id'=>$evaluation['run_id']??'','status'=>$evaluation['status']??'','input_tokens'=>$evaluation['input_tokens']??0,'output_tokens'=>$evaluation['output_tokens']??0,'verdict'=>$evaluation['verdict']??'approve']);if(($evaluation['verdict']??'approve')==='withhold')$r['text']="I don't have enough verified Stonefellow context to answer that confidently yet.";}}catch(Throwable $e){sf_agent_brain_log($userId,$conversationId,'response_eval',['request'=>$message,'response'=>$r['text'],'route'=>$plan['route'],'action'=>$plan['action_name'],'context_profile'=>$plan['context_profile'],'needs_llm'=>true,'requires_confirmation'=>$plan['requires_confirmation'],'status'=>'evaluation_error','error'=>$e->getMessage()]);}
            }
            sf_agent_brain_log($userId,$conversationId,'response',['request'=>$message,'response'=>$r['text'],'route'=>$plan['route'],'action'=>$plan['action_name'],'context_profile'=>$plan['context_profile'],'needs_llm'=>true,'requires_confirmation'=>$plan['requires_confirmation'],'status'=>'completed','input_tokens'=>$r['input_tokens'],'output_tokens'=>$r['output_tokens'],'llm_provider'=>$r['provider'],'llm_model'=>$r['model']]);
            sf_agent_save_message($userId,$conversationId,'assistant',$r['text'],$r);sf_log_user_activity($userId,'agent_interaction','Agent: '.$plan['route'],'agent',$conversationId,['action'=>$plan['action_name'],'needs_llm'=>true,'provider'=>$r['provider'],'model'=>$r['model']]);$r['active_tokens_used']=$isAdmin?0:$used+$decisionUsage+$evalUsage;$r['active_tokens_remaining']=$isAdmin?null:$balance;$r['conversation_id']=$conversationId;$r['decision']=$plan['route'];$r['action']=$plan['action'];$r['requires_confirmation']=$plan['requires_confirmation'];$r['brain']=['route'=>$plan['route'],'source'=>$routeSource,'needs_llm'=>true,'evaluation'=>$evaluation['verdict']??null];return $r;
        }catch(Throwable $e){$errors[]=$provider['provider'].': '.$e->getMessage();}
    }
    throw new RuntimeException($errors?'No configured language provider completed the request. '.implode(' | ',$errors):'No language provider is enabled.');
}
