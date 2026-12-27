<?php
// api.php
require_once 'db.php';
header('Content-Type: application/json; charset=utf-8');

$action = $_GET['action'] ?? '';

if ($action === 'get_article_details' && isset($_GET['article_id'])) {
    $article_id = (int)$_GET['article_id'];

    // 1. جلب بيانات القطعة + الآلة + المردودية
    $stmt = $pdo->prepare("
        SELECT 
            a.id AS article_id,
            a.article_ref,
            a.description,
            COALESCE(a.raw_weight_g, 0) AS raw_weight_g,
            COALESCE(a.piece_length_mm, 0) AS piece_length_mm,
            a.raw_material_ref,
            COALESCE(ci.machine_id, m_cad.id) AS machine_id,
            COALESCE(m_ci.machine_ref, m_cad.machine_ref) AS machine_ref,
            COALESCE(mt_ci.type_name, mt_cad.type_name) AS machine_type,
            COALESCE(ci.cadence_value, c.cadence_value, 0) AS cadence_value
        FROM articles a
        LEFT JOIN cadence_import ci ON ci.article_id = a.id
        LEFT JOIN machines m_ci ON m_ci.id = ci.machine_id AND m_ci.active = 1
        LEFT JOIN machine_types mt_ci ON mt_ci.id = m_ci.machine_type_id
        LEFT JOIN cadences c ON c.article_id = a.id
        LEFT JOIN machines m_cad ON m_cad.machine_type_id = c.machine_type_id AND m_cad.active = 1
        LEFT JOIN machine_types mt_cad ON mt_cad.id = m_cad.machine_type_id
        WHERE a.id = ?
        ORDER BY (ci.id IS NOT NULL AND m_ci.id IS NOT NULL) DESC, ci.id ASC, c.id ASC, m_cad.id ASC
        LIMIT 1
    ");
    $stmt->execute([$article_id]);
    $details = $stmt->fetch();

    // 2. جلب أوامر التصنيع الخاصة بالقطعة مع حساب المنتج والمستهلك حتى الآن
    $stmtOf = $pdo->prepare("
        SELECT 
            po.id,
            po.order_ref,
            po.target_quantity,
            po.status,
            COALESCE(SUM(pr.produced_quantity), 0) AS produced_so_far,
            COALESCE(SUM(pr.good_quantity), 0) AS good_so_far,
            COALESCE(SUM(mc.actual_weight_g), 0) AS consumed_weight_g,
            (COALESCE(po.target_quantity, 0) * COALESCE(a.raw_weight_g, 0)) AS target_weight_g,
            (
                SELECT ws_last.machine_id
                FROM work_sessions ws_last
                WHERE ws_last.order_id = po.id AND ws_last.machine_id IS NOT NULL
                ORDER BY ws_last.id DESC
                LIMIT 1
            ) AS last_machine_id
        FROM production_orders po
        JOIN articles a ON a.id = po.article_id
        LEFT JOIN work_sessions ws ON ws.order_id = po.id
        LEFT JOIN production_records pr ON pr.session_id = ws.id
        LEFT JOIN material_consumption mc ON mc.session_id = ws.id
        WHERE po.article_id = ?
        GROUP BY po.id, po.order_ref, po.target_quantity, po.status, a.raw_weight_g
        ORDER BY po.id ASC
    ");
    $stmtOf->execute([$article_id]);
    $orders = $stmtOf->fetchAll();

    // إغلاق تلقائي لأي أمر بلغ أو تجاوز هدفه وهو ما زال open
    foreach ($orders as &$o) {
        if ($o['status'] === 'open' && (int)$o['good_so_far'] >= (int)$o['target_quantity'] && (int)$o['target_quantity'] > 0) {
            $pdo->prepare("UPDATE production_orders SET status = 'completed', ended_at = NOW() WHERE id = ?")->execute([$o['id']]);
            $o['status'] = 'completed';
        }
    }
    unset($o);

    // اختيار أول أمر غير مكتمل تلقائياً
    $activeOrder = null;
    foreach ($orders as $o) {
        if ($o['status'] === 'open' && (int)$o['good_so_far'] < (int)$o['target_quantity']) {
            $activeOrder = $o;
            break;
        }
    }

    echo json_encode([
        'status' => 'success',
        'details' => $details ?: null,
        'orders' => $orders,
        'active_order' => $activeOrder,
        'needs_new_order' => ($activeOrder === null)
    ]);
    exit;
}

if ($action === 'get_order_details' && isset($_GET['order_id'])) {
    $order_id = (int)$_GET['order_id'];

    $stmt = $pdo->prepare("
        SELECT 
            po.id AS order_id,
            po.order_ref,
            po.target_quantity,
            po.status,
            a.id AS article_id,
            a.article_ref,
            a.description,
            COALESCE(a.raw_weight_g, 0) AS raw_weight_g,
            COALESCE(a.piece_length_mm, 0) AS piece_length_mm,
            a.raw_material_ref,
            COALESCE(SUM(pr.produced_quantity), 0) AS produced_so_far,
            COALESCE(SUM(pr.good_quantity), 0) AS good_so_far,
            COALESCE(SUM(mc.actual_weight_g), 0) AS consumed_weight_g,
            (COALESCE(po.target_quantity, 0) * COALESCE(a.raw_weight_g, 0)) AS target_weight_g,
            COALESCE(
                (SELECT ws_last.machine_id FROM work_sessions ws_last WHERE ws_last.order_id = po.id AND ws_last.machine_id IS NOT NULL ORDER BY ws_last.id DESC LIMIT 1),
                ci.machine_id,
                m_cad.id
            ) AS machine_id
        FROM production_orders po
        JOIN articles a ON a.id = po.article_id
        LEFT JOIN work_sessions ws ON ws.order_id = po.id
        LEFT JOIN production_records pr ON pr.session_id = ws.id
        LEFT JOIN material_consumption mc ON mc.session_id = ws.id
        LEFT JOIN cadence_import ci ON ci.article_id = a.id
        LEFT JOIN cadences c ON c.article_id = a.id
        LEFT JOIN machines m_cad ON m_cad.machine_type_id = c.machine_type_id AND m_cad.active = 1
        WHERE po.id = ?
        GROUP BY po.id, po.order_ref, po.target_quantity, po.status, a.id, a.article_ref, a.description, a.raw_weight_g, a.piece_length_mm, a.raw_material_ref, ci.machine_id, m_cad.id
        LIMIT 1
    ");
    $stmt->execute([$order_id]);
    $orderData = $stmt->fetch();

    $cadence = 0;
    if ($orderData && !empty($orderData['machine_id'])) {
        $stmtCad = $pdo->prepare("
            SELECT COALESCE(
                (SELECT ci2.cadence_value FROM cadence_import ci2 WHERE ci2.article_id = ? AND ci2.machine_id = ? LIMIT 1),
                (SELECT c2.cadence_value FROM cadences c2 JOIN machines m2 ON m2.machine_type_id = c2.machine_type_id WHERE c2.article_id = ? AND m2.id = ? LIMIT 1),
                (SELECT c3.cadence_value FROM cadences c3 WHERE c3.article_id = ? LIMIT 1),
                0
            ) AS cadence_value
        ");
        $stmtCad->execute([
            $orderData['article_id'], $orderData['machine_id'],
            $orderData['article_id'], $orderData['machine_id'],
            $orderData['article_id']
        ]);
        $cadence = (float)$stmtCad->fetchColumn();
    }

    if ($orderData) {
        $orderData['cadence_value'] = $cadence;
        $orderData['is_completed_qty'] = ((int)$orderData['good_so_far'] >= (int)$orderData['target_quantity'] && (int)$orderData['target_quantity'] > 0);
    }

    echo json_encode([
        'status' => $orderData ? 'success' : 'error',
        'order' => $orderData ?: null
    ]);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Invalid request']);
