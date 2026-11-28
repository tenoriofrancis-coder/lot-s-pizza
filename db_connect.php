<?php
// db_connect.php - the ONE place that connects to MySQL.
// lib.php calls db_connect() (through db()), so every page uses this same connection.
// To TEST your connection, open this file in the browser:  http://localhost/lotsapizza/db_connect.php
require_once __DIR__ . '/config.php';

function db_connect(): PDO
{
    $pdo = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('USE `' . str_replace('`', '``', DB_NAME) . '`');   // works even if the name has spaces or an apostrophe
    $pdo->exec("SET time_zone = '" . (new DateTime('now', new DateTimeZone(TZ)))->format('P') . "'");   // same time zone as config.php
    return $pdo;
}

// ---------------- Test page: runs only when this file is opened directly ----------------
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== realpath(__FILE__)) {
    return;
}

$verbose = defined('APP_DEBUG') && APP_DEBUG; // when APP_DEBUG is false or undefined, details are hidden
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$steps = [];
$step = function (bool $ok, string $title, string $detail = '', string $tip = '') use (&$steps) {
    $steps[] = [$ok, $title, $detail, $tip];
};

function mask_email(string $e): string
{
    [$u, $dom] = array_pad(explode('@', $e, 2), 2, '');
    return substr($u, 0, 2) . str_repeat('*', max(1, strlen($u) - 2)) . '@' . $dom;
}

function tip_for(string $msg): string
{
    if (stripos($msg, 'could not find driver') !== false) return 'The MySQL driver is off. In XAMPP open php.ini, remove the ; before extension=pdo_mysql, then restart Apache.';
    if (!preg_match('/\[(\d{4})\]/', $msg, $m)) return 'Read the message above.';
    return [
        '1045' => 'Wrong username or password. In XAMPP the default is user "root" with an empty password. On InfinityFree use the user and password from the control panel.',
        '1049' => 'That database name does not exist. Use the exact name from the list below.',
        '1044' => 'This user is not allowed to use that database.',
        '2002' => 'Cannot reach MySQL. In XAMPP click Start next to MySQL. On InfinityFree DB_HOST is NOT "localhost": use the MySQL hostname from the control panel.',
        '2006' => 'MySQL stopped answering. Restart MySQL.',
        '2013' => 'MySQL stopped answering. Restart MySQL.',
    ][$m[1]] ?? 'Read the message above.';
}

$step(extension_loaded('pdo_mysql'), 'PHP can talk to MySQL (pdo_mysql)', 'PHP ' . PHP_VERSION, 'In XAMPP open php.ini, remove the ; before extension=pdo_mysql, then restart Apache.');

// 1) reach the MySQL server
$server = null;
try {
    $server = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
    $step(true, 'Reached the MySQL server', 'host ' . DB_HOST . ', user ' . DB_USER . ', version ' . $server->query('SELECT VERSION()')->fetchColumn());
} catch (PDOException $x) {
    $step(false, 'Reach the MySQL server', $verbose ? $x->getMessage() : 'Could not connect.', tip_for($x->getMessage()));
}

// 2) find the database
$found = false;
$others = [];
if ($server) {
    try {
        $server->exec('USE `' . str_replace('`', '``', DB_NAME) . '`');
        $found = true;
        $step(true, 'Found the database', DB_NAME);
    } catch (PDOException $x) {
        $step(false, 'Find the database "' . DB_NAME . '"', $verbose ? $x->getMessage() : 'Database not found.', tip_for($x->getMessage()));
        if ($verbose) $others = $server->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
    }
}

// 3) run the real db_connect() used by every page
$pdo = null;
$live = null;   // rows currently in the database (shown only when APP_DEBUG is true)
if ($found) {
    try {
        $pdo = db_connect();
        $step(true, 'db_connect() works', 'Every page of the shop uses this same function.');
    } catch (PDOException $x) {
        $step(false, 'db_connect() works', $verbose ? $x->getMessage() : '', tip_for($x->getMessage()));
    }
}

