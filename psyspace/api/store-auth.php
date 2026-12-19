<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
const STORE_AUTH_TTL=31536000;
const STORE_COOKIE='STORE_REMEMBER';
function store_json(array $d,int $s=200):never{http_response_code($s);echo json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
function store_cookie(string $v,int $e):void{setcookie(STORE_COOKIE,$v,['expires'=>$e,'path'=>'/psyspace/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);}
function store_issue_token(PDO $p,int $uid):void{$s=bin2hex(random_bytes(12));$v=bin2hex(random_bytes(32));$e=time()+STORE_AUTH_TTL;$q=$p->prepare('INSERT INTO psyspace_store_remember_tokens(user_id,selector,validator_hash,expires_at) VALUES(:u,:s,:h,FROM_UNIXTIME(:e))');$q->execute(['u'=>$uid,'s'=>$s,'h'=>hash('sha256',$v),'e'=>$e]);store_cookie($s.':'.$v,$e);}
function store_user(PDO $p,int $id):array{$q=$p->prepare('SELECT id,display_name,avatar_url,balance,created_at FROM psyspace_store_users WHERE id=:id AND is_active=1 LIMIT 1');$q->execute(['id'=>$id]);$u=$q->fetch(PDO::FETCH_ASSOC);if(!$u)store_json(['ok'=>false,'error'=>'account_unavailable'],401);return $u;}
try{
 if(strtolower((string)($_SERVER['HTTPS']??''))==='off'||empty($_SERVER['HTTPS']))store_json(['ok'=>false,'error'=>'https_required'],400);
 require_once __DIR__.'/db.php';$pdo=psyspace_db();$a=(string)($_GET['action']??$_POST['action']??'me');
 if($a==='start'&&$_SERVER['REQUEST_METHOD']==='POST'){
  $cfg=is_file(__DIR__.'/config.php')?require __DIR__.'/config.php':[];$m=is_array($cfg)&&is_array($cfg['max']??null)?$cfg['max']:[];
  $bot=trim((string)($m['bot_username']??'se1000002106_bot'));if(!preg_match('/^[A-Za-z0-9_]{3,64}$/',$bot)||empty($m['enabled']))store_json(['ok'=>false,'error'=>'max_not_configured'],503);
  $t=bin2hex(random_bytes(24));$q=$pdo->prepare('INSERT INTO psyspace_store_auth_challenges(token_hash,expires_at) VALUES(:h,DATE_ADD(NOW(),INTERVAL 10 MINUTE))');$q->execute(['h'=>hash('sha256',$t)]);
  store_json(['ok'=>true,'challenge'=>$t,'link'=>'https://max.ru/'.$bot.'?start=store_'.$t,'expires_in'=>600]);
 }
 if($a==='status'&&$_SERVER['REQUEST_METHOD']==='GET'){
  $t=preg_replace('/[^a-f0-9]/','',(string)($_GET['challenge']??''));if(strlen($t)!==48)store_json(['ok'=>false,'error'=>'invalid_challenge'],400);
  $pdo->beginTransaction();$q=$pdo->prepare('SELECT * FROM psyspace_store_auth_challenges WHERE token_hash=:h AND expires_at>NOW() LIMIT 1 FOR UPDATE');$q->execute(['h'=>hash('sha256',$t)]);$c=$q->fetch(PDO::FETCH_ASSOC);
  if(!$c||empty($c['confirmed_at'])||!empty($c['consumed_at'])){$pdo->commit();store_json(['ok'=>true,'status'=>$c?(!empty($c['consumed_at'])?'used':'pending'):'expired']);}
  $max=(int)$c['max_user_id'];$name=trim((string)$c['display_name']);if($name==='')$name='Пользователь MAX';
  $existing=$pdo->prepare('SELECT id FROM psyspace_store_users WHERE max_user_id=:m LIMIT 1');$existing->execute(['m'=>$max]);$isNew=!$existing->fetchColumn();
  $q=$pdo->prepare('INSERT INTO psyspace_store_users(max_user_id,display_name,avatar_url,last_login_at) VALUES(:m,:n,:a,NOW()) ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),avatar_url=COALESCE(VALUES(avatar_url),avatar_url),last_login_at=NOW()');$q->execute(['m'=>$max,'n'=>$name,'a'=>$c['avatar_url']?:null]);
  $q=$pdo->prepare('SELECT id FROM psyspace_store_users WHERE max_user_id=:m LIMIT 1');$q->execute(['m'=>$max]);$uid=(int)$q->fetchColumn();
  $pdo->prepare('UPDATE psyspace_store_auth_challenges SET consumed_at=NOW() WHERE id=:id')->execute(['id'=>(int)$c['id']]);$pdo->commit();
  store_issue_token($pdo,$uid);
  if($isNew){require_once __DIR__.'/max-lib.php';$admins=$pdo->query("SELECT DISTINCT m.max_user_id FROM psyspace_max_links m INNER JOIN users u ON u.id=m.user_id WHERE u.is_active=1 AND u.role IN ('admin','administrator','school_admin') AND m.max_user_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
  foreach($admins as $id)psyspace_max_send_user_message((int)$id,"🛍 Новая регистрация в магазине\nПользователь: ".$name."\nMAX ID: ".$max);}
  store_json(['ok'=>true,'status'=>'authorized','user'=>store_user($pdo,$uid)]);
 }
 if($a==='redeem'&&$_SERVER['REQUEST_METHOD']==='POST'){
  $ticket=preg_replace('/[^a-f0-9]/','',(string)($_POST['ticket']??''));if(strlen($ticket)!==64)store_json(['ok'=>false,'error'=>'invalid_ticket'],400);
  $pdo->beginTransaction();$q=$pdo->prepare('SELECT * FROM psyspace_store_login_links WHERE token_hash=:h AND expires_at>NOW() AND consumed_at IS NULL LIMIT 1 FOR UPDATE');$q->execute(['h'=>hash('sha256',$ticket)]);$t=$q->fetch(PDO::FETCH_ASSOC);
  if(!$t){$pdo->rollBack();store_json(['ok'=>false,'error'=>'ticket_expired'],401);}
  $max=(int)$t['max_user_id'];$name=trim((string)$t['display_name']);$q=$pdo->prepare('INSERT INTO psyspace_store_users(max_user_id,display_name,avatar_url,last_login_at) VALUES(:m,:n,:a,NOW()) ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),avatar_url=COALESCE(VALUES(avatar_url),avatar_url),last_login_at=NOW()');$q->execute(['m'=>$max,'n'=>$name!==''?$name:'Пользователь MAX','a'=>$t['avatar_url']?:null]);
  $q=$pdo->prepare('SELECT id FROM psyspace_store_users WHERE max_user_id=:m LIMIT 1');$q->execute(['m'=>$max]);$uid=(int)$q->fetchColumn();
  $pdo->prepare('UPDATE psyspace_store_login_links SET consumed_at=NOW() WHERE id=:id')->execute(['id'=>(int)$t['id']]);$pdo->commit();
  store_issue_token($pdo,$uid);store_json(['ok'=>true,'status'=>'authorized','user'=>store_user($pdo,$uid)]);
 }
 if($a==='logout'&&$_SERVER['REQUEST_METHOD']==='POST'){
  if (($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin' ||
      (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN']!=='https://'.($_SERVER['HTTP_HOST']??''))) {
      store_json(['ok'=>false,'error'=>'origin_not_allowed'],403);
  }
  $parts=explode(':',(string)($_COOKIE[STORE_COOKIE]??''),2);
  if(count($parts)===2){
      $pdo->prepare('DELETE FROM psyspace_store_remember_tokens WHERE selector=? AND validator_hash=?')
          ->execute([$parts[0],hash('sha256',$parts[1])]);
  }
  store_cookie('',time()-3600);
  store_json(['ok'=>true]);
 }
 if($a==='me'&&$_SERVER['REQUEST_METHOD']==='GET'){
  $cookie=(string)($_COOKIE[STORE_COOKIE]??'');
  if(!preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/D',$cookie,$parts))
      store_json(['ok'=>true,'authenticated'=>false]);
  $q=$pdo->prepare('SELECT id,user_id,validator_hash,UNIX_TIMESTAMP(expires_at) expires
      FROM psyspace_store_remember_tokens WHERE selector=? AND expires_at>NOW() LIMIT 1');
  $q->execute([$parts[1]]);
  $r=$q->fetch(PDO::FETCH_ASSOC);
  // A stale request must never delete or clear another tab's current token.
  if(!$r || !hash_equals((string)$r['validator_hash'],hash('sha256',$parts[2])))
      store_json(['ok'=>true,'authenticated'=>false]);
  $user=store_user($pdo,(int)$r['user_id']);
  // Renew at most once per day, keeping the browser credential stable.
  $until=time()+STORE_AUTH_TTL;
  if((int)$r['expires'] <= $until-86400){
      $renew=$pdo->prepare('UPDATE psyspace_store_remember_tokens SET expires_at=FROM_UNIXTIME(?)
          WHERE id=? AND validator_hash=? AND expires_at>NOW() AND expires_at<FROM_UNIXTIME(?)');
      $renew->execute([$until,$r['id'],$r['validator_hash'],$until]);
      if($renew->rowCount()) store_cookie($cookie,$until);
  }
  store_json(['ok'=>true,'authenticated'=>true,'user'=>$user]);
 }
 header('Allow: GET, POST');store_json(['ok'=>false,'error'=>'method_not_allowed'],405);
}catch(Throwable $e){if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();error_log('[Store auth] '.$e->getMessage());store_json(['ok'=>false,'error'=>'server_error'],500);}
