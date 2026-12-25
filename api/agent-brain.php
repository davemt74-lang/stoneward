<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/agent-runtime.php';
require_once __DIR__.'/agent-skill-registry.php';
require_once __DIR__.'/agent-mission-planner.php';
require_once __DIR__.'/agent-proactive-research.php';
require_once __DIR__.'/agent-specialist-delegation.php';
require_once __DIR__.'/agent-feedback-core.php';
$write=($_SERVER['REQUEST_METHOD']??'GET')!=='GET';
$user=sf_require_user(false,$write);
sf_require_streaming_agent($user);
$userId=(int)$user['id'];
header('Cache-Control: no-store, private');
if(!$write){
    $snapshot=sf_agent_customer_brain_snapshot($userId);
    $snapshot['skill_inventory']=sf_agent_skill_inventory('customer');
    $snapshot['planned_missions']=sf_agent_mission_plan_recent('customer',$userId);
    $snapshot['specialist_assignments']=sf_agent_specialist_recent('customer',$userId);
    $snapshot['feedback_summary']=sf_agent_feedback_summary('customer',$userId);
    $snapshot['recovery_summary']=sf_agent_mission_recovery_summary('customer',$userId);
    $snapshot['proactive_suggestion']=sf_agent_proactive_customer_suggestion($userId);
    // Optional owner-initiated search: never forward the retrieved messages to
    // Claude/OpenAI. Existing Personalization consent remains authoritative.
    $memoryQuery=sf_clean_text($_GET['memory_query']??'',180);
    if($memoryQuery!==''){
        $snapshot['recalled_conversation_excerpts']=sf_agent_cross_thread_recall($userId,'',$memoryQuery,6);
    }
    $conversation=sf_clean_text($_GET['conversation_id']??'',80);
    if($conversation!==''&&preg_match('/^[A-Za-z0-9_-]{12,80}$/D',$conversation)){
        $snapshot['messages']=sf_agent_history($userId,$conversation,30);
        // Canvas-only reply IDs: never add API-only fields to LLM history.
        // Keep reply IDs aligned with the visible/LLM-safe history: a queued
        // action without a browser result is deliberately not a chat reply.
        $ids=sf_db()->prepare("SELECT id FROM agent_messages WHERE conversation_id=? AND user_id=? AND (provider IS NULL OR provider NOT LIKE 'agent-action-pending:%') ORDER BY id DESC LIMIT 30");
        $ids->execute([$conversation,$userId]);$replyIds=array_reverse($ids->fetchAll(PDO::FETCH_COLUMN));
        foreach($snapshot['messages'] as $i=>&$entry)$entry['id']=(int)($replyIds[$i]??0);
        unset($entry);
    }
    sf_json_response(['ok'=>true,'brain'=>$snapshot]);
}
if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST')sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
$body=sf_request_json();$action=(string)($body['action']??'');
try{
    if($action==='remember'){
        $memory=sf_agent_customer_memory_save($userId,(string)($body['label']??''),(string)($body['text']??''));
        sf_json_response(['ok'=>true,'memory'=>$memory]);
    }
    if($action==='forget'){
        sf_json_response(['ok'=>true,'forgot'=>sf_agent_customer_memory_forget($userId,(string)($body['label']??''))]);
    }
    if($action==='clear_memories'){
        if(($body['confirmation']??'')!=='CLEAR')sf_json_response(['ok'=>false,'error'=>'confirmation_required'],422);
        sf_json_response(['ok'=>true,'cleared'=>sf_agent_customer_memory_clear($userId)]);
    }
    sf_json_response(['ok'=>false,'error'=>'unsupported_action'],422);
}catch(InvalidArgumentException $e){
    sf_json_response(['ok'=>false,'error'=>'invalid_memory','message'=>'Check the memory label and text length.'],422);
}catch(RuntimeException $e){
    sf_json_response(['ok'=>false,'error'=>'memory_unavailable','message'=>'Your privacy settings or memory limits prevent this change.'],409);
}
