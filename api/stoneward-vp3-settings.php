<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/stoneward-vp3-core.php';

header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');http_response_code(405);exit;}
$user=sf_current_user();
header('Cache-Control: no-store, private');
$checking=$method==='GET'&&($_GET['check']??'')==='1';
if(!$user&&$checking)sf_json_response(['revision'=>'guest'],401);
if(!$user)http_response_code(401);
$uid=(int)($user['id']??0);
$escape=static fn(string $s):string=>htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$code=null;$message='';$status=[];$identity=null;
if($user)try{
    if($method==='POST'&&(!is_string($_POST['csrf']??null)||!sf_csrf_valid($_POST['csrf']))){
        http_response_code(403);exit('Your session changed. Reopen VP3 Connections.');
    }
    if(!$checking)sf_vp3_listener_schema();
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
        // WebKit can repeat a POST on reload even after history.replaceState().
        // Show the result once, on a clean GET, without putting a code in the URL.
        $_SESSION['sf_vp3_listener_result']=['uid'=>$uid,'code'=>$code,'message'=>$message,'until'=>time()+60];
        session_write_close();
        header('Location: /vp3-connections.php',true,303);
        exit;
    }
    if(!$checking){
        $result=$_SESSION['sf_vp3_listener_result']??null;
        unset($_SESSION['sf_vp3_listener_result']);
        if($result&&$result['uid']===$uid&&$result['until']>=time()){
            $message=$result['message'];
            if($identity&&$result['code']!==null)try{
                $grant=sf_vp3_listener_grant($identity,$result['code'],'code');
                if((int)$grant['user_id']===$uid)$code=$result['code'];
            }catch(SfVp3ListenerError){} // Canceled, replaced or redeemed before the redirect.
        }
    }
    $enabled=sf_vp3_listener_enabled($uid);
    $q=sf_db()->prepare('SELECT kind,issued_at,connection_id FROM vp3_listener_grants WHERE user_id=?');
    $q->execute([$uid]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        if($row['kind']==='code'&&(int)$row['issued_at']<=time()-600)continue;
        $status[$row['kind']]=$row;
    }
    ksort($status);
}catch(SfVp3ListenerError $e){
    http_response_code($e->getCode());
    exit('Open VP3 Connections on the configured HTTPS domain. Enable listening history and personalization, then confirm sharing before creating a code.');
}catch(Throwable){
    http_response_code(503);exit('VP3 Connections is unavailable. Please try again later.');
}
$csrf=$user?$escape(sf_user_csrf()):'';
$remaining=isset($status['code'])?max(0,600+(int)$status['code']['issued_at']-time()):0;
// A status refresh can detect changes even when two codes are issued in the same second.
// It never returns a user's identity, credentials, pairing code or listening activity.
$revision=hash('sha256',json_encode([$uid,$csrf,$enabled??false,$status,$identity['origin']??'']));
if($checking)sf_json_response(['revision'=>$revision]);
session_write_close();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>VP3 Connections · Stonefellow</title>
  <link rel="stylesheet" href="/assets/css/vp3-connections.css?v=1.3.394">
  <script defer src="/assets/js/vp3-connections.js?v=1.3.394"></script>
