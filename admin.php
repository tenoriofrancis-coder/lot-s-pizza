<?php
require __DIR__ . '/lib.php';
$u = require_role('admin');

/* ---- Orders backup (CSV) ---- */
if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="lots-a-pizza-orders-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Order', 'Date', 'Customer', 'Status', 'Payment', 'Paid', 'Subtotal', 'Delivery', 'Discount', 'Total', 'Address']);
    $safe = fn($v) => (is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) ? "'" . $v : $v; // stop spreadsheet formulas
    foreach (all('SELECT o.*, u.name FROM orders o JOIN users u ON u.id=o.customerId ORDER BY o.id DESC') as $o) {
        fputcsv($out, array_map($safe, [$o['orderNo'], $o['createdAt'], $o['name'], $o['status'], $o['paymentMethod'], $o['paymentStatus'], $o['subtotal'], $o['deliveryFee'], $o['discount'], $o['total'], $o['addrDetails']]));
    }
    exit;
}

/* ---- Overview numbers ---- */
$salesToday = (float)one("SELECT IFNULL(SUM(total),0) s FROM orders WHERE status='delivered' AND deliveredAt >= CURDATE()")['s'];
$ordersToday = (int)one('SELECT COUNT(*) n FROM orders WHERE createdAt >= CURDATE()')['n'];
$ridersOnline = (int)one("SELECT COUNT(*) n FROM riderProfiles rp JOIN users u ON u.id=rp.userId WHERE u.status='active' AND rp.isOnline=1 AND rp.locationAt > (NOW() - INTERVAL 3 MINUTE)")['n'];
$pending = all("SELECT u.id,u.name,u.phone,u.createdAt,rp.vehicle,rp.plate FROM users u JOIN riderProfiles rp ON rp.userId=u.id WHERE u.role='rider' AND u.status='pending' ORDER BY u.id");
$report = all("SELECT DATE(createdAt) d, COUNT(*) n, SUM(IF(status='delivered',total,0)) sales, SUM(IF(status='delivered',deliveryFee,0)) fees, SUM(status IN ('cancelled','rejected')) canc
               FROM orders WHERE createdAt >= (CURDATE() - INTERVAL 6 DAY) GROUP BY DATE(createdAt) ORDER BY d DESC");
$riders = all("SELECT u.id,u.name,u.phone,u.status,rp.vehicle,rp.plate,rp.ratingAvg,rp.isOnline,(rp.locationAt > (NOW() - INTERVAL 3 MINUTE)) fresh,
               (SELECT COUNT(*) FROM orders x WHERE x.riderId=u.id AND x.status='delivered') trips,
               (SELECT COUNT(*) FROM orders x WHERE x.riderId=u.id AND x.status IN ('ready','onTheWay')) active
               FROM users u JOIN riderProfiles rp ON rp.userId=u.id WHERE u.role='rider' AND u.status IN ('active','disabled') ORDER BY u.name");
$staff = all("SELECT id,name,email,status FROM users WHERE role='staff' ORDER BY name");
$promos = all('SELECT id,code,type,value,minOrder,usedCount,maxUses,isActive FROM promoCodes ORDER BY id');
$cats = all('SELECT name FROM categories ORDER BY sortOrder');
$menu = [];
foreach (all('SELECT m.id,m.name,m.basePrice,m.photo,m.isAvailable,c.name cat FROM menuItems m JOIN categories c ON c.id=m.categoryId ORDER BY c.sortOrder,m.sortOrder,m.id') as $i => $r) {
    $menu[] = ['i' => $i, 'id' => (int)$r['id'], 'n' => $r['name'], 'c' => $r['cat'], 'p' => (float)$r['basePrice'], 'v' => menu_visual($r['name'], $r['cat']), 'photo' => $r['photo'], 'off' => !$r['isAvailable']];
}
$S = settings_js();
$sw = fn($on, $js) => '<button class="sw' . ($on ? ' on' : '') . '" onclick="' . h($js) . '"></button>';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Admin panel – Lot's a Pizza</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.js"></script>
    <script>
        try {
            var t = localStorage.getItem('lp_theme') || (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');
            document.documentElement.dataset.theme = t
        } catch (e) {}
    </script>
    <link rel="stylesheet" href="style.css">
</head>

<body>
    <header>
        <div class="logo">Lot's a Pizza</div>
        <div class="tabs" id="tabs"></div><span class="badge a">Admin</span><span id="who" style="font-size:14px;color:var(--m)"></span><button class="sm" onclick="logout()">Log out</button>
    </header>

    <div class="v on" id="a-dash">
        <h1 style="font-size:36px;margin-bottom:18px">Overview</h1>
        <div class="stats">
            <div><b>₱<?= number_format($salesToday) ?></b><span>Sales today</span></div>
            <div><b><?= $ordersToday ?></b><span>Orders today</span></div>
            <div><b><?= $ridersOnline ?></b><span>Riders online</span></div>
            <div><b><?= count($pending) ?></b><span>Rider applications</span></div>
        </div>
        <div class="pnl">
            <h3>Shop status</h3>
            <div style="display:flex;gap:18px;align-items:center;flex-wrap:wrap"><span>Shop open</span><?= $sw(setting('shopOpen', '1') === '1', "flag(this,'shopOpen','Shop is open','Shop is closed. Customers cannot check out.')") ?><span>Busy mode</span><?= $sw(setting('busyMode') === '1', "flag(this,'busyMode','Busy mode on: orders wait for review','Busy mode off')") ?><span>Auto-accept</span><?= $sw(setting('autoAccept', '1') === '1', "flag(this,'autoAccept','Auto-accept on','Auto-accept off: staff reviews every order')") ?><a href="staff.php" class="btn sm" style="text-decoration:none">Open order board</a></div>
            <p style="font-size:12.5px;color:var(--m);margin-top:10px">Opening hours: <?= h(setting('openTime', '10:00')) ?> to <?= h(setting('closeTime', '23:00')) ?>. Customers can order only while the shop is open (switch and hours).</p>
        </div>
        <div class="pnl">
            <h3>Reports (last 7 days)</h3>
            <div class="tb">
                <table>
                    <tr>
                        <th>Date</th>
                        <th>Orders</th>
                        <th>Sales</th>
                        <th>Delivery fees</th>
                        <th>Cancelled</th>
                    </tr>
                    <?php foreach ($report as $r): ?><tr>
                            <td><?= h(date('D, M j', strtotime($r['d']))) ?></td>
                            <td><?= (int)$r['n'] ?></td>
                            <td>₱<?= number_format($r['sales']) ?></td>
                            <td>₱<?= number_format($r['fees']) ?></td>
                            <td><?= (int)$r['canc'] ?></td>
                        </tr><?php endforeach;
                            if (!$report): ?><tr>
                            <td colspan="5" style="color:var(--m)">Daily totals will appear here once orders come in.</td>
                        </tr><?php endif; ?>
                </table>
            </div><br><a class="btn sm o" href="admin.php?csv=1" style="text-decoration:none">Export backup (CSV)</a>
        </div>
    </div>

    <div class="v" id="a-menu">
        <h1 style="font-size:36px;margin-bottom:18px">Manage menu</h1>
        <div class="pnl">
            <div style="display:flex;justify-content:space-between;margin-bottom:10px">
                <h3>Items</h3><button class="btn sm" onclick="op('item')">+ Add item</button>
            </div>
            <div class="tb">
                <table id="mt"></table>
            </div>
        </div>
        <div class="pnl">
            <div style="display:flex;justify-content:space-between;margin-bottom:10px">
                <h3>Promo codes</h3><button class="btn sm" onclick="op('pr')">+ Add promo</button>
            </div>
            <?php foreach ($promos as $p): ?><div class="addr">
                    <div><b><?= h($p['code']) ?></b> · <?= $p['type'] === 'percent' ? h(rtrim(rtrim($p['value'], '0'), '.')) . '% off' : '₱' . number_format($p['value']) . ' off' ?><?= $p['minOrder'] > 0 ? ' · min ₱' . number_format($p['minOrder']) : '' ?> · used <?= (int)$p['usedCount'] ?><?= $p['maxUses'] ? '/' . (int)$p['maxUses'] : '' ?> · <?= $p['isActive'] ? 'active' : 'off' ?></div><?= $sw($p['isActive'], "promoTog(this," . (int)$p['id'] . ")") ?>
                </div><?php endforeach;
                    if (!$promos): ?><p style="color:var(--m)">No promo codes yet.</p><?php endif; ?>
        </div>
    </div>

    <div class="v" id="a-riders">
        <h1 style="font-size:36px;margin-bottom:18px">Riders</h1>
        <div class="pnl">
            <h3>Applications</h3>
            <?php foreach ($pending as $r): ?><div class="addr">
                    <div><b><?= h($r['name']) ?></b> · <?= h(ucfirst($r['vehicle'])) ?> · <?= h($r['plate']) ?><br><small style="color:var(--m)"><?= h($r['phone']) ?> · applied <?= h(date('M j', strtotime($r['createdAt']))) ?></small></div>
                    <a class="sm" style="text-decoration:none" target="_blank" rel="noopener" href="doc.php?t=id&amp;id=<?= (int)$r['id'] ?>">View ID</a><a class="sm" style="text-decoration:none" target="_blank" rel="noopener" href="doc.php?t=license&amp;id=<?= (int)$r['id'] ?>">View license</a>
                    <button class="btn sm g" onclick="rd(<?= (int)$r['id'] ?>,'approve')">Approve</button><button class="sm" onclick="rd(<?= (int)$r['id'] ?>,'reject')">Reject</button>
                </div><?php endforeach;
                    if (!$pending): ?><p style="color:var(--m)">No applications waiting.</p><?php endif; ?>
        </div>
        <div class="pnl">
            <h3>Riders</h3>
            <?php foreach ($riders as $r): $on = $r['isOnline'] && $r['fresh']; ?><div class="addr <?= $on ? 'd' : '' ?>">
                    <div><b><?= h($r['name']) ?></b> · ★ <?= number_format((float)$r['ratingAvg'], 1) ?> · <?= (int)$r['trips'] ?> trips<br><small style="color:var(--m)"><?= $r['status'] === 'disabled' ? 'Disabled' : ($on ? 'Online' : 'Offline') ?> · <?= (int)$r['active'] ?> active delivery · <?= h(ucfirst($r['vehicle'])) ?> <?= h($r['plate']) ?></small></div>
                    <?php if ($r['status'] === 'disabled'): ?><button class="sm" onclick="rd(<?= (int)$r['id'] ?>,'enable')">Enable</button><?php else: ?><button class="sm" onclick="rd(<?= (int)$r['id'] ?>,'disable')">Disable</button><?php endif; ?>
                </div><?php endforeach;
                    if (!$riders): ?><p style="color:var(--m)">No approved riders yet.</p><?php endif; ?>
        </div>
    </div>

    <div class="v" id="a-staff">
        <h1 style="font-size:36px;margin-bottom:18px">Staff</h1>
        <div class="pnl">
            <div style="display:flex;justify-content:space-between;margin-bottom:10px">
                <h3>Staff accounts</h3><button class="btn sm" onclick="op('as')">+ Add staff</button>
            </div>
            <?php foreach ($staff as $s): ?><div class="addr <?= $s['status'] === 'active' ? 'd' : '' ?>">
                    <div><b><?= h($s['name']) ?></b> · <?= h($s['email']) ?><br><small style="color:var(--m)"><?= $s['status'] === 'active' ? 'Handles orders and rider assignment' : 'Disabled' ?></small></div><button class="sm" onclick="stf(<?= (int)$s['id'] ?>,'reset')">Reset password</button><button class="sm" onclick="stf(<?= (int)$s['id'] ?>,'toggle')"><?= $s['status'] === 'active' ? 'Disable' : 'Enable' ?></button>
                </div><?php endforeach;
                    if (!$staff): ?><p style="color:var(--m)">No staff accounts yet. Add one so someone can run the order board.</p><?php endif; ?>
        </div>
    </div>

    <div class="v" id="a-settings">
        <h1 style="font-size:36px;margin-bottom:18px">Settings</h1>
        <div class="two">
            <div>
                <div class="pnl">
                    <h3>Shop hours</h3>
                    <div class="fld">
                        <div><label>Opens</label><input type="time" id="s-openTime" value="<?= h(setting('openTime', '10:00')) ?>"></div>
                        <div><label>Closes</label><input type="time" id="s-closeTime" value="<?= h(setting('closeTime', '23:00')) ?>"></div>
                    </div>
                </div>
                <div class="pnl">
                    <h3>Delivery</h3>
                    <div class="fld">
                        <div><label>Delivery area (km)</label><input type="number" min="1" id="s-radiusKm" value="<?= h($S['radius']) ?>"></div>
                        <div><label>Free delivery from (₱)</label><input type="number" min="0" id="s-freeOver" value="<?= h($S['freeOver']) ?>"></div>
                        <div><label>Fee for first <?= h($S['baseKm']) ?> km (₱)</label><input type="number" min="0" id="s-baseFee" value="<?= h($S['base']) ?>"></div>
                        <div><label>Each extra km (₱)</label><input type="number" min="0" id="s-perKm" value="<?= h($S['perKm']) ?>"></div>
                    </div>
                </div>
                <div class="pnl">
                    <h3>Orders</h3>
                    <div class="fld">
                        <div><label>Busy when preparing more than</label><input type="number" min="1" id="s-busyThreshold" value="<?= h(setting('busyThreshold', 10)) ?>"></div>
                        <div><label>COD limit, new customers (₱)</label><input type="number" min="0" id="s-codLimitNew" value="<?= h(setting('codLimitNew', 1000)) ?>"></div>
                    </div>
                </div>
                <div class="pnl">
                    <h3>GCash</h3><label>GCash number</label><input id="s-gcashNumber" placeholder="09xx xxx xxxx" value="<?= h(setting('gcashNumber')) ?>"><label>GCash QR (optional)</label><input type="file" accept="image/*" id="s-gcashQr"><?php if (setting('gcashQr')): ?><p style="font-size:12.5px;color:var(--m);margin-top:6px">A QR is saved. Choose a new file to replace it.</p><?php endif; ?>
                </div>
                <button class="btn" onclick="saveSettings()">Save settings</button>
            </div>
            <div class="pnl">
                <h3>Shop location</h3>
                <p style="font-size:13px;color:var(--m)">Tap the map or drag the pin to place it exactly on Lot's a Pizza, then press Save settings. Delivery distance is measured from here.</p>
                <div class="lmap" id="smap" style="height:380px"></div>
            </div>
        </div>
    </div>

    <div class="ov" id="item">
        <div class="box">
            <h2>Add menu item</h2><label>Name</label><input id="i-n" maxlength="80"><label>Description</label><input id="i-d" maxlength="255"><label>Price (₱)</label><input type="number" min="1" id="i-p"><label>Category</label><select id="i-c"><?php foreach ($cats as $c): ?><option><?= h($c['name']) ?></option><?php endforeach; ?></select><label>Photo (JPG or PNG, shown 4:3)</label><input type="file" id="pf" accept="image/*"><br><br><button class="btn" onclick="addItem()">Save item</button> <button class="sm" onclick="cl()">Cancel</button>
        </div>
    </div>
    <div class="ov" id="pr">
        <div class="box">
            <h2>Add promo code</h2><label>Code</label><input id="p-c" maxlength="30" style="text-transform:uppercase" placeholder="SUMMER15"><label>Type</label><select id="p-t">
                <option value="percent">Percent off</option>
                <option value="fixed">Fixed amount off (₱)</option>
            </select><label>Value</label><input type="number" min="1" id="p-v"><label>Minimum order (₱, optional)</label><input type="number" min="0" id="p-m"><br><br><button class="btn" onclick="addPromo()">Create code</button> <button class="sm" onclick="cl()">Cancel</button>
        </div>
    </div>
    <div class="ov" id="as">
        <div class="box">
            <h2>Add staff</h2><label>Full name</label><input id="f-n"><label>Email</label><input type="email" id="f-e"><label>Temporary password (8+ characters)</label><input id="f-p"><br><br><button class="btn" onclick="addStaff()">Create account</button> <button class="sm" onclick="cl()">Cancel</button>
        </div>
    </div>
    <div class="toast" id="ts"></div>
    <?php bootstrap_js(['M' => $menu]) ?><script src="app.js"></script>
    <script>
        $('who').textContent = user().name;
        const P = 'a',
            TABS = [
                ['dash', 'Overview'],
                ['menu', 'Menu'],
                ['riders', 'Riders'],
                ['staff', 'Staff'],
                ['settings', 'Settings']
            ];
        const ss = {
            get: k => {
                try {
                    return sessionStorage.getItem(k)
                } catch (e) {
                    return null
                }
            },
            set: (k, v) => {
                try {
                    sessionStorage.setItem(k, v)
                } catch (e) {}
            }
        };

        function tab(t) {
            ss.set('lp_atab', t);
            document.querySelectorAll('.v').forEach(v => v.classList.toggle('on', v.id == P + '-' + t));
            $('tabs').innerHTML = TABS.map(x => `<button class="${x[0]==t?'on':''}" onclick="tab('${x[0]}')">${x[1]}</button>`).join('');
            scrollTo(0, 0);
            setTimeout(() => (window.MAPS || []).forEach(m => m.invalidateSize()), 60)
        }
        tab(TABS.some(x => x[0] == ss.get('lp_atab')) ? ss.get('lp_atab') : TABS[0][0]);
        const again = () => setTimeout(() => location.reload(), 500);
        async function flag(b, key, onMsg, offMsg) {
            b.classList.toggle('on');
            const on = b.classList.contains('on');
            const j = await api('ad_flag', {
                key,
                on: on ? 1 : 0
            });
            if (!j) {
                b.classList.toggle('on');
                return
            }
            toast(on ? onMsg : offMsg)
        }
        /* Menu */
        function mt() {
            $('mt').innerHTML = '<tr><th>Photo</th><th>Item</th><th>Price</th><th>Available</th><th></th></tr>' + M.map(m => `<tr><td><div class="th" style="width:56px;height:56px;border-radius:12px;background:var(--p2);position:relative;overflow:hidden;display:grid;place-items:center">${art(m)}</div></td><td>${esc(m.n)}<br><small style="color:var(--m)">${esc(m.c)}</small></td><td>${peso(m.p)}</td><td><button class="sw ${m.off?'':'on'}" onclick="avail(this,${m.i})"></button></td><td><label class="btn sm" style="display:inline-block;margin:0;cursor:pointer">Upload photo<input type="file" accept="image/*" hidden onchange="upPhoto(${m.i},this.files[0])"></label>${m.photo?` <button class="sm" onclick="rmPhoto(${m.i})">Remove</button>`:''}</td></tr>`).join('')
        }
        async function avail(b, i) {
            b.classList.toggle('on');
            const on = b.classList.contains('on');
            const j = await api('ad_item_toggle', {
                id: M[i].id,
                on: on ? 1 : 0
            });
            if (!j) {
                b.classList.toggle('on');
                return
            }
            M[i].off = !on;
            toast(M[i].n + (on ? ' is available' : ' is sold out'))
        }
        async function upPhoto(i, f) {
            if (!f) return;
            const j = await api('ad_item_photo', {
                id: M[i].id
            }, {
                photo: f
            });
            if (j) {
                M[i].photo = j.photo;
                mt();
                toast('Photo saved for ' + M[i].n)
            }
        }
        async function rmPhoto(i) {
            const j = await api('ad_item_photo', {
                id: M[i].id,
                remove: 1
            });
            if (j) {
                M[i].photo = null;
                mt();
                toast('Photo removed')
            }
        }
        async function addItem() {
            const j = await api('ad_item_add', {
                name: $('i-n').value,
                description: $('i-d').value,
                price: $('i-p').value,
                category: $('i-c').value
            }, {
                photo: $('pf').files[0]
            });
            if (j) {
                toast('Item saved');
                ss.set('lp_atab', 'menu');
                again()
            }
        }
        async function addPromo() {
            const j = await api('ad_promo_add', {
                code: $('p-c').value,
                type: $('p-t').value,
                value: $('p-v').value,
                minOrder: $('p-m').value || 0
            });
            if (j) {
                toast('Promo created');
                ss.set('lp_atab', 'menu');
                again()
            }
        }
        async function promoTog(b, id) {
            b.classList.toggle('on');
            const j = await api('ad_promo_toggle', {
                id,
                on: b.classList.contains('on') ? 1 : 0
            });
            if (!j) b.classList.toggle('on');
            else toast('Promo ' + (b.classList.contains('on') ? 'on' : 'off'))
        }
        mt();
        /* Riders and staff */
        async function rd(id, doit) {
            let reason = '';
            if (doit == 'reject') {
                reason = prompt('Reason for rejecting (optional)');
                if (reason === null) return
            } else if (doit == 'disable' && !confirm('Disable this rider?')) return;
            const j = await api('ad_rider', {
                id,
                do: doit,
                reason
            });
            if (j) {
                toast({
                    approve: 'Rider approved',
                    reject: 'Application rejected',
                    disable: 'Rider disabled',
                    enable: 'Rider enabled'
                } [doit]);
                ss.set('lp_atab', 'riders');
                again()
            }
        }
        async function stf(id, doit) {
            if (doit == 'reset' && !confirm('Make a new temporary password for this person?')) return;
            const j = await api('ad_staff_' + doit, {
                id
            });
            if (!j) return;
            if (doit == 'reset') {
                prompt('New temporary password. Copy it and give it to the staff member:', j.temp);
                return
            }
            ss.set('lp_atab', 'staff');
            again()
        }
        async function addStaff() {
            const j = await api('ad_staff_add', {
                name: $('f-n').value,
                email: $('f-e').value,
                password: $('f-p').value
            });
            if (j) {
                toast('Staff account created');
                ss.set('lp_atab', 'staff');
                again()
            }
        }
        /* Settings */
        const sm = mapInit('smap', SET.shop, 15);
        let sp = null;
        if (sm) {
            sp = L.marker(SET.shop, {
                icon: ic('🍕'),
                draggable: true
            }).addTo(sm);
            sm.on('click', e => sp.setLatLng(e.latlng))
        }
        async function saveSettings() {
            const d = {};
            ['openTime', 'closeTime', 'radiusKm', 'freeOver', 'baseFee', 'perKm', 'busyThreshold', 'codLimitNew', 'gcashNumber'].forEach(k => d[k] = $('s-' + k).value);
            if (sp) {
                const p = sp.getLatLng();
                d.shopLat = p.lat.toFixed(7);
                d.shopLng = p.lng.toFixed(7)
            }
            const j = await api('ad_settings', d, {
                gcashQr: $('s-gcashQr').files[0]
            });
            if (j) {
                toast('Settings saved');
                ss.set('lp_atab', 'settings');
                again()
            }
        }
    </script>
</body>

</html>