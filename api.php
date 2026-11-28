<?php
require __DIR__ . '/lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST only', 405);
if (!hash_equals(csrf(), $_POST['csrf'] ?? '')) fail('Your session expired. Reload the page.', 403);

$act = $_POST['action'] ?? '';
$PUBLIC = ['login', 'register'];
$ROLES = [
    'customer' => ['save_address', 'delete_address', 'default_address', 'update_profile', 'quote', 'place_order', 'cancel_order', 'rate_order', 'order_status', 'upload_gcash'],
    'staff'    => ['board', 'st_busy', 'st_move', 'st_paid', 'st_reject', 'st_assign'],
    'rider'    => ['rider_online', 'rider_location', 'rider_state', 'rider_accept', 'rider_decline', 'rider_pickup', 'rider_deliver'],
    'admin'    => ['ad_flag', 'ad_settings', 'ad_item_toggle', 'ad_item_photo', 'ad_item_add', 'ad_promo_add', 'ad_promo_toggle', 'ad_rider', 'ad_staff_add', 'ad_staff_toggle', 'ad_staff_reset'],
];

try {
    if (!in_array($act, $PUBLIC, true)) {
        $u = me();
        if (!$u) fail('Please log in again.', 401);
        $ok = false;
        foreach ($ROLES as $role => $acts) {
            if (!in_array($act, $acts, true)) continue;
            // admin can do everything staff can
            if ($u['role'] === $role || ($role === 'staff' && $u['role'] === 'admin')) $ok = true;
        }
        if (!$ok) fail('Not allowed.', 403);
    }
    $fn = 'a_' . $act;
    if (!function_exists($fn)) fail('Unknown action.');
    $fn();
} catch (Throwable $e) {
    error_log($e);
    fail('Something went wrong. Please try again.', 500);
}

/* =========================================================
   LOGIN / SIGN UP / RIDER APPLICATION
   ========================================================= */
function valid_phone($p)
{
    return preg_match('/^09\d{9}$/', preg_replace('/\s/', '', $p));
}

function a_login()
{
    $e = strtolower(trim($_POST['email'] ?? ''));
    $p = $_POST['password'] ?? '';
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    q('DELETE FROM loginAttempts WHERE attemptedAt < (NOW() - INTERVAL 1 DAY)');
    $n = one('SELECT COUNT(*) c FROM loginAttempts WHERE success=0 AND attemptedAt > (NOW() - INTERVAL 15 MINUTE) AND (email=? OR ip=?)', [$e, $ip])['c'];
    if ($n >= 8) fail('Too many tries. Wait 15 minutes, then try again.', 429);
    $u = one('SELECT * FROM users WHERE email=?', [$e]);
    $ok = $u && password_verify($p, $u['passwordHash']);
    q('INSERT INTO loginAttempts(email,ip,success) VALUES(?,?,?)', [$e, $ip, $ok ? 1 : 0]);
    if (!$ok) fail('Wrong email or password.');
    if ($u['status'] === 'pending') fail('Your rider application is still being reviewed.');
    if ($u['status'] === 'rejected') fail('Your rider application was not approved.');
    if ($u['status'] === 'disabled') fail('This account is disabled. Please contact the shop.');
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    q('UPDATE users SET lastLoginAt=NOW() WHERE id=?', [$u['id']]);
    jout(['ok' => 1, 'name' => $u['name'], 'role' => $u['role'], 'url' => home_for($u['role'])]);
}

