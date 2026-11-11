<?php
declare(strict_types=1);
require_once __DIR__.'/_init.php';
require_once __DIR__.'/method-definitions.php';
require_once __DIR__.'/method-catalog.php';

function method_public_secret(): string {
 $path=__DIR__.'/config.php';if(!is_file($path)||!is_readable($path))throw new RuntimeException('Configuration unavailable');
 $cfg=require $path;$secret=is_array($cfg)?(string)($cfg['setup_key']??''):'';
 if(strlen($secret)<32||str_contains($secret,'ВПИШИТЕ_'))throw new RuntimeException('Secret unavailable');return $secret;
}
function method_public_session(PDO $pdo,string $token): ?array {
 if(!preg_match('/^[a-f0-9]{64}$/',$token))return null;
 $q=$pdo->prepare("SELECT m.id,m.class_id,m.method_key,m.title,m.status,m.expires_at,m.connections_open,c.name AS class_name FROM method_test_sessions m INNER JOIN classes c ON c.id=m.class_id AND c.is_active=1 WHERE m.public_token=:token LIMIT 1");
 $q->execute(['token'=>$token]);$s=$q->fetch();
 if(!$s||$s['status']!=='open'||strtotime((string)$s['expires_at'])<time())return null;return $s;
}
function method_public_connection(PDO $pdo,int $sessionId,string $token,bool $lock=false): ?array {
 if(!preg_match('/^[a-f0-9]{64}$/',$token))return null;
 $sql='SELECT id,student_id,pin_attempts,blocked_until FROM method_test_connections WHERE session_id=:sid AND connection_token_hash=:hash LIMIT 1'.($lock?' FOR UPDATE':'');
 $q=$pdo->prepare($sql);$q->execute(['sid'=>$sessionId,'hash'=>hash('sha256',$token)]);return $q->fetch()?:null;
}
function method_public_progress(PDO $pdo,int $sessionId,int $studentId): array {
 $q=$pdo->prepare('SELECT current_question_index,answers_json,UNIX_TIMESTAMP(started_at) AS started_at_epoch FROM method_test_progress WHERE session_id=:sid AND student_id=:student LIMIT 1');
 $q->execute(['sid'=>$sessionId,'student'=>$studentId]);$row=$q->fetch();
 if(!$row)return ['current_question_index'=>0,'answers'=>[],'started_at'=>null];
 $answers=json_decode((string)$row['answers_json'],true);if(!is_array($answers))$answers=[];
 return ['current_question_index'=>(int)$row['current_question_index'],'answers'=>$answers,'started_at'=>isset($row['started_at_epoch'])?(int)$row['started_at_epoch']:null];
}

function method_public_answer_sheet_timing(int $timestamp): array {
 $zone=new DateTimeZone('Europe/Moscow');
 $date=(new DateTimeImmutable('@'.$timestamp))->setTimezone($zone);
 $weekday=(int)$date->format('w');
 $weekdayNames=['воскресенье','понедельник','вторник','среда','четверг','пятница','суббота'];
 return [
  'started_at'=>$date->format(DateTimeInterface::ATOM),
  'date'=>$date->format('Y-m-d'),
  'time'=>$date->format('H:i:s'),
  'weekday'=>$weekday,
  'weekday_name'=>$weekdayNames[$weekday],
  'timezone'=>'Europe/Moscow'
 ];
}
function method_public_attach_answer_sheet_timing(array $definition,array $clean,?int $timestamp): array {
 if((string)($definition['key']??'')!=='intellectual_lability')return $clean;
 $question=$definition['questions'][0]??null;
 if(!is_array($question))return $clean;
 $id=(string)($question['id']??'');
 if($id===''||!isset($clean[$id])||!is_array($clean[$id]))return $clean;
 $clean[$id]['meta']=method_public_answer_sheet_timing($timestamp??time());
 return $clean;
}

