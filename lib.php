<?php
require __DIR__ . '/config.php';
date_default_timezone_set(TZ);

/* If something crashes, show a short message. Never show the server's error details (they can include passwords). */
set_exception_handler(function ($e) {
    error_log((string)$e);
    http_response_code(500);
    $msg = $e instanceof PDOException
        ? 'The database is not connected. Open db_connect.php in your browser to see what to fix.'
        : 'Something went wrong. Please try again.';
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'api.php') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $msg]);
    } else {
        echo '<!doctype html><meta charset="utf-8"><body style="font-family:system-ui;padding:30px"><h2>' . htmlspecialchars($msg) . '</h2>';
    }
});
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

/* ---------- Database ---------- */
function db()
{
    static $p;
    if (!$p) {
        require_once __DIR__ . '/db_connect.php';   // the one place that connects to MySQL
        $p = db_connect();
    }
    return $p;
}
function q($sql, $a = [])
{
    $s = db()->prepare($sql);
    $s->execute($a);
    return $s;
}
function one($sql, $a = [])
{
    return q($sql, $a)->fetch() ?: null;
}
function all($sql, $a = [])
{
    return q($sql, $a)->fetchAll();
}
function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/* ---------- Auth ---------- */
function me()
{
    static $u = false;
    if ($u === false) {
        $u = !empty($_SESSION['uid']) ? one('SELECT id,role,name,email,phone,status FROM users WHERE id=?', [$_SESSION['uid']]) : null;
        if ($u && $u['status'] !== 'active') $u = null;
    }
    return $u;
}
function home_for($role)
{
    return ['customer' => 'customer.php', 'admin' => 'admin.php', 'staff' => 'staff.php', 'rider' => 'rider.php'][$role] ?? 'login.php';
}
function require_role(...$roles)
{
    $u = me();
    if (!$u) {
        header('Location: login.php');
        exit;
    }
    if (!in_array($u['role'], $roles, true)) {
        header('Location: ' . home_for($u['role']));
        exit;
    }
    return $u;
}
function csrf()
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

/* ---------- Settings ---------- */
function setting($k, $d = '')
{
    static $S = null;
    if ($S === null) $S = array_column(all('SELECT settingKey k, settingValue v FROM settings'), 'v', 'k');
    return $S[$k] ?? $d;
}
function set_setting($k, $v)
{
    q('INSERT INTO settings(settingKey,settingValue) VALUES(?,?) ON DUPLICATE KEY UPDATE settingValue=VALUES(settingValue)', [$k, (string)$v]);
}
function settings_js()
{
    return [
        'shop' => [(float)setting('shopLat', 13.2225), (float)setting('shopLng', 120.5964)],
        'radius' => (float)setting('radiusKm', 10),
        'base' => (float)setting('baseFee', 39),
        'baseKm' => (float)setting('baseKm', 2),
        'perKm' => (float)setting('perKm', 10),
        'freeOver' => (float)setting('freeOver', 500)
    ];
}
function shop_is_open()
{
    if (setting('shopOpen', '1') !== '1') return false;
    $now = date('H:i');
    $o = setting('openTime', '10:00');
    $c = setting('closeTime', '23:00');
    return $o <= $c ? ($now >= $o && $now < $c) : ($now >= $o || $now < $c);
}

/* ---------- Delivery math (same formulas as the old JS) ---------- */
function km_between($a, $b)
{
    $r = fn($x) => deg2rad($x);
    $d = $r($b[0] - $a[0]);
    $e = $r($b[1] - $a[1]);
    $h = sin($d / 2) ** 2 + cos($r($a[0])) * cos($r($b[0])) * sin($e / 2) ** 2;
    return 12742 * asin(sqrt($h));
}
function fee_for($d, $sub)
{
    if ($d > (float)setting('radiusKm', 10)) return null;
    if ($sub >= (float)setting('freeOver', 500)) return 0.0;
    return (float)setting('baseFee', 39) + max(0, ceil($d - (float)setting('baseKm', 2))) * (float)setting('perKm', 10);
}

