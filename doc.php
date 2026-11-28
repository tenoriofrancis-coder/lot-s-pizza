<?php
// Binubuksan ang PRIVATE na larawan (ID, lisensya, GCash screenshot). Hindi diretso ang file sa browser.
require __DIR__ . '/lib.php';
$u = me();
if (!$u) {
    http_response_code(401);
    exit('Log in first.');
}
$type = $_GET['t'] ?? '';
$id = (int)($_GET['id'] ?? 0);
$file = null;
$dir = null;
if (in_array($type, ['id', 'license'], true) && $u['role'] === 'admin') {          // rider documents: Admin lang
    $r = one('SELECT idPhoto, licensePhoto FROM riderProfiles WHERE userId=?', [$id]);
    $file = $r ? ($type === 'id' ? $r['idPhoto'] : $r['licensePhoto']) : null;
    $dir = 'riders';
} elseif ($type === 'gcash') {                                                       // Staff/Admin, o ang may-ari ng order
    $r = one('SELECT customerId, gcashScreenshot FROM orders WHERE orderNo=?', [$_GET['order'] ?? '']);
    if ($r && (in_array($u['role'], ['admin', 'staff'], true) || (int)$r['customerId'] === (int)$u['id'])) {
        $file = $r['gcashScreenshot'];
        $dir = 'gcash';
    }
}
if (!$file || !preg_match('/^[a-f0-9]{24}\.(jpg|png|webp)$/', $file) || !is_file(__DIR__ . "/private/$dir/$file")) {
    http_response_code(404);
    exit('Not found.');
}
$mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][pathinfo($file, PATHINFO_EXTENSION)];
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile(__DIR__ . "/private/$dir/$file");
