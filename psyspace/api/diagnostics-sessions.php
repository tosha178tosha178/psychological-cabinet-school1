<?php
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';

psyspace_require_method('GET');
try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');
    if (!psyspace_user_has_permission($pdo, $user, 'diagnostics.view')
        && !psyspace_user_has_permission($pdo, $user, 'diagnostics.manage')) {
        psyspace_json(['ok' => false, 'error' => 'forbidden'], 403);
    }

    $classId = filter_var($_GET['class_id'] ?? null, FILTER_VALIDATE_INT);
    if ($classId !== false && $classId !== null) {
        if ($classId < 1) psyspace_json(['ok' => false, 'error' => 'invalid_class'], 400);
        psyspace_require_class_access($pdo, $user, (int)$classId);
    } else {
        $classId = null;
    }

    $isWideAccess = psyspace_is_admin($user) || ($user['role'] ?? '') === 'psychologist';
    $classJoin = $isWideAccess ? '' : ' INNER JOIN user_class_access uca ON uca.class_id = c.id AND uca.user_id = :user_id ';
    $classParams = $isWideAccess ? [] : ['user_id' => (int)$user['id']];
    $classFilter = $classId !== null ? ' AND c.id = :class_id ' : '';
    if ($classId !== null) $classParams['class_id'] = (int)$classId;

    if (($_GET['summary'] ?? '') === '1') {
        $countQuery = static function(string $sql) use ($pdo, $classParams): int {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($classParams);
            return (int)$stmt->fetchColumn();
        };
        $frontActive = $countQuery("SELECT COUNT(*) FROM front_test_sessions f INNER JOIN classes c ON c.id=f.class_id AND c.is_active=1 {$classJoin} WHERE f.status='open' {$classFilter}");
        $frontCompleted = $countQuery("SELECT COUNT(*) FROM front_test_sessions f INNER JOIN classes c ON c.id=f.class_id AND c.is_active=1 {$classJoin} WHERE f.status<>'open' {$classFilter}");
        $socioBase = " FROM sociometry_sessions d INNER JOIN classes c ON c.id=d.class_id AND c.is_active=1 {$classJoin} WHERE d.class_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM front_test_methods fm INNER JOIN front_test_sessions fs ON fs.id=fm.front_session_id WHERE fm.method_session_id=d.id AND fs.status='open') {$classFilter}";
        $socioActive = $countQuery("SELECT COUNT(*)" . $socioBase . " AND d.status='open'");
        $socioCompleted = $countQuery("SELECT COUNT(*)" . $socioBase . " AND d.status<>'open'");
        $methodBase = " FROM method_test_sessions d INNER JOIN classes c ON c.id=d.class_id AND c.is_active=1 {$classJoin} WHERE NOT EXISTS (SELECT 1 FROM front_test_methods fm WHERE fm.method_key=d.method_key AND fm.method_session_id=d.id) {$classFilter}";
        $methodActive = $countQuery("SELECT COUNT(*)" . $methodBase . " AND d.status='open' AND d.expires_at>NOW()");
        $methodCompleted = $countQuery("SELECT COUNT(*)" . $methodBase . " AND (d.status<>'open' OR d.expires_at<=NOW())");
        psyspace_json(['ok'=>true,'summary'=>[
            'active'=>$frontActive+$socioActive+$methodActive,
            'completed'=>$frontCompleted+$socioCompleted+$methodCompleted
        ]]);
    }

    $rows = [];
    // Aggregate results screen uses bounded, status-specific batches. Legacy callers
    // keep the complete response when these parameters are absent.
    $paged = isset($_GET['status']) && in_array((string)$_GET['status'], ['active','completed'], true);
    $status = $paged ? (string)$_GET['status'] : '';
    $limit = $paged ? max(1, min(50, (int)($_GET['limit'] ?? 30))) : 0;
    $offset = $paged ? max(0, (int)($_GET['offset'] ?? 0)) : 0;
    $fetchLimit = $paged ? $offset + $limit + 1 : 0;
    $frontStatusFilter = !$paged ? '' : ($status === 'active' ? " AND f.status='open' " : " AND f.status<>'open' ");
    $socioStatusFilter = !$paged ? '' : ($status === 'active' ? " AND d.status='open' " : " AND d.status<>'open' ");
    $methodStatusFilter = !$paged ? '' : ($status === 'active'
        ? " AND d.status='open' AND d.expires_at>NOW() "
        : " AND (d.status<>'open' OR d.expires_at<=NOW()) ");
    $frontSql = "SELECT 'front' AS kind, f.id, f.class_id, c.name AS class_name, f.title, f.status, f.created_at, f.closed_at, f.expires_at,
        COUNT(DISTINCT fm.id) AS methods_count,
        (SELECT COUNT(*) FROM front_test_connections fc WHERE fc.front_session_id=f.id AND fc.completed_at IS NOT NULL) AS completed_students,
        (SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=f.class_id) AS students_total
      FROM front_test_sessions f
      INNER JOIN classes c ON c.id=f.class_id AND c.is_active=1
      {$classJoin}
      LEFT JOIN front_test_methods fm ON fm.front_session_id=f.id
      WHERE f.status IN ('open','closed') {$frontStatusFilter} {$classFilter}
      GROUP BY f.id, f.class_id, c.name, f.title, f.status, f.created_at, f.closed_at, f.expires_at
      ORDER BY f.created_at DESC, f.id DESC" . ($paged ? " LIMIT {$fetchLimit}" : "");
    $stmt = $pdo->prepare($frontSql);
    $stmt->execute($classParams);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $rows[] = ['kind'=>'front','class_id'=>(int)$item['class_id'],'class_name'=>$item['class_name'],
            'label'=>'Фронтальный комплекс','item'=>$item];
    }

    $socioSql = "SELECT 'socio' AS kind, d.id, d.class_id, c.name AS class_name, d.title, d.status, d.created_at, d.closed_at, d.expires_at, d.connections_open,
        CASE WHEN d.status='open' AND d.expires_at>NOW() AND :can_manage=1 THEN d.public_token ELSE NULL END AS public_token,
        (SELECT COUNT(*) FROM sociometry_responses r WHERE r.session_id=d.id) AS response_count,
        (SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=d.class_id) AS students_total
      FROM sociometry_sessions d
      INNER JOIN classes c ON c.id=d.class_id AND c.is_active=1
      {$classJoin}
      WHERE d.class_id IS NOT NULL {$socioStatusFilter}
        AND NOT EXISTS (SELECT 1 FROM front_test_methods fm INNER JOIN front_test_sessions fs ON fs.id=fm.front_session_id WHERE fm.method_session_id=d.id AND fs.status='open')
        {$classFilter}
      ORDER BY d.created_at DESC, d.id DESC" . ($paged ? " LIMIT {$fetchLimit}" : "");
    $socioParams = $classParams;
    $socioParams['can_manage'] = psyspace_user_has_permission($pdo, $user, 'diagnostics.manage') ? 1 : 0;
    $stmt = $pdo->prepare($socioSql);
    $stmt->execute($socioParams);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $rows[] = ['kind'=>'socio','class_id'=>(int)$item['class_id'],'class_name'=>$item['class_name'],
            'label'=>'Социометрия','item'=>$item];
    }

    $methodSql = "SELECT 'method' AS kind, d.id, d.class_id, c.name AS class_name, d.method_key, d.title,
        CASE WHEN d.status='open' AND d.expires_at<=NOW() THEN 'closed' ELSE d.status END AS status,
        d.created_at, CASE WHEN d.status='open' AND d.expires_at<=NOW() THEN COALESCE(d.closed_at,NOW()) ELSE d.closed_at END AS closed_at,
        d.connections_open,
        (SELECT COUNT(*) FROM method_test_responses r WHERE r.session_id=d.id) AS response_count,
        (SELECT COUNT(*) FROM students s INNER JOIN student_class_history h ON h.student_id=s.id AND h.end_date IS NULL WHERE s.is_active=1 AND h.class_id=d.class_id) AS students_total
      FROM method_test_sessions d
      INNER JOIN classes c ON c.id=d.class_id AND c.is_active=1
      {$classJoin}
      WHERE NOT EXISTS (SELECT 1 FROM front_test_methods fm WHERE fm.method_key=d.method_key AND fm.method_session_id=d.id) {$methodStatusFilter}
        {$classFilter}
      ORDER BY d.created_at DESC, d.id DESC" . ($paged ? " LIMIT {$fetchLimit}" : "");
    $stmt = $pdo->prepare($methodSql);
    $stmt->execute($classParams);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $methodKey = (string)($item['method_key'] ?? '');
        $label = $methodKey === 'sociometry' ? 'Социометрия' : 'Методика';
        $rows[] = ['kind'=>'method','class_id'=>(int)$item['class_id'],'class_name'=>$item['class_name'],
            'label'=>$label,'item'=>$item];
    }

    usort($rows, static function(array $a, array $b): int {
        return strcmp((string)($b['item']['created_at'] ?? ''), (string)($a['item']['created_at'] ?? ''));
    });
    if ($paged) {
        $hasMore = count($rows) > ($offset + $limit);
        $rows = array_slice($rows, $offset, $limit);
        psyspace_json(['ok'=>true,'sessions'=>$rows,'has_more'=>$hasMore,'offset'=>$offset,'limit'=>$limit]);
    }
    psyspace_json(['ok'=>true,'sessions'=>$rows]);
} catch (Throwable $e) {
    error_log('[PsySpace] Diagnostics sessions aggregate failure: '.$e->getMessage());
    psyspace_json(['ok'=>false,'error'=>'server_error'],500);
}
