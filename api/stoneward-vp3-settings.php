<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/stoneward-vp3-core.php';

header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');http_response_code(405);exit;}
$user=sf_current_user();
header('Cache-Control: no-store, private');
if(!$user){http_response_code(401);exit('Sign in on this site, then open VP3 Connections in Listening History.');}
$uid=(int)$user['id'];
$escape=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$code=null;$message='';$status=[];$identity=null;
try{
    if($method==='POST'&&(!is_string($_POST['csrf']??null)||!sf_csrf_valid($_POST['csrf']))){
        http_response_code(403);exit('Your session changed. Reopen VP3 Connections.');
    }
    sf_vp3_listener_schema();
    try{$identity=sf_vp3_listener_identity();}catch(SfVp3ListenerError){}
    if($method==='POST'){
        switch($_POST['action']??''){
            case 'issue':
                if(!$identity)throw new SfVp3ListenerError('site_origin_mismatch',421);
                $code=sf_vp3_listener_issue($uid,$identity,($_POST['consent']??null)==='yes');
                break;
            case 'cancel':
                sf_vp3_listener_revoke_owner($uid,true);
                $message='Pending code canceled.';
                break;
            case 'revoke':
                sf_vp3_listener_revoke_owner($uid);
                $message='VP3 access and pending codes revoked. Remove the saved connection in VP3 as well.';
                break;
            default:http_response_code(400);exit('Invalid action.');
        }
    }
    $enabled=sf_vp3_listener_enabled($uid);
    $q=sf_db()->prepare('SELECT kind,issued_at FROM vp3_listener_grants WHERE user_id=?');
    $q->execute([$uid]);
    $status=$q->fetchAll(PDO::FETCH_KEY_PAIR);
}catch(SfVp3ListenerError $e){
    http_response_code($e->getCode());
    exit('Open VP3 Connections on the configured HTTPS domain. Enable listening history and confirm sharing before creating a code.');
}catch(Throwable){
    http_response_code(503);exit('VP3 Connections is unavailable. Please try again later.');
}
$csrf=$escape(sf_user_csrf());
session_write_close();
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>VP3 Connections</title>
<style>
:root{color-scheme:dark;background:#111318;color:#f3f5f8;font:1rem/1.55 system-ui,sans-serif}
body{max-width:36rem;margin:5vh auto;padding:1.25rem}h1{line-height:1.2}h2{font-size:1.2rem}
section{margin:1.5rem 0;padding:1.25rem;background:#1d2028;border:1px solid #383c46;border-radius:1rem}
a,strong{color:#c3ddff}button,input{font:inherit}button{background:#b9d7ff;color:#131f33;border:none;border-radius:2rem;padding:.55rem 1.1rem;cursor:pointer;margin-top:.75rem;font-weight:600}
button.secondary{background:#343945;color:white}code{display:block;overflow-wrap:anywhere;user-select:all;background:#111318;padding:.75rem;border-radius:.4rem}
label{display:block}input{accent-color:#b9d7ff}p{overflow-wrap:anywhere}
</style></head>
<body><main>
<a href="/">Return to the listening room</a>
<h1>VP3 Connections</h1>
<p>Signed in as <strong><?= $escape((string)$user['display_name']) ?></strong></p>
<?php if($message!==''): ?><p role="status"><?= $escape($message) ?></p><?php endif; ?>
<?php if($code!==null): ?>
<section><h2>Your one-time code</h2>
<p>In your VP3 account, connect Stonefellow using <strong><?= $escape($identity['origin']) ?></strong> and the code below.</p>
<code tabindex="0"><?= $escape($code) ?></code>
<p>Copy it now. It expires in 10 minutes. Anyone with this code can link your listening history.</p></section>
<?php endif; ?>
<section><h2>Personal listening history</h2>
<p><?= isset($status['token'])?'Linked since '.gmdate('M j, Y H:i',(int)$status['token']).' UTC.':'No active VP3 link.' ?></p>
<?php if(($status['code']??0)>time()-600): ?>
<form method="post" action="/vp3-connections.php"><input type="hidden" name="csrf" value="<?= $csrf ?>">
A one-time code is pending. <button class="secondary" name="action" value="cancel">Cancel code</button></form>
<?php endif; ?>
<?php if(isset($status['token'])): ?>
<form method="post" action="/vp3-connections.php"><input type="hidden" name="csrf" value="<?= $csrf ?>">
<button class="secondary" name="action" value="revoke">Revoke VP3 access and codes</button></form>
<?php endif; ?>
<?php if(!$identity): ?><p>Use the configured HTTPS site address to create a code.</p>
<?php elseif(!$enabled): ?><p>Enable listening history in your privacy settings before connecting.</p>
<?php elseif($code===null): ?>
<p>VP3 can read up to 31 days of your public song plays, including titles, artists, play times and seconds listened. It can also find and queue public MP3s. This does not grant artist or publishing access.</p>
<p>Use a code only in your own VP3 account. A new code replaces any pending code. Redeeming it replaces your existing link. You can revoke access here at any time.</p>
<form method="post" action="/vp3-connections.php">
<input type="hidden" name="csrf" value="<?= $csrf ?>">
<label><input type="checkbox" name="consent" value="yes" required> I allow VP3 to read my listening history on <?= $escape($identity['origin']) ?>.</label>
<button name="action" value="issue">Create one-time code</button></form>
<?php endif; ?>
</section>
<p>Clearing history or turning it off revokes this connection. Revoke access before sharing this device. Manage separate Media specialist permissions in VP3.</p>
<a href="/vp3-connections.php">Refresh connection status</a>
</main></body></html>
