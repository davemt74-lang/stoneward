<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
header('Cache-Control: private, no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
sf_admin_require_auth($method==='POST');
$csrf=sf_admin_csrf();
session_write_close();

function sf_surprise_upload(array $values,array $upload,array $occasions): array {
    $limit=filter_var($values['limit']??null,FILTER_VALIDATE_INT);
    $budget=filter_var($values['budget']??null,FILTER_VALIDATE_INT);
    $title=$values['title']??null;$occasion=$values['occasion']??null;
    if(!is_string($title)||trim($title)===''||!preg_match('/^.{1,100}$/uD',$title)||sf_runway_unsafe_text($title)||
       !is_string($occasion)||!isset($occasions[$occasion])||$limit<1||$limit>10000||$budget<1||$budget>1000000||
       ($values['confirmed']??'')!=='1')throw new InvalidArgumentException('Check the reward, limits and permission to share.');
    $title=trim($title);$tmp=$upload['tmp_name']??null;
    if(!is_string($tmp)||($upload['error']??-1)!==UPLOAD_ERR_OK||!is_uploaded_file($tmp))
        throw new InvalidArgumentException('Choose a file within the server upload limit.');
    $size=filesize($tmp);
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if($mime==='audio/mpeg'&&$size<=20*1024*1024){
        require_once SF_ROOT.'/api/media-core.php';
        if((sf_media_mp3_fallback($tmp)['duration']??0)<=0)throw new InvalidArgumentException('Choose a playable MP3 recording.');
        $kind='audio';
    }elseif(in_array($mime,['image/jpeg','image/png'],true)&&$size<=6*1024*1024&&
        ($info=@getimagesize($tmp))&&$info[0]*$info[1]<=16000000&&$info['mime']===$mime){
        $kind='art';
    }else throw new InvalidArgumentException('Use a valid MP3 up to 20 MB or a JPG or PNG up to 6 MB and 16 megapixels.');
    sf_runway_ensure_dir();
    $id=bin2hex(random_bytes(16));
    $path=sf_surprise_path($id);
    if(!move_uploaded_file($tmp,$path))throw new RuntimeException();
    @chmod($path,0600);
    return compact('id','mime','title','kind','occasion','limit','budget')+
        ['issued'=>0,'spent'=>0,'winners'=>[],'holds'=>[],'enabled'=>true];
}

try{
    $occasions=['any'=>'Any surprise']+SF_CHAPTER_MOMENTS;
    if($method==='POST'){
        $action=$_POST['action']??null;
        if(!in_array($action,['publish','disable'],true))throw new InvalidArgumentException('Choose a reward action.');
        $incoming=$action==='publish'?sf_surprise_upload($_POST,$_FILES['file']??[],$occasions):null;
        try{
            $previous=sf_runway_update(static function(&$state)use($incoming){
                $old=$state['bonusReward']['id']??null;
                if($incoming)$state['bonusReward']=$incoming;
                elseif($old){
                    $state['bonusReward']['enabled']=false;
                    $state['bonusReward']['winners']=$state['bonusReward']['holds']=[];
                }
                return $old;
            });
        }catch(Throwable $e){
            if($incoming)@unlink(sf_surprise_path($incoming['id']));
            throw $e;
        }
        if($previous)@unlink(sf_surprise_path($previous));
    }
    $r=sf_runway_read()['bonusReward']??null;
    $reward=$r?array_intersect_key($r,array_flip(['title','kind','occasion','limit','budget','issued','spent','enabled'])):null;
    sf_json_response(['ok'=>true]+compact('csrf','reward','occasions'));
}catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(Throwable){sf_json_response(['ok'=>false,'message'=>'The surprise settings are unavailable. Check private storage and upload limits.'],503);}
