"""Extra still, avatar and rejection responses for the disposable Runway server."""


def install(site):
    provider = site/'api/runway-provider.php'
    code = provider.read_text()
    request = "    if($body!==null){\n        if($mode==='timeout')"
    download = "    if($url!=='https://cdn.example.invalid/signed?never-return=1')"
    assert code.count(request) == code.count(download) == 1, 'Install after the local runway-hero.py fixture'
    code = code.replace(request, """
    if($path==='text_to_image'){
        $portrait=count($body['referenceImages'])===2;
        if($mode===($portrait?'reject-portrait':'reject-scene'))throw new SfRunwayRejected('Denied',403);
        return ['id'=>'c'.substr(bin2hex(random_bytes(18)),1)];
    }
    if(str_starts_with($path,'tasks/c')){
        return ['status'=>'SUCCEEDED','output'=>['https://cdn.example.invalid/still']];
    }
    if($path==='avatars'){
        if($mode==='reject-casting')throw new SfRunwayRejected('Denied',403);
        $id='550e8400-e29b-41d4-a716-'.bin2hex(random_bytes(6));
        return ['id'=>$id,'status'=>'PROCESSING'];
    }
    if(str_starts_with($path,'avatars/')){
        $flag=SF_ROOT.'/avatar-'.hash('sha256',$path);
        $ready=is_file($flag);
        touch($flag);
        return ['status'=>$mode==='fail-casting'?'FAILED':($ready?'READY':'PROCESSING')];
    }
    if(($mode==='reject-video'&&$path==='image_to_video')||
       ($mode==='reject-avatar'&&$path==='avatar_videos'))throw new SfRunwayRejected('Denied',403);
    """ + request)
    code = code.replace(download, """
    if($url==='https://cdn.example.invalid/still'){
        copy(SF_ROOT.'/assets/images/streaming-sunset.webp',$path);
        return;
    }
    """ + download)
    provider.write_text(code)
