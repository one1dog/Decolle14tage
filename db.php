<?php
// إعدادات الاتصال
$host = "sql311.infinityfree.com"; 
$dbname = "if0_43468148_Deco14";
$username = "if0_43468148";
$password = "ingelec2027sam"; // تنبيه: يفضل تغييرها لاحقاً من لوحة التحكم

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    die("خطأ في الاتصال بقاعدة البيانات: " . $e->getMessage());
}
?>