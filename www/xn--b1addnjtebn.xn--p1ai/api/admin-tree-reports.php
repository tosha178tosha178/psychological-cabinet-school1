<?php
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params(['httponly' => true, 'secure' => $isHttps, 'samesite' => 'Strict', 'path' => '/']);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function adminReportsRespond(int $status, array $data): never { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { header('Allow: GET'); adminReportsRespond(405, ['success'=>false,'error'=>'method_not_allowed','message'=>'Используйте GET.']); }
if (empty($_SESSION['arbr_admin_authenticated']) || empty($_SESSION['arbr_admin_login_time']) || empty($_SESSION['arbr_admin_last_activity']) || time()-(int)$_SESSION['arbr_admin_login_time']>28800 || time()-(int)$_SESSION['arbr_admin_last_activity']>1800) { $_SESSION=[]; session_destroy(); adminReportsRespond(401,['success'=>false,'error'=>'unauthorized','message'=>'Сеанс администратора завершён. Войдите снова.']); }
$_SESSION['arbr_admin_last_activity'] = time();
$configPath = dirname(__DIR__, 3) . '/arbr-private/db-config.php';
if (!is_file($configPath) || !is_readable($configPath)) { error_log('ARBR admin reports API: database configuration unavailable.'); adminReportsRespond(500,['success'=>false,'error'=>'server_configuration_error','message'=>'Сервис временно недоступен.']); }
try {
 $config=require $configPath; if(!is_array($config)) throw new RuntimeException('Invalid database configuration.');
 foreach(['host','database','username','password'] as $key) if(!array_key_exists($key,$config)) throw new RuntimeException('Missing database configuration key.');
 $dsn=sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',(string)$config['host'],(int)($config['port']??3306),(string)$config['database']);
 $pdo=new PDO($dsn,(string)$config['username'],(string)$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
 $rows=$pdo->query("SELECT id, tree_id, tree_title, tree_type, latitude, longitude, category, message, photo_url, status, admin_note, created_at, reviewed_at FROM tree_reports ORDER BY CASE status WHEN 'new' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END, created_at DESC LIMIT 1000")->fetchAll();
 $labels=['disease'=>'Болезнь или грибок','pests'=>'Вредители','trunk_damage'=>'Повреждение ствола или ветвей','dangerous'=>'Возможная опасность для людей','drying'=>'Дерево засыхает','other'=>'Другая проблема'];
 foreach($rows as &$row){ $row['category_label']=$labels[(string)$row['category']]??'Другая проблема'; $photo=trim((string)($row['photo_url']??'')); if($photo==='')$row['photo_url']=null; elseif(preg_match('~^https?://~i',$photo)===1)$row['photo_url']=$photo; else $row['photo_url']='/tree-photos/'.ltrim(str_replace('\\','/',$photo),'/'); }
 unset($row); adminReportsRespond(200,['success'=>true,'count'=>count($rows),'reports'=>$rows]);
} catch(Throwable $error){ error_log('ARBR admin tree reports API error: '.$error->getMessage()); adminReportsRespond(500,['success'=>false,'error'=>'server_error','message'=>'Не удалось загрузить сообщения о проблемах.']); }