function a_register()
{
    $mode = ($_POST['mode'] ?? '') === 'rider' ? 'rider' : 'customer';
    $e = strtolower(trim($_POST['email'] ?? ''));
    $p = $_POST['password'] ?? '';
    $name = trim($_POST['name'] ?? '');
    $phone = preg_replace('/\s/', '', $_POST['phone'] ?? '');
    if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($p) < 6) fail('Enter a valid email and a password of at least 6 characters.');
    if ($name === '' || mb_strlen($name) > 100) fail('Enter your full name.');
    if (!valid_phone($phone)) fail('Enter a valid phone number, like 0917 123 4567.');
    if (empty($_POST['privacy'])) fail('Please agree to the privacy notice.');
    if (one('SELECT id FROM users WHERE email=?', [$e])) fail('This email already has an account. Log in instead.');

    $plate = trim($_POST['plate'] ?? '');
    $idFile = $licFile = null;
    if ($mode === 'rider') {
        if ($plate === '' || mb_strlen($plate) > 20) fail('Add your plate number, ID photo and license photo.');
        $idFile = save_upload('idphoto', __DIR__ . '/private/riders');
        $licFile = save_upload('license', __DIR__ . '/private/riders');
        if (!$idFile || !$licFile) fail('Add your plate number, ID photo and license photo.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    q(
        'INSERT INTO users(role,name,email,phone,passwordHash,status,privacyAcceptedAt) VALUES(?,?,?,?,?,?,NOW())',
        [$mode, $name, $e, $phone, password_hash($p, PASSWORD_DEFAULT), $mode === 'rider' ? 'pending' : 'active']
    );
    $uid = (int)$pdo->lastInsertId();
    if ($mode === 'rider') {
        $veh = ($_POST['vehicle'] ?? '') === 'Bicycle' ? 'bicycle' : 'motorcycle';
        q('INSERT INTO riderProfiles(userId,vehicle,plate,idPhoto,licensePhoto) VALUES(?,?,?,?,?)', [$uid, $veh, $plate, $idFile, $licFile]);
        $pdo->commit();
        jout(['ok' => 1, 'pending' => 1, 'msg' => 'Application sent. The shop will review it. You can log in once it is approved.']);
    }
    $pdo->commit();
    session_regenerate_id(true);
    $_SESSION['uid'] = $uid;
    jout(['ok' => 1, 'name' => $name, 'role' => 'customer', 'url' => 'customer.php']);
}

/* =========================================================
   CUSTOMER
   ========================================================= */
function a_update_profile()
{
    $u = me();
    $name = trim($_POST['name'] ?? '');
    $phone = preg_replace('/\s/', '', $_POST['phone'] ?? '');
    if ($name === '' || mb_strlen($name) > 100) fail('Enter your full name.');
    if (!valid_phone($phone)) fail('Enter a valid phone number, like 0917 123 4567.');
    q('UPDATE users SET name=?, phone=? WHERE id=?', [$name, $phone, $u['id']]);
    jout(['ok' => 1]);
}


function a_save_address()
{
    $u = me();
    $label = trim($_POST['label'] ?? '') ?: 'Home';
    $det = trim($_POST['details'] ?? '');
    $lat = (float)($_POST['lat'] ?? 0);
    $lng = (float)($_POST['lng'] ?? 0);
    if ($det === '') fail('Add your house number or landmark.');
    if (!$lat || !$lng || abs($lat) > 90 || abs($lng) > 180) fail('Tap the map or search to place your pin.');
    if (km_between(settings_js()['shop'], [$lat, $lng]) > (float)setting('radiusKm', 10)) fail('That pin is outside our delivery area.');
    $first = !one('SELECT id FROM customerAddresses WHERE userId=?', [$u['id']]);
    q(
        'INSERT INTO customerAddresses(userId,label,details,lat,lng,isDefault) VALUES(?,?,?,?,?,?)',
        [$u['id'], mb_substr($label, 0, 40), mb_substr($det, 0, 255), $lat, $lng, $first ? 1 : 0]
    );
    jout(['ok' => 1, 'locs' => addr_list($u['id'])]);
}

function a_delete_address()
{
    $u = me();
    q('DELETE FROM customerAddresses WHERE id=? AND userId=?', [(int)$_POST['id'], $u['id']]);
    if (!one('SELECT id FROM customerAddresses WHERE userId=? AND isDefault=1', [$u['id']])) {
        q('UPDATE customerAddresses SET isDefault=1 WHERE userId=? ORDER BY id LIMIT 1', [$u['id']]);
    }
    jout(['ok' => 1, 'locs' => addr_list($u['id'])]);
}

function a_default_address()
{
    $u = me();
    $a = one('SELECT id FROM customerAddresses WHERE id=? AND userId=?', [(int)$_POST['id'], $u['id']]);
    if (!$a) fail('Address not found.');
    q('UPDATE customerAddresses SET isDefault=(id=?) WHERE userId=?', [$a['id'], $u['id']]);
    jout(['ok' => 1, 'locs' => addr_list($u['id'])]);
}