</head>
<body>
  <header><a class="brand" href="/">Stonefellow</a><a href="/">Back to music</a></header>
  <main data-revision="<?= $revision ?>" data-remaining="<?= $remaining ?>">
    <div class="eyebrow">
      <svg aria-hidden="true" viewBox="0 0 32 32" width="26" height="26"><path d="M16 0 23 7 16 14 9 7Z M7 9 14 16 7 23 0 16Z M25 9 32 16 25 23 18 16Z M16 18 23 25 16 32 9 25Z"/></svg>
      Listener account
    </div>
    <h1>VP3 Connections</h1>
    <p class="intro">Ask your VP3 agent about songs you’ve heard here, or ask it to play a public track.</p>
    <?php if(!$user): ?>
    <section id="guest">
      <h2>Sign in to Stonefellow</h2>
      <p>Sign in with the account you listen with, then return to this tab.</p>
      <a class="primary" href="/?view=login" target="_blank" rel="noopener noreferrer">Sign in</a>
    </section>
    <?php else: ?>
    <div class="identity">
      <span>Signed in as <strong><?= $escape((string)$user['display_name']) ?></strong></span>
      <span><?= $escape($identity['origin']??'') ?></span>
    </div>
    <?php if($message!==''): ?><p id="status" role="status"><?= $escape($message) ?></p><?php endif; ?>
    <?php if($remaining>0): ?>
    <section id="pending">
      <div class="row"><h2>Pair in VP3</h2><span id="timer"></span></div>
      <?php if($code!==null): ?>
      <p>In VP3 Chat, open <strong>Connected Sites</strong> and select <strong>Stonefellow (Stoneward)</strong>. Enter <strong><?= $escape($identity['origin']) ?></strong> and paste this code in the pairing field.</p>
      <code id="code" tabindex="0"><?= $escape($code) ?></code>
      <p><small>Copy it now. It expires in 10 minutes. Anyone with the code can connect to your listening history.</small></p>
      <button class="primary" id="copy" type="button" hidden>Copy code</button>
      <?php else: ?>
      <p>A one-time code is pending. If you didn’t copy it, cancel it and create another.</p>
      <?php endif; ?>
      <form method="post" action="/vp3-connections.php"><input type="hidden" name="csrf" value="<?= $csrf ?>">
        <button name="action" value="cancel">Cancel code</button>
      </form>
    </section>
    <?php endif; ?>
    <?php if(isset($status['token'])): ?>
    <section id="access">
      <h2>VP3 is connected</h2>
      <p>Linked since <?= gmdate('M j, Y H:i',(int)$status['token']['issued_at']) ?> UTC.</p>
      <small>Revoking access stops future reads. Also choose Disconnect in VP3 to remove its saved connection. Earlier chat messages may remain.</small>
      <form method="post" action="/vp3-connections.php"><input type="hidden" name="csrf" value="<?= $csrf ?>">
        <button id="revoke" name="action" value="revoke">Revoke VP3 access and codes</button>
      </form>
    </section>
    <?php endif; ?>
    <?php if(!$identity): ?>
    <p>Open this page at the site’s configured HTTPS address. The site administrator can check Listener setup in VP3 Connect.</p>
    <?php elseif(!$enabled): ?>
    <section id="privacy">
      <h2>Listening access is off</h2>
      <p>Enable listening history and personalization to connect, then return here.</p>
      <a href="/?view=account-privacy" target="_blank" rel="noopener noreferrer">Review privacy settings</a>
    </section>
    <?php elseif(!$remaining): ?>
    <section id="create">
      <h2><?= isset($status['token'])?'Replace your connection':'Connect your listening history' ?></h2>
      <p>VP3 can read up to 31 days of public song plays, including song titles, artists, play times and listening duration. It can also find and queue public MP3s. Publishing and purchases stay separate.</p>
      <?php if(isset($status['token'])): ?><p>Redeeming a new code replaces the current link. Disconnect the old entry in VP3 before pairing again.</p><?php endif; ?>
      <form method="post" action="/vp3-connections.php">
        <input type="hidden" name="csrf" value="<?= $csrf ?>">
        <label><input id="consent" type="checkbox" name="consent" value="yes" required autocomplete="off">Allow VP3 to read my listening history until I revoke access.</label>
        <button id="issue" class="primary" name="action" value="issue">Create one-time code</button>
      </form>
    </section>
    <?php endif; ?>
    <details id="pairing-help"><summary>How to manage access</summary>
      <p>Clearing history or turning off listening history or personalization revokes this connection. Enable proactive suggestions separately in VP3 if you want them.</p>
    </details>
    <?php endif; ?>
    <p><a href="/vp3-connections.php">Refresh connection status</a></p>
  </main>
</body>
</html>
