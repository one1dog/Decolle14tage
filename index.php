<?php
// index.php
require_once 'db.php';
require_once 'lang.php';

// التأكد من وجود التوقيت العادي N في جدول teams
$stmtCheckN = $pdo->query("SELECT id FROM teams WHERE team_name LIKE 'N%' LIMIT 1");
if (!$stmtCheckN->fetch()) {
    $pdo->exec("INSERT INTO teams (team_name, start_time, end_time) VALUES ('N (08:00 - 17:25)', '08:00:00', '17:25:00')");
}

$message = '';

function getShiftMinutes($startTime, $endTime) {
    $start = strtotime('2000-01-01 ' . $startTime);
    $end = strtotime('2000-01-01 ' . $endTime);
    if ($end <= $start) {
        $end = strtotime('2000-01-02 ' . $endTime);
    }
    return (int)round(($end - $start) / 60);
}

function getShiftTimestamps($workDate, $startTime, $endTime) {
    $startTs = strtotime($workDate . ' ' . $startTime);
    $endDate = ($endTime <= $startTime)
        ? date('Y-m-d', strtotime($workDate . ' +1 day'))
        : $workDate;
    $endTs = strtotime($endDate . ' ' . $endTime);
    return [$startTs, $endTs];
}

function isDirectlyConsecutiveShift($prevStart, $prevEnd, $newStart, $newEnd) {
    $overlaps = ($newStart < $prevEnd && $newEnd > $prevStart);
    $gapAfter = abs($newStart - $prevEnd);
    $gapBefore = abs($prevStart - $newEnd);
    return $overlaps || ($gapAfter <= 1200) || ($gapBefore <= 1200);
}