// 4) tables, data, write permission
if ($pdo) {
    $need = ['users', 'riderProfiles', 'customerAddresses', 'categories', 'menuItems', 'itemSizes', 'addons', 'menuItemAddons', 'promoCodes', 'orders', 'orderItems', 'orderItemAddons', 'orderAssignments', 'orderEvents', 'riderLocations', 'orderRatings', 'notifications', 'settings', 'passwordResets', 'loginAttempts'];
    $have = array_map('strtolower', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    $missing = array_values(array_filter($need, fn($t) => !in_array(strtolower($t), $have, true)));
    $step(!$missing, 'The 20 tables are there', $missing ? 'Missing: ' . implode(', ', $missing) : '20 of 20', 'Open phpMyAdmin, choose this database, click Import and choose database.sql.');
    if (!$missing) {
        $count = fn(string $t): int => (int)$pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
        if ($verbose) {
            $live = ['counts' => [], 'users' => [], 'orders' => []];
            foreach (['users', 'customerAddresses', 'riderProfiles', 'orders', 'orderItems'] as $t) $live['counts'][$t] = $count($t);
            $live['users'] = $pdo->query('SELECT id, role, name, email, status, createdAt FROM users ORDER BY id DESC LIMIT 5')->fetchAll();
            $live['orders'] = $pdo->query('SELECT orderNo, status, total, createdAt FROM orders ORDER BY id DESC LIMIT 5')->fetchAll();
        }
        $step($count('menuItems') > 0, 'Starting data is loaded', $count('menuItems') . ' menu items, ' . $count('settings') . ' settings, ' . $count('users') . ' users', 'Import database.sql again to load the starting menu.');
        try {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO loginAttempts (email, ip, success) VALUES (?, ?, 0)')->execute(['connection-test', '0.0.0.0']);
            $pdo->rollBack();   // nothing is kept
            $step(true, 'The shop can save data', 'Test write worked and was undone.');
        } catch (PDOException $x) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $step(false, 'The shop can save data', $verbose ? $x->getMessage() : '', 'The database user needs permission to INSERT. In XAMPP the root user has it.');
        }
    }
}

$allOk = count(array_filter($steps, fn($s) => !$s[0])) === 0;
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Database connection test</title>
    <style>
        :root {
            color-scheme: light dark;
            --bg: #fbf5ea;
            --card: #fff;
            --ink: #2a1d12;
            --mut: #7a6652;
            --ln: #e5d7c0;
            --ok: #1d7a44;
            --bad: #c0392b;
            --tip: #9a6200
        }

        @media(prefers-color-scheme:dark) {
            :root {
                --bg: #14100d;
                --card: #1f1914;
                --ink: #fff1dc;
                --mut: #a8957f;
                --ln: #3a2f25;
                --ok: #3fbf6f;
                --bad: #ff8a7e;
                --tip: #ffc93c
            }
        }

        body {
            font-family: system-ui, Segoe UI, sans-serif;
            background: var(--bg);
            color: var(--ink);
            margin: 0;
            padding: 28px 16px
        }

        main {
            max-width: 760px;
            margin: auto
        }

        h1 {
            margin: 0 0 6px;
            font-size: 30px
        }

        .banner {
            border-radius: 18px;
            padding: 18px 22px;
            margin: 16px 0 22px;
            font-size: 22px;
            font-weight: 800
        }

        .banner.ok {
            background: color-mix(in srgb, var(--ok) 18%, transparent);
            color: var(--ok)
        }

        .banner.bad {
            background: color-mix(in srgb, var(--bad) 16%, transparent);
            color: var(--bad)
        }

        .row {
            background: var(--card);
            border: 1px solid var(--ln);
            border-radius: 14px;
            padding: 13px 17px;
            margin-bottom: 10px
        }

        .row b.s {
            margin-right: 6px
        }

        .d {
            color: var(--mut);
            font-size: 13.5px;
            margin-top: 4px;
            word-break: break-word
        }

        .t {
            color: var(--tip);
            font-size: 13.5px;
            margin-top: 6px
        }

        code {
            background: var(--ln);
            padding: 1px 6px;
            border-radius: 6px
        }

        a {
            color: var(--tip)
        }
    </style>
