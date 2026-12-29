<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/vp3-album-evidence-v3.php';

$ctx['album_contract']=1;$ctx['album_pages']=true;$ctx['releases']=[];$ctx['file_totals']['album_ledger']=[];
$rows=[];$grant=$ctx['grant'];
for($i=1;$i<=33;$i++){
    $ref=sprintf('%064x',$i);
    $source=hash('sha256','approved album '.$i);
    foreach(['USD','CAD'] as $iso)
        sf_vp3_album_line_v3($ctx['file_totals'],$ctx,$receipt('paid',$iso),$ref,$i,1);
    $rows[]=['ref'=>$ref,'album_source'=>$source,'label'=>'Synthetic '.$i,'paid'=>2,'blocked'=>0,'open'=>0];
}
foreach($rows as &$item)ksort($item);
unset($item);
$set=$ctx['release_set']=hash('sha256',sf_vp3_music_json($rows));
$clock=time();$pages=[];
foreach(['recent','away'] as $presence){
    unset($ctx['album_page_cursor']);
    $seen=[];$manifest=null;
    for($turn=0;$turn<6;$turn++){
        $ctx['releases']=array_slice($rows,0,16);
        for($i=0;$i<16;$i++)$ctx['releases'][]=$rows[16+(($turn*16+$i)%17)];
        $ctx=json_decode(sf_vp3_music_json($ctx),true);
        $page=sf_vp3_album_snapshot_v3($ctx,$clock,[]);
        $manifest??=$page['sales_page']['manifest'];
        checkSite($manifest===$page['sales_page']['manifest']&&strlen(sf_vp3_music_json($page))<=11500,"$presence scoped archive and byte cap");
        checkSite(count($page['sales'])<=48&&count($page['sales_page']['omitted'])>0,"$presence over capacity has explicit omissions");
        checkSite(sf_vp3_album_snapshot_v3($ctx,$clock,[])===$page,"$presence interrupted response replays same page");
        $counts=array_count_values(array_column($page['sales'],'source'));
        checkSite(count($counts)+count($page['sales_page']['omitted'])===32&&array_unique(array_values($counts))===[2],
            "$presence never splits a release by currency");
        $seen+=$counts;
        $ctx['album_page_cursor']=end($page['sales'])['source'];
        $pages[]=['album_v3'=>$page,'releases'=>$ctx['releases'],'release_set'=>$set,'through'=>$clock,
            'incomplete'=>[],'pending'=>0,'ops_version'=>2,'run_source'=>'worker','metrics'=>['releases_omitted'=>1]];
    }
    checkSite(count($seen)===33,"$presence all 33 releases available over the rotation");
    $amended=$ctx;
    $amended['file_totals']['album_ledger'][$rows[0]['ref']]['USD']['net']=0;
    checkSite(sf_vp3_album_snapshot_v3($amended,$clock,[])['sales_page']['manifest']!==$manifest,"$presence refund changes set even at flat gross");
    checkSite(sf_vp3_album_snapshot_v3($ctx,$clock+86400,[])['sales_page']['manifest']!==$manifest,"$presence new period cannot join prior pages");
    checkSite(sf_vp3_album_snapshot_v3($ctx,$clock,['vinyl'])===null,"$presence withdrawal blocks archive");
    $old=$ctx;unset($old['album_pages']);
    checkSite(sf_vp3_album_snapshot_v3($old,$clock,[])===null,"$presence older receiver gets no unsupported fields");
}
if(in_array('--emit-pages',$argv,true))echo 'PAGES='.json_encode($pages,JSON_THROW_ON_ERROR)."\n";
echo "PASS $checks Stoneward paging and operations checks\n";