function computeNonOverlappingMinutesOnMachine($pdo, $machineId, $workDate, $newStartTs, $newEndTs) {
    $stmt = $pdo->prepare("
        SELECT started_at, ended_at
        FROM work_sessions
        WHERE machine_id = ?
          AND DATE(started_at) = ?
    ");
    $stmt->execute([$machineId, $workDate]);
    $existing = $stmt->fetchAll();

    $intervals = [];
    foreach ($existing as $row) {
        $s = strtotime($row['started_at']);
        $e = strtotime($row['ended_at']);
        if ($e > $s) {
            $intervals[] = [$s, $e];
        }
    }

    $remainingSegments = [[$newStartTs, $newEndTs]];
    foreach ($intervals as [$exS, $exE]) {
        $nextSegments = [];
        foreach ($remainingSegments as [$segS, $segE]) {
            if ($exE <= $segS || $exS >= $segE) {
                $nextSegments[] = [$segS, $segE];
            } else {
                if ($exS > $segS) {
                    $nextSegments[] = [$segS, min($segE, $exS)];
                }
                if ($exE < $segE) {
                    $nextSegments[] = [max($segS, $exE), $segE];
                }
            }
        }
        $remainingSegments = $nextSegments;
    }

    $netSeconds = 0;
    foreach ($remainingSegments as [$segS, $segE]) {
        if ($segE > $segS) {
            $netSeconds += ($segE - $segS);
        }
    }
    return (int)round($netSeconds / 60);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo->beginTransaction();

        $operator_num = (int)($_POST['operator_num'] ?? 0);
        $team_id = (int)($_POST['team_id'] ?? 0);
        $article_id = (int)($_POST['article_id'] ?? 0);
        $machine_id = (int)($_POST['machine_id'] ?? 0);
        $order_id = !empty($_POST['order_id']) ? (int)$_POST['order_id'] : null;
        $work_date = $_POST['work_date'] ?? date('Y-m-d');

        $authorization_reason = trim($_POST['authorization_reason'] ?? '');
        $authorization_ref = trim($_POST['authorization_ref'] ?? '');

        $break_minutes = max(0, (float)($_POST['break_minutes'] ?? 0));
        $good_qty = (int)($_POST['good_quantity'] ?? 0);
        $rejected_qty = (int)($_POST['rejected_quantity'] ?? 0);
        $produced_qty = $good_qty + $rejected_qty;

        $actual_weight_g = (float)($_POST['actual_weight_g'] ?? 0);
        $actual_length_mm = (float)($_POST['actual_length_mm'] ?? 0);

        if ($operator_num <= 0 || $team_id <= 0 || $article_id <= 0 || $machine_id <= 0) {
            throw new Exception("يرجى التأكد من اختيار المشغل والفريق والقطعة والآلة.");
        }

        if ($produced_qty <= 0) {
            throw new Exception("يرجى إدخال عدد قطع منتجة أكبر من 0.");
        }

        if (!$order_id) {
            throw new Exception("لا يوجد أمر تصنيع (OF) مفتوح لهذه القطعة؛ يرجى إنشاء أمر تصنيع جديد أولاً.");
        }

        $stmtTeam = $pdo->prepare("SELECT * FROM teams WHERE id = ?");
        $stmtTeam->execute([$team_id]);
        $team = $stmtTeam->fetch();
        if (!$team) {
            throw new Exception("الفريق المحدد غير موجود.");
        }

        [$newStartTs, $newEndTs] = getShiftTimestamps($work_date, $team['start_time'], $team['end_time']);
        $started_at = date('Y-m-d H:i:s', $newStartTs);
        $ended_at = date('Y-m-d H:i:s', $newEndTs);

        // 1. فحص الآلة في نفس اليوم (منع تكرار نفس الآلة في نفس الفريق، وحساب التكملة ضمن منطق 24 ساعة)
        $stmtMachineDay = $pdo->prepare("
            SELECT ws.id, ws.operator_id, ws.team_id, ws.started_at, ws.ended_at, m.machine_ref, t.team_name
            FROM work_sessions ws
            JOIN machines m ON m.id = ws.machine_id
            JOIN teams t ON t.id = ws.team_id
            WHERE ws.machine_id = ?
              AND DATE(ws.started_at) = ?
        ");
        $stmtMachineDay->execute([$machine_id, $work_date]);
        $machineDayRows = $stmtMachineDay->fetchAll();

        foreach ($machineDayRows as $mRow) {
            if ((int)$mRow['team_id'] === $team_id) {
                throw new Exception("ممنوع التكرار: الآلة (" . $mRow['machine_ref'] . ") مسجلة مسبقاً في (" . $mRow['team_name'] . ") بتاريخ " . $work_date . "!");
            }
        }

        $nonOverlapMin = computeNonOverlappingMinutesOnMachine($pdo, $machine_id, $work_date, $newStartTs, $newEndTs);
        if ($nonOverlapMin <= 0) {
            throw new Exception("الوقت المحدد للآلة في هذا اليوم مغطى بالكامل بالفعل ضمن فترات مسجلة أخرى (منطق 24 ساعة).");
        }

        // 2. فحص المشغل: السماح بـ 3-4 آلات في نفس الفترة خلال الأسبوع، ومنع الفترتين المتتاليتين مباشرة (16 ساعة متواصلة)
        $weekStart = date('Y-m-d 00:00:00', strtotime($work_date . ' -7 days'));
        $weekEnd = date('Y-m-d 23:59:59', strtotime($work_date . ' +2 days'));

        $stmtOpWeek = $pdo->prepare("
            SELECT ws.id, ws.machine_id, ws.team_id, ws.started_at, ws.ended_at, t.team_name, m.machine_ref
            FROM work_sessions ws
            JOIN teams t ON t.id = ws.team_id
            JOIN machines m ON m.id = ws.machine_id
            WHERE ws.operator_id = ?
              AND ws.started_at >= ?
              AND ws.started_at <= ?
        ");
        $stmtOpWeek->execute([$operator_num, $weekStart, $weekEnd]);
        $opWeekRows = $stmtOpWeek->fetchAll();

        $machinesInSameTeamWeek = [];
        foreach ($opWeekRows as $prev) {
            $prevStart = strtotime($prev['started_at']);
            $prevEnd = strtotime($prev['ended_at']);

            if ((int)$prev['team_id'] === $team_id) {
                $machinesInSameTeamWeek[(int)$prev['machine_id']] = true;
            } else {
                if (isDirectlyConsecutiveShift($prevStart, $prevEnd, $newStartTs, $newEndTs)) {
                    throw new Exception("غير مسموح: لا يمكن للمشغل (#" . $operator_num . ") العمل في فترتين متتاليتين مباشرة (" . $prev['team_name'] . ")!");
                }
            }
        }

        $machinesInSameTeamWeek[$machine_id] = true;
        if (count($machinesInSameTeamWeek) > 4 && $authorization_reason === '') {
            throw new Exception("تجاوز المشغل (#" . $operator_num . ") الحد الأسبوعي (4 آلات في نفس الفترة)؛ يرجى اختيار سبب الترخيص الاستثنائي.");
        }

        // 3. حساب أوقات التشغيل الفعلية
        $allStopsMin = 0;
        if (!empty($_POST['stop_type_id']) && is_array($_POST['stop_type_id'])) {
            foreach ($_POST['stop_type_id'] as $idx => $st_id) {
                $dur = (float)($_POST['stop_duration'][$idx] ?? 0);
                if (!empty($st_id) && $dur > 0) {
                    $allStopsMin += $dur;
                }
            }
        }

        $actualRunMin = max(0, $nonOverlapMin - $break_minutes - $allStopsMin);
        $actualRunHours = $actualRunMin / 60.0;

        $stmtCad = $pdo->prepare("
            SELECT COALESCE(
                (SELECT ci.cadence_value FROM cadence_import ci WHERE ci.article_id = ? AND ci.machine_id = ? LIMIT 1),
                (SELECT c.cadence_value FROM cadences c JOIN machines m ON m.machine_type_id = c.machine_type_id WHERE c.article_id = ? AND m.id = ? LIMIT 1),
                (SELECT c2.cadence_value FROM cadences c2 WHERE c2.article_id = ? LIMIT 1),
                0
            ) AS cadence_value
        ");
        $stmtCad->execute([$article_id, $machine_id, $article_id, $machine_id, $article_id]);
        $cadenceVal = (float)$stmtCad->fetchColumn();

        if ($cadenceVal > 0) {
            $maxPossiblePieces = (int)floor($cadenceVal * $actualRunHours);
            if ($produced_qty > $maxPossiblePieces) {
                throw new Exception("خطأ: عدد القطع المدخل (" . number_format($produced_qty) . ") يتجاوز الحد الأقصى الممكن إنتاجه (" . number_format($maxPossiblePieces) . " قطعة) خلال الوقت المتاح (" . $actualRunMin . " دقيقة)!");
            }
        }

        // 4. التحقق من سقف أمر التصنيع OF (هامش +5% كحد أقصى)
        $stmtCheckOf = $pdo->prepare("
            SELECT 
                po.id,
                po.order_ref,
                po.target_quantity,
                po.status,
                COALESCE(SUM(pr.good_quantity), 0) AS good_so_far
            FROM production_orders po
            LEFT JOIN work_sessions ws ON ws.order_id = po.id
            LEFT JOIN production_records pr ON pr.session_id = ws.id
            WHERE po.id = ?
            GROUP BY po.id, po.order_ref, po.target_quantity, po.status
        ");
        $stmtCheckOf->execute([$order_id]);
        $ofInfo = $stmtCheckOf->fetch();
        if (!$ofInfo) {
            throw new Exception("أمر التصنيع المحدد غير موجود.");
        }

        $targetQty = (int)$ofInfo['target_quantity'];
        $maxAllowedOfQty = (int)floor($targetQty * 1.05);
        $goodSoFar = (int)$ofInfo['good_so_far'];

        if ($ofInfo['status'] === 'completed' || ($targetQty > 0 && $goodSoFar >= $maxAllowedOfQty)) {
            throw new Exception("أمر التصنيع (" . $ofInfo['order_ref'] . ") مكتمل بالفعل؛ يرجى إنشاء أو اختيار أمر تصنيع جديد.");
        }

        if ($targetQty > 0 && ($goodSoFar + $good_qty) > $maxAllowedOfQty) {
            $remainingAllowed = max(0, $maxAllowedOfQty - $goodSoFar);
            throw new Exception("تجاوزت الحد المسموح لأمر التصنيع (" . $ofInfo['order_ref'] . "). الحد الأقصى مع هامش 5% هو " . number_format($maxAllowedOfQty) . " قطعة (المتبقي: " . number_format($remainingAllowed) . " قطعة).");
        }

        $notesText = trim($_POST['notes'] ?? '');
        if ($authorization_reason !== '') {
            $authTag = "[" . $authorization_reason . ($authorization_ref !== '' ? " | " . $authorization_ref : "") . "]";
            $notesText = trim($authTag . ($notesText !== '' ? " - " . $notesText : ''));
        }

        $stmtSession = $pdo->prepare("
            INSERT INTO work_sessions (machine_id, order_id, team_id, operator_id, started_at, ended_at, status, notes)
            VALUES (?, ?, ?, ?, ?, ?, 'completed', ?)
        ");
        $stmtSession->execute([
            $machine_id,
            $order_id,
            $team_id,
            $operator_num,
            $started_at,
            $ended_at,
            $notesText
        ]);
        $session_id = $pdo->lastInsertId();

        $stmtProd = $pdo->prepare("
            INSERT INTO production_records (session_id, produced_quantity, good_quantity, rejected_quantity, recorded_at, notes)
            VALUES (?, ?, ?, ?, NOW(), ?)
        ");
        $stmtProd->execute([$session_id, $produced_qty, $good_qty, $rejected_qty, $notesText]);

        $stmtMat = $pdo->prepare("
            INSERT INTO material_consumption (session_id, actual_weight_g, actual_length_mm, recorded_at, notes)
            VALUES (?, ?, ?, NOW(), ?)
        ");
        $stmtMat->execute([$session_id, $actual_weight_g, $actual_length_mm, 'Calcul automatique/saisi']);

        $stmtStop = $pdo->prepare("
            INSERT INTO machine_stops (session_id, stop_type_id, started_at, ended_at, duration_minutes, notes)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        if ($break_minutes > 0) {
            $stmtPauseType = $pdo->query("SELECT id FROM stop_types WHERE excluded_from_planned_time = 1 OR stop_name LIKE '%Pause%' LIMIT 1");
            $pauseTypeId = (int)$stmtPauseType->fetchColumn();
            if ($pauseTypeId > 0) {
                $pauseEnd = date('Y-m-d H:i:s', strtotime($started_at . " +{$break_minutes} minutes"));
                $stmtStop->execute([$session_id, $pauseTypeId, $started_at, $pauseEnd, $break_minutes, 'Pause opérateur']);
            }
        }

        if (!empty($_POST['stop_type_id']) && is_array($_POST['stop_type_id'])) {
            foreach ($_POST['stop_type_id'] as $idx => $st_id) {
                $dur = (float)($_POST['stop_duration'][$idx] ?? 0);
                if (!empty($st_id) && $dur > 0) {
                    $stop_end = date('Y-m-d H:i:s', strtotime($started_at . " +{$dur} minutes"));
                    $stmtStop->execute([$session_id, (int)$st_id, $started_at, $stop_end, $dur, trim($_POST['stop_notes'][$idx] ?? '')]);
                }
            }
        }

        $newGoodTotal = $goodSoFar + $good_qty;
        if ($targetQty > 0 && $newGoodTotal >= $targetQty) {
            $pdo->prepare("UPDATE production_orders SET status = 'completed', ended_at = NOW() WHERE id = ?")->execute([$order_id]);
        }

        $pdo->commit();
        $message = '<div class="alert alert-success fw-bold">تم تسجيل بيانات الوردية بنجاح!</div>';
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = '<div class="alert alert-danger fw-bold">' . htmlspecialchars($e->getMessage()) . '</div>';
    }
}

$colsOp = $pdo->query("SHOW COLUMNS FROM operators")->fetchAll(PDO::FETCH_COLUMN);
$opNameCol = in_array('name', $colsOp, true) ? 'name' : (in_array('full_name', $colsOp, true) ? 'full_name' : null);
$opSelectSql = $opNameCol ? "id, {$opNameCol} AS op_name" : "id, CONCAT('Opérateur #', id) AS op_name";
$operators_list = $pdo->query("SELECT {$opSelectSql} FROM operators ORDER BY id ASC")->fetchAll();

$teams = $pdo->query("SELECT * FROM teams ORDER BY id")->fetchAll();
$articles = $pdo->query("SELECT * FROM articles WHERE active = 1 ORDER BY article_ref")->fetchAll();
$machines = $pdo->query("SELECT m.*, mt.type_name FROM machines m LEFT JOIN machine_types mt ON m.machine_type_id = mt.id WHERE m.active = 1 ORDER BY m.machine_ref")->fetchAll();
$stop_types = $pdo->query("SELECT * FROM stop_types WHERE active = 1 AND excluded_from_planned_time = 0 ORDER BY id")->fetchAll();
$cadence_import_rows = $pdo->query("SELECT article_id, machine_id, cadence_value FROM cadence_import")->fetchAll();
$cadences_rows = $pdo->query("SELECT article_id, machine_type_id, cadence_value FROM cadences")->fetchAll();

// إرسال أوقات الورديات كنصوص ثابتة (بدون UNIX_TIMESTAMP) لتفادي أي فرق توقيت بين السيرفر والمتصفح
$existing_sessions = $pdo->query("
    SELECT 
        ws.id,
        ws.machine_id,
        ws.team_id,
        ws.operator_id,
        DATE(ws.started_at) AS work_date,
        DATE_FORMAT(ws.started_at, '%Y-%m-%d %H:%i:%s') AS start_str,
        DATE_FORMAT(ws.ended_at, '%Y-%m-%d %H:%i:%s') AS end_str,
        m.machine_ref,
        t.team_name
    FROM work_sessions ws
    JOIN machines m ON m.id = ws.machine_id
    JOIN teams t ON t.id = ws.team_id
    WHERE ws.started_at >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
")->fetchAll();

$orders_rows = $pdo->query("
    SELECT 
        po.id,
        po.order_ref,
        po.article_id,
        po.target_quantity,
        po.status,
        COALESCE(a.raw_weight_g, 0) AS raw_weight_g,
        COALESCE(SUM(pr.produced_quantity), 0) AS produced_so_far,
        COALESCE(SUM(pr.good_quantity), 0) AS good_so_far,
        COALESCE(SUM(mc.actual_weight_g), 0) AS consumed_weight_g,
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
    GROUP BY po.id, po.order_ref, po.article_id, po.target_quantity, po.status, a.raw_weight_g
    ORDER BY po.id ASC
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($lang) ?>" dir="<?= htmlspecialchars($html_dir) ?>">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($t['brand']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap<?= $is_rtl ? '.rtl' : '' ?>.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; }
        .kpi-box { background: #fff; border-radius: 10px; padding: 15px; box-shadow: 0 2px 6px rgba(0,0,0,0.06); text-align: center; }
        .kpi-val { font-size: 1.5rem; font-weight: bold; color: #0d6efd; }
        .of-card { background: #f8fbff; border: 1px solid #cfe2ff; border-radius: 10px; padding: 15px; }
        .auth-card { background: #fffdf5; border: 1px solid #ffe69c; border-radius: 10px; padding: 15px; }
    </style>
</head>
<body>
<?php renderNavBar('index.php', $t, $lang); ?>

<div class="container mb-5">
    <?= $message ?>
    <div id="validation_alert" class="alert alert-danger d-none fw-bold"></div>

    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="kpi-box">
                <div class="text-muted small"><?= htmlspecialchars($t['kpi_cadence_title']) ?></div>
                <div class="kpi-val" id="kpi_cadence">0</div>
                <small id="kpi_machine_info" class="text-secondary">-</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="kpi-box">
                <div class="text-muted small"><?= htmlspecialchars($t['kpi_trs_title']) ?></div>
                <div class="kpi-val text-success" id="kpi_trs">0.00%</div>
                <small id="kpi_time_info" class="text-secondary">-</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="kpi-box">
                <div class="text-muted small"><?= htmlspecialchars($t['kpi_weight_title']) ?></div>
                <div class="kpi-val text-warning" id="kpi_weight">0.000 kg</div>
                <small id="kpi_mat_ref" class="text-secondary">-</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="kpi-box">
                <div class="text-muted small"><?= htmlspecialchars($t['kpi_length_title']) ?></div>
                <div class="kpi-val text-info" id="kpi_length">0.00 m</div>
                <small class="text-secondary"><?= htmlspecialchars($t['kpi_length_sub']) ?></small>
            </div>
        </div>
    </div>

    <form method="POST" class="card shadow-sm p-4">
        <h5 class="mb-3 border-bottom pb-2"><?= htmlspecialchars($t['sec1_title']) ?></h5>
        <div class="row g-3">
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['date']) ?></label>
                <input type="date" name="work_date" id="work_date" class="form-control" value="<?= date('Y-m-d') ?>" required onchange="calculateAll()">
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['operator']) ?></label>
                <select name="operator_num" id="operator_num" class="form-select" required onchange="calculateAll()">
                    <option value=""><?= htmlspecialchars($t['select_operator']) ?></option>
    <?php foreach ($operators_list as $op): ?>
                        <option value="<?= (int)$op['id'] ?>">#<?= (int)$op['id'] ?> - <?= htmlspecialchars($op['op_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['shift']) ?></label>
                <select name="team_id" id="team_id" class="form-select" required onchange="calculateAll()">
                    <?php foreach ($teams as $tm): 
                        $mins = getShiftMinutes($tm['start_time'], $tm['end_time']);
                    ?>
                        <option value="<?= $tm['id'] ?>" data-minutes="<?= $mins ?>" data-start="<?= $tm['start_time'] ?>" data-end="<?= $tm['end_time'] ?>">
                            <?= htmlspecialchars($tm['team_name']) ?> (<?= substr($tm['start_time'], 0, 5) ?> - <?= substr($tm['end_time'], 0, 5) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['article']) ?></label>
                <select name="article_id" id="article_id" class="form-select" required onchange="onArticleSelect(this.value)">
                    <option value=""><?= htmlspecialchars($t['select_article']) ?></option>
                    <?php foreach ($articles as $art): ?>
                        <option value="<?= $art['id'] ?>"><?= htmlspecialchars($art['article_ref']) ?> - <?= htmlspecialchars($art['description']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['order_of']) ?></label>
                <select name="order_id" id="order_id" class="form-select" onchange="onOrderSelect(this.value)">
                    <option value="">-- OF --</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['machine']) ?></label>
                <select name="machine_id" id="machine_id" class="form-select" required onchange="onMachineChange()">
                    <option value="">--</option>
                    <?php foreach ($machines as $m): ?>
                        <option value="<?= $m['id'] ?>" data-type-id="<?= $m['machine_type_id'] ?>" data-ref="<?= htmlspecialchars($m['machine_ref']) ?>" data-type="<?= htmlspecialchars($m['type_name'] ?? '') ?>">
                            <?= htmlspecialchars($m['machine_ref']) ?> (<?= htmlspecialchars($m['type_name'] ?? '') ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['cadence_hr']) ?></label>
                <input type="number" step="0.01" id="cadence_value" class="form-control bg-light" value="0" readonly>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['break_min']) ?></label>
                <input type="number" name="break_minutes" id="break_minutes" class="form-control" value="30" min="0" max="120" oninput="calculateAll()">
                <small class="text-muted"><?= htmlspecialchars($t['break_hint']) ?></small>
            </div>
        </div>
        <div class="auth-card mt-4">
            <h6 class="fw-bold mb-2"><?= htmlspecialchars($t['auth_title']) ?></h6>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label"><?= htmlspecialchars($t['auth_reason']) ?></label>
                    <select name="authorization_reason" id="authorization_reason" class="form-select" onchange="calculateAll()">
                        <option value=""><?= htmlspecialchars($t['auth_none']) ?></option>
                        <option value="<?= htmlspecialchars($t['auth_appt']) ?>"><?= htmlspecialchars($t['auth_appt']) ?></option>
                        <option value="<?= htmlspecialchars($t['auth_death']) ?>"><?= htmlspecialchars($t['auth_death']) ?></option>
                        <option value="<?= htmlspecialchars($t['auth_sick']) ?>"><?= htmlspecialchars($t['auth_sick']) ?></option>
                        <option value="<?= htmlspecialchars($t['auth_admin']) ?>"><?= htmlspecialchars($t['auth_admin']) ?></option>
                        <option value="<?= htmlspecialchars($t['auth_birth']) ?>"><?= htmlspecialchars($t['auth_birth']) ?></option>
                        <option value="<?= htmlspecialchars($t['auth_marriage']) ?>"><?= htmlspecialchars($t['auth_marriage']) ?></option>
                        <option value="<?= htmlspecialchars($t['auth_other']) ?>"><?= htmlspecialchars($t['auth_other']) ?></option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label"><?= htmlspecialchars($t['auth_ref']) ?></label>
                    <input type="text" name="authorization_ref" id="authorization_ref" class="form-control">
                </div>
            </div>
        </div>

        <div class="of-card mt-4" id="of_summary_box">
            <h6 class="fw-bold text-primary mb-3">📦 <?= htmlspecialchars($t['of_box_title']) ?> <span id="of_ref_label">-</span></h6>
            <div class="row g-3 text-center">
                <div class="col-md-3">
                    <div class="bg-white p-2 rounded border">
                        <div class="small text-muted"><?= htmlspecialchars($t['of_target_qty_lbl']) ?></div>
                        <div class="fw-bold fs-6" id="of_target_qty">0</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="bg-white p-2 rounded border">
                        <div class="small text-muted"><?= htmlspecialchars($t['of_produced_now_lbl']) ?></div>
                        <div class="fw-bold fs-5 text-success" id="of_produced_now">0</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="bg-white p-2 rounded border">
                        <div class="small text-muted"><?= htmlspecialchars($t['of_target_weight_lbl']) ?></div>
                        <div class="fw-bold fs-5 text-dark" id="of_target_weight">0.000 kg</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="bg-white p-2 rounded border">
                        <div class="small text-muted"><?= htmlspecialchars($t['of_consumed_now_lbl']) ?></div>
                        <div class="fw-bold fs-5 text-warning" id="of_consumed_now">0.000 kg</div>
                    </div>
                </div>
            </div>
        </div>
        
        <h5 class="mt-4 mb-3 border-bottom pb-2"><?= htmlspecialchars($t['sec2_title']) ?></h5>
        <div class="row g-3">
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['good_qty']) ?></label>
                <input type="number" name="good_quantity" id="good_quantity" class="form-control" value="0" min="0" required oninput="calculateAll()">
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['rej_qty']) ?></label>
                <input type="number" name="rejected_quantity" id="rejected_quantity" class="form-control" value="0" min="0" oninput="calculateAll()">
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['weight_g']) ?></label>
                <input type="number" step="0.001" name="actual_weight_g" id="actual_weight_g" class="form-control" value="0" required>
            </div>
            <div class="col-md-3">
                <label class="form-label"><?= htmlspecialchars($t['length_mm']) ?></label>
                <input type="number" step="0.001" name="actual_length_mm" id="actual_length_mm" class="form-control" value="0" required>
            </div>
        </div>

        <h5 class="mt-4 mb-3 border-bottom pb-2"><?= htmlspecialchars($t['sec3_title']) ?></h5>
        <div id="stops_container">
            <div class="row g-2 mb-2 stop-row">
                <div class="col-md-5">
                    <select name="stop_type_id[]" class="form-select stop-type" onchange="calculateAll()">
                        <option value=""><?= htmlspecialchars($t['select_stop']) ?></option>
                        <?php foreach ($stop_types as $st): ?>
                            <option value="<?= $st['id'] ?>"><?= htmlspecialchars($st['stop_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <input type="number" name="stop_duration[]" class="form-control stop-duration" placeholder="<?= htmlspecialchars($t['stop_dur']) ?>" min="0" oninput="calculateAll()">
                </div>
                <div class="col-md-4">
                    <input type="text" name="stop_notes[]" class="form-control" placeholder="<?= htmlspecialchars($t['stop_note']) ?>">
                </div>
            </div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary mb-3" style="width: fit-content;" onclick="addStopRow()"><?= htmlspecialchars($t['add_stop']) ?></button>

        <div class="mb-3">
            <label class="form-label"><?= htmlspecialchars($t['notes']) ?></label>
            <input type="text" name="notes" class="form-control">
        </div>

        <button type="submit" id="submit_btn" class="btn btn-primary btn-lg"><?= htmlspecialchars($t['save']) ?></button>
    </form>
</div>

<script>
const articlesData = <?= json_encode($articles, JSON_UNESCAPED_UNICODE) ?>;
const machinesData = <?= json_encode($machines, JSON_UNESCAPED_UNICODE) ?>;
const cadenceImportData = <?= json_encode($cadence_import_rows, JSON_UNESCAPED_UNICODE) ?>;
const cadencesData = <?= json_encode($cadences_rows, JSON_UNESCAPED_UNICODE) ?>;
const ordersData = <?= json_encode($orders_rows, JSON_UNESCAPED_UNICODE) ?>;
const existingSessionsData = <?= json_encode($existing_sessions, JSON_UNESCAPED_UNICODE) ?>;

let currentArticle = { id: 0, raw_weight_g: 0, piece_length_mm: 0, cadence_value: 0, raw_material_ref: '-' };
let currentOrder = { id: 0, order_ref: '-', target_quantity: 0, produced_so_far: 0, good_so_far: 0, target_weight_g: 0, consumed_weight_g: 0, is_completed: false };

// تحويل أي تاريخ ووقت نصي YYYY-MM-DD HH:MM:SS إلى طابع زمني موحد (UTC) لتفادي اختلاف التوقيت
function parseSqlDateTimeUtc(dateTimeStr) {
    if (!dateTimeStr) return 0;
    const parts = dateTimeStr.trim().split(/[- :T]/);
    if (parts.length < 5) return 0;
    const y = parseInt(parts[0], 10);
    const m = parseInt(parts[1], 10) - 1;
    const d = parseInt(parts[2], 10);
    const h = parseInt(parts[3], 10);
    const min = parseInt(parts[4], 10);
    const s = parts[5] ? parseInt(parts[5], 10) : 0;
    return Math.floor(Date.UTC(y, m, d, h, min, s) / 1000);
}

function getSelectedShiftRangeUtc(workDate, startTime, endTime) {
    const startTs = parseSqlDateTimeUtc(`${workDate} ${startTime}`);
    let endDateStr = workDate;
    if (endTime <= startTime) {
        const dObj = new Date(parseSqlDateTimeUtc(`${workDate} 00:00:00`) * 1000);
        dObj.setUTCDate(dObj.getUTCDate() + 1);
        const yyyy = dObj.getUTCFullYear();
        const mm = String(dObj.getUTCMonth() + 1).padStart(2, '0');
        const dd = String(dObj.getUTCDate()).padStart(2, '0');
        endDateStr = `${yyyy}-${mm}-${dd}`;
    }
    const endTs = parseSqlDateTimeUtc(`${endDateStr} ${endTime}`);
    return { startTs, endTs };
}

function findMachineAndCadence(articleId, preferredMachineId = null) {
    let machineId = preferredMachineId ? String(preferredMachineId) : '';
    let cadenceValue = 0;

    const impMatch = preferredMachineId
        ? cadenceImportData.find(r => String(r.article_id) === String(articleId) && String(r.machine_id) === String(preferredMachineId))
        : cadenceImportData.find(r => String(r.article_id) === String(articleId));

    if (impMatch) {
        if (!machineId) machineId = String(impMatch.machine_id);
        cadenceValue = parseFloat(impMatch.cadence_value) || 0;
    }

    if (cadenceValue === 0 || !machineId) {
        const cadMatch = cadencesData.find(r => String(r.article_id) === String(articleId));
        if (cadMatch) {
            if (cadenceValue === 0) cadenceValue = parseFloat(cadMatch.cadence_value) || 0;
            if (!machineId) {
                const machByType = machinesData.find(m => String(m.machine_type_id) === String(cadMatch.machine_type_id));
                if (machByType) machineId = String(machByType.id);
            }
        }
    }

    if (machineId && cadenceValue === 0) {
        const selectedMach = machinesData.find(m => String(m.id) === String(machineId));
        if (selectedMach) {
            const cadByType = cadencesData.find(r => String(r.article_id) === String(articleId) && String(r.machine_type_id) === String(selectedMach.machine_type_id));
            if (cadByType) cadenceValue = parseFloat(cadByType.cadence_value) || 0;
        }
    }

    return { machineId, cadenceValue };
}

function setCadenceUI(val) {
    const numVal = parseFloat(val) || 0;
    currentArticle.cadence_value = numVal;
    document.getElementById('cadence_value').value = numVal > 0 ? numVal.toFixed(2) : '0';
    document.getElementById('kpi_cadence').innerText = numVal + ' /h';
}

function onArticleSelect(articleId) {
    if (!articleId) {
        resetOrderSummary();
        setCadenceUI(0);
        calculateAll();
        return;
    }

    const art = articlesData.find(a => String(a.id) === String(articleId));
    const found = findMachineAndCadence(articleId);

    currentArticle = {
        id: articleId,
        raw_weight_g: art ? (parseFloat(art.raw_weight_g) || 0) : 0,
        piece_length_mm: art ? (parseFloat(art.piece_length_mm) || 0) : 0,
        cadence_value: found.cadenceValue,
        raw_material_ref: art && art.raw_material_ref ? art.raw_material_ref : '-'
    };

    if (found.machineId) {
        document.getElementById('machine_id').value = found.machineId;
    }

    setCadenceUI(found.cadenceValue);
    document.getElementById('kpi_mat_ref').innerText = currentArticle.raw_material_ref;
    updateMachineKpiLabel();

    const artOrders = ordersData.filter(o => String(o.article_id) === String(articleId));
    const orderSelect = document.getElementById('order_id');
    orderSelect.innerHTML = '';

    if (artOrders.length > 0) {
        let autoOrder = null;
        artOrders.forEach(o => {
            const target = parseInt(o.target_quantity, 10) || 0;
            const maxAllowed = Math.floor(target * 1.05);
            const good = parseInt(o.good_so_far, 10) || 0;
            const done = (o.status === 'completed') || (target > 0 && good >= maxAllowed);
            orderSelect.innerHTML += `<option value="${o.id}">${o.order_ref}</option>`;
            if (!done && !autoOrder) autoOrder = o;
        });
        const chosenOrder = autoOrder || artOrders[artOrders.length - 1];
        orderSelect.value = String(chosenOrder.id);
        onOrderSelect(chosenOrder.id);
    } else {
        resetOrderSummary();
        calculateAll();
    }
}

function onOrderSelect(orderId) {
    if (!orderId) {
        resetOrderSummary();
        calculateAll();
        return;
    }
    const o = ordersData.find(item => String(item.id) === String(orderId));
    if (!o) return;

    const targetQty = parseFloat(o.target_quantity) || 0;
    const maxAllowed = Math.floor(targetQty * 1.05);
    const goodSoFar = parseFloat(o.good_so_far) || 0;
    const isDone = (o.status === 'completed') || (targetQty > 0 && goodSoFar >= maxAllowed);

    currentOrder = {
        id: o.id,
        order_ref: o.order_ref || '-',
        target_quantity: targetQty,
        produced_so_far: parseFloat(o.produced_so_far) || 0,
        good_so_far: goodSoFar,
        target_weight_g: targetQty * currentArticle.raw_weight_g,
        consumed_weight_g: parseFloat(o.consumed_weight_g) || 0,
        is_completed: isDone
    };

    if (o.last_machine_id) {
        document.getElementById('machine_id').value = String(o.last_machine_id);
        const found = findMachineAndCadence(o.article_id, o.last_machine_id);
        if (found.cadenceValue > 0) setCadenceUI(found.cadenceValue);
        updateMachineKpiLabel();
    }
    calculateAll();
}

function onMachineChange() {
    const articleId = document.getElementById('article_id').value;
    const machineId = document.getElementById('machine_id').value;
    if (articleId && machineId) {
        const found = findMachineAndCadence(articleId, machineId);
        setCadenceUI(found.cadenceValue);
    }
    updateMachineKpiLabel();
    calculateAll();
}

function updateMachineKpiLabel() {
    const machineSelect = document.getElementById('machine_id');
    const opt = machineSelect.options[machineSelect.selectedIndex];
    if (opt && opt.value) {
        document.getElementById('kpi_machine_info').innerText = `${opt.getAttribute('data-ref') || ''} (${opt.getAttribute('data-type') || ''})`;
    } else {
        document.getElementById('kpi_machine_info').innerText = '-';
    }
}

function resetOrderSummary() {
    currentOrder = { id: 0, order_ref: '-', target_quantity: 0, produced_so_far: 0, good_so_far: 0, target_weight_g: 0, consumed_weight_g: 0, is_completed: false };
}

function addStopRow() {
    const container = document.getElementById('stops_container');
    const firstRow = container.querySelector('.stop-row');
    const newRow = firstRow.cloneNode(true);
    newRow.querySelectorAll('input').forEach(i => i.value = '');
    newRow.querySelector('select').selectedIndex = 0;
    container.appendChild(newRow);
}

function setValidationError(msg) {
    const alertBox = document.getElementById('validation_alert');
    const submitBtn = document.getElementById('submit_btn');
    if (msg) {
        alertBox.innerHTML = msg;
        alertBox.classList.remove('d-none');
        submitBtn.disabled = true;
    } else {
        alertBox.classList.add('d-none');
        alertBox.innerHTML = '';
        submitBtn.disabled = false;
    }
}

function getNonOverlapMinutesJs(machineId, workDate, startTs, endTs, defaultMin) {
    if (!machineId || !workDate) return defaultMin;
    const sameDayRows = existingSessionsData.filter(s => s.work_date === workDate && String(s.machine_id) === String(machineId));
    let segs = [[startTs, endTs]];
    for (const r of sameDayRows) {
        const exS = parseSqlDateTimeUtc(r.start_str);
        const exE = parseSqlDateTimeUtc(r.end_str);
        if (!exS || !exE) continue;
        const next = [];
        for (const [s, e] of segs) {
            if (exE <= s || exS >= e) {
                next.push([s, e]);
            } else {
                if (exS > s) next.push([s, Math.min(e, exS)]);
                if (exE < e) next.push([Math.max(s, exE), e]);
            }
        }
        segs = next;
    }
    let totalSec = 0;
    for (const [s, e] of segs) {
        if (e > s) totalSec += (e - s);
    }
    return Math.round(totalSec / 60);
}

function calculateAll() {
    const goodQty = parseFloat(document.getElementById('good_quantity').value) || 0;
    const rejQty = parseFloat(document.getElementById('rejected_quantity').value) || 0;
    const totalProduced = goodQty + rejQty;

    const totalWeightG = totalProduced * currentArticle.raw_weight_g;
    const totalLengthMm = totalProduced * currentArticle.piece_length_mm;

    document.getElementById('actual_weight_g').value = totalWeightG.toFixed(3);
    document.getElementById('actual_length_mm').value = totalLengthMm.toFixed(3);
    document.getElementById('kpi_weight').innerText = (totalWeightG / 1000).toFixed(3) + ' kg';
    document.getElementById('kpi_length').innerText = (totalLengthMm / 1000).toFixed(2) + ' m';

    const workDate = document.getElementById('work_date').value;
    const operatorNum = document.getElementById('operator_num').value;
    const machineId = document.getElementById('machine_id').value;
    const teamSelect = document.getElementById('team_id');
    const teamId = teamSelect.value;
    const selectedTeamOpt = teamSelect.options[teamSelect.selectedIndex];
    const totalShiftMinutes = selectedTeamOpt ? (parseFloat(selectedTeamOpt.getAttribute('data-minutes')) || 480) : 480;
    const startTime = selectedTeamOpt ? selectedTeamOpt.getAttribute('data-start') : '06:00:00';
    const endTime = selectedTeamOpt ? selectedTeamOpt.getAttribute('data-end') : '14:00:00';
    const authReason = document.getElementById('authorization_reason').value;
    const breakMinutes = Math.max(0, parseFloat(document.getElementById('break_minutes').value) || 0);

    let allStopsMinutes = 0;
    document.querySelectorAll('.stop-row').forEach(row => {
        const sel = row.querySelector('.stop-type');
        const dur = parseFloat(row.querySelector('.stop-duration').value) || 0;
        if (sel && sel.selectedIndex > 0 && dur > 0) {
            allStopsMinutes += dur;
        }
    });

    const { startTs, endTs } = getSelectedShiftRangeUtc(workDate, startTime, endTime);
    const effectiveSlotMinutes = getNonOverlapMinutesJs(machineId, workDate, startTs, endTs, totalShiftMinutes);

    const plannedMinutesForTrs = Math.max(1, effectiveSlotMinutes - breakMinutes);
    const actualRunMinutes = Math.max(0, effectiveSlotMinutes - breakMinutes - allStopsMinutes);
    const actualRunHours = actualRunMinutes / 60.0;

    const maxPossiblePieces = currentArticle.cadence_value > 0
        ? Math.floor(currentArticle.cadence_value * actualRunHours)
        : 0;

    let trs = 0;
    if (currentArticle.cadence_value > 0 && plannedMinutesForTrs > 0) {
        const theoreticalShiftPieces = currentArticle.cadence_value * (plannedMinutesForTrs / 60.0);
        trs = (goodQty / theoreticalShiftPieces) * 100;
    }

    const trsEl = document.getElementById('kpi_trs');
    trsEl.innerText = trs.toFixed(2) + '%';
    trsEl.className = (trs > 100 || (maxPossiblePieces > 0 && totalProduced > maxPossiblePieces))
        ? 'kpi-val text-danger'
        : 'kpi-val text-success';
    document.getElementById('kpi_time_info').innerText = `${actualRunMinutes} min | Max: ${maxPossiblePieces.toLocaleString()}`;

    const maxAllowedOfQty = Math.floor(currentOrder.target_quantity * 1.05);
    const liveProducedTotal = currentOrder.produced_so_far + totalProduced;
    const liveGoodTotal = currentOrder.good_so_far + goodQty;
    const liveConsumedWeightG = currentOrder.consumed_weight_g + totalWeightG;

    document.getElementById('of_ref_label').innerText = currentOrder.order_ref;
    document.getElementById('of_target_qty').innerText = currentOrder.target_quantity > 0
        ? `${Number(currentOrder.target_quantity).toLocaleString()} (+5%: ${Number(maxAllowedOfQty).toLocaleString()})`
        : '0';
    document.getElementById('of_produced_now').innerText = Number(liveProducedTotal).toLocaleString();
    document.getElementById('of_target_weight').innerText = (currentOrder.target_weight_g / 1000).toFixed(3) + ' kg';
    document.getElementById('of_consumed_now').innerText = (liveConsumedWeightG / 1000).toFixed(3) + ' kg';

    let ruleError = '';
    if (workDate && machineId && teamId) {
        const dupTeamMachine = existingSessionsData.find(s =>
            s.work_date === workDate &&
            String(s.machine_id) === String(machineId) &&
            String(s.team_id) === String(teamId)
        );
        if (dupTeamMachine) {
            ruleError = `⚠️ ممنوع التكرار: الآلة (${dupTeamMachine.machine_ref}) مسجلة مسبقاً في (${dupTeamMachine.team_name}) بتاريخ ${workDate}!`;
        } else if (effectiveSlotMinutes <= 0) {
            ruleError = `⚠️ الوقت المحدد للآلة في ${workDate} مغطى بالكامل بالفعل ضمن فترات مسجلة أخرى.`;
        }
    }

    if (!ruleError && workDate && operatorNum) {
        const opRows = existingSessionsData.filter(s => String(s.operator_id) === String(operatorNum));

        for (const s of opRows) {
            const prevStart = parseSqlDateTimeUtc(s.start_str);
            const prevEnd = parseSqlDateTimeUtc(s.end_str);
            if (!prevStart || !prevEnd) continue;

            if (s.work_date === workDate && String(s.team_id) === String(teamId) && String(s.machine_id) === String(machineId)) {
                ruleError = `⚠️ المشغل (#${operatorNum}) مسجل مسبقاً على نفس الآلة (${s.machine_ref}) في نفس الفترة والتاريخ!`;
                break;
            }

            if (String(s.team_id) !== String(teamId)) {
                const overlaps = (startTs < prevEnd && endTs > prevStart);
                const isDirectConsecutive = (Math.abs(startTs - prevEnd) <= 1200) || (Math.abs(prevStart - endTs) <= 1200);
                if (overlaps || isDirectConsecutive) {
                    ruleError = `⚠️ غير مسموح: لا يمكن للمشغل (#${operatorNum}) العمل في فترتين متتاليتين مباشرة (${s.team_name} بتاريخ ${s.work_date})!`;
                    break;
                }
            }
        }

        if (!ruleError && machineId && teamId && authReason === '') {
            const teamMachines = new Set(
                opRows.filter(s => String(s.team_id) === String(teamId)).map(s => String(s.machine_id))
            );
            teamMachines.add(String(machineId));
            if (teamMachines.size > 4) {
                ruleError = `⚠️ تجاوز المشغل (#${operatorNum}) الحد الأسبوعي (4 آلات في نفس الفترة)؛ يرجى اختيار سبب الترخيص الاستثنائي.`;
            }
        }
    }

    const articleSelected = document.getElementById('article_id').value !== '';
    let errorMsg = '';

    if (ruleError) {
        errorMsg = ruleError;
    } else if (articleSelected && currentOrder.id === 0) {
        errorMsg = '⚠️ OF';
    } else if (currentOrder.is_completed) {
        errorMsg = `⚠️ OF (${currentOrder.order_ref})`;
    } else if (currentArticle.cadence_value > 0 && totalProduced > maxPossiblePieces) {
        errorMsg = `⚠️ (${totalProduced.toLocaleString()} > ${maxPossiblePieces.toLocaleString()})`;
    } else if (currentOrder.target_quantity > 0 && liveGoodTotal > maxAllowedOfQty) {
        errorMsg = `⚠️ (${liveGoodTotal.toLocaleString()} > ${maxAllowedOfQty.toLocaleString()})`;
    }

    setValidationError(errorMsg);
}
</script>
</body>
</html>