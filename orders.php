<?php
// orders.php
require_once 'db.php';

$message = '';

// إضافة أمر تصنيع جديد (OF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_order') {
    $order_ref = trim($_POST['order_ref']);
    $article_id = (int)$_POST['article_id'];
    $target_quantity = (int)$_POST['target_quantity'];
    $notes = trim($_POST['notes'] ?? '');

    if ($order_ref && $article_id > 0 && $target_quantity > 0) {
        $stmt = $pdo->prepare("
            INSERT INTO production_orders (order_ref, article_id, target_quantity, status, started_at, notes)
            VALUES (?, ?, ?, 'open', NOW(), ?)
        ");
        $stmt->execute([$order_ref, $article_id, $target_quantity, $notes]);
        $message = '<div class="alert alert-success">تم إنشاء أمر التصنيع (' . htmlspecialchars($order_ref) . ') بنجاح!</div>';
    } else {
        $message = '<div class="alert alert-danger">يرجى تعبئة جميع الحقول المطلوبة بشكل صحيح.</div>';
    }
}

// تغيير حالة أمر التصنيع (مفتوح / مكتمل)
if (isset($_GET['toggle_id'])) {
    $order_id = (int)$_GET['toggle_id'];
    $stmt = $pdo->prepare("SELECT status FROM production_orders WHERE id = ?");
    $stmt->execute([$order_id]);
    $current = $stmt->fetchColumn();
    if ($current) {
        $new_status = ($current === 'open') ? 'completed' : 'open';
        $ended_at = ($new_status === 'completed') ? date('Y-m-d H:i:s') : null;
        $upd = $pdo->prepare("UPDATE production_orders SET status = ?, ended_at = ? WHERE id = ?");
        $upd->execute([$new_status, $ended_at, $order_id]);
        header("Location: orders.php");
        exit;
    }
}

$articles = $pdo->query("SELECT id, article_ref, description FROM articles WHERE active = 1 ORDER BY article_ref")->fetchAll();

// جلب أوامر التصنيع مع إجمالي الكمية المنتجة فعلياً
$orders_sql = "
    SELECT 
        po.*,
        a.article_ref,
        a.description AS article_desc,
        COALESCE(SUM(pr.good_quantity), 0) AS produced_good,
        COALESCE(SUM(pr.produced_quantity), 0) AS produced_total
    FROM production_orders po
    JOIN articles a ON po.article_id = a.id
    LEFT JOIN work_sessions ws ON ws.order_id = po.id
    LEFT JOIN production_records pr ON pr.session_id = ws.id
    GROUP BY po.id
    ORDER BY po.id DESC
";
$orders = $pdo->query($orders_sql)->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <title>إدارة أوامر التصنيع (OF)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
</head>
<body class="bg-light">

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4">
    <div class="container">
        <a class="navbar-brand" href="index.php">نظام تتبع الإنتاج (Deco14)</a>
        <div class="navbar-nav">
            <a class="nav-link" href="index.php">إدخال وردية</a>
            <a class="nav-link active" href="orders.php">أوامر التصنيع (OF)</a>
            <a class="nav-link" href="daily_log.php">السجل اليومي</a>
            <a class="nav-link" href="monthly_report.php">السجل الشهري</a>
        </div>
    </div>
</nav>

<div class="container mb-5">
    <?= $message ?>

    <div class="card shadow-sm p-4 mb-4">
        <h5 class="mb-3 border-bottom pb-2">إضافة أمر تصنيع جديد (Ordre de Fabrication)</h5>
        <form method="POST" class="row g-3">
            <input type="hidden" name="action" value="create_order">
            <div class="col-md-3">
                <label class="form-label">رقم أمر التصنيع (Order Ref)</label>
                <input type="text" name="order_ref" class="form-control" placeholder="مثال: OF-2026-002" required>
            </div>
            <div class="col-md-4">
                <label class="form-label">القطعة (Reference Article)</label>
                <select name="article_id" class="form-select" required>
                    <option value="">-- اختر القطعة --</option>
                    <?php foreach ($articles as $art): ?>
                        <option value="<?= $art['id'] ?>">
                            <?= htmlspecialchars($art['article_ref']) ?> - <?= htmlspecialchars($art['description']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">الكمية المستهدفة</label>
                <input type="number" name="target_quantity" class="form-control" min="1" required>
            </div>
            <div class="col-md-3">
                <label class="form-label">ملاحظات</label>
                <input type="text" name="notes" class="form-control" placeholder="اختياري">
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-primary">حفظ أمر التصنيع</button>
            </div>
        </form>
    </div>

    <div class="card shadow-sm">
        <div class="card-header bg-white fw-bold">قائمة أوامر التصنيع وحالة الإنجاز</div>
        <div class="table-responsive">
            <table class="table table-bordered table-hover align-middle mb-0 text-center">
                <thead class="table-dark">
                    <tr>
                        <th>رقم OF</th>
                        <th>Ref Article</th>
                        <th>الكمية المستهدفة</th>
                        <th>المنتج (سليم)</th>
                        <th>نسبة الإنجاز</th>
                        <th>الحالة</th>
                        <th>إجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $o): 
                        $pct = ($o['target_quantity'] > 0) ? min(100, ($o['produced_good'] / $o['target_quantity']) * 100) : 0;
                    ?>
                    <tr>
                        <td class="fw-bold"><?= htmlspecialchars($o['order_ref']) ?></td>
                        <td><?= htmlspecialchars($o['article_ref']) ?><br><small class="text-muted"><?= htmlspecialchars($o['article_desc']) ?></small></td>
                        <td><?= number_format($o['target_quantity']) ?></td>
                        <td class="text-success fw-bold"><?= number_format($o['produced_good']) ?></td>
                        <td style="min-width: 150px;">
                            <div class="progress" style="height: 20px;">
                                <div class="progress-bar bg-info text-dark fw-bold" style="width: <?= round($pct, 1) ?>%;">
                                    <?= number_format($pct, 1) ?>%
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="badge <?= $o['status'] === 'open' ? 'bg-primary' : 'bg-success' ?>">
                                <?= $o['status'] === 'open' ? 'مفتوح (Open)' : 'مكتمل (Completed)' ?>
                            </span>
                        </td>
                        <td>
                            <a href="?toggle_id=<?= $o['id'] ?>" class="btn btn-sm btn-outline-secondary">
                                <?= $o['status'] === 'open' ? 'إغلاق الأمر' : 'إعادة فتح' ?>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
