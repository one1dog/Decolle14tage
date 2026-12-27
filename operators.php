<?php
// operators.php
require_once 'db.php';
require_once 'lang.php';

$msg = '';
$cols = $pdo->query("SHOW COLUMNS FROM operators")->fetchAll(PDO::FETCH_COLUMN);
$nameCol = in_array('name', $cols, true) ? 'name' : (in_array('full_name', $cols, true) ? 'full_name' : null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $op_id = (int)($_POST['operator_id'] ?? 0);
    $op_name = trim($_POST['operator_name'] ?? '');

    if ($op_id <= 0) {
        $msg = '<div class="alert alert-danger fw-bold">رقم المشغل غير صحيح.</div>';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT id FROM operators WHERE id = ?");
            $stmt->execute([$op_id]);
            if ($stmt->fetch()) {
                if ($nameCol) {
                    $upd = $pdo->prepare("UPDATE operators SET {$nameCol} = ? WHERE id = ?");
                    $upd->execute([$op_name !== '' ? $op_name : ('Opérateur #' . $op_id), $op_id]);
                }
                $msg = '<div class="alert alert-success fw-bold">تم تحديث بيانات المشغل #' . $op_id . ' بنجاح.</div>';
            } else {
                if ($nameCol) {
                    $ins = $pdo->prepare("INSERT INTO operators (id, {$nameCol}) VALUES (?, ?)");
                    $ins->execute([$op_id, $op_name !== '' ? $op_name : ('Opérateur #' . $op_id)]);
                } else {
                    $ins = $pdo->prepare("INSERT INTO operators (id) VALUES (?)");
                    $ins->execute([$op_id]);
                }
                $msg = '<div class="alert alert-success fw-bold">تم إضافة المشغل #' . $op_id . ' بنجاح.</div>';
            }
        } catch (Exception $e) {
            $msg = '<div class="alert alert-danger fw-bold">' . htmlspecialchars($e->getMessage()) . '</div>';
        }
    }
}

$selectName = $nameCol ? "{$nameCol} AS op_name" : "CONCAT('Opérateur #', id) AS op_name";
$operators_list = $pdo->query("SELECT id, {$selectName} FROM operators ORDER BY id ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($lang) ?>" dir="<?= htmlspecialchars($html_dir) ?>">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($t['op_page_title']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap<?= $is_rtl ? '.rtl' : '' ?>.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<?php renderNavBar('operators.php', $t, $lang); ?>

<div class="container mb-5">
    <?= $msg ?>
    <div class="row g-4">
        <div class="col-md-5">
            <div class="card shadow-sm p-4">
                <h5 class="mb-3"><?= htmlspecialchars($t['op_page_title']) ?></h5>
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label"><?= htmlspecialchars($t['op_num']) ?></label>
                        <input type="number" name="operator_id" class="form-control" required min="1" placeholder="4445">
                    </div>
                    <?php if ($nameCol): ?>
                    <div class="mb-3">
                        <label class="form-label"><?= htmlspecialchars($t['op_name']) ?></label>
                        <input type="text" name="operator_name" class="form-control" placeholder="Nom complet">
                    </div>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary w-100"><?= htmlspecialchars($t['op_add']) ?></button>
                </form>
            </div>
        </div>

        <div class="col-md-7">
            <div class="card shadow-sm p-4">
                <h5 class="mb-3"><?= htmlspecialchars($t['op_list']) ?></h5>
                <table class="table table-bordered table-striped text-center align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th><?= htmlspecialchars($t['op_num']) ?></th>
                            <th><?= htmlspecialchars($t['op_name']) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($operators_list as $op): ?>
                        <tr>
                            <td><strong>#<?= (int)$op['id'] ?></strong></td>
                            <td><?= htmlspecialchars($op['op_name']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</body>
</html>
