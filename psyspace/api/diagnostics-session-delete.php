<?php
declare(strict_types=1);

require_once __DIR__ . '/_init.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/diagnostics-delete-functions.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    psyspace_json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
psyspace_check_same_origin();

try {
    $pdo = psyspace_db();
    $user = psyspace_require_auth($pdo);
    psyspace_require_csrf_header();
    psyspace_require_permission($pdo, $user, 'classes.view');
    psyspace_require_permission($pdo, $user, 'students.view');
    psyspace_require_permission($pdo, $user, 'diagnostics.manage');

    $input = psyspace_read_json();
    $kind = (string)($input['kind'] ?? '');
    $sessionId = filter_var($input['session_id'] ?? null, FILTER_VALIDATE_INT);
    $password = (string)($input['admin_password'] ?? '');
    if (!in_array($kind, ['sociometry', 'front_test', 'method_test'], true) || !$sessionId || $sessionId < 1) {
        psyspace_json(['ok' => false, 'error' => 'invalid_input'], 400);
    }
    psyspace_require_destructive_admin($pdo, $user, $password);

    if ($kind === 'front_test') {
        $stmt = $pdo->prepare('SELECT id, class_id FROM front_test_sessions WHERE id = :id LIMIT 1');
    } elseif ($kind === 'method_test') {
        $stmt = $pdo->prepare('SELECT id, class_id FROM method_test_sessions WHERE id = :id LIMIT 1');
    } else {
        $stmt = $pdo->prepare('SELECT id, class_id FROM sociometry_sessions WHERE id = :id LIMIT 1');
    }
    $stmt->execute(['id' => (int)$sessionId]);
    $session = $stmt->fetch();
    if (!$session) psyspace_json(['ok' => false, 'error' => 'not_found'], 404);
    $classId = (int)$session['class_id'];
    psyspace_require_class_access($pdo, $user, $classId);

    $pdo->beginTransaction();
    if ($kind === 'front_test') {
        $deleted = psyspace_delete_front_test_sessions($pdo, [(int)$sessionId]);
        psyspace_audit($pdo, $user, 'diagnostics.session.delete.front_test', 'front_test_session', (int)$sessionId);
    } elseif ($kind === 'method_test') {
        // Если авторская методика создана внутри фронтального комплекса,
        // удаляем родительский комплекс целиком, а не оставляем пустую последовательность.
        $parent = $pdo->prepare("SELECT front_session_id FROM front_test_methods WHERE method_key<>'sociometry' AND method_session_id=:id LIMIT 1");
        $parent->execute(['id'=>(int)$sessionId]);
        $frontId = (int)($parent->fetchColumn() ?: 0);
        if ($frontId > 0) {
            $front = $pdo->prepare('SELECT id,class_id FROM front_test_sessions WHERE id=:id LIMIT 1');
            $front->execute(['id'=>$frontId]);
            $frontSession = $front->fetch();
            if ($frontSession && (int)$frontSession['class_id'] === $classId) {
                $deleted = psyspace_delete_front_test_sessions($pdo,[$frontId]);
                psyspace_audit($pdo,$user,'diagnostics.session.delete.front_test','front_test_session',$frontId);
            } else {
                $deleted = psyspace_delete_method_test_sessions($pdo,[(int)$sessionId]);
                psyspace_audit($pdo,$user,'diagnostics.session.delete.method_test','method_test_session',(int)$sessionId);
            }
        } else {
            $deleted = psyspace_delete_method_test_sessions($pdo,[(int)$sessionId]);
            psyspace_audit($pdo,$user,'diagnostics.session.delete.method_test','method_test_session',(int)$sessionId);
        }
    } else {
        // Если социометрия была создана как часть фронтального комплекса,
        // удаляем весь комплекс, чтобы в истории не осталось пустой карточки.
        $parent = $pdo->prepare("SELECT front_session_id FROM front_test_methods WHERE method_key='sociometry' AND method_session_id = :id LIMIT 1");
        $parent->execute(['id' => (int)$sessionId]);
        $frontId = (int)($parent->fetchColumn() ?: 0);
        if ($frontId > 0) {
            $front = $pdo->prepare('SELECT id, class_id FROM front_test_sessions WHERE id = :id LIMIT 1');
            $front->execute(['id' => $frontId]);
            $frontSession = $front->fetch();
            if ($frontSession && (int)$frontSession['class_id'] === $classId) {
                $deleted = psyspace_delete_front_test_sessions($pdo, [$frontId]);
                psyspace_audit($pdo, $user, 'diagnostics.session.delete.front_test', 'front_test_session', $frontId);
            } else {
                $deleted = psyspace_delete_sociometry_sessions($pdo, [(int)$sessionId]);
                psyspace_audit($pdo, $user, 'diagnostics.session.delete.sociometry', 'sociometry_session', (int)$sessionId);
            }
        } else {
            $deleted = psyspace_delete_sociometry_sessions($pdo, [(int)$sessionId]);
            psyspace_audit($pdo, $user, 'diagnostics.session.delete.sociometry', 'sociometry_session', (int)$sessionId);
        }
    }
    $pdo->commit();
    psyspace_json(['ok' => true, 'deleted' => $deleted]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[PsySpace] Diagnostic session deletion failure: ' . $e->getMessage());
    psyspace_json(['ok' => false, 'error' => 'server_error'], 500);
}