/* ---------- Menu for the JS pages ---------- */
function menu_visual($name, $cat)
{
    $pz = [
        'Margherita' => ['#e63b2e'],
        'Pepperoni' => ['#c9301c', '#e63b2e'],
        'Hawaiian' => ['#f6d55c', '#f4a6a0'],
        'Four Cheese' => ['#fff0a8', '#ffe27a'],
        'Supreme' => ['#c9301c', '#2d7d3a', '#3b2a1a'],
        'BBQ Chicken' => ['#a4571d', '#e9d3a3']
    ];
    $em = ['Carbonara' => '🍝', 'Baked Lasagna' => '🍝', 'Garlic Bread' => '🥖', 'Chicken Wings' => '🍗', 'Fries' => '🍟', 'Iced Tea' => '🧋', 'Cola' => '🥤'];
    if ($cat === 'Pizza') return $pz[$name] ?? ['#e63b2e', '#c9301c'];
    if (isset($em[$name])) return $em[$name];
    return ['Pasta' => '🍝', 'Sides' => '🍟', 'Drinks' => '🥤', 'Combos' => '🍕'][$cat] ?? '🍽';
}
function menu_items_js()
{
    $rows = all('SELECT m.id,m.name,m.description,m.basePrice,m.photo,m.badge,m.isAvailable,c.name cat
                 FROM menuItems m JOIN categories c ON c.id=m.categoryId WHERE m.isHidden=0 ORDER BY c.sortOrder,m.sortOrder,m.id');
    $out = [];
    foreach ($rows as $i => $r) {
        $out[] = [
            'i' => $i,
            'id' => (int)$r['id'],
            'n' => $r['name'],
            'c' => $r['cat'],
            'p' => (float)$r['basePrice'],
            'd' => $r['description'],
            'v' => menu_visual($r['name'], $r['cat']),
            't' => $r['badge'] ?? '',
            'photo' => $r['photo'],
            'off' => !$r['isAvailable']
        ];
    }
    return $out;
}

/* ---------- Output helpers ---------- */
function jout($d, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail($msg, $code = 400)
{
    jout(['error' => $msg], $code);
}
function js_json($v)
{
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}
/* Prints the data the page scripts need. Call right before <script src="app.js"> */
function bootstrap_js($extra = [])
{
    $u = me();
    echo '<script>window.LP_SET=' . js_json(settings_js()) . ';window.LP_CSRF=' . js_json(csrf()) . ';window.LP_ME=' .
        js_json($u ? ['name' => $u['name'], 'email' => $u['email'], 'phone' => $u['phone'], 'role' => $u['role']] : null) . ';';
    foreach ($extra as $k => $v) echo 'window.LP_' . $k . '=' . js_json($v) . ';';
    echo '</script>';
}

/* ---------- Uploads ---------- */
function save_upload($field, $dir, $max = 5242880)
{
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
    $t = $_FILES[$field];
    if ($t['error'] !== UPLOAD_ERR_OK) fail('Upload failed. Try a smaller photo.');
    if ($t['size'] > $max) fail('The photo is too big (max 5 MB).');
    $info = @getimagesize($t['tmp_name']);
    if (!$info) fail('That file is not an image.');
    $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2]] ?? null;
    if (!$ext) fail('Use a JPG, PNG or WEBP photo.');
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($t['tmp_name'], $dir . '/' . $name)) fail('Could not save the photo.');
    return $name;
}

/* ---------- Orders ---------- */
function order_event($oid, $status, $by = null, $note = null)
{
    q('INSERT INTO orderEvents(orderId,status,byUserId,note) VALUES(?,?,?,?)', [$oid, $status, $by, $note]);
}

