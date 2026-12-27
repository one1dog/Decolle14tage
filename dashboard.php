<?php
// dashboard.php
require_once 'db.php';

$selected_date = $_GET['date'] ?? date('Y-m-d');
// الحد الأقصى المسموح للتوقفات غير المبرمجة لكل آلة في اليوم (بالدقائق) - قابل للتعديل
$stop_alert_threshold_min = isset($_GET['threshold']) ? max(1, (int)$_GET['threshold']) : 60;

// جلب ملخص الأداء لكل آلة في التاريخ المحدد
$sql = "
    SELECT 
        m.id AS machine_id,
        m.machine_ref,
        mt.type_name AS machine_type,
        COUNT(DISTINCT ws.id) AS sessions_count,
        COALESCE(SUM(pr.produced_quantity), 0) AS total_produced,
        COALESCE(SUM(pr.good_quantity), 0) AS total_good,
        COALESCE(SUM(pr.rejected_quantity), 0) AS total_rejected,
        COALESCE(SUM(mc.actual_weight_g), 0) AS total_weight_g,
        COALESCE((
            SELECT SUM(ms.duration_minutes)
            FROM machine_stops ms
            JOIN work_sessions ws2 ON ms.session_id = ws2.id
            JOIN stop_types st ON ms.stop_type_id = st.id
            WHERE ws2.machine_id = m.id
              AND DATE(ws2.started_at) = :work_date
              AND st.excluded_from_planned_time = 0
        ), 0) AS unplanned_stops_min,
        COALESCE((
            SELECT GROUP_CONCAT(DISTINCT st.stop_name SEPARATOR '، ')
            FROM machine_stops ms
            JOIN work_sessions ws3 ON ms.session_id = ws3.id
            JOIN stop_types st ON ms.stop_type_id = st.id
            WHERE ws3.machine_id = m.id
              AND DATE(ws3.started_at) = :work_date
              AND st.excluded_from_planned_time = 0
              AND ms.duration_minutes > 0
        ), '') AS stop_reasons,
        COALESCE(SUM(
            (GREATEST(1, TIMESTAMPDIFF(MINUTE, ws.started_at, ws.ended_at) - COALESCE((
                SELECT SUM(ms2.duration_minutes)
                FROM machine_stops ms2
                JOIN stop_types st2 ON ms2.stop_type_id = st2.id
                WHERE ms2.session_id = ws.id AND st2.excluded_from_planned_time = 1
            ), 0)) / 60.0) * COALESCE(ci.cadence_value, c.cadence_value, 0)
        ), 0) AS theoretical_qty
    FROM machines m
    LEFT JOIN machine_types mt ON m.machine_type_id = mt.id
    LEFT JOIN work_sessions ws ON ws.machine_id = m.id AND DATE(ws.started_at) = :work_date
    LEFT JOIN production_orders po ON ws.order_id = po.id
    LEFT JOIN articles a ON po.article_id = a.id
    LEFT JOIN production_records pr ON pr.session_id = ws.id
    LEFT JOIN material_consumption mc ON mc.session_id = ws.id
    LEFT JOIN cadence_import ci ON ci.article_id = a.id AND ci.machine_id = m.id
    LEFT JOIN cadences c ON c.article_id = a.id AND c.machine_type_id = m.machine_type_id
    WHERE m.active = 1
    GROUP BY m.id, m.machine_ref, mt.type_name
    ORDER BY m.machine_ref ASC
";

$stmt = $pdo->prepare($sql);
$stmt->execute(['work_date' => $selected_date]);
$machines_data = $stmt->fetchAll();

// تجهيز الإجماليات والتنبيهات والرسم البياني
$total_good_all = 0;
$total_weight_kg_all = 0;
$total_stops_min_all = 0;
$alerts = [];
$chart_labels = [];
$chart_trs = [];
$trs_sum = 0;
$active_machines_trs_count = 0;

foreach ($machines_data as &$row) {
    $trs = ($row['theoretical_qty'] > 0)
        ? ($row['total_good'] / $row['theoretical_qty']) * 100
        : 0;
    $row['trs'] = $trs;

    $total_good_all += (int)$row['total_good'];
    $total_weight_kg_all += ((float)$row['total_weight_g']) / 1000.0;
    $total_stops_min_all += (float)$row['unplanned_stops_min'];

    if ((float)$row['theoretical_qty'] > 0 || (int)$row['sessions_count'] > 0) {
        $trs_sum += $trs;
        $active_machines_trs_count++;
    }

    if ((float)$row['unplanned_stops_min'] > $stop_alert_threshold_min) {
        $alerts[] = [
            'machine_ref' => $row['machine_ref'],
            'stops_min' => (float)$row['unplanned_stops_min'],
            'reasons' => $row['stop_reasons'] ?: 'توقفات متنوعة'
        ];
    }

    $chart_labels[] = 'آلة ' . $row['machine_ref'];
    $chart_trs[] = round($trs, 2);
}
unset($row);

