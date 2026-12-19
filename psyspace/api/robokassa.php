<?php
declare(strict_types=1);
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

const RK_DURATION = ['day'=>86400, 'week'=>604800, 'month'=>2592000, 'quarter'=>7776000];
const RK_PLANS = [
    'day' => ['Пробный доступ', 145, '24 часа'],
    'week' => ['Недельный доступ', 290, '7 дней'],
    'month' => ['Месячный доступ', 490, '30 дней'],
    'quarter' => ['Квартальный доступ', 990, '90 дней'],
];

function rk_reply(array $data, int $status=200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}
function rk_stop(int $status): never {
    rk_reply(['ok'=>false], $status);
}
function rk_user_id(PDO $db): ?int {
    $cookie = $_COOKIE['STORE_REMEMBER'] ?? '';
    if (!is_string($cookie) || !preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/D', $cookie, $m)) return null;
    $q = $db->prepare('SELECT t.user_id, t.validator_hash FROM psyspace_store_remember_tokens t
        JOIN psyspace_store_users u ON u.id=t.user_id
        WHERE t.selector=? AND t.expires_at>CURRENT_TIMESTAMP AND u.is_active=1');
    $q->execute([$m[1]]);
    $u = $q->fetch(PDO::FETCH_ASSOC);
    if (!$u || !hash_equals($u['validator_hash'], hash('sha256', $m[2]))) return null;
    return (int)$u['user_id'];
}
function rk_user(PDO $db): int {
    $uid = rk_user_id($db);
    if ($uid === null) rk_stop(401);
    return $uid;
}
function rk_test_user_allowed(?int $uid, array $cfg): bool {
    return $uid !== null && $uid > 0 && $uid === (int)($cfg['test_user_id'] ?? 0);
}
function rk_package_list(PDO $db, int $uid, bool $testAllowed, bool $ready, string $mode, int $now): array {
    $q = $db->prepare("SELECT o.id,o.plan,o.amount,o.mode,o.paid_at,
            UNIX_TIMESTAMP(o.paid_at) AS paid_epoch, COALESCE(r.root_order_id,o.id) AS root_id
        FROM psyspace_rk_orders o
        LEFT JOIN psyspace_rk_package_renewals r ON r.order_id=o.id
        LEFT JOIN psyspace_rk_package_hidden h ON h.order_id=COALESCE(r.root_order_id,o.id)
        WHERE o.user_id=? AND o.paid_at IS NOT NULL AND h.order_id IS NULL
          AND (o.mode='live' OR (o.mode='test' AND ?=1))
        ORDER BY o.paid_at ASC,o.id ASC");
    $q->execute([$uid,$testAllowed ? 1 : 0]);
    $groups = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $order) {
        $root = (string)$order['root_id'];
        $plan = $order['plan'];
        if (!isset(RK_DURATION[$plan])) continue;
        $paid = (int)$order['paid_epoch'];
        if (!isset($groups[$root])) {
            $groups[$root] = ['id'=>$root, 'plan'=>$plan, 'mode'=>$order['mode'],
                'name'=>RK_PLANS[$plan][0], 'term'=>RK_PLANS[$plan][2], 'expires_at'=>0];
        }
        $package = &$groups[$root];
        // An explicitly renewed package keeps its identity. If two payments arrive
        // close together, each paid period is preserved instead of overwriting one.
        $package['starts_at'] = max($paid, $package['expires_at']);
        $package['expires_at'] = $package['starts_at'] + RK_DURATION[$plan];
        $package['last_order_id'] = (string)$order['id'];
        $package['amount'] = (int)$order['amount'];
        $package['paid_at'] = $order['paid_at'];
        $package['paid_epoch'] = $paid;
        unset($package);
    }
    foreach ($groups as &$package) {
        $package['status'] = $package['expires_at'] > $now ? 'active' : 'expired';
        $package['can_renew'] = $package['status'] === 'expired' && $ready && $mode === $package['mode'];
        $package['renewal_price'] = RK_PLANS[$package['plan']][1];
    }
    unset($package);
    $packages = array_values($groups);
    usort($packages, static fn(array $a, array $b): int => $b['paid_epoch'] <=> $a['paid_epoch']);
    return $packages;
}
function rk_result(PDO $db, string $mode, string $password): never {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') rk_stop(405);
    $id = $_POST['InvId'] ?? '';
    $sum = $_POST['OutSum'] ?? '';
    $sig = $_POST['SignatureValue'] ?? '';
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $id)
        || !is_string($sum) || !preg_match('/^[0-9]{1,8}(?:\\.0{1,8})?$/D', $sum)
        || !is_string($sig) || !hash_equals(hash('sha256', "$sum:$id:$password"), strtolower($sig))) rk_stop(403);
    $q = $db->prepare('SELECT o.amount, o.plan, u.max_user_id FROM psyspace_rk_orders o
        JOIN psyspace_store_users u ON u.id=o.user_id WHERE o.id=? AND o.mode=?');
    $q->execute([$id, $mode]);
    $o = $q->fetch(PDO::FETCH_ASSOC);
    if (!$o || (int)$o['amount'] !== (int)$sum) rk_stop(409);
    // One atomic transition, even when Robokassa retries a notification.
    $q = $db->prepare('UPDATE psyspace_rk_orders SET paid_at=CURRENT_TIMESTAMP
        WHERE id=? AND mode=? AND amount=? AND paid_at IS NULL');
    $q->execute([$id, $mode, (int)$sum]);
    if ($q->rowCount() === 1 && $mode === 'live' && !empty($o['max_user_id'])) {
        try {
            require_once __DIR__.'/max-lib.php';
            $name = RK_PLANS[$o['plan']][0];
            psyspace_max_send_user_message((int)$o['max_user_id'],
                "Оплата получена. $name, ".(int)$sum." ₽. Заказ №$id. Доступ подключит администратор.");
        } catch (Throwable $e) { error_log('Robokassa: MAX notification failed'); }
    }
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OK'.$id;
    exit;
}

try {
    $action = $_GET['action'] ?? 'info';
    $cfg = (require __DIR__.'/config.php')['robokassa'] ?? [];
    $mode = $cfg['mode'] ?? 'off';
    $login = trim($cfg['login'] ?? '');
    $p1 = $cfg[$mode]['password1'] ?? '';
    $p2 = $cfg[$mode]['password2'] ?? '';
    $ready = in_array($mode, ['test','live'], true) && $login !== '' && $p1 !== '' && $p2 !== '' && $p1 !== $p2;
    if ($mode === 'live' && array_intersect([$p1,$p2], array_values($cfg['test'] ?? []))) $ready=false;
    // Purchases remain visible when checkout is disabled or its mode changes.
    if ($action === 'packages' || $action === 'hide-package') {
        require_once __DIR__.'/db.php';
        $db = psyspace_db();
        $uid = rk_user($db);
        $testAllowed = rk_test_user_allowed($uid, $cfg) ? 1 : 0;
        if ($action === 'packages') {
            if ($_SERVER['REQUEST_METHOD'] !== 'GET') rk_stop(405);
            $now = time();
            $packages = rk_package_list($db,$uid,(bool)$testAllowed,$ready,$mode,$now);
            rk_reply(['ok'=>true,'packages'=>$packages,'server_now'=>$now]);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') rk_stop(405);
        if (($_SERVER['HTTP_X_PSYSPACE_CHECKOUT'] ?? '') !== '1' ||
            ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://psysbor1.ru') rk_stop(403);
        $id = $_POST['id'] ?? '';
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $id)) rk_stop(400);
        // Keep the paid order intact for reconciliation and restoration by support.
        $q = $db->prepare("INSERT INTO psyspace_rk_package_hidden (order_id)
            SELECT o.id FROM psyspace_rk_orders o
            WHERE o.id=? AND o.user_id=? AND o.paid_at IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM psyspace_rk_package_renewals r WHERE r.order_id=o.id)
              AND (mode='live' OR (mode='test' AND ?=1))
            ON DUPLICATE KEY UPDATE hidden_at=psyspace_rk_package_hidden.hidden_at");
        $q->execute([$id,$uid,$testAllowed]);
        rk_reply(['ok'=>true]);
    }
    if ($action === 'available' && (!$ready || $mode === 'live')) {
        rk_reply(['ok'=>true,'enabled'=>$ready,'test'=>false,'plans'=>$ready ? RK_PLANS : []]);
    }
    if (!$ready) {
        if ($action === 'info') rk_reply(['ok'=>true,'enabled'=>false]);
        rk_stop(503);
    }
    require_once __DIR__.'/db.php';
    $db = psyspace_db();
    if ($action === 'available') {
        $allowed = rk_test_user_allowed(rk_user_id($db), $cfg);
        rk_reply(['ok'=>true,'enabled'=>$allowed,'test'=>$allowed,'plans'=>$allowed ? RK_PLANS : []]);
    }
    if ($action === 'result') rk_result($db, $mode, $p2);
    $uid = rk_user($db);
    if ($mode === 'test' && !rk_test_user_allowed($uid, $cfg)) {
        if ($action === 'info') rk_reply(['ok'=>true,'enabled'=>false]);
        rk_stop(403);
    }
    if ($action === 'info') {
        $q = $db->prepare('SELECT id,plan,amount,paid_at FROM psyspace_rk_orders
            WHERE user_id=? AND mode=? AND paid_at IS NOT NULL ORDER BY paid_at DESC LIMIT 20');
        $q->execute([$uid,$mode]);
        $orders = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($orders as &$row) $row['id']=(string)$row['id'];
        rk_reply(['ok'=>true,'enabled'=>true,'test'=>$mode==='test','plans'=>RK_PLANS,'orders'=>$orders]);
    }
    if ($action !== 'create' || $_SERVER['REQUEST_METHOD'] !== 'POST') rk_stop(405);
    if (($_SERVER['HTTP_X_PSYSPACE_CHECKOUT'] ?? '') !== '1' ||
        ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://psysbor1.ru') rk_stop(403);
    $plan = $_POST['plan'] ?? '';
    if (!is_string($plan) || !isset(RK_PLANS[$plan])) rk_stop(400);
    $renewal = $_POST['renewal_of'] ?? '';
    if (!is_string($renewal) || ($renewal !== '' && !preg_match('/^[1-9][0-9]{0,17}$/D', $renewal))) rk_stop(400);
    if ($renewal !== '') {
        $packages = rk_package_list($db,$uid,rk_test_user_allowed($uid,$cfg),$ready,$mode,time());
        $allowed = false;
        foreach ($packages as $package) {
            if ($package['id'] === $renewal && $package['plan'] === $plan && $package['can_renew']) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) rk_stop(409);
    }
    // Include hidden paid packages: hiding a card must not bypass the purchase restriction.
    $q = $db->prepare("SELECT o.id,o.plan,UNIX_TIMESTAMP(o.paid_at) AS paid_epoch,COALESCE(r.root_order_id,o.id) AS root_id
        FROM psyspace_rk_orders o LEFT JOIN psyspace_rk_package_renewals r ON r.order_id=o.id
        LEFT JOIN psyspace_rk_package_hidden h ON h.order_id=COALESCE(r.root_order_id,o.id)
        WHERE o.user_id=? AND o.mode=? AND o.plan=? AND o.paid_at IS NOT NULL
          AND (o.mode='live' OR h.order_id IS NULL) ORDER BY o.paid_at,o.id");
    $q->execute([$uid,$mode,$plan]);
    $ends=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $paid) {
        $root=(string)$paid['root_id'];
        $ends[$root]=max((int)$paid['paid_epoch'],$ends[$root]??0)+RK_DURATION[$plan];
    }
    foreach ($ends as $expires) {
        if ($expires>time()) rk_reply(['ok'=>false,'code'=>'package_active','expires_at'=>$expires],409);
    }
    [$name,$amount,$term] = RK_PLANS[$plan];
    $id = (string)random_int(100000000000,999999999999);
    $db->beginTransaction();
    try {
        $q = $db->prepare('INSERT INTO psyspace_rk_orders (id,user_id,mode,plan,amount) VALUES (?,?,?,?,?)');
        $q->execute([$id,$uid,$mode,$plan,$amount]);
        if ($renewal !== '') {
            $q = $db->prepare('INSERT INTO psyspace_rk_package_renewals (order_id,root_order_id) VALUES (?,?)');
            $q->execute([$id,$renewal]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $sum = $amount.'.00';
    $fields = ['MerchantLogin'=>$login,'OutSum'=>$sum,'InvId'=>$id,
        'Description'=>"PsySpace. $name на $term",'Culture'=>'ru','Encoding'=>'utf-8',
        'SignatureValue'=>hash('sha256', "$login:$sum:$id:$p1")];
    if ($mode==='test') $fields['IsTest']='1';
    rk_reply(['ok'=>true,'fields'=>$fields]);
} catch (Throwable $e) {
    error_log('Robokassa request failed: '.get_class($e));
    rk_stop(500);
}