/* Staff order board data (used by staff.php and api.php) */
function board_data()
{
    $rows = all("SELECT o.*, u.name who, u.phone ph, ru.name riderName,
        TIMESTAMPDIFF(MINUTE,o.createdAt,NOW()) mins,
        (SELECT ru2.name FROM orderAssignments a JOIN users ru2 ON ru2.id=a.riderId WHERE a.orderId=o.id AND a.status='offered' ORDER BY a.id DESC LIMIT 1) offeredTo
        FROM orders o JOIN users u ON u.id=o.customerId LEFT JOIN users ru ON ru.id=o.riderId
        WHERE o.status IN ('needsReview','received','preparing','ready','onTheWay') ORDER BY o.createdAt");
    $ids = array_column($rows, 'id');
    $items = [];
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        foreach (all("SELECT orderId,qty,name FROM orderItems WHERE orderId IN ($in) ORDER BY id") as $r) $items[$r['orderId']][] = [(int)$r['qty'], $r['name']];
    }
    $orders = [];
    foreach ($rows as $o) {
        $col = ['needsReview' => 'review', 'received' => 'preparing', 'preparing' => 'preparing', 'ready' => 'ready', 'onTheWay' => 'out'][$o['status']];
        if ($o['status'] === 'ready' && ($o['offeredTo'] || $o['riderId'])) $col = 'out';
        $orders[] = [
            'id' => $o['orderNo'],
            'c' => $col,
            'st' => $o['status'],
            'm' => (int)$o['mins'],
            'why' => $o['reviewReason'],
            'who' => $o['who'],
            'ph' => $o['ph'],
            'addr' => $o['addrDetails'],
            'km' => (float)$o['distanceKm'],
            'items' => $items[$o['id']] ?? [],
            'total' => (float)$o['total'],
            'pay' => $o['paymentMethod'] === 'gcash' ? 'GCash' : 'Cash',
            'paid' => $o['paymentStatus'] === 'paid',
            'shot' => (bool)$o['gcashScreenshot'],
            'note' => $o['note'],
            'rider' => $o['riderName'],
            'offered' => $o['offeredTo']
        ];
    }
    $riders = all("SELECT u.id, u.name n, rp.ratingAvg r,
        (SELECT COUNT(*) FROM orders x WHERE x.riderId=u.id AND x.status IN ('ready','onTheWay'))
        + (SELECT COUNT(*) FROM orderAssignments a WHERE a.riderId=u.id AND a.status='offered') a
        FROM users u JOIN riderProfiles rp ON rp.userId=u.id WHERE u.role='rider' AND u.status='active' AND rp.isOnline=1 AND rp.locationAt > (NOW() - INTERVAL 3 MINUTE) ORDER BY u.name");
    foreach ($riders as &$r) {
        $r['id'] = (int)$r['id'];
        $r['r'] = (float)$r['r'];
        $r['a'] = (int)$r['a'];
    }
    return ['orders' => $orders, 'riders' => $riders, 'busy' => setting('busyMode') === '1'];
}

/* The one job the rider should see now. stage 0 = offered, 1 = accepted, 2 = picked up. */
function rider_job($uid)
{
    $o = one("SELECT o.* FROM orders o JOIN orderAssignments a ON a.orderId=o.id AND a.riderId=? AND a.status='offered' WHERE o.status='ready' ORDER BY a.id DESC LIMIT 1", [$uid]);
    $stage = 0;
    if (!$o) {
        $o = one("SELECT * FROM orders WHERE riderId=? AND status IN ('ready','onTheWay') ORDER BY id DESC LIMIT 1", [$uid]);
        $stage = $o && $o['status'] === 'onTheWay' ? 2 : 1;
    }
    if (!$o) return null;
    $c = one('SELECT name,phone FROM users WHERE id=?', [$o['customerId']]);
    $items = implode(', ', array_map(fn($r) => $r['qty'] . '× ' . $r['name'], all('SELECT qty,name FROM orderItems WHERE orderId=? ORDER BY id', [$o['id']])));
    $cod = $o['paymentMethod'] === 'cod' && $o['paymentStatus'] !== 'paid';
    return ['stage' => $stage, 'ord' => [
        'id' => $o['orderNo'],
        'home' => [(float)$o['addrLat'], (float)$o['addrLng']],
        'who' => $c['name'],
        'ph' => $c['phone'],
        'addr' => $o['addrDetails'] . ($o['note'] ? ' (' . $o['note'] . ')' : ''),
        'pay' => $cod ? 'cod' : 'gcash',
        'collect' => $cod ? (float)$o['total'] : 0,
        'fee' => (float)$o['deliveryFee'],
        'items' => $items
    ]];
}

function addr_list($uid)
{
    $rows = all('SELECT id,label,details,lat,lng,isDefault FROM customerAddresses WHERE userId=? ORDER BY isDefault DESC,id', [$uid]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'l' => $r['label'], 'd' => $r['details'], 'p' => [(float)$r['lat'], (float)$r['lng']]], $rows);
}
