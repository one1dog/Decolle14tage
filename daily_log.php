<?php
// daily_log.php
require_once 'db.php';
require_once 'lang.php';

$delete_msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_session_id'])) {
    $del_session_id = (int)$_POST['delete_session_id'];
    if ($del_session_id > 0) {
        try {
            $pdo->beginTransaction();

            $stmtInfo = $pdo->prepare("SELECT order_id FROM work_sessions WHERE id = ?");
            $stmtInfo->execute([$del_session_id]);
            $orderId = $stmtInfo->fetchColumn();

            $pdo->prepare("DELETE FROM machine_stops WHERE session_id = ?")->execute([$del_session_id]);
            $pdo->prepare("DELETE FROM material_consumption WHERE session_id = ?")->execute([$del_session_id]);
            $pdo->prepare("DELETE FROM production_records WHERE session_id = ?")->execute([$del_session_id]);
            $pdo->prepare("DELETE FROM work_sessions WHERE id = ?")->execute([$del_session_id]);

            if ($orderId) {
                $stmtOf = $pdo->prepare("
                    SELECT po.target_quantity, COALESCE(SUM(pr.good_quantity), 0) AS good_now
                    FROM production_orders po
                    LEFT JOIN work_sessions ws ON ws.order_id = po.id
                    LEFT JOIN production_records pr ON pr.session_id = ws.id
                    WHERE po.id = ?
                    GROUP BY po.id, po.target_quantity
                ");
                $stmtOf->execute([$orderId]);
                $ofRow = $stmtOf->fetch();
                if ($ofRow && (int)$ofRow['good_now'] < (int)$ofRow['target_quantity']) {
                    $pdo->prepare("UPDATE production_orders SET status = 'open', ended_at = NULL WHERE id = ?")->execute([$orderId]);
                }
            }

            $pdo->commit();
            $delete_msg = '<div class="alert alert-success fw-bold">#' . $del_session_id . '</div>';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $delete_msg = '<div class="alert alert-danger fw-bold">' . htmlspecialchars($e->getMessage()) . '</div>';
        }
    }
}

$filter_date = $_GET['date'] ?? date('Y-m-d');
$filter_team = $_GET['team_id'] ?? '';

$sql = "
    SELECT 
        ws.id AS session_id,
        DATE(ws.started_at) AS work_date,
        ws.notes AS session_notes,
        t.team_name,
        ws.operator_id,
        m.machine_ref,
        a.article_ref,
        a.description AS article_desc,
        a.raw_material_ref,
        po.order_ref,
        COALESCE(pr.produced_quantity, 0) AS produced_qty,
        COALESCE(pr.good_quantity, 0) AS good_qty,
        COALESCE(pr.rejected_quantity, 0) AS rejected_qty,
        COALESCE(mc.actual_weight_g, 0) AS weight_g,
        COALESCE(mc.actual_length_mm, 0) AS length_mm,
        COALESCE(ci.cadence_value, c.cadence_value, 0) AS cadence,
        TIMESTAMPDIFF(MINUTE, ws.started_at, ws.ended_at) AS total_shift_min,
        COALESCE((
            SELECT SUM(ms.duration_minutes) 
            FROM machine_stops ms 
            JOIN stop_types st ON ms.stop_type_id = st.id 
            WHERE ms.session_id = ws.id AND st.excluded_from_planned_time = 1
        ), 0) AS excluded_min,
        COALESCE((
            SELECT SUM(ms.duration_minutes) 
            FROM machine_stops ms 
            JOIN stop_types st ON ms.stop_type_id = st.id 
            WHERE ms.session_id = ws.id AND st.excluded_from_planned_time = 0
        ), 0) AS unplanned_stop_min
    FROM work_sessions ws
    LEFT JOIN teams t ON ws.team_id = t.id
    LEFT JOIN machines m ON ws.machine_id = m.id
    LEFT JOIN production_orders po ON ws.order_id = po.id
    LEFT JOIN articles a ON po.article_id = a.id
    LEFT JOIN production_records pr ON pr.session_id = ws.id
    LEFT JOIN material_consumption mc ON mc.session_id = ws.id
    LEFT JOIN cadence_import ci ON ci.article_id = a.id AND ci.machine_id = m.id
    LEFT JOIN cadences c ON c.article_id = a.id AND c.machine_type_id = m.machine_type_id
    WHERE DATE(ws.started_at) = :work_date
