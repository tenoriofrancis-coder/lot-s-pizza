<?php
require __DIR__ . '/lib.php';
$u = require_role('rider');
$prof = one('SELECT * FROM riderProfiles WHERE userId=?', [$u['id']]);
$rating = number_format((float)$prof['ratingAvg'], 1);
$d = one("SELECT COUNT(*) n, IFNULL(SUM(deliveryFee),0) s FROM orders WHERE riderId=? AND status='delivered' AND deliveredAt>=CURDATE()", [$u['id']]);
$todayTrips = (int)$d['n'];
$todayFees = (float)$d['s'];
$totalTrips = one("SELECT COUNT(*) n FROM orders WHERE riderId=? AND status='delivered'", [$u['id']])['n'];
$recent = all("SELECT o.orderNo,o.addrLabel,o.deliveredAt,o.deliveryFee,r.riderRating FROM orders o LEFT JOIN orderRatings r ON r.orderId=o.id WHERE o.riderId=? AND o.status='delivered' ORDER BY o.deliveredAt DESC LIMIT 10", [$u['id']]);
$job = rider_job($u['id']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Rider app – Lot's a Pizza</title>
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
        <div class="tabs" id="tabs"></div><span class="badge r">Rider</span><span id="who" style="font-size:14px;color:var(--m)"></span><button class="sm" onclick="logout()">Log out</button>
    </header>
    <div class="v on" id="r-home" style="max-width:560px;margin:auto">
        <div class="pnl">
            <div class="me">
                <div class="av" id="av"></div>
                <div class="nm"><b id="rn"></b><span id="gs">You are offline</span></div><button class="sw" id="sw" onclick="goOnline(this)"></button>
            </div>
            <div class="mini">
                <div><b id="st-today">₱0</b><span>Today</span></div>
                <div><b id="st-trips">0</b><span>Trips today</span></div>
                <div><b>★ <?= h($rating) ?></b><span>Rating</span></div>
            </div>
        </div>
        <div id="job"></div>
    </div>
    <div class="v" id="r-history" style="max-width:560px;margin:auto">
        <h1 style="font-size:30px;margin-bottom:14px">History</h1>
        <div class="pnl">
            <div class="mini" style="margin:0">
                <div><b>★ <?= h($rating) ?></b><span>Average rating</span></div>
                <div><b><?= (int)$totalTrips ?></b><span>Total trips</span></div>
                <div><b>₱<?= number_format($todayFees) ?></b><span>Earned today</span></div>
            </div>
        </div>
        <div class="pnl">
            <h3>Recent trips</h3><?php foreach ($recent as $t): ?><div class="addr">
                    <div><b>#<?= h($t['orderNo']) ?></b> · <?= h($t['addrLabel']) ?><br><small style="color:var(--m)"><?= h(date('M j', strtotime($t['deliveredAt']))) ?> · fee ₱<?= number_format($t['deliveryFee']) ?></small></div><?php if ($t['riderRating']): ?><span class="pill b">★ <?= (int)$t['riderRating'] ?></span><?php endif; ?>
                </div><?php endforeach;
                                    if (!$recent): ?><p style="color:var(--m)">No trips yet.</p><?php endif; ?>
        </div>
    </div>
    <div class="ov" id="dc">
        <div class="box">
            <h2>Decline this delivery?</h2><label>Reason</label><select id="dr">
                <option>Too far</option>
                <option>Motorcycle problem</option>
                <option>I am on another delivery</option>
                <option>Other</option>
            </select><br><br><button class="btn" onclick="cl();decline()">Decline</button> <button class="sm" onclick="cl()">Back</button>
        </div>
    </div>
    <div class="toast" id="ts"></div>
    <div id="slip"></div>
    <?php bootstrap_js(['JOB' => $job, 'ONLINE' => (bool)$prof['isOnline'], 'TODAY' => $todayFees, 'TRIPS' => $todayTrips]) ?><script src="app.js"></script>
    <script>
        const P = 'r',
            TABS = [
                ['home', 'Deliveries'],
                ['history', 'History']
            ];

        function tab(t) {
            document.querySelectorAll('.v').forEach(v => v.classList.toggle('on', v.id == P + '-' + t));
            $('tabs').innerHTML = TABS.map(x => `<button class="${x[0]==t?'on':''}" onclick="tab('${x[0]}')">${x[1]}</button>`).join('');
            scrollTo(0, 0);
            setTimeout(() => (window.MAPS || []).forEach(m => m.invalidateSize()), 60)
        }
        tab(TABS[0][0]);
        $('who').textContent = user().name;
        $('rn').textContent = user().name;
        $('av').textContent = user().name[0];
        let ORD = LP_JOB ? LP_JOB.ord : null,
            stage = LP_JOB ? LP_JOB.stage : -1,
            rm, me, meM, watch, lock, lastSent = 0,
            hb;

        function stats(today, trips) {
            $('st-today').textContent = peso(today);
            $('st-trips').textContent = trips
        }
        stats(LP_TODAY, LP_TRIPS);

        function sendLoc() {
            if (!me) return;
            lastSent = Date.now();
            api('rider_location', {
                lat: me[0],
                lng: me[1]
            }, null, true)
        }

        function startGps() {
            if (!navigator.geolocation) {
                $('gs').textContent = 'This browser has no GPS';
                return false
            }
            $('gs').textContent = 'Finding your location…';
            watch = navigator.geolocation.watchPosition(p => {
                me = [p.coords.latitude, p.coords.longitude];
                $('gs').textContent = '🟢 Online · sharing your location';
                if (rm) {
                    meM ? meM.setLatLng(me) : meM = L.marker(me, {
                        icon: ic('🛵')
                    }).addTo(rm)
                }
                if (Date.now() - lastSent > 5000) sendLoc()
            }, () => {
                $('gs').textContent = 'Location blocked. Allow it in browser settings.'
            }, {
                enableHighAccuracy: true,
                maximumAge: 3000
            });
            hb = setInterval(sendLoc, 20000); /* keeps you "online" for the shop even when you are standing still */
            if (navigator.wakeLock) navigator.wakeLock.request('screen').then(l => lock = l).catch(() => {});
            return true
        }
        async function goOnline(b) {
            b.classList.toggle('on');
            const on = b.classList.contains('on');
            if (!on) {
                navigator.geolocation && watch != null && navigator.geolocation.clearWatch(watch);
                clearInterval(hb);
                lock && lock.release && lock.release();
                $('gs').textContent = 'You are offline';
                await api('rider_online', {
                    on: 0
                });
                return toast('You are offline')
            }
            if (!startGps()) {
                b.classList.remove('on');
                return
            }
            await api('rider_online', {
                on: 1
            });
            toast('You are online. Keep this page open.')
        }
        if (LP_ONLINE) {
            $('sw').classList.add('on');
            startGps()
        }

        function job() {
            const o = ORD,
                el = $('job');
            if (!o || stage < 0 || stage == 3) {
                el.innerHTML = `<div class="pnl" style="text-align:center;color:var(--m)"><p style="font-size:40px">🛵</p><p>${stage==3?'Delivered! You earned '+peso(o.fee)+'.':'No active delivery.'}<br>Wait for the shop to assign you an order.</p></div>`;
                return
            }
            const L = ['Accept', 'Pick up', 'Deliver'];
            let h = `<div class="pnl"><h3 style="margin-bottom:12px">Order #${esc(o.id)}</h3><div class="stp">${L.map((x,i)=>`<i class="${i<=stage?'d':''}"></i>`).join('')}</div><div class="stl">${L.map((x,i)=>`<span class="${i<=stage?'d':''}">${x}</span>`).join('')}</div>
<div class="loc"><div class="ic">🍕</div><div><small>Pick up</small><b>Lot's a Pizza</b><span>${esc(o.items)}</span></div></div>
<div class="loc"><div class="ic">🏠</div><div><small>Drop off</small><b>${esc(o.who)}</b><span>${esc(o.addr)}</span></div></div>
<div class="cash ${o.pay=='cod'?'':'paid'}"><span>${o.pay=='cod'?'Collect from customer':'Already paid with GCash'}</span><b>${o.pay=='cod'?peso(o.collect):'₱0 to collect'}</b></div>
<div style="display:flex;justify-content:space-between;font-size:14px;color:var(--m)"><span>Your fee</span><b style="color:var(--yt)">${peso(o.fee)}</b></div>`;
            if (stage > 0) h += `<div class="lmap" id="rmap" style="height:220px"></div>`;
            if (stage == 0) h += `<button class="btn big g" onclick="act('rider_accept')">Accept delivery</button><div class="sec"><button class="btn o" onclick="op('dc')">Decline</button></div>`;
            if (stage == 1) h += `<p style="font-size:13px;color:var(--m);margin-top:10px">Go to Lot's a Pizza and collect the order.</p><button class="btn big y" onclick="act('rider_pickup')">I picked up the order</button>`;
            if (stage == 2) h += `<label>Delivery code from the customer</label><input id="cd" inputmode="numeric" maxlength="4" placeholder="4 digits"><button class="btn big g" onclick="done()">Delivered</button><div class="sec"><a class="btn o" target="_blank" rel="noopener" href="https://www.openstreetmap.org/directions?to=${o.home[0]},${o.home[1]}">🗺 Directions</a><a class="btn o" href="tel:${esc(o.ph.replace(/\s/g,''))}">📞 Call customer</a></div>`;
            el.innerHTML = h + '</div>';
            if (stage > 0) {
                rm = mapInit('rmap', o.home, 14);
                meM = null;
                if (rm) {
                    L.marker(SET.shop, {
                        icon: ic('🍕')
                    }).addTo(rm);
                    L.marker(o.home, {
                        icon: ic('🏠')
                    }).addTo(rm);
                    if (me) meM = L.marker(me, {
                        icon: ic('🛵')
                    }).addTo(rm);
                    rm.fitBounds(L.latLngBounds([SET.shop, o.home]), {
                        padding: [40, 40]
                    })
                }
            }
        }
        /* Ask the server what the rider should be doing now. */
        async function sync() {
            const j = await api('rider_state', null, null, true);
            if (!j || j.error) return;
            stats(j.today, j.trips);
            if (j.job) {
                if (!ORD || ORD.id != j.job.ord.id || stage != j.job.stage) {
                    ORD = j.job.ord;
                    stage = j.job.stage;
                    job();
                    if (stage == 0) toast('New delivery for you!')
                }
            } else if (stage >= 0 && stage < 3) {
                ORD = null;
                stage = -1;
                job()
            }
        }
        async function act(a, d) {
            const j = await api(a, d);
            await sync();
            return j
        }
        async function decline() {
            await act('rider_decline', {
                reason: $('dr').value
            });
            toast('Returned to the shop for reassignment')
        }
        document.querySelector('#dc .btn').onclick = () => {
            cl();
            decline()
        };
        async function done() {
            const j = await api('rider_deliver', {
                code: $('cd').value.trim()
            });
            if (!j) return;
            stage = 3;
            job();
            stats(parseFloat(($('st-today').textContent || '0').replace(/[^\d.]/g, '')) + j.fee, (+$('st-trips').textContent) + 1);
            toast('Delivered! +' + peso(j.fee));
            sync()
        }
        job();
        setInterval(() => {
            if (!document.hidden) sync()
        }, 10000);
    </script>
</body>

</html>