$avg_trs = $active_machines_trs_count > 0 ? ($trs_sum / $active_machines_trs_count) : 0;
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>لوحة المؤشرات العامة - أداء الآلات</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        body { background-color: #f4f6f9; font-family: 'Segoe UI', Tahoma, sans-serif; }
        .summary-card { background: #fff; border-radius: 12px; padding: 18px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); }
        .summary-val { font-size: 1.7rem; font-weight: 700; }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4">
    <div class="container">
        <a class="navbar-brand" href="dashboard.php">نظام تتبع الإنتاج (Deco14)</a>
        <div class="navbar-nav">
            <a class="nav-link active" href="dashboard.php">لوحة المؤشرات</a>
            <a class="nav-link" href="index.php">إدخال وردية</a>
            <a class="nav-link" href="orders.php">أوامر التصنيع (OF)</a>
            <a class="nav-link" href="daily_log.php">السجل اليومي</a>
            <a class="nav-link" href="monthly_report.php">السجل الشهري</a>
        </div>
    </div>
</nav>

<div class="container-fluid px-4 mb-5">

    <!-- شريط الفلاتر وتحديد حد تنبيه التوقفات -->
    <div class="card p-3 mb-4 shadow-sm">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-3">
                <label class="form-label">تاريخ التقرير</label>
                <input type="date" name="date" class="form-control" value="<?= htmlspecialchars($selected_date) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">حد تنبيه التوقفات غير المبرمجة (دقيقة)</label>
                <input type="number" name="threshold" class="form-control" min="1" value="<?= (int)$stop_alert_threshold_min ?>">
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary w-100">تحديث اللوحة</button>
            </div>
        </form>
    </div>

    <!-- تنبيهات تجاوز التوقفات -->
    <?php if (!empty($alerts)): ?>
        <div class="alert alert-danger shadow-sm mb-4">
            <h6 class="alert-heading fw-bold mb-2">⚠️ تنبيه: تجاوز حد التوقفات المسموح (أكثر من <?= (int)$stop_alert_threshold_min ?> دقيقة)</h6>
            <ul class="mb-0">
                <?php foreach ($alerts as $al): ?>
                    <li>
                        <strong>آلة <?= htmlspecialchars($al['machine_ref']) ?></strong>: 
                        إجمالي التوقفات غير المبرمجة <strong><?= number_format($al['stops_min'], 0) ?> دقيقة</strong>
                        (الأسباب: <?= htmlspecialchars($al['reasons']) ?>)
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php else: ?>
        <div class="alert alert-success shadow-sm mb-4">
            ✅ جميع الآلات ضمن الحد المسموح للتوقفات غير المبرمجة (≤ <?= (int)$stop_alert_threshold_min ?> دقيقة) ليوم <?= htmlspecialchars($selected_date) ?>.
        </div>
    <?php endif; ?>

    <!-- بطاقات الملخص اليومي -->
    <div class="row g-3 mb-4 text-center">
        <div class="col-md-3">
            <div class="summary-card">
                <div class="text-muted small">متوسط TRS اليومي</div>
                <div class="summary-val text-primary"><?= number_format($avg_trs, 2) ?>%</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="summary-card">
                <div class="text-muted small">إجمالي القطع السليمة</div>
                <div class="summary-val text-success"><?= number_format($total_good_all) ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="summary-card">
                <div class="text-muted small">إجمالي المادة الخام المستهلكة</div>
                <div class="summary-val text-warning"><?= number_format($total_weight_kg_all, 3) ?> كغ</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="summary-card">
                <div class="text-muted small">إجمالي التوقفات غير المبرمجة</div>
                <div class="summary-val text-danger"><?= number_format($total_stops_min_all, 0) ?> د</div>
            </div>
        </div>
    </div>

    <!-- الرسم البياني وجدول أداء الآلات -->
    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card shadow-sm p-3 h-100">
                <h6 class="fw-bold mb-3">مقارنة TRS حسب الآلة (%)</h6>
                <canvas id="trsChart" height="240"></canvas>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-white fw-bold">ملخص أداء الآلات ليوم <?= htmlspecialchars($selected_date) ?></div>
                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle mb-0 text-center">
                        <thead class="table-dark">
                            <tr>
                                <th>الآلة</th>
                                <th>نوع الآلة</th>
                                <th>الورديات</th>
                                <th>القطع السليمة</th>
                                <th>المادة (كغ)</th>
                                <th>التوقفات (د)</th>
                                <th>TRS %</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($machines_data as $m): 
                                $is_over = (float)$m['unplanned_stops_min'] > $stop_alert_threshold_min;
                                $badge = $m['trs'] >= 85 ? 'bg-success' : ($m['trs'] >= 65 ? 'bg-warning text-dark' : 'bg-danger');
                            ?>
                            <tr class="<?= $is_over ? 'table-danger' : '' ?>">
                                <td class="fw-bold">آلة <?= htmlspecialchars($m['machine_ref']) ?></td>
                                <td><small><?= htmlspecialchars($m['machine_type'] ?? '-') ?></small></td>
                                <td><?= (int)$m['sessions_count'] ?></td>
                                <td class="text-success fw-bold"><?= number_format($m['total_good']) ?></td>
                                <td><?= number_format($m['total_weight_g'] / 1000, 3) ?></td>
                                <td class="<?= $is_over ? 'text-danger fw-bold' : '' ?>">
                                    <?= number_format($m['unplanned_stops_min'], 0) ?> د
                                    <?= $is_over ? '⚠️' : '' ?>
                                </td>
                                <td><span class="badge <?= $badge ?>"><?= number_format($m['trs'], 2) ?>%</span></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>

<script>
const ctx = document.getElementById('trsChart').getContext('2d');
new Chart(ctx, {
    type: 'bar',
    data: {
        labels: <?= json_encode($chart_labels, JSON_UNESCAPED_UNICODE) ?>,
        datasets: [{
            label: 'TRS (%)',
            data: <?= json_encode($chart_trs) ?>,
            backgroundColor: 'rgba(13, 110, 253, 0.75)',
            borderColor: 'rgba(13, 110, 253, 1)',
            borderWidth: 1,
            borderRadius: 6
        }]
    },
    options: {
        responsive: true,
        scales: {
            y: {
                beginAtZero: true,
                max: 120,
                ticks: { callback: val => val + '%' }
            }
        }
    }
});
</script>
</body>
</html>