function method_public_validate_answers(array $definition, array $answers, bool $partial): array {
 $questions=$definition['questions']??[];$byId=[];foreach($questions as $q)$byId[(string)$q['id']]=$q;
 $clean=[];$scoreSum=0.0;$scoreCount=0;
 foreach($answers as $id=>$value){
  $id=(string)$id;if(!isset($byId[$id]))throw new InvalidArgumentException('invalid_answers');
  $q=$byId[$id];$type=(string)($q['type']??'scale');
  if($type==='ranking'){
   $options=$q['options']??[];$map=[];
   foreach($options as $key=>$option){$choiceKey=(string)($option['value']??$key);$map[$choiceKey]=true;}
   if(!is_array($value)||count($value)!==count($map))throw new InvalidArgumentException('invalid_answers');
   $normalized=[];$seen=[];
   foreach($value as $choice){$choice=(string)$choice;if(!isset($map[$choice])||isset($seen[$choice]))throw new InvalidArgumentException('invalid_answers');$seen[$choice]=true;$normalized[]=$choice;}
   if(count($normalized)!==count($map))throw new InvalidArgumentException('invalid_answers');
   $clean[$id]=$normalized;continue;
  }
  if($type==='answer_sheet'){
   if(!is_array($value)||!isset($value['cells'])||!is_array($value['cells'])||count($value['cells'])!==25)throw new InvalidArgumentException('invalid_answers');
   $cells=[];$totalPoints=0;
   foreach(array_values($value['cells']) as $cell){
    if(!is_array($cell))throw new InvalidArgumentException('invalid_answers');
    // Старое поле text принимаем только для совместимости с уже сохранённым прогрессом,
    // но никогда не переносим его в новые ответы и результаты.
    $rawStrokes=$cell['strokes']??[];if(!is_array($rawStrokes)||count($rawStrokes)>200)throw new InvalidArgumentException('invalid_answers');
    $strokes=[];
    foreach($rawStrokes as $stroke){
     if(!is_array($stroke)||!isset($stroke['points'])||!is_array($stroke['points'])||count($stroke['points'])<1||count($stroke['points'])>1000)throw new InvalidArgumentException('invalid_answers');
     $points=[];
     foreach($stroke['points'] as $point){
      if(!is_array($point)||count($point)!==2||!is_numeric($point[0])||!is_numeric($point[1]))throw new InvalidArgumentException('invalid_answers');
      $x=(float)$point[0];$y=(float)$point[1];if(!is_finite($x)||!is_finite($y)||$x<0||$x>1||$y<0||$y>1)throw new InvalidArgumentException('invalid_answers');
      $points[]=[$x,$y];$totalPoints++;if($totalPoints>25000)throw new InvalidArgumentException('invalid_answers');
     }
     $strokes[]=['points'=>$points];
    }
    $cells[]=['strokes'=>$strokes];
   }
   $clean[$id]=['cells'=>$cells];continue;
  }
  if($type==='tree_positions'){
   if(!is_array($value))throw new InvalidArgumentException('invalid_answers');
   $current=trim((string)($value['current']??''));$desired=trim((string)($value['desired']??''));
   foreach(['current'=>$current,'desired'=>$desired] as $position){
    if($position!==''&&(!preg_match('/^(?:[1-9]|1[0-9]|2[01])$/',$position)))throw new InvalidArgumentException('invalid_answers');
   }
   if(!$partial&&($current===''||$desired===''||$current===$desired))throw new InvalidArgumentException('invalid_answers');
   if($current!==''&&$desired!==''&&$current===$desired)throw new InvalidArgumentException('invalid_answers');
   $clean[$id]=['current'=>$current,'desired'=>$desired];continue;
  }
  if($type==='text'){if(!is_string($value))throw new InvalidArgumentException('invalid_answers');$value=trim($value);$max=min(5000,max(1,(int)($q['max_length']??1000)));if(mb_strlen($value,'UTF-8')>$max)throw new InvalidArgumentException('invalid_answers');$clean[$id]=$value;continue;}
  $options=$q['options']??($definition['scale']??[]);$map=[];
  foreach($options as $key=>$option){if(is_array($option))$map[(string)($option['value']??$key)]=$option;else $map[(string)$key]=['value'=>(string)$key,'label'=>(string)$option,'score'=>(float)$key];}
  $selected=$type==='multiple'?$value:[$value];if(!is_array($selected)||($type!=='multiple'&&count($selected)!==1))throw new InvalidArgumentException('invalid_answers');
  $normalized=[];$seen=[];foreach($selected as $choice){$choice=(string)$choice;if(!isset($map[$choice])||isset($seen[$choice]))throw new InvalidArgumentException('invalid_answers');$seen[$choice]=true;$normalized[]=$choice;if(isset($map[$choice]['score'])&&is_numeric($map[$choice]['score'])){$scoreSum+=(float)$map[$choice]['score'];$scoreCount++;}}
  $clean[$id]=$type==='multiple'?$normalized:$normalized[0];
 }
 if(!$partial){foreach($byId as $id=>$q){$required=!array_key_exists('required',$q)||(bool)$q['required'];$type=(string)($q['type']??'scale');if($required&&!array_key_exists($id,$clean))throw new InvalidArgumentException('invalid_answers');if($required&&$type==='text'&&trim((string)($clean[$id]??''))==='')throw new InvalidArgumentException('invalid_answers');if(($required&&$type==='multiple'||$required&&$type==='ranking')&&empty($clean[$id]))throw new InvalidArgumentException('invalid_answers');}}
 $scoreDenominator=str_starts_with((string)($definition['key']??''),'raven_spm_')?count($questions):$scoreCount;
 return ['answers'=>$clean,'score'=>$scoreDenominator?round($scoreSum/$scoreDenominator,3):0.0];
}