";

$params = ['work_date' => $filter_date];
if (!empty($filter_team)) {
    $sql .= " AND ws.team_id = :team_id";
    $params['team_id'] = $filter_team;
}
$sql .= " ORDER BY t.id ASC, ws.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();
$teams = $pdo->query("SELECT * FROM teams ORDER BY id")->fetchAll();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($lang) ?>" dir="<?= htmlspecialchars($html_dir) ?>">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($t['nav_daily']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap<?= $is_rtl ? '.rtl' : '' ?>.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<?php renderNavBar('daily_log.php', $t, $lang); ?>

<div class="container-fluid px-4 mb-5">
    <?= $delete_msg ?>

    <div class="card p-3 mb-4 shadow-sm">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['date']) ?></label>
                <input type="date" name="date" class="form-control" value="<?= htmlspecialchars($filter_date) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['shift']) ?></label>
                <select name="team_id" class="form-select">
                    <option value="">--</option>
                    <?php foreach ($teams as $tm): ?>
                        <option value="<?= $tm['id'] ?>" <?= $filter_team == $tm['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($tm['team_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100"><?= htmlspecialchars($t['nav_daily']) ?></button>
            </div>
        </form>
    </div>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-bordered table-hover align-middle mb-0 text-center">
                <thead class="table-dark">
                    <tr>
                        <th><?= htmlspecialchars($t['shift']) ?></th>
                        <th><?= htmlspecialchars($t['operator']) ?></th>
                        <th><?= htmlspecialchars($t['machine']) ?></th>
                        <th><?= htmlspecialchars($t['article']) ?></th>
                        <th>OF</th>
                        <th><?= htmlspecialchars($t['good_qty']) ?></th>
                        <th><?= htmlspecialchars($t['rej_qty']) ?></th>
                        <th><?= htmlspecialchars($t['stops_title']) ?></th>
                        <th><?= htmlspecialchars($t['weight_g']) ?></th>
                        <th><?= htmlspecialchars($t['length_mm']) ?></th>
                        <th>TRS %</th>
                        <th><?= htmlspecialchars($t['notes']) ?></th>
                        <th><?= htmlspecialchars($t['delete']) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                        <tr><td colspan="13" class="text-muted py-4">-</td></tr>
                    <?php else: ?>
                        <?php foreach ($rows as $r): 
                            $planned_min = max(1, $r['total_shift_min'] - $r['excluded_min']);
                            $planned_hours = $planned_min / 60;
                            $theo_qty = $r['cadence'] * $planned_hours;
                            $trs = ($theo_qty > 0) ? ($r['good_qty'] / $theo_qty) * 100 : 0;
                            $badge = $trs >= 85 ? 'bg-success' : ($trs >= 65 ? 'bg-warning text-dark' : 'bg-danger');
                        ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($r['team_name']) ?></strong></td>
                            <td>#<?= htmlspecialchars($r['operator_id'] ?? '-') ?></td>
                            <td><?= htmlspecialchars($r['machine_ref']) ?></td>
                            <td><?= htmlspecialchars($r['article_ref']) ?></td>
                            <td><?= htmlspecialchars($r['order_ref']) ?></td>
                            <td class="text-success fw-bold"><?= number_format($r['good_qty']) ?></td>
                            <td class="text-danger"><?= number_format($r['rejected_qty']) ?></td>
                            <td><?= number_format($r['unplanned_stop_min'], 0) ?> min</td>
                            <td><?= number_format($r['weight_g'] / 1000, 3) ?> kg</td>
                            <td><?= number_format($r['length_mm'] / 1000, 2) ?> m</td>
                            <td><span class="badge <?= $badge ?> fs-6"><?= number_format($trs, 2) ?>%</span></td>
                            <td><small><?= htmlspecialchars($r['session_notes'] ?: '-') ?></small></td>
                            <td>
                                <form method="POST" onsubmit="return confirm('<?= htmlspecialchars($t['confirm_delete'], ENT_QUOTES) ?>');">
                                    <input type="hidden" name="delete_session_id" value="<?= (int)$r['session_id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger"><?= htmlspecialchars($t['delete']) ?></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