/* Server-side price. The browser's numbers are never trusted. */
function build_quote($items, $addr, $code)
{
    $lines = [];
    $sub = 0.0;
    foreach ($items as $it) {
        $qty = (int)($it['qty'] ?? 0);
        if ($qty < 1 || $qty > 50) continue;
        $m = one('SELECT id,name,basePrice,isAvailable,isHidden FROM menuItems WHERE id=?', [(int)($it['id'] ?? 0)]);
        if (!$m || $m['isHidden']) return ['error' => 'An item in your cart is no longer on the menu.'];
        if (!$m['isAvailable']) return ['error' => $m['name'] . ' is sold out.'];
        $lines[] = ['id' => (int)$m['id'], 'name' => $m['name'], 'price' => (float)$m['basePrice'], 'qty' => $qty];
        $sub += $m['basePrice'] * $qty;
    }
    if (!$lines) return ['error' => 'Your cart is empty.'];
    $d = km_between(settings_js()['shop'], [(float)$addr['lat'], (float)$addr['lng']]);
    $fee = fee_for($d, $sub);
    if ($fee === null) return ['error' => sprintf('Sorry, %.1f km is outside our %s km delivery area.', $d, (string)(float)setting('radiusKm', 10))];
    $disc = 0.0;
    $promo = null;
    $code = strtoupper(trim($code));
    if ($code !== '') {
        $p = one('SELECT * FROM promoCodes WHERE code=? AND isActive=1', [$code]);
        $now = date('Y-m-d H:i:s');
        if (!$p || ($p['startsAt'] && $p['startsAt'] > $now) || ($p['expiresAt'] && $p['expiresAt'] < $now)) return ['error' => 'That promo code is not valid.'];
        if ($sub < (float)$p['minOrder']) return ['error' => 'This code needs a minimum order of ₱' . number_format($p['minOrder']) . '.'];
        if ($p['maxUses'] !== null && $p['usedCount'] >= $p['maxUses']) return ['error' => 'This promo code has been used up.'];
        $disc = $p['type'] === 'percent' ? round($sub * $p['value'] / 100, 2) : min($sub, (float)$p['value']);
        $promo = $p;
    }
    return ['lines' => $lines, 'sub' => $sub, 'dist' => $d, 'fee' => (float)$fee, 'disc' => $disc, 'total' => max(0, $sub + $fee - $disc), 'promo' => $promo];
}

function quote_input($uid)
{
    $items = json_decode($_POST['items'] ?? '[]', true) ?: [];
    $addr = one('SELECT * FROM customerAddresses WHERE id=? AND userId=?', [(int)($_POST['addressId'] ?? 0), $uid]);
    if (!$addr) return [null, ['error' => 'Choose a delivery location first.']];
    return [$addr, build_quote($items, $addr, $_POST['promo'] ?? '')];
}

function a_quote()
{
    $u = me();
    [$addr, $Q] = quote_input($u['id']);
    if (isset($Q['error'])) jout(['ok' => 0, 'error' => $Q['error']]);
    jout(['ok' => 1, 'sub' => $Q['sub'], 'fee' => $Q['fee'], 'disc' => $Q['disc'], 'total' => $Q['total'], 'dist' => round($Q['dist'], 1)]);
}