try{
 $pdo=psyspace_db();$http=$_SERVER['REQUEST_METHOD']??'GET';
 if($http==='GET'){
  $s=method_public_session($pdo,trim((string)($_GET['token']??'')));if(!$s)psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);
  $def=psyspace_method_definition($pdo,(string)$s['method_key']);if(!$def)psyspace_json(['ok'=>false,'error'=>'method_unavailable'],404);
  unset($def['polarity']);
  // Не передаём правильные ответы ученику: баллы вариантов используются только сервером.
  if(str_starts_with((string)$s['method_key'],'raven_spm_')||(string)$s['method_key']==='spielberger_state_anxiety'){
   foreach(($def['questions']??[]) as &$question){
    foreach(($question['options']??[]) as &$option){unset($option['score']);}
    unset($option);
   }
   unset($question);
  }
  psyspace_json(['ok'=>true,'session'=>['title'=>$s['title'],'class_name'=>$s['class_name']],'method'=>$def]);
 }
 if($http!=='POST'){header('Allow: GET, POST');psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);}
 psyspace_check_same_origin();$in=psyspace_read_json();$s=method_public_session($pdo,trim((string)($in['token']??'')));if(!$s)psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);
 $sid=(int)$s['id'];$action=(string)($in['action']??'');$connectionToken=trim((string)($in['connection_token']??''));
 if($action==='connect'){
  if($connectionToken!==''&&preg_match('/^[a-f0-9]{64}$/',$connectionToken)){
   $known=method_public_connection($pdo,$sid,$connectionToken);
   if($known){
    $pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$known['id']]);
    $result=['ok'=>true,'connection_token'=>$connectionToken,'identified'=>false,'connections_open'=>(bool)$s['connections_open']];
    if(!empty($known['student_id'])){
     $studentId=(int)$known['student_id'];
     $done=$pdo->prepare('SELECT 1 FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$done->execute(['sid'=>$sid,'student'=>$studentId]);
     if($done->fetchColumn())$result['completed']=true;
     else $pdo->prepare('UPDATE method_test_connections SET student_id=NULL,pin_attempts=0,blocked_until=NULL,last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$known['id']]);
    }
    psyspace_json($result);
   }
  }
  // QR may still be opened after connections are closed; only an existing identity can resume then.
  $connectionToken=bin2hex(random_bytes(32));
  $q=$pdo->prepare('INSERT INTO method_test_connections(session_id,connection_token_hash) VALUES(:sid,:hash)');
  $q->execute(['sid'=>$sid,'hash'=>hash('sha256',$connectionToken)]);
  psyspace_json(['ok'=>true,'connection_token'=>$connectionToken,'identified'=>false,'connections_open'=>(bool)$s['connections_open']],201);
 }
 if($action==='heartbeat'){
  $connection=method_public_connection($pdo,$sid,$connectionToken);
  if(!$connection)psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
  $pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
  psyspace_json(['ok'=>true]);
 }
 if(!in_array($action,['verify','register_identity','resume_identity','save_progress','submit','start_raven_timer','start_answer_sheet','submit_timeout'],true))psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
 $secret=method_public_secret();
 if($action==='register_identity'||$action==='resume_identity'){
  $surname=trim((string)($in['surname']??''));$secretWord=trim((string)($in['secret_word']??''));
  $surname=preg_replace('/\\s+/u',' ',$surname)??'';
  if($surname===''||mb_strlen($surname,'UTF-8')<2||mb_strlen($surname,'UTF-8')>100||$secretWord===''||mb_strlen($secretWord,'UTF-8')<3||mb_strlen($secretWord,'UTF-8')>100||strlen($secretWord)>72)psyspace_json(['ok'=>false,'error'=>'invalid_identity'],400);
  $surname=mb_strtoupper(mb_substr($surname,0,1,'UTF-8'),'UTF-8').mb_substr($surname,1,null,'UTF-8');
  $surnameKey=mb_strtolower($surname,'UTF-8');$secretWord=mb_strtolower($secretWord,'UTF-8');
  $connection=method_public_connection($pdo,$sid,$connectionToken,true);if(!$connection)psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
  $pdo->beginTransaction();
  if($action==='register_identity'){
   if(empty($connection['student_id'])){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'pin_required'],403);}
   $studentId=(int)$connection['student_id'];
   $q=$pdo->prepare('SELECT surname_key,secret_word_hash FROM method_test_pins WHERE session_id=:sid AND student_id=:student FOR UPDATE');$q->execute(['sid'=>$sid,'student'=>$studentId]);$identity=$q->fetch();
   if(!$identity){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_unavailable'],404);}
   if(!empty($identity['surname_key'])||!empty($identity['secret_word_hash'])){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_already_set'],409);}
   $same=$pdo->prepare('SELECT secret_word_hash FROM method_test_pins WHERE session_id=:sid AND surname_key=:surname AND student_id<>:student');$same->execute(['sid'=>$sid,'surname'=>$surnameKey,'student'=>$studentId]);
   foreach($same->fetchAll(PDO::FETCH_COLUMN) as $hash){if($hash&&password_verify($secretWord,(string)$hash)){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_conflict'],409);}}
   $pdo->prepare('UPDATE method_test_pins SET surname_key=:surname,secret_word_hash=:hash WHERE session_id=:sid AND student_id=:student')
    ->execute(['surname'=>$surnameKey,'hash'=>password_hash($secretWord,PASSWORD_DEFAULT),'sid'=>$sid,'student'=>$studentId]);
  }else{
   if(!empty($connection['student_id'])){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_identified'],409);}
   if(!(bool)$s['connections_open']){
    // Returning students can resume while the psychologist has closed new connections.
   }
   $ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown').'|'.substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,180));
   $lim=$pdo->prepare('SELECT attempts,blocked_until FROM method_test_attempt_limits WHERE session_id=:sid AND ip_hash=:ip FOR UPDATE');$lim->execute(['sid'=>$sid,'ip'=>$ipHash]);$limit=$lim->fetch();
   if($limit&&$limit['blocked_until']&&strtotime((string)$limit['blocked_until'])>time()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_temporarily_blocked'],429);}
   $find=$pdo->prepare('SELECT p.student_id,p.secret_word_hash FROM method_test_pins p INNER JOIN students st ON st.id=p.student_id AND st.is_active=1 INNER JOIN student_class_history h ON h.student_id=st.id AND h.end_date IS NULL AND h.class_id=:cid WHERE p.session_id=:sid AND p.surname_key=:surname');
   $find->execute(['cid'=>(int)$s['class_id'],'sid'=>$sid,'surname'=>$surnameKey]);$studentId=0;
   foreach($find->fetchAll() as $candidate){if(!empty($candidate['secret_word_hash'])&&password_verify($secretWord,(string)$candidate['secret_word_hash'])){$studentId=(int)$candidate['student_id'];break;}}
   if(!$studentId){
    $up=$pdo->prepare('INSERT INTO method_test_attempt_limits(session_id,ip_hash,attempts,blocked_until) VALUES(:sid,:ip,1,NULL) ON DUPLICATE KEY UPDATE attempts=attempts+1,blocked_until=IF(attempts>=20,DATE_ADD(NOW(),INTERVAL 10 MINUTE),blocked_until)');
    $up->execute(['sid'=>$sid,'ip'=>$ipHash]);$pdo->commit();psyspace_json(['ok'=>false,'error'=>'identity_not_found'],401);
   }
   $pdo->prepare('INSERT INTO method_test_attempt_limits(session_id,ip_hash,attempts,blocked_until) VALUES(:sid,:ip,0,NULL) ON DUPLICATE KEY UPDATE attempts=0,blocked_until=NULL')->execute(['sid'=>$sid,'ip'=>$ipHash]);
   $done=$pdo->prepare('SELECT 1 FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$done->execute(['sid'=>$sid,'student'=>$studentId]);$completed=(bool)$done->fetchColumn();
   $pdo->prepare('DELETE FROM method_test_connections WHERE session_id=:sid AND student_id=:student AND id<>:id')->execute(['sid'=>$sid,'student'=>$studentId,'id'=>(int)$connection['id']]);
   $pdo->prepare('UPDATE method_test_connections SET student_id=:student,pin_attempts=0,blocked_until=NULL,last_seen_at=NOW() WHERE id=:id')->execute(['student'=>$studentId,'id'=>(int)$connection['id']]);
  }
  $pdo->commit();
  if($action==='register_identity')$studentId=(int)$connection['student_id'];
  $student=$pdo->prepare('SELECT display_name FROM students WHERE id=:id AND is_active=1');$student->execute(['id'=>$studentId]);$studentName=(string)($student->fetchColumn()?:'');
  psyspace_json(['ok'=>true,'student_name'=>$studentName,'completed'=>$action==='resume_identity'?$completed:false,'progress'=>method_public_progress($pdo,$sid,$studentId)]);
 }
 if($action==='verify'){
  $pin=trim((string)($in['pin']??''));if(!preg_match('/^\d{8}$/',$pin))psyspace_json(['ok'=>false,'error'=>'invalid_pin'],400);
  $connection=method_public_connection($pdo,$sid,$connectionToken,true);if(!$connection)psyspace_json(['ok'=>false,'error'=>'connection_expired'],410);
  if(!empty($connection['blocked_until'])&&strtotime((string)$connection['blocked_until'])>time())psyspace_json(['ok'=>false,'error'=>'pin_blocked'],429);
  $ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown').'|'.substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,180));
  $limit=$pdo->prepare('SELECT attempts,blocked_until FROM method_test_attempt_limits WHERE session_id=:sid AND ip_hash=:ip');$limit->execute(['sid'=>$sid,'ip'=>$ipHash]);$limitRow=$limit->fetch();
  if($limitRow&&$limitRow['blocked_until']&&strtotime((string)$limitRow['blocked_until'])>time())psyspace_json(['ok'=>false,'error'=>'pin_blocked'],429);
  $q=$pdo->prepare('SELECT id,student_id,pin_hash,pin_ciphertext,recovery_pin_hash,blocked_until,used_at,surname_key,secret_word_hash FROM method_test_pins WHERE session_id=:sid');$q->execute(['sid'=>$sid]);$match=null;$isRecoveryPin=false;
  foreach($q->fetchAll() as $p){
   $expected=hash_hmac('sha256',$sid.':'.(int)$p['student_id'].':'.$pin,$secret);
   $hashMatches=hash_equals((string)$p['pin_hash'],$expected);
   // Сверяем также с зашифрованным PIN, который показывается психологу.
   // Это поддерживает ранее созданные записи, если формат их хеша отличался.
   $cipherMatches=false;
   if(!$hashMatches&&!empty($p['pin_ciphertext'])){
    $raw=base64_decode((string)$p['pin_ciphertext'],true);
    if($raw!==false&&strlen($raw)>=29){
     $stored=openssl_decrypt(substr($raw,28),'aes-256-gcm',hash('sha256',$secret,true),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
     $cipherMatches=is_string($stored)&&hash_equals($stored,$pin);
    }
   }
   $recoveryMatches=!empty($p['recovery_pin_hash'])&&hash_equals((string)$p['recovery_pin_hash'],$expected);
   if($hashMatches||$cipherMatches||$recoveryMatches){$match=$p;$isRecoveryPin=$recoveryMatches&&!$hashMatches&&!$cipherMatches;if($cipherMatches&&!$hashMatches){$pdo->prepare('UPDATE method_test_pins SET pin_hash=:hash WHERE id=:id')->execute(['hash'=>$expected,'id'=>(int)$p['id']]);}break;}
  }
  if(!$match){
   $up=$pdo->prepare('INSERT INTO method_test_attempt_limits(session_id,ip_hash,attempts,blocked_until) VALUES(:sid,:ip,1,NULL) ON DUPLICATE KEY UPDATE attempts=attempts+1,blocked_until=IF(attempts>=20,DATE_ADD(NOW(),INTERVAL 10 MINUTE),blocked_until)');
   $up->execute(['sid'=>$sid,'ip'=>$ipHash]);psyspace_json(['ok'=>false,'error'=>'invalid_pin'],401);
  }
  $pdo->prepare('UPDATE method_test_attempt_limits SET attempts=0,blocked_until=NULL WHERE session_id=:sid AND ip_hash=:ip')->execute(['sid'=>$sid,'ip'=>$ipHash]);
  if($match['blocked_until']&&strtotime((string)$match['blocked_until'])>time())psyspace_json(['ok'=>false,'error'=>'pin_blocked'],429);
  if($match['used_at'])psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);
  if(!$isRecoveryPin&&!empty($match['surname_key'])&&!empty($match['secret_word_hash']))psyspace_json(['ok'=>false,'error'=>'identity_required'],409);
  // Действующий неиспользованный PIN принимается и после закрытия окна новых подключений; повторно использованный PIN отклоняется через used_at.
  $studentQuery=$pdo->prepare('SELECT s.display_name FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.id=:id AND s.is_active=1 AND h.class_id=:cid');$studentQuery->execute(['id'=>(int)$match['student_id'],'cid'=>(int)$s['class_id']]);$student=$studentQuery->fetchColumn();
  if(!$student)psyspace_json(['ok'=>false,'error'=>'student_unavailable'],404);
  $pdo->beginTransaction();
  $pinLock=$pdo->prepare('SELECT used_at,surname_key,secret_word_hash FROM method_test_pins WHERE id=:id FOR UPDATE');$pinLock->execute(['id'=>(int)$match['id']]);
  if($pinLock->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
  $pinIdentity=$pdo->prepare('SELECT surname_key,secret_word_hash FROM method_test_pins WHERE id=:id');$pinIdentity->execute(['id'=>(int)$match['id']]);$identityRow=$pinIdentity->fetch();if(!$isRecoveryPin&&!empty($identityRow['surname_key'])&&!empty($identityRow['secret_word_hash'])){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'identity_required'],409);}
  if(!empty($connection['student_id'])&&(int)$connection['student_id']!==(int)$match['student_id']){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'connection_already_bound'],409);}
  $pdo->prepare('DELETE FROM method_test_connections WHERE session_id=:sid AND student_id=:student AND id<>:id')->execute(['sid'=>$sid,'student'=>(int)$match['student_id'],'id'=>(int)$connection['id']]);
  $pdo->prepare('UPDATE method_test_connections SET student_id=:student,pin_attempts=0,blocked_until=NULL,last_seen_at=NOW() WHERE id=:id')->execute(['student'=>(int)$match['student_id'],'id'=>(int)$connection['id']]);
  $pdo->commit();
  psyspace_json(['ok'=>true,'student_name'=>(string)$student,'needs_identity'=>!$isRecoveryPin&&(empty($match['surname_key'])||empty($match['secret_word_hash'])),'progress'=>method_public_progress($pdo,$sid,(int)$match['student_id'])]);
 }
 $connection=method_public_connection($pdo,$sid,$connectionToken);
 if(!$connection||empty($connection['student_id']))psyspace_json(['ok'=>false,'error'=>'pin_required'],403);
 $studentId=(int)$connection['student_id'];$definition=psyspace_method_definition($pdo,(string)$s['method_key']);
 if(!$definition)psyspace_json(['ok'=>false,'error'=>'method_unavailable'],404);
 $questionIds=array_map(static fn($q)=>(string)$q['id'],$definition['questions']);
 if($action==='start_raven_timer'){
  if(!str_starts_with((string)$s['method_key'],'raven_spm_'))psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
  $done=$pdo->prepare('SELECT used_at FROM method_test_pins WHERE session_id=:sid AND student_id=:student');$done->execute(['sid'=>$sid,'student'=>$studentId]);$usedAt=$done->fetchColumn();
  if($usedAt!==false&&$usedAt!==null)psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);
  $pdo->prepare("INSERT INTO method_test_progress(session_id,student_id,current_question_index,answers_json,started_at) VALUES(:sid,:student,0,'{}',NOW()) ON DUPLICATE KEY UPDATE started_at=COALESCE(started_at,NOW())")
   ->execute(['sid'=>$sid,'student'=>$studentId]);
  $progress=method_public_progress($pdo,$sid,$studentId);
  $deadline=(int)$progress['started_at']+240;
  $pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
  psyspace_json(['ok'=>true,'started_at'=>(int)$progress['started_at'],'deadline'=>$deadline,'remaining'=>max(0,$deadline-(int)$pdo->query('SELECT UNIX_TIMESTAMP(NOW())')->fetchColumn()),'progress'=>$progress]);
 }
 if($action==='start_answer_sheet'){
  if((string)$s['method_key']!=='intellectual_lability')psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
  $done=$pdo->prepare('SELECT used_at FROM method_test_pins WHERE session_id=:sid AND student_id=:student');$done->execute(['sid'=>$sid,'student'=>$studentId]);$used=$done->fetchColumn();
  if($used!==null&&$used!==false)psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);
  $pdo->prepare("INSERT INTO method_test_progress(session_id,student_id,current_question_index,answers_json,started_at) VALUES(:sid,:student,0,'{}',NOW()) ON DUPLICATE KEY UPDATE started_at=COALESCE(started_at,NOW())")
   ->execute(['sid'=>$sid,'student'=>$studentId]);
  $progress=method_public_progress($pdo,$sid,$studentId);
  $timing=method_public_answer_sheet_timing((int)($progress['started_at']??time()));
  $pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
  psyspace_json(['ok'=>true,'timing'=>$timing,'progress'=>$progress]);
 }
 if($action==='save_progress'){
  $done=$pdo->prepare('SELECT used_at FROM method_test_pins WHERE session_id=:sid AND student_id=:student');$done->execute(['sid'=>$sid,'student'=>$studentId]);$used=$done->fetchColumn();
  $responseCheck=$pdo->prepare('SELECT 1 FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$responseCheck->execute(['sid'=>$sid,'student'=>$studentId]);
  if($used!==null&&$used!==false||$responseCheck->fetchColumn())psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);
  $step=filter_var($in['current_question_index']??null,FILTER_VALIDATE_INT);$answers=$in['answers']??null;
  if($step===false||$step<0||$step>=count($questionIds)||!is_array($answers))psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);
  try{$validated=method_public_validate_answers($definition,$answers,true);}catch(InvalidArgumentException $e){psyspace_json(['ok'=>false,'error'=>'invalid_progress'],400);}
  $clean=$validated['answers'];
  if((string)$s['method_key']==='intellectual_lability'){$timingProgress=method_public_progress($pdo,$sid,$studentId);$clean=method_public_attach_answer_sheet_timing($definition,$clean,isset($timingProgress['started_at'])?(int)$timingProgress['started_at']:null);}
  $pdo->prepare('INSERT INTO method_test_progress(session_id,student_id,current_question_index,answers_json) VALUES(:sid,:student,:step,:answers) ON DUPLICATE KEY UPDATE current_question_index=VALUES(current_question_index),answers_json=VALUES(answers_json),updated_at=CURRENT_TIMESTAMP')
   ->execute(['sid'=>$sid,'student'=>$studentId,'step'=>$step,'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
  $pdo->prepare('UPDATE method_test_connections SET last_seen_at=NOW() WHERE id=:id')->execute(['id'=>(int)$connection['id']]);
  psyspace_json(['ok'=>true,'saved'=>true]);
 }
if($action==='submit_timeout'){
  if(!str_starts_with((string)$s['method_key'],'raven_spm_'))psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
  $progress=method_public_progress($pdo,$sid,$studentId);
  if(empty($progress['started_at']))psyspace_json(['ok'=>false,'error'=>'timer_not_started'],409);
  $deadline=strtotime((string)$progress['started_at'])+240;
  if(time()<$deadline)psyspace_json(['ok'=>false,'error'=>'timer_not_expired','remaining'=>$deadline-time()],409);
  $saved=is_array($progress['answers']??null)?$progress['answers']:[];
  $posted=$in['answers']??[];if(!is_array($posted))$posted=[];
  $answers=array_replace($saved,$posted);
  try{$validated=method_public_validate_answers($definition,$answers,true);}catch(InvalidArgumentException $e){psyspace_json(['ok'=>false,'error'=>'invalid_answers_value'],400);}
  $clean=$validated['answers'];
  $pdo->beginTransaction();
  $pinLock=$pdo->prepare('SELECT id,used_at FROM method_test_pins WHERE session_id=:sid AND student_id=:student FOR UPDATE');$pinLock->execute(['sid'=>$sid,'student'=>$studentId]);$pinRow=$pinLock->fetch();
  if(!$pinRow||$pinRow['used_at']){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
  $existing=$pdo->prepare('SELECT id FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$existing->execute(['sid'=>$sid,'student'=>$studentId]);
  if($existing->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
  $score=(float)$validated['score'];
  $insert=$pdo->prepare('INSERT INTO method_test_responses(session_id,student_id,answers_json,score) VALUES(:sid,:student,:answers,:score)');
  $insert->execute(['sid'=>$sid,'student'=>$studentId,'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>$score]);
  $pdo->prepare('UPDATE method_test_pins SET used_at=NOW() WHERE id=:id')->execute(['id'=>(int)$pinRow['id']]);
  $pdo->prepare('DELETE FROM method_test_progress WHERE session_id=:sid AND student_id=:student')->execute(['sid'=>$sid,'student'=>$studentId]);
  $pdo->commit();psyspace_json(['ok'=>true,'message'=>'Время истекло. Сохранены все успевшие ответы.','timed_out'=>true]);
 }
  $answers=$in['answers']??null;if(!is_array($answers))psyspace_json(['ok'=>false,'error'=>'invalid_answers'],400);
 // Raven: объединяем клиентский снимок с серверным прогрессом при обычной отправке.
 if(str_starts_with((string)$s['method_key'],'raven_spm_')){
  $savedProgress=method_public_progress($pdo,$sid,$studentId);
  $savedAnswers=is_array($savedProgress['answers']??null)?$savedProgress['answers']:[];
  $answers=array_replace($savedAnswers,$answers);
 }
 // Люшер: объединяем клиентский снимок с сохранённым прогрессом,
 // чтобы восстановление страницы не приводило к потере ранее введённых ответов.
 if((string)$s['method_key']==='luscher'){
  $savedProgress=method_public_progress($pdo,$sid,$studentId);
  $savedAnswers=is_array($savedProgress['answers']??null)?$savedProgress['answers']:[];
  $answers=array_replace($savedAnswers,$answers);
 }
 $missingRequired=[];
 foreach(($definition['questions']??[]) as $question){
  if(str_starts_with((string)$s['method_key'],'raven_spm_'))break;
  $questionId=(string)($question['id']??'');
  $required=!array_key_exists('required',$question)||(bool)$question['required'];
  if($required&&(!array_key_exists($questionId,$answers)||$answers[$questionId]===null||$answers[$questionId]===''||$answers[$questionId]===[]))$missingRequired[]=$questionId;
 }
 if($missingRequired)psyspace_json(['ok'=>false,'error'=>'invalid_answers_missing_'.implode('_',$missingRequired)],400);
 try{$validated=method_public_validate_answers($definition,$answers,str_starts_with((string)$s['method_key'],'raven_spm_'));}catch(InvalidArgumentException $e){psyspace_json(['ok'=>false,'error'=>'invalid_answers_value'],400);}
 $clean=$validated['answers'];
 if((string)$s['method_key']==='intellectual_lability'){$timingProgress=method_public_progress($pdo,$sid,$studentId);$clean=method_public_attach_answer_sheet_timing($definition,$clean,isset($timingProgress['started_at'])?(int)$timingProgress['started_at']:null);}
 $pdo->beginTransaction();
 $pinLock=$pdo->prepare('SELECT id,used_at FROM method_test_pins WHERE session_id=:sid AND student_id=:student FOR UPDATE');$pinLock->execute(['sid'=>$sid,'student'=>$studentId]);$pinRow=$pinLock->fetch();
 if(!$pinRow||$pinRow['used_at']){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
 $existing=$pdo->prepare('SELECT id FROM method_test_responses WHERE session_id=:sid AND student_id=:student LIMIT 1');$existing->execute(['sid'=>$sid,'student'=>$studentId]);
 if($existing->fetchColumn()){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'already_submitted'],409);}
 $score=(float)$validated['score'];
 $insert=$pdo->prepare('INSERT INTO method_test_responses(session_id,student_id,answers_json,score) VALUES(:sid,:student,:answers,:score)');
 $insert->execute(['sid'=>$sid,'student'=>$studentId,'answers'=>json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'score'=>$score]);
 $pdo->prepare('UPDATE method_test_pins SET used_at=NOW() WHERE id=:id')->execute(['id'=>(int)$pinRow['id']]);
 $pdo->prepare('DELETE FROM method_test_progress WHERE session_id=:sid AND student_id=:student')->execute(['sid'=>$sid,'student'=>$studentId]);
 $pdo->commit();psyspace_json(['ok'=>true,'message'=>'Ответы сохранены']);
}catch(Throwable $e){if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();error_log('[PsySpace] Method test public failure: '.$e->getMessage());psyspace_json(['ok'=>false,'error'=>'server_error'],500);}
