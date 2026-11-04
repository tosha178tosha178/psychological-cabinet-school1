<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

function sociometry_session(PDO $pdo, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $stmt = $pdo->prepare(
        'SELECT d.id, d.class_id, d.title, d.status, d.expires_at, c.name AS class_name
         FROM sociometry_sessions d
         INNER JOIN classes c ON c.id = d.class_id AND c.is_active = 1
         WHERE d.public_token = :token LIMIT 1'
    );
    $stmt->execute(['token' => $token]);
    $row = $stmt->fetch();
    if (!$row || $row['status'] !== 'open' || strtotime((string)$row['expires_at']) < time()) return null;
    return $row;
}

try {
    $pdo = psyspace_db();
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        $token = trim((string)($_GET['token'] ?? ''));
        $session = sociometry_session($pdo, $token);
        if (!$session) psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);
        $stmt = $pdo->prepare(
            'SELECT s.id, s.display_name
             FROM students s
             INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL
             WHERE h.class_id=:class_id AND s.is_active=1
             ORDER BY s.display_name'
        );
        $stmt->execute(['class_id'=>(int)$session['class_id']]);
        psyspace_json(['ok'=>true,'class_name'=>$session['class_name'],'title'=>$session['title'],'students'=>$stmt->fetchAll()]);
    }
    if ($method !== 'POST') { header('Allow: GET, POST'); psyspace_json(['ok'=>false,'error'=>'method_not_allowed'],405); }
    psyspace_check_same_origin();
    $input=psyspace_read_json();
    $token=trim((string)($input['token']??''));
    $session=sociometry_session($pdo,$token);
    if (!$session) psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404);
    $studentId=filter_var($input['student_id']??null,FILTER_VALIDATE_INT);
    if (!$studentId || $studentId<1) psyspace_json(['ok'=>false,'error'=>'student_required'],400);
    $answers=$input['answers']??null;
    $questions=['seat_positive','seat_negative','birthday_positive','birthday_negative'];
    if (!is_array($answers)) psyspace_json(['ok'=>false,'error'=>'answers_required'],400);
    foreach($questions as $question){
        $ids=$answers[$question]??null;
        if(!is_array($ids)||count($ids)<1||count($ids)>3) psyspace_json(['ok'=>false,'error'=>'select_one_to_three'],400);
        $ids=array_map('intval',$ids);
        if(count(array_unique($ids))!==count($ids)||in_array((int)$studentId,$ids,true)||min($ids)<1) psyspace_json(['ok'=>false,'error'=>'invalid_choices'],400);
        $answers[$question]=$ids;
    }
    $pdo->beginTransaction();
    $lock=$pdo->prepare('SELECT id FROM sociometry_sessions WHERE id=:id AND status=\'open\' AND expires_at>NOW() FOR UPDATE');
    $lock->execute(['id'=>(int)$session['id']]);
    if(!$lock->fetchColumn()){ $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'session_unavailable'],404); }
    $valid=$pdo->prepare(
      'SELECT COUNT(*) FROM students s
       INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL
       WHERE s.id=:student_id AND s.is_active=1 AND h.class_id=:class_id'
    );
    $valid->execute(['student_id'=>(int)$studentId,'class_id'=>(int)$session['class_id']]);
    if((int)$valid->fetchColumn()!==1){$pdo->rollBack();psyspace_json(['ok'=>false,'error'=>'student_not_in_class'],400);}
    $allIds=[];
    foreach($questions as $q) $allIds=array_merge($allIds,$answers[$q]);
    $allIds=array_values(array_unique($allIds));
    $marks=implode(',',array_fill(0,count($allIds),'?'));
    $check=$pdo->prepare(
      'SELECT COUNT(*) FROM students s
       INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL
       WHERE s.is_active=1 AND h.class_id=? AND s.id IN ('.$marks.')'
    );
    $check->execute(array_merge([(int)$session['class_id']],$allIds));
    if((int)$check->fetchColumn()!==count($allIds)){ $pdo->rollBack(); psyspace_json(['ok'=>false,'error'=>'choice_not_in_class'],400); }
    $response=$pdo->prepare(
      'INSERT INTO sociometry_responses (session_id, student_id) VALUES (:session_id,:student_id)
       ON DUPLICATE KEY UPDATE submitted_at=CURRENT_TIMESTAMP'
    );
    $response->execute(['session_id'=>(int)$session['id'],'student_id'=>(int)$studentId]);
    $responseId=(int)$pdo->lastInsertId();
    if($responseId===0){
      $find=$pdo->prepare('SELECT id FROM sociometry_responses WHERE session_id=:session_id AND student_id=:student_id');
      $find->execute(['session_id'=>(int)$session['id'],'student_id'=>(int)$studentId]);
      $responseId=(int)$find->fetchColumn();
    }
    $pdo->prepare('DELETE FROM sociometry_choices WHERE response_id=:id')->execute(['id'=>$responseId]);
    $insert=$pdo->prepare('INSERT INTO sociometry_choices (response_id,question_code,chosen_student_id) VALUES (:response_id,:question_code,:chosen_student_id)');
    foreach($questions as $q) foreach($answers[$q] as $chosenId) $insert->execute(['response_id'=>$responseId,'question_code'=>$q,'chosen_student_id'=>$chosenId]);
    $pdo->commit();
    psyspace_json(['ok'=>true]);
} catch(Throwable $e){
    if(isset($pdo)&&$pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();
    error_log('[PsySpace] Sociometry public failure: '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