</head>

<body>
    <main>
        <h1>Database connection test</h1>
        <p style="color:var(--mut);margin:0">Lot's a Pizza · <?= $h(date('Y-m-d H:i')) ?></p>
        <div class="banner <?= $allOk ? 'ok' : 'bad' ?>"><?= $allOk ? '✔ CONNECTED. Your database is working.' : '✘ NOT CONNECTED yet. Fix the red lines below, then refresh this page.' ?></div>
        <?php foreach ($steps as [$ok, $title, $detail, $tip]): ?>
            <div class="row"><b class="s" style="color:var(--<?= $ok ? 'ok' : 'bad' ?>)"><?= $ok ? '✔' : '✘' ?></b><b><?= $h($title) ?></b>
                <?php if ($detail !== ''): ?><div class="d"><?= $h($detail) ?></div><?php endif; ?>
                <?php if (!$ok && $tip !== ''): ?><div class="t">How to fix: <?= $h($tip) ?></div><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if ($live): ?>
            <div class="row"><b>Live data in your database</b>
                <div class="d">To test: sign up on <a href="login.php">login.php</a>, then refresh this page. The new user should appear below. (Emails are partly hidden. This box shows only while APP_DEBUG is true.)</div>
                <div class="d" style="margin-top:10px"><?php foreach ($live['counts'] as $t => $n): ?><span style="margin-right:16px"><code><?= $h($t) ?></code> <b><?= (int)$n ?></b></span><?php endforeach; ?></div>
                <div class="d" style="margin-top:12px"><b>Newest 5 users</b></div>
                <?php if (!$live['users']): ?><div class="d">No users yet. Make the admin in <a href="setup.php">setup.php</a>, or sign up in login.php.</div><?php endif; ?>
                <?php foreach ($live['users'] as $u): ?><div class="d">#<?= (int)$u['id'] ?> · <?= $h($u['role']) ?> · <?= $h($u['name']) ?> · <?= $h(mask_email($u['email'])) ?> · <?= $h($u['status']) ?> · <?= $h($u['createdAt']) ?></div><?php endforeach; ?>
                <div class="d" style="margin-top:12px"><b>Newest 5 orders</b></div>
                <?php if (!$live['orders']): ?><div class="d">No orders yet.</div><?php endif; ?>
                <?php foreach ($live['orders'] as $o): ?><div class="d"><?= $h($o['orderNo']) ?> · <?= $h($o['status']) ?> · ₱<?= $h(number_format((float)$o['total'])) ?> · <?= $h($o['createdAt']) ?></div><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($others): ?>
            <div class="row"><b>Databases found on this MySQL server</b>
                <div class="d">Copy the exact name into <code>DB_NAME</code> in config.php:</div>
                <ul style="margin:8px 0 0;padding-left:20px"><?php foreach ($others as $d) if (!in_array($d, ['information_schema', 'performance_schema', 'mysql', 'sys', 'phpmyadmin'], true)) echo '<li><code>' . $h($d) . '</code></li>'; ?></ul>
            </div>
        <?php endif; ?>
        <?php if ($allOk): ?><p style="margin-top:20px">Next: <a href="setup.php">setup.php</a> (make your admin account) or <a href="login.php">login.php</a>.</p><?php endif; ?>
        <p style="color:var(--mut);font-size:13px;margin-top:26px">Settings live in <code>config.php</code>. When your site is online, set <code>APP_DEBUG</code> to false so this page hides the details.</p>
    </main>
</body>

</html>