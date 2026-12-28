<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Illustrations for the listener's scrapbook. These never confer admission,
 * product ownership, a signature or a voucher. Only the voucher ledger can do that. */
function sf_collection_design(array $story): array {
    $options=[
        'ticket'=>'Show ticket print',
        'pick'=>'Guitar pick print',
        'postcard'=>'Story postcard',
        'print'=>'Scene photograph',
    ];
    $place=$story['place']??'';
    $type=match($place){
        'stage','backstage'=>'ticket',
        'studio','workshop'=>'pick',
        'water','road','porch'=>'postcard',
        default=>'print'
    };
    $palette=sf_story_hash((string)($story['seed']??$place),'ink',5);
    return ['type'=>$type,'name'=>$options[$type],'palette'=>$palette];
}

/** Called only as a new, verified chapter advances inside the Runway index lock.
 * Keep the receipt on the originating job. No second store of a person's details. */
function sf_collection_seen(array &$state,array $job): void {
    $id=$job['id']??'';
    if(empty($job['play'])||empty($job['story']['owner'])||!isset($state['jobs'][$id])||
        ($state['jobs'][$id]['state']??'')!=='ready'||isset($state['jobs'][$id]['keepsake']))return;
    $state['jobs'][$id]['keepsake']=time();
    sf_surprise_deliver($state,$job);
}

/** Reauthorize each item like a private replay, including current likeness
 * consent, epoch, account, finished listen and currently published recording. */
function sf_collection_items(array $state,array $user,?string $only=null): array {
    $uid=(int)$user['id'];
    $key=sf_runway_memory_key(['user_id'=>$uid,'epoch'=>sf_listening_playback_epoch($uid)]);
    if(!isset($state['stories'][$key]))return [];
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $items=[];
    foreach(sf_runway_library_records($state,$user,$only) as $id=>$row){
        if($row['bucket']!=='jobs'||!isset($tracks[$row['track']]))continue;
        $job=$row['record'];
        $s=$job['story']??[];
        if(empty($job['keepsake'])||($s['owner']??null)!==$key||!sf_story_current($state,$s))continue;
        $items[]=sf_collection_design($s)+sf_surprise_item($state,$job)+[
            'id'=>$id,'track'=>$row['track'],'title'=>$tracks[$row['track']]['title'],
            'place'=>SF_STORY_PLACES[$s['place']][0],'chapter'=>$s['number'],
            'motif'=>$s['motif'],'moment'=>$s['moment']??'','received'=>gmdate('c',$job['keepsake'])
        ];
    }
    usort($items,static fn($a,$b)=>$b['chapter']<=>$a['chapter']);
    return $items;
}

function sf_collection_response(array $body,array $user): array {
    $state=sf_runway_read();
    if(array_key_exists('remove',$body)){
        $id=$body['remove'];
        if(($body['confirmed']??false)!==true||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))
            throw new InvalidArgumentException();
        if(!sf_collection_items($state,$user,$id))throw new SfRunwayError('Item unavailable.');
        $prior=$state['jobs'][$id];
        sf_runway_update(static function(&$index)use($id,$prior){
            if(($index['jobs'][$id]??null)!==$prior)throw new SfRunwayError('Item changed.');
            // A tombstone prevents replays from recreating a removed collectible.
            $index['jobs'][$id]['keepsake']=0;
        });
        $state=sf_runway_read();
    }
    return ['keepsakes'=>sf_collection_items($state,$user)]+sf_film_collection($state,$user);
}
