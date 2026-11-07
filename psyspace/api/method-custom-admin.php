<?php
declare(strict_types=1);
require_once __DIR__.'/_init.php';
require_once __DIR__.'/permissions.php';
require_once __DIR__.'/method-definitions.php';
require_once __DIR__.'/method-catalog.php';

function custom_method_clean_definition(array $in): array {
 $questions=$in['questions']??null;
 if(!is_array($questions)||count($questions)<1||count($questions)>150)throw new InvalidArgumentException('invalid_questions');
 $clean=[];$ids=[];
 foreach($questions as $index=>$q){
  if(!is_array($q))throw new InvalidArgumentException('invalid_question');
  $type=(string)($q['type']??'scale');if(!in_array($type,['scale','single','multiple','text'],true))throw new InvalidArgumentException('invalid_question_type');
  $text=trim((string)($q['text']??''));if($text===''||mb_strlen($text,'UTF-8')>1000)throw new InvalidArgumentException('invalid_question_text');
  $id='q'.($index+1);$item=['id'=>$id,'type'=>$type,'text'=>$text];
  if($type!=='text'){
   $options=$q['options']??null;if(!is_array($options)||count($options)<2||count($options)>20)throw new InvalidArgumentException('invalid_options');
   $cleanOptions=[];$values=[];
   foreach($options as $oi=>$option){
    if(!is_array($option))throw new InvalidArgumentException('invalid_option');
    $label=trim((string)($option['label']??''));$value=(string)($option['value']??$oi);
    if($label===''||mb_strlen($label,'UTF-8')>120||!preg_match('/^[a-zA-Z0-9_-]{1,32}$/',$value)||isset($values[$value]))throw new InvalidArgumentException('invalid_option');
    $values[$value]=true;$cleanOption=['value'=>$value,'label'=>$label];
    if(array_key_exists('score',$option)&&$option['score']!==null&&$option['score']!==''){
     $score=filter_var($option['score'],FILTER_VALIDATE_FLOAT);if($score===false||$score < -1000||$score > 1000)throw new InvalidArgumentException('invalid_score');$cleanOption['score']=(float)$score;
    }
    $cleanOptions[]=$cleanOption;
   }
   $item['options']=$cleanOptions;
  }else $item['max_length']=min(5000,max(1,(int)($q['max_length']??1000)));
  $item['required']=!array_key_exists('required',$q)||(bool)$q['required'];$clean[]=$item;
 }
 return ['questions'=>$clean,'version'=>1];
}
try{
 $pdo=psyspace_db();$http=$_SERVER['REQUEST_METHOD']??'GET';
 if(!in_array($http,['GET','POST'],true)){header('Allow: GET, POST');psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405);}
 if($http!=='GET')psyspace_check_same_origin();
 $user=psyspace_require_auth($pdo);psyspace_require_permission($pdo,$user,'diagnostics.manage');
 if($http==='GET'){
  // Гарантируем корневую папку для каждой категории: без неё методику некуда сохранить.
  // Создаём её только если в категории ещё нет ни одной папки, не меняя существующую структуру.
  $ensureFolder=$pdo->prepare('SELECT id FROM method_catalog_folders WHERE group_key=:group_key LIMIT 1');
  $createRoot=$pdo->prepare('INSERT INTO method_catalog_folders(parent_id,group_key,title,created_by) VALUES(NULL,:group_key,:title,:uid)');
  foreach(['author'=>'Авторские методики','standardized'=>'Стандартизированные методики'] as $groupKey=>$groupTitle){
   $ensureFolder->execute(['group_key'=>$groupKey]);
   if(!$ensureFolder->fetchColumn())$createRoot->execute(['group_key'=>$groupKey,'title'=>$groupTitle,'uid'=>(int)$user['id']]);
  }
  $folders=$pdo->query('SELECT id,parent_id,group_key,title,sort_order FROM method_catalog_folders ORDER BY group_key,COALESCE(parent_id,0),sort_order,title')->fetchAll();
  $methods=$pdo->query('SELECT m.method_key,m.folder_id,m.title,m.description,m.age,m.definition_json,f.group_key FROM custom_method_definitions m INNER JOIN method_catalog_folders f ON f.id=m.folder_id WHERE m.is_visible=1 ORDER BY m.title')->fetchAll();
  foreach($methods as &$m){$m['definition']=json_decode((string)$m['definition_json'],true)?:[];unset($m['definition_json']);}unset($m);
  psyspace_json(['ok'=>true,'folders'=>$folders,'methods'=>$methods]);
 }
 psyspace_require_csrf_header();$in=psyspace_read_json();$action=(string)($in['action']??'');
 if($action==='create_folder'){
  $title=trim((string)($in['title']??''));$group=(string)($in['group_key']??'');$parent=filter_var($in['parent_id']??null,FILTER_VALIDATE_INT);
  if($title===''||mb_strlen($title,'UTF-8')>120||!in_array($group,['author','standardized'],true))psyspace_json(['ok'=>false,'error'=>'invalid_folder'],400);
  if($parent!==false&&$parent!==null){$q=$pdo->prepare('SELECT group_key FROM method_catalog_folders WHERE id=:id');$q->execute(['id'=>$parent]);$parentGroup=$q->fetchColumn();if(!$parentGroup||$parentGroup!==$group)psyspace_json(['ok'=>false,'error'=>'invalid_parent'],400);}
  $q=$pdo->prepare('INSERT INTO method_catalog_folders(parent_id,group_key,title,created_by) VALUES(:parent,:group_key,:title,:uid)');
  $q->execute(['parent'=>$parent?:null,'group_key'=>$group,'title'=>$title,'uid'=>(int)$user['id']]);
  psyspace_json(['ok'=>true,'folder_id'=>(int)$pdo->lastInsertId()],201);
 }
 if($action==='create_method'){
  $folder=filter_var($in['folder_id']??null,FILTER_VALIDATE_INT);$title=trim((string)($in['title']??''));$description=trim((string)($in['description']??''));$age=trim((string)($in['age']??''));
  if(!$folder||$folder<1||$title===''||mb_strlen($title,'UTF-8')>150||mb_strlen($description,'UTF-8')>5000||mb_strlen($age,'UTF-8')>80)psyspace_json(['ok'=>false,'error'=>'invalid_method'],400);
  $q=$pdo->prepare('SELECT id FROM method_catalog_folders WHERE id=:id');$q->execute(['id'=>$folder]);if(!$q->fetchColumn())psyspace_json(['ok'=>false,'error'=>'folder_not_found'],404);
  try{$definition=custom_method_clean_definition($in);}catch(InvalidArgumentException $e){psyspace_json(['ok'=>false,'error'=>$e->getMessage()],400);}
  $key='custom_'.bin2hex(random_bytes(12));
  $q=$pdo->prepare('INSERT INTO custom_method_definitions(method_key,folder_id,title,description,age,definition_json,created_by) VALUES(:key,:folder,:title,:description,:age,:definition,:uid)');
  $q->execute(['key'=>$key,'folder'=>$folder,'title'=>$title,'description'=>$description,'age'=>$age?:'Не указано','definition'=>json_encode($definition,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'uid'=>(int)$user['id']]);
  psyspace_audit($pdo,$user,'method_catalog.custom.create','custom_method',(int)$pdo->lastInsertId());
  psyspace_json(['ok'=>true,'method_key'=>$key],201);
 }
 psyspace_json(['ok'=>false,'error'=>'invalid_action'],400);
}catch(Throwable $e){error_log('[PsySpace] Custom method builder failure: '.$e->getMessage());psyspace_json(['ok'=>false,'error'=>'server_error'],500);}