function a_place_order()
{
    $u = me();
    if (!shop_is_open()) fail('The shop is closed right now. Opening hours: ' . setting('openTime', '10:00') . ' to ' . setting('closeTime', '23:00') . '.');
    [$addr, $Q] = quote_input($u['id']);
    if (isset($Q['error'])) fail($Q['error']);
    $pay = ($_POST['payment'] ?? '') === 'gcash' ? 'gcash' : 'cod';
    if ($pay === 'gcash' && trim(setting('gcashNumber')) === '') fail('GCash is not available right now. Choose cash on delivery.');

    // Should the shop look at this order before cooking?
    $usr = one('SELECT strikes FROM users WHERE id=?', [$u['id']]);
    $delivered = one("SELECT COUNT(*) c FROM orders WHERE customerId=? AND status='delivered'", [$u['id']])['c'];
    $preparing = one("SELECT COUNT(*) c FROM orders WHERE status IN ('received','preparing')")['c'];
    $why = null;
    if (setting('busyMode') === '1') $why = 'Shop is in busy mode';
    elseif (setting('autoAccept', '1') !== '1') $why = 'Auto-accept is off';
    elseif ($preparing >= (int)setting('busyThreshold', 10)) $why = 'Kitchen is busy';
    elseif ($usr['strikes'] >= 2) $why = 'Customer has refused orders before';
    elseif ($pay === 'cod' && $delivered == 0 && $Q['total'] > (float)setting('codLimitNew', 1000)) $why = 'New customer over the COD limit';
    if ($pay === 'gcash') $why = $why ?: 'GCash payment not confirmed yet';

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $promoId = null;
        if ($Q['promo']) {
            $r = q('UPDATE promoCodes SET usedCount=usedCount+1 WHERE id=? AND (maxUses IS NULL OR usedCount<maxUses)', [$Q['promo']['id']]);
            if ($r->rowCount() !== 1) {
                $pdo->rollBack();
                fail('This promo code has been used up.');
            }
            $promoId = (int)$Q['promo']['id'];
        }
        q(
            'INSERT INTO orders(orderNo,customerId,status,reviewReason,addrLabel,addrDetails,addrLat,addrLng,distanceKm,subtotal,deliveryFee,discount,total,promoId,paymentMethod,paymentStatus,note,deliveryCode)
           VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                'T' . bin2hex(random_bytes(5)),
                $u['id'],
                $why ? 'needsReview' : 'received',
                $why,
                $addr['label'],
                $addr['details'],
                $addr['lat'],
                $addr['lng'],
                round($Q['dist'], 2),
                $Q['sub'],
                $Q['fee'],
                $Q['disc'],
                $Q['total'],
                $promoId,
                $pay,
                $pay === 'gcash' ? 'waiting' : 'unpaid',
                mb_substr(trim($_POST['note'] ?? ''), 0, 255) ?: null,
                str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT)
            ]
        );
        $oid = (int)$pdo->lastInsertId();
        q('UPDATE orders SET orderNo=? WHERE id=?', ['LP' . (1000 + $oid), $oid]);
        foreach ($Q['lines'] as $l) {
            q('INSERT INTO orderItems(orderId,itemId,name,unitPrice,qty) VALUES(?,?,?,?,?)', [$oid, $l['id'], $l['name'], $l['price'], $l['qty']]);
        }
        order_event($oid, $why ? 'needsReview' : 'received', $u['id'], $why);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    jout(['ok' => 1, 'orderNo' => 'LP' . (1000 + $oid), 'gcash' => $pay === 'gcash']);
}

function own_order($uid)
{
    $o = one('SELECT * FROM orders WHERE orderNo=? AND customerId=?', [$_POST['orderNo'] ?? '', $uid]);
    if (!$o) fail('Order not found.', 404);
    return $o;
}

