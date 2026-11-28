<?php
// Gawin ang unang Admin. Gumagana lang kung WALA pang admin. Burahin ang file na ito pagkatapos.
require __DIR__ . '/lib.php';
$err = '';
$done = false;
$dbOk = true;
try {
  $has = one("SELECT id FROM users WHERE role='admin' LIMIT 1");
} catch (Throwable $e) {
  $dbOk = false;
  $has = null;
}
if ($dbOk && $has) {
  header('Location: login.php');
  exit;
}
if ($dbOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) {
    $err = 'Session expired. Reload the page.';
  } else {
    $n = trim($_POST['name'] ?? '');
    $e = strtolower(trim($_POST['email'] ?? ''));
    $p = $_POST['password'] ?? '';
    $ph = preg_replace('/\s/', '', $_POST['phone'] ?? '');
    if ($n === '') $err = 'Enter your name.';
    elseif (!filter_var($e, FILTER_VALIDATE_EMAIL)) $err = 'Enter a valid email.';
    elseif (strlen($p) < 8) $err = 'Use a password of at least 8 characters.';
    else {
      q("INSERT INTO users(role,name,email,phone,passwordHash,status,privacyAcceptedAt) VALUES('admin',?,?,?,?,'active',NOW())", [$n, $e, $ph, password_hash($p, PASSWORD_DEFAULT)]);
      $done = true;
    }
  }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Setup – Lot's a Pizza</title>
  <link rel="stylesheet" href="style.css">
  <script>
    try {
      var t = localStorage.getItem('lp_theme') || (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');
      document.documentElement.dataset.theme = t
    } catch (e) {}
  </script>
</head>

<body style="display:grid;place-items:center;min-height:100vh">
  <div class="pnl" style="max-width:440px;width:100%">
    <div class="logo" style="font-size:30px;margin-bottom:10px">Lot's a Pizza</div>
    <?php if (!$dbOk): ?>
      <h2>Database not ready</h2>
      <p style="color:var(--m);margin:10px 0">Could not connect, or the tables are missing. Check <b>config.php</b>, then import <b>database.sql</b> in phpMyAdmin (select your database first).</p>
    <?php elseif ($done): ?>
      <h2>Admin created</h2>
      <p style="color:var(--m);margin:10px 0">Now <b>delete setup.php</b> from the server, then log in.</p>
      <a class="btn" href="login.php" style="text-decoration:none;display:inline-block">Go to login</a>
    <?php else: ?>
      <h2>Create the first Admin</h2>
      <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <label>Full name</label><input name="name" required value="<?= h($_POST['name'] ?? '') ?>">
        <label>Email</label><input name="email" type="email" required value="<?= h($_POST['email'] ?? '') ?>">
        <label>Phone</label><input name="phone" placeholder="09xx xxx xxxx" value="<?= h($_POST['phone'] ?? '') ?>">
        <label>Password (8+ characters)</label><input name="password" type="password" required minlength="8">
        <div class="err" style="color:var(--rt)"><?= h($err) ?></div><br>
        <button class="btn" style="width:100%">Create Admin</button>
      </form>
    <?php endif; ?>
  </div>
</body>

</html>