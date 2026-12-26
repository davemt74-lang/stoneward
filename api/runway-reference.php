<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

function sf_runway_reference(string $key,array $source,array $analysis=[]): array {
    return ['url'=>!$source?'':'api/runway-reference.php?source='.rawurlencode($key).'&v='.$source['sha'],
        'description'=>$analysis['description']??'','provider'=>$analysis['provider']??''];
}

/** Only the verified public image goes to vision. Listener details belong to the separate writing step. */
function sf_runway_analyze(array $source,array &$unauthorized=[]): array {
    try{[$mime,$bytes]=sf_runway_reference_bytes($source);}
    catch(Throwable $e){sf_runway_problem('reference',$e);throw $e;}
    sf_runway_log('reference','ok','Verified the selected banner and prepared the reference image.');
    $sha=$source['sha'];
    $cache=sf_runway_read()['references'][$sha]??null;
    if(($cache['motionVersion']??0)===SF_RUNWAY_MOTION_VERSION){
        sf_runway_log('analysis','ok','Reused the visual description for this exact banner.');
        return $cache;
    }
    try{
        $providers=sf_ai_llm_candidates('chat');
        if(!$providers){
            sf_runway_log('analysis','info','No vision provider enabled. Using the listening context alone.');
            return [];
        }
        require_once __DIR__.'/agent-runtime.php';
        require_once __DIR__.'/story-inference-worker-core.php';
        // Serialise the first description per image without holding the job index lock across an API call.
        sf_runway_ensure_dir();
        $lock=@fopen(SF_RUNWAY_DIR.'/.vision-'.$sha.'.lock','c');
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){
            sf_runway_log('analysis','warning','Image analysis busy. Using the listening context for this draft.');
            return [];
        }
        $cache=sf_runway_read()['references'][$sha]??null;
        if(($cache['motionVersion']??0)===SF_RUNWAY_MOTION_VERSION)return $cache;
        $question='In plain English under 360 characters describe visible subjects and their positions. If people are visible, distinguish the foreground person from background figures, describe their pose, gaze, visible hands and any instrument. Note the setting, color palette, key light and depth layers that could move. Do not identify people by name, transcribe text, invent a story or give instructions.';
        $transport=static fn($url,$headers,$body)=>sf_http_json($url,$headers,$body,9);
        foreach($providers as $provider){
            $name=$provider['provider'];
            if(!in_array($name,['openai','anthropic'],true)||!empty($provider['endpoint_url']))continue;
            if($provider['model']==='')$provider['model']=$name==='openai'?'gpt-4o-mini':SF_CLAUDE_FAST_MODEL;
            $label=$name==='openai'?'OpenAI':'Anthropic';
            $start=hrtime(true);
            try{
                $description=sf_inference_describe_still($bytes,$mime,$provider,$transport,$question);
                $description=trim(preg_replace('/\s+/u',' ',$description)??'');
                if(sf_runway_length($description)<10||sf_runway_length($description)>600
                    ||preg_match('~[<>{}\[\]@\x00-\x1F]|https?:|www\.|data:|key_[0-9a-z]~iu',$description))
                    throw new RuntimeException('Invalid visual description.');
            }catch(Throwable $e){
                if($e instanceof SfProviderHttpError&&$e->getCode()===401)$unauthorized[]=$name;
                sf_runway_log('analysis','warning',$label.' could not describe the image. Check model image support and access.',
                    $e instanceof SfProviderHttpError?(int)$e->getCode():0,(int)((hrtime(true)-$start)/1000000));
                continue;
            }
            $cache=['description'=>$description,'provider'=>$name,'motionVersion'=>SF_RUNWAY_MOTION_VERSION];
            sf_runway_update(static function(&$state)use($sha,$cache){
                $state['references'][$sha]=$cache;
                $state['references']=array_slice($state['references'],-SF_STREAM_BANNER_LIMIT,null,true);
            });
            sf_runway_log('analysis','ok',$label.' described the reference image.',0,(int)((hrtime(true)-$start)/1000000));
            return $cache;
        }
    }catch(Throwable){
        sf_runway_log('analysis','warning','Image analysis unavailable. Check the configured chat provider and storage.');
    }finally{if(isset($lock)&&is_resource($lock))fclose($lock);}
    return [];
}