function a_cancel_order()
{
    $u = me();
    $o = own_order($u['id']);
    $r = q("UPDATE orders SET status='cancelled', cancelledBy='customer', cancelReason='Cancelled by customer', paymentStatus=IF(paymentStatus='paid','refunded',paymentStatus)
            WHERE id=? AND status IN ('received','needsReview')", [$o['id']]);
    if ($r->rowCount() !== 1) fail('This order is already being prepared, so it can no longer be cancelled. Please call the shop.');
    if ($o['promoId']) q('UPDATE promoCodes SET usedCount=GREATEST(usedCount-1,0) WHERE id=?', [$o['promoId']]);
    order_event($o['id'], 'cancelled', $u['id'], 'Cancelled by customer');
    jout(['ok' => 1]);
}

function a_upload_gcash()
{
    $u = me();
    $o = own_order($u['id']);
    if ($o['paymentMethod'] !== 'gcash' || $o['paymentStatus'] === 'paid') fail('No payment is needed for this order.');
    $f = save_upload('shot', __DIR__ . '/private/gcash');
    if (!$f) fail('Choose your GCash screenshot first.');
    q('UPDATE orders SET gcashScreenshot=? WHERE id=?', [$f, $o['id']]);
    order_event($o['id'], 'gcashScreenshot', $u['id'], 'Customer uploaded a GCash screenshot');
    jout(['ok' => 1]);
}

function a_rate_order()
{
    $u = me();
    $o = own_order($u['id']);
    if ($o['status'] !== 'delivered') fail('You can rate an order after it is delivered.');
    if (one('SELECT id FROM orderRatings WHERE orderId=?', [$o['id']])) fail('You already rated this order.');
    $food = (int)($_POST['food'] ?? 0);
    $rid = (int)($_POST['rider'] ?? 0);
    if ($food < 1 || $food > 5) fail('Tap the stars to rate the food.');
    if ($rid && ($rid < 1 || $rid > 5)) fail('Invalid rider rating.');
    q(
        'INSERT INTO orderRatings(orderId,customerId,riderId,foodRating,foodComment,riderRating,riderComment) VALUES(?,?,?,?,?,?,?)',
        [$o['id'], $u['id'], $o['riderId'], $food, mb_substr(trim($_POST['comment'] ?? ''), 0, 255) ?: null, $rid ?: null, null]
    );
    if ($o['riderId'] && $rid) {
        q('UPDATE riderProfiles SET ratingAvg=((ratingAvg*ratingCount)+?)/(ratingCount+1), ratingCount=ratingCount+1 WHERE userId=?', [$rid, $o['riderId']]);
    }
    jout(['ok' => 1]);
}

/* Customer page asks this every few seconds: has the status moved, where is the rider? */
function a_order_status()
{
    $u = me();
    $o = own_order($u['id']);
    $pos = null;
    if ($o['status'] === 'onTheWay' && $o['riderId']) {
        $r = one('SELECT lat,lng FROM riderProfiles WHERE userId=? AND lat IS NOT NULL', [$o['riderId']]);
        if ($r) $pos = [(float)$r['lat'], (float)$r['lng']];
    }
    jout(['status' => $o['status'], 'pos' => $pos]);
}

/* =========================================================
   STAFF ORDER BOARD
   ========================================================= */
function a_board()
{
    jout(board_data());
}

function staff_order()
{
    $o = one('SELECT * FROM orders WHERE orderNo=?', [$_POST['orderNo'] ?? '']);
    if (!$o) fail('Order not found.', 404);
    return $o;
}

function a_st_busy()
{
    set_setting('busyMode', empty($_POST['on']) ? '0' : '1');
    jout(['ok' => 1]);
}

function a_st_move()
{
    $u = me();
    $o = staff_order();
    $to = $_POST['to'] ?? '';
    if ($to === 'preparing') {
        if ($o['paymentMethod'] === 'gcash' && $o['paymentStatus'] !== 'paid') fail('Mark the GCash payment as paid first.');
        $r = q("UPDATE orders SET status='preparing', reviewReason=NULL, acceptedAt=IFNULL(acceptedAt,NOW()) WHERE id=? AND status IN ('needsReview','received')", [$o['id']]);
    } elseif ($to === 'ready') {
        $r = q("UPDATE orders SET status='ready', readyAt=NOW() WHERE id=? AND status IN ('received','preparing')", [$o['id']]);
    } else fail('Unknown step.');
    if ($r->rowCount() !== 1) fail('That order already moved. The board was refreshed.');
    order_event($o['id'], $to, $u['id']);
    jout(['ok' => 1]);
}

function a_st_paid()
{
    $u = me();
    $o = staff_order();
    if ($o['paymentMethod'] !== 'gcash') fail('This is a cash order.');
    q("UPDATE orders SET paymentStatus='paid', reviewReason=IF(status='needsReview','Payment confirmed. Ready to accept',reviewReason) WHERE id=?", [$o['id']]);
    order_event($o['id'], 'paid', $u['id'], 'GCash payment confirmed');
    jout(['ok' => 1]);
}

function a_st_reject()
{
    $u = me();
    $o = staff_order();
    $r = q("UPDATE orders SET status='rejected', cancelledBy=?, cancelReason=?, paymentStatus=IF(paymentStatus='paid','refunded',paymentStatus)
            WHERE id=? AND status IN ('needsReview','received','preparing')", [$u['role'], mb_substr(trim($_POST['reason'] ?? '') ?: 'Rejected by the shop', 0, 255), $o['id']]);
    if ($r->rowCount() !== 1) fail('This order can no longer be rejected.');
    if ($o['promoId']) q('UPDATE promoCodes SET usedCount=GREATEST(usedCount-1,0) WHERE id=?', [$o['promoId']]);
    order_event($o['id'], 'rejected', $u['id'], $_POST['reason'] ?? null);
    jout(['ok' => 1]);
}

function a_st_assign()
{
    $u = me();
    $o = staff_order();
    $rid = (int)($_POST['riderId'] ?? 0);
    $rd = one("SELECT u.id FROM users u JOIN riderProfiles rp ON rp.userId=u.id WHERE u.id=? AND u.role='rider' AND u.status='active' AND rp.isOnline=1 AND rp.locationAt > (NOW() - INTERVAL 3 MINUTE)", [$rid]);
    if (!$rd) fail('That rider is not online.');
    if ($o['status'] !== 'ready') fail('Mark the order as ready first.');
    $pdo = db();
    $pdo->beginTransaction();
    q("UPDATE orderAssignments SET status='cancelled', respondedAt=NOW() WHERE orderId=? AND status='offered'", [$o['id']]);
    q('INSERT INTO orderAssignments(orderId,riderId,assignedBy) VALUES(?,?,?)', [$o['id'], $rid, $u['id']]);
    q('UPDATE orders SET riderId=NULL WHERE id=?', [$o['id']]);
    order_event($o['id'], 'riderOffered', $u['id']);
    $pdo->commit();
    jout(['ok' => 1]);
}

/* =========================================================
   RIDER
   ========================================================= */
function a_rider_online()
{
    $u = me();
    q('UPDATE riderProfiles SET isOnline=? WHERE userId=?', [empty($_POST['on']) ? 0 : 1, $u['id']]);
    jout(['ok' => 1]);
}

function a_rider_location()
{
    $u = me();
    $lat = (float)($_POST['lat'] ?? 0);
    $lng = (float)($_POST['lng'] ?? 0);
    if (!$lat || !$lng || abs($lat) > 90 || abs($lng) > 180) fail('Bad location.');
    q('UPDATE riderProfiles SET lat=?, lng=?, locationAt=NOW() WHERE userId=?', [$lat, $lng, $u['id']]);
    $act = one("SELECT id FROM orders WHERE riderId=? AND status='onTheWay'", [$u['id']]);
    if ($act) q('INSERT INTO riderLocations(riderId,orderId,lat,lng) VALUES(?,?,?,?)', [$u['id'], $act['id'], $lat, $lng]);
    if (random_int(1, 50) === 1) q('DELETE FROM riderLocations WHERE recordedAt < (NOW() - INTERVAL 2 DAY)');
    jout(['ok' => 1]);
}

function a_rider_state()
{
    $u = me();
    $j = rider_job($u['id']);
    $d = one("SELECT COUNT(*) n, IFNULL(SUM(deliveryFee),0) s FROM orders WHERE riderId=? AND status='delivered' AND deliveredAt>=CURDATE()", [$u['id']]);
    jout(['job' => $j, 'today' => (float)$d['s'], 'trips' => (int)$d['n']]);
}

function rider_order($stageOk)
{
    $u = me();
    $j = rider_job($u['id']);
    if (!$j || !in_array($j['stage'], $stageOk, true)) fail('This delivery is no longer yours.');
    return [$u, one('SELECT * FROM orders WHERE orderNo=?', [$j['ord']['id']])];
}
function a_rider_accept()
{
    [$u, $o] = rider_order([0]);
    $pdo = db();
    $pdo->beginTransaction();
    $r = q("UPDATE orders SET riderId=? WHERE id=? AND status='ready' AND riderId IS NULL", [$u['id'], $o['id']]);
    if ($r->rowCount() !== 1) {
        $pdo->rollBack();
        fail('This delivery was taken by someone else.');
    }
    q("UPDATE orderAssignments SET status='accepted', respondedAt=NOW() WHERE orderId=? AND riderId=? AND status='offered'", [$o['id'], $u['id']]);
    order_event($o['id'], 'riderAccepted', $u['id']);
    $pdo->commit();
    jout(['ok' => 1]);
}
function a_rider_decline()
{
    [$u, $o] = rider_order([0]);
    q(
        "UPDATE orderAssignments SET status='declined', declineReason=?, respondedAt=NOW() WHERE orderId=? AND riderId=? AND status='offered'",
        [mb_substr($_POST['reason'] ?? '', 0, 120), $o['id'], $u['id']]
    );
    order_event($o['id'], 'riderDeclined', $u['id'], $_POST['reason'] ?? null);
    jout(['ok' => 1]);
}
function a_rider_pickup()
{
    [$u, $o] = rider_order([1]);
    q("UPDATE orders SET status='onTheWay', pickedUpAt=NOW() WHERE id=? AND riderId=? AND status='ready'", [$o['id'], $u['id']]);
    order_event($o['id'], 'onTheWay', $u['id']);
    jout(['ok' => 1]);
}
function a_rider_deliver()
{
    [$u, $o] = rider_order([2]);
    if (!hash_equals($o['deliveryCode'], trim($_POST['code'] ?? ''))) fail('Wrong code. Ask the customer for the 4-digit code.');
    q("UPDATE orders SET status='delivered', deliveredAt=NOW(), paymentStatus='paid' WHERE id=? AND status='onTheWay'", [$o['id']]);
    order_event($o['id'], 'delivered', $u['id']);
    jout(['ok' => 1, 'fee' => (float)$o['deliveryFee']]);
}

/* =========================================================
   ADMIN
   ========================================================= */
function a_ad_flag()
{
    $k = $_POST['key'] ?? '';
    if (!in_array($k, ['shopOpen', 'busyMode', 'autoAccept'], true)) fail('Unknown setting.');
    set_setting($k, empty($_POST['on']) ? '0' : '1');
    jout(['ok' => 1]);
}

function a_ad_settings()
{
    $num = function ($k, $min, $max) {
        $v = $_POST[$k] ?? '';
        if (!is_numeric($v) || $v < $min || $v > $max) fail("Check the value for $k.");
        return $v;
    };
    foreach (['openTime', 'closeTime'] as $k) if (!preg_match('/^\d\d:\d\d$/', $_POST[$k] ?? '')) fail('Enter the opening and closing time.');
    set_setting('openTime', $_POST['openTime']);
    set_setting('closeTime', $_POST['closeTime']);
    set_setting('radiusKm', $num('radiusKm', 1, 100));
    set_setting('freeOver', $num('freeOver', 0, 100000));
    set_setting('baseFee', $num('baseFee', 0, 10000));
    set_setting('perKm', $num('perKm', 0, 1000));
    set_setting('busyThreshold', $num('busyThreshold', 1, 500));
    set_setting('codLimitNew', $num('codLimitNew', 0, 100000));
    $g = preg_replace('/\s/', '', $_POST['gcashNumber'] ?? '');
    if ($g !== '' && !valid_phone($g)) fail('Enter a valid GCash number, like 09171234567.');
    set_setting('gcashNumber', $g);
    $lat = (float)($_POST['shopLat'] ?? 0);
    $lng = (float)($_POST['shopLng'] ?? 0);
    if ($lat && $lng && abs($lat) <= 90 && abs($lng) <= 180) {
        set_setting('shopLat', $lat);
        set_setting('shopLng', $lng);
    }
    $qr = save_upload('gcashQr', __DIR__ . '/uploads');
    if ($qr) set_setting('gcashQr', 'uploads/' . $qr);
    jout(['ok' => 1]);
}

function a_ad_item_toggle()
{
    q('UPDATE menuItems SET isAvailable=? WHERE id=?', [empty($_POST['on']) ? 0 : 1, (int)$_POST['id']]);
    jout(['ok' => 1]);
}

function a_ad_item_photo()
{
    $id = (int)$_POST['id'];
    $m = one('SELECT photo FROM menuItems WHERE id=?', [$id]);
    if (!$m) fail('Item not found.');
    $new = null;
    if (empty($_POST['remove'])) {
        $f = save_upload('photo', __DIR__ . '/uploads/menu');
        if (!$f) fail('Choose a photo first.');
        $new = 'uploads/menu/' . $f;
    }
    q('UPDATE menuItems SET photo=? WHERE id=?', [$new, $id]);
    if ($m['photo'] && strpos($m['photo'], 'uploads/menu/') === 0) @unlink(__DIR__ . '/' . $m['photo']);
    jout(['ok' => 1, 'photo' => $new]);
}

function a_ad_item_add()
{
    $name = trim($_POST['name'] ?? '');
    $price = $_POST['price'] ?? '';
    if ($name === '' || mb_strlen($name) > 80) fail('Enter the item name.');
    if (!is_numeric($price) || $price <= 0 || $price > 100000) fail('Enter a price.');
    $cat = one('SELECT id FROM categories WHERE name=?', [$_POST['category'] ?? '']);
    if (!$cat) fail('Choose a category.');
    if (one('SELECT id FROM menuItems WHERE name=?', [$name])) fail('An item with this name already exists.');
    $f = save_upload('photo', __DIR__ . '/uploads/menu');
    q(
        'INSERT INTO menuItems(categoryId,name,description,basePrice,photo,sortOrder) VALUES(?,?,?,?,?,99)',
        [$cat['id'], $name, mb_substr(trim($_POST['description'] ?? ''), 0, 255), $price, $f ? 'uploads/menu/' . $f : null]
    );
    jout(['ok' => 1]);
}

function a_ad_promo_add()
{
    $code = strtoupper(trim($_POST['code'] ?? ''));
    $type = ($_POST['type'] ?? '') === 'fixed' ? 'fixed' : 'percent';
    $val = $_POST['value'] ?? '';
    if (!preg_match('/^[A-Z0-9]{3,30}$/', $code)) fail('Code: 3 to 30 letters or numbers.');
    if (!is_numeric($val) || $val <= 0 || ($type === 'percent' && $val > 100)) fail('Enter a valid discount.');
    if (one('SELECT id FROM promoCodes WHERE code=?', [$code])) fail('That code already exists.');
    q('INSERT INTO promoCodes(code,type,value,minOrder) VALUES(?,?,?,?)', [$code, $type, $val, max(0, (float)($_POST['minOrder'] ?? 0))]);
    jout(['ok' => 1]);
}
function a_ad_promo_toggle()
{
    q('UPDATE promoCodes SET isActive=? WHERE id=?', [empty($_POST['on']) ? 0 : 1, (int)$_POST['id']]);
    jout(['ok' => 1]);
}

function a_ad_rider()
{
    $u = me();
    $id = (int)$_POST['id'];
    $do = $_POST['do'] ?? '';
    $r = one("SELECT id FROM users WHERE id=? AND role='rider'", [$id]);
    if (!$r) fail('Rider not found.');
    if ($do === 'approve') {
        q("UPDATE users SET status='active' WHERE id=?", [$id]);
        q('UPDATE riderProfiles SET approvedBy=?, approvedAt=NOW(), rejectReason=NULL WHERE userId=?', [$u['id'], $id]);
    } elseif ($do === 'reject') {
        q("UPDATE users SET status='rejected' WHERE id=?", [$id]);
        q('UPDATE riderProfiles SET rejectReason=? WHERE userId=?', [mb_substr(trim($_POST['reason'] ?? ''), 0, 255) ?: null, $id]);
    } elseif ($do === 'disable') {
        q("UPDATE users SET status='disabled' WHERE id=?", [$id]);
        q('UPDATE riderProfiles SET isOnline=0 WHERE userId=?', [$id]);
    } elseif ($do === 'enable') {
        q("UPDATE users SET status='active' WHERE id=?", [$id]);
    } else fail('Unknown step.');
    jout(['ok' => 1]);
}

function a_ad_staff_add()
{
    $name = trim($_POST['name'] ?? '');
    $e = strtolower(trim($_POST['email'] ?? ''));
    $p = $_POST['password'] ?? '';
    if ($name === '') fail('Enter the full name.');
    if (!filter_var($e, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email.');
    if (strlen($p) < 8) fail('The temporary password needs at least 8 characters.');
    if (one('SELECT id FROM users WHERE email=?', [$e])) fail('This email already has an account.');
    q(
        "INSERT INTO users(role,name,email,phone,passwordHash,status) VALUES('staff',?,?,?,?,'active')",
        [$name, $e, preg_replace('/\s/', '', $_POST['phone'] ?? ''), password_hash($p, PASSWORD_DEFAULT)]
    );
    jout(['ok' => 1]);
}
function a_ad_staff_toggle()
{
    $s = one("SELECT id,status FROM users WHERE id=? AND role='staff'", [(int)$_POST['id']]);
    if (!$s) fail('Staff not found.');
    q('UPDATE users SET status=? WHERE id=?', [$s['status'] === 'active' ? 'disabled' : 'active', $s['id']]);
    jout(['ok' => 1]);
}
function a_ad_staff_reset()
{
    $s = one("SELECT id FROM users WHERE id=? AND role='staff'", [(int)$_POST['id']]);
    if (!$s) fail('Staff not found.');
    $tmp = substr(strtr(base64_encode(random_bytes(9)), '+/=', 'abc'), 0, 10);
    q('UPDATE users SET passwordHash=? WHERE id=?', [password_hash($tmp, PASSWORD_DEFAULT), $s['id']]);
    jout(['ok' => 1, 'temp' => $tmp]);
}
