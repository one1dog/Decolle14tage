<?php
// export.php
require_once 'db.php';

$type = $_GET['type'] ?? 'daily';

if ($type === 'monthly') {
    $month = $_GET['month'] ?? date('Y-m');
    $filename = "rapport_mensuel_{$month}.csv";

    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"{$filename}\"");

    $out = fopen('php://output', 'w');
    // إضافة UTF-8 BOM لفتح الملف بشكل صحيح في Excel
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));

    fputcsv($out, [
        'Ref Article', 'الوصف', 'أمر التصنيع (OF)', 'الآلة',
        'الكمية المستهدفة', 'القطع السليمة', 'إجمالي القطع المنتجة',
        'مرجع المادة الخام', 'المادة المستهلكة (كغ)', 'الطول المستهلك (م)', 'TRS (%)'
    ], ';');

    $sql = "
        SELECT 
            a.article_ref, a.description, po.order_ref, m.machine_ref,
            po.target_quantity,
            SUM(COALESCE(pr.good_quantity, 0)) AS total_good,
            SUM(COALESCE(pr.produced_quantity, 0)) AS total_produced,
            a.raw_material_ref,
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
    $stmt->execute(['month' => $month]);

    while ($row = $stmt->fetch()) {
        $trs = ($row['total_theoretical_qty'] > 0) ? ($row['total_good'] / $row['total_theoretical_qty']) * 100 : 0;
        fputcsv($out, [
            $row['article_ref'],
            $row['description'],
            $row['order_ref'],
            $row['machine_ref'],
            $row['target_quantity'],
            $row['total_good'],
            $row['total_produced'],
            $row['raw_material_ref'],
            number_format($row['total_weight_g'] / 1000, 3, '.', ''),
            number_format($row['total_length_mm'] / 1000, 2, '.', ''),
            number_format($trs, 2, '.', '')
        ], ';');
    }
    fclose($out);
    exit;
}

// التصدير اليومي (الافتراضي)
$date = $_GET['date'] ?? date('Y-m-d');
$filename = "journalier_{$date}.csv";

header('Content-Type: text/csv; charset=utf-8');
header("Content-Disposition: attachment; filename=\"{$filename}\"");

$out = fopen('php://output', 'w');
fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));

fputcsv($out, [
    'التاريخ', 'الفريق', 'رقم المشغل', 'الآلة', 'Ref Article', 'OF',
    'القطع السليمة', 'المرفوضة', 'التوقفات غير المبرمجة (د)',
    'المادة الخام (كغ)', 'الطول (م)', 'TRS (%)'
], ';');

$sql = "
    SELECT 
        DATE(ws.started_at) AS work_date, t.team_name, ws.operator_id,
        m.machine_ref, a.article_ref, po.order_ref,
        COALESCE(pr.good_quantity, 0) AS good_qty,
        COALESCE(pr.rejected_quantity, 0) AS rejected_qty,
        COALESCE(mc.actual_weight_g, 0) AS weight_g,
        COALESCE(mc.actual_length_mm, 0) AS length_mm,
        COALESCE(ci.cadence_value, c.cadence_value, 0) AS cadence,
        TIMESTAMPDIFF(MINUTE, ws.started_at, ws.ended_at) AS total_shift_min,
        COALESCE((
            SELECT SUM(ms.duration_minutes) FROM machine_stops ms 
            JOIN stop_types st ON ms.stop_type_id = st.id 
            WHERE ms.session_id = ws.id AND st.excluded_from_planned_time = 1
        ), 0) AS excluded_min,
        COALESCE((
            SELECT SUM(ms.duration_minutes) FROM machine_stops ms 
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
    ORDER BY t.id ASC, ws.id DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute(['work_date' => $date]);

while ($r = $stmt->fetch()) {
    $planned_hours = max(1, $r['total_shift_min'] - $r['excluded_min']) / 60;
    $theo_qty = $r['cadence'] * $planned_hours;
    $trs = ($theo_qty > 0) ? ($r['good_qty'] / $theo_qty) * 100 : 0;

    fputcsv($out, [
        $r['work_date'],
        $r['team_name'],
        $r['operator_id'],
        $r['machine_ref'],
        $r['article_ref'],
        $r['order_ref'],
        $r['good_qty'],
        $r['rejected_qty'],
        $r['unplanned_stop_min'],
        number_format($r['weight_g'] / 1000, 3, '.', ''),
        number_format($r['length_mm'] / 1000, 2, '.', ''),
        number_format($trs, 2, '.', '')
    ], ';');
}
fclose($out);
exit;
