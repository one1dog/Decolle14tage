<?php
// monthly_report.php
require_once 'db.php';

$selected_month = $_GET['month'] ?? date('Y-m');

$sql = "
    SELECT 
        a.article_ref,
        a.description AS article_desc,
        a.raw_material_ref,
        po.order_ref,
        po.target_quantity,
        m.machine_ref,
        SUM(COALESCE(pr.produced_quantity, 0)) AS total_produced,
        SUM(COALESCE(pr.good_quantity, 0)) AS total_good,
        SUM(COALESCE(pr.rejected_quantity, 0)) AS total_rejected,
        SUM(COALESCE(mc.actual_weight_g, 0)) AS total_weight_g,
        SUM(COALESCE(mc.actual_length_mm, 0)) AS total_length_mm,
        SUM(
            (GREATEST(1, TIMESTAMPDIFF(MINUTE, ws.started_at, ws.ended_at) - COALESCE((
                SELECT SUM(ms.duration_minutes) 
                FROM machine_stops ms 
                JOIN stop_types st ON ms.stop_type_id = st.id 
                WHERE ms.session_id = ws.id AND st.excluded_from_planned_time = 1
            ), 0)) / 60.0) * COALESCE(ci.cadence_value, c.cadence_value, 0)
        ) AS total_theoretical_qty
    FROM work_sessions ws
    JOIN production_orders po ON ws.order_id = po.id
    JOIN articles a ON po.article_id = a.id
    JOIN machines m ON ws.machine_id = m.id
    LEFT JOIN production_records pr ON pr.session_id = ws.id
    LEFT JOIN material_consumption mc ON mc.session_id = ws.id
    LEFT JOIN cadence_import ci ON ci.article_id = a.id AND ci.machine_id = m.id
    LEFT JOIN cadences c ON c.article_id = a.id AND c.machine_type_id = m.machine_type_id
    WHERE DATE_FORMAT(ws.started_at, '%Y-%m') = :month
    GROUP BY a.id, po.id, m.id
    ORDER BY a.article_ref ASC, m.machine_ref ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute(['month' => $selected_month]);
$report_rows = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>السجل الشهري - Ref Article و OF</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
</head>
<body class="bg-light">

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4">
    <div class="container">
        <a class="navbar-brand" href="index.php">نظام تتبع الإنتاج (Deco14)</a>
        <div class="navbar-nav">
            <a class="nav-link" href="index.php">إدخال وردية</a>
            <a class="nav-link" href="daily_log.php">السجل اليومي (الفرق والمشغلين)</a>
            <a class="nav-link active" href="monthly_report.php">السجل الشهري (Ref Article & OF)</a>
        </div>
    </div>
</nav>

<div class="container-fluid px-4">
    <div class="card p-3 mb-4 shadow-sm">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label">اختر الشهر</label>
                <input type="month" name="month" class="form-control" value="<?= htmlspecialchars($selected_month) ?>">
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">تحديث التقرير</button>           
    <a href="export.php?type=monthly&month=<?= urlencode($selected_month) ?>" class="btn btn-success w-100">تصدير Excel</a>    
            </div>
        </form>
    </div>

    <div class="card shadow-sm">
        <div class="card-header bg-white fw-bold">الملخص الشهري للإنتاج والمادة الخام و TRS لشهر <?= htmlspecialchars($selected_month) ?></div>
        <div class="table-responsive">
            <table class="table table-bordered table-striped align-middle mb-0 text-center">
                <thead class="table-dark">
                    <tr>
                        <th>Ref Article</th>
                        <th>الوصف</th>
                        <th>أمر التصنيع (OF)</th>
                        <th>الآلة</th>
                        <th>الكمية المستهدفة (OF)</th>
                        <th>القطع المنتجة (السليمة)</th>
                        <th>مرجع المادة الخام</th>
                        <th>المادة المستهلكة (كغ)</th>
                        <th>الطول المستهلك (م)</th>
                        <th>TRS الآلة %</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($report_rows)): ?>
                        <tr><td colspan="10" class="text-muted py-4">لا توجد بيانات إنتاج مسجلة في هذا الشهر.</td></tr>
                    <?php else: ?>
                        <?php foreach ($report_rows as $row): 
                            $trs = ($row['total_theoretical_qty'] > 0) 
                                ? ($row['total_good'] / $row['total_theoretical_qty']) * 100 
                                : 0;
                            $badge = $trs >= 85 ? 'bg-success' : ($trs >= 65 ? 'bg-warning text-dark' : 'bg-danger');
                        ?>
                        <tr>
                            <td class="fw-bold"><?= htmlspecialchars($row['article_ref']) ?></td>
                            <td><?= htmlspecialchars($row['article_desc']) ?></td>
                            <td><span class="badge bg-secondary"><?= htmlspecialchars($row['order_ref']) ?></span></td>
                            <td class="fw-bold text-primary">آلة <?= htmlspecialchars($row['machine_ref']) ?></td>
                            <td><?= number_format($row['target_quantity']) ?></td>
                            <td class="text-success fw-bold"><?= number_format($row['total_good']) ?> <small class="text-muted">(من <?= number_format($row['total_produced']) ?>)</small></td>
                            <td><?= htmlspecialchars($row['raw_material_ref']) ?></td>
                            <td class="fw-bold"><?= number_format($row['total_weight_g'] / 1000, 3) ?> كغ</td>
                            <td><?= number_format($row['total_length_mm'] / 1000, 2) ?> م</td>
                            <td><span class="badge <?= $badge ?> fs-6"><?= number_format($trs, 2) ?>%</span></td>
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
