<?php
require __DIR__ . '/lib.php';
$u = require_role('customer');
$u = one('SELECT id,role,name,email,phone,status FROM users WHERE id=?', [$u['id']]);
$locs = addr_list($u['id']);
$menu = menu_items_js();
$idx = [];
foreach ($menu as $m) $idx[$m['id']] = $m['i'];

/* Latest active order (or one delivered in the last 2 hours) */
$order = null;
$o = one("SELECT * FROM orders WHERE customerId=? AND (status IN ('needsReview','received','preparing','ready','onTheWay') OR (status='delivered' AND deliveredAt > (NOW() - INTERVAL 2 HOUR))) ORDER BY id DESC LIMIT 1", [$u['id']]);
if ($o) {
    $lvl = ['needsReview' => 0, 'received' => 0, 'preparing' => 1, 'ready' => 2, 'onTheWay' => 3, 'delivered' => 4];
    $its = array_map(
        fn($r) => ['n' => $r['name'], 'q' => (int)$r['qty'], 'p' => (float)$r['unitPrice'], 'i' => $r['itemId'] !== null ? ($idx[$r['itemId']] ?? null) : null],
        all('SELECT name,qty,unitPrice,itemId FROM orderItems WHERE orderId=? ORDER BY id', [$o['id']])
    );
    $rider = null;
    if ($o['riderId'] && in_array($o['status'], ['ready', 'onTheWay'], true)) {
        $r = one("SELECT u.name,u.phone,rp.vehicle,rp.ratingAvg,rp.lat,rp.lng,(SELECT COUNT(*) FROM orders x WHERE x.riderId=u.id AND x.status='delivered') trips FROM users u JOIN riderProfiles rp ON rp.userId=u.id WHERE u.id=?", [$o['riderId']]);
        if ($r) $rider = [
            'name' => $r['name'],
            'phone' => $r['phone'],
            'vehicle' => ucfirst($r['vehicle']),
            'rating' => number_format((float)$r['ratingAvg'], 1),
            'trips' => (int)$r['trips'],
            'pos' => ($o['status'] === 'onTheWay' && $r['lat'] !== null) ? [(float)$r['lat'], (float)$r['lng']] : null
        ];
    }
    $order = [
        'id' => $o['orderNo'],
        'status' => $lvl[$o['status']],
        'st' => $o['status'],
        'eta' => max(5, (int)round($o['distanceKm'] * 3 + 5)) . ' min',
        'pay' => $o['paymentMethod'] === 'gcash' ? 'GCash' . ($o['paymentStatus'] === 'paid' ? ' (paid)' : '') : 'Cash on delivery',
        'pm' => $o['paymentMethod'],
        'ps' => $o['paymentStatus'],
        'shot' => (bool)$o['gcashScreenshot'],
        'gcash' => setting('gcashNumber'),
        'qr' => setting('gcashQr') ?: null,
        'home' => [(float)$o['addrLat'], (float)$o['addrLng']],
        'addr' => $o['addrDetails'],
        'items' => $its,
        'sub' => (float)$o['subtotal'],
        'fee' => (float)$o['deliveryFee'],
        'disc' => (float)$o['discount'],
        'total' => (float)$o['total'],
        'code' => in_array($o['status'], ['ready', 'onTheWay'], true) ? $o['deliveryCode'] : null,
        'rider' => $rider,
        'can' => in_array($o['status'], ['needsReview', 'received'], true)
    ];
}
/* Past orders */
$hist = [];
foreach (all("SELECT o.id,o.orderNo,o.total,o.status,o.createdAt,o.riderId,(SELECT COUNT(*) FROM orderRatings r WHERE r.orderId=o.id) rated FROM orders o WHERE o.customerId=? AND o.status IN ('delivered','cancelled','rejected') ORDER BY o.id DESC LIMIT 15", [$u['id']]) as $h) {
    $rows = all('SELECT name,qty,itemId FROM orderItems WHERE orderId=? ORDER BY id', [$h['id']]);
    $re = [];
    foreach ($rows as $r) if ($r['itemId'] !== null && isset($idx[$r['itemId']])) $re[] = [$idx[$r['itemId']], (int)$r['qty']];
    $hist[] = [
        'id' => $h['orderNo'],
        'total' => (float)$h['total'],
        'status' => $h['status'],
        'date' => date('M j', strtotime($h['createdAt'])),
        'items' => implode(', ', array_map(fn($r) => $r['qty'] . '× ' . $r['name'], $rows)),
        're' => $re,
        'rated' => (bool)$h['rated'],
        'rider' => (bool)$h['riderId']
    ];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Order – Lot's a Pizza</title>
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

<body class="cust">
    <header>
        <div class="logo">Lot's a Pizza</div>
        <div class="tabs" id="tabs"></div><span class="badge c">Customer</span><span id="who" style="font-size:14px;color:var(--m)"></span><button class="sm" onclick="logout()">Log out</button><button class="cartb" id="cb" onclick="dr(1)">🛒 Cart<b id="cn">0</b></button>
    </header>

    <div class="v on" id="c-home"><?php if (!shop_is_open()): ?><div class="callout w" style="margin:0 0 14px">The shop is closed right now. We are open <?= h(setting('openTime', '10:00')) ?> to <?= h(setting('closeTime', '23:00')) ?>. You can look around, but you can order only when we are open.</div><?php endif; ?><div class="greet">
            <div class="av2" id="av2"></div>
            <div><small id="hi"></small><b>Craving something hot?</b></div>
            <div class="dl">📍 Deliver to <b id="dto">Home</b></div>
            <div class="sr"><input id="gs" placeholder="Search pizza, pasta, drinks…" oninput="q=this.value.toLowerCase();grid();$('menu').scrollIntoView({behavior:'smooth'})"></div>
        </div>
        <div class="hero">
            <div><span class="script">fresh from the oven</span>
                <h1>Hot pizza,<span>lots of it.</span></h1>
                <p>Hand-stretched dough, real mozzarella and a hot oven. Order online and watch it come to your door.</p>
                <div class="row"><button class="btn" onclick="$('menu').scrollIntoView({behavior:'smooth'})">Order now</button><button class="btn o" onclick="cat('Combos')">See combos</button></div>
            </div>
            <div class="st" id="st">
                <div class="pz" id="pz"><i></i><i></i><i></i></div><span class="steam"></span><span class="steam s2"></span><span class="steam s3"></span>
                <div class="stamp"><svg viewBox="0 0 120 120">
                        <defs>
                            <path id="cp" d="M60,60 m-44,0 a44,44 0 1,1 88,0 a44,44 0 1,1 -88,0" />
                        </defs><text>
                            <textPath href="#cp">HOT • FRESH • FAST •</textPath>
                        </text>
                    </svg><span>🔥</span></div><span class="fl" style="left:8%;top:12%">🌿</span><span class="fl" style="right:6%;top:20%;animation-delay:1s">🍅</span><span class="fl" style="right:14%;bottom:8%;animation-delay:2s">🧀</span>
            </div>
        </div>
        <div class="facts">
            <div><b>30–45 min</b><span>Average delivery time</span></div>
            <div><b>Free delivery</b><span>On orders ₱500 and up</span></div>
            <div><b>Fresh daily</b><span>Dough made every morning</span></div>
        </div>
        <div class="offer">
            <div><small>Weekend offer</small>
                <h2>Get Special Offers</h2>
                <p>Up to <b>10% off</b> on your orders. Hot, fresh and delivered to your door.</p><button class="btn y" onclick="promo()">Use code LOTS10</button>
            </div>
            <div class="op" id="op"><span class="e1">🌿</span><span class="e2">🍅</span></div>
        </div>
        <div class="sh">
            <h2>Categories</h2>
        </div>
        <div class="cats" id="cats"></div>
        <div class="sh">
            <h2>Top sellers</h2><a onclick="cat('All')">See all</a>
        </div>
        <div class="tops" id="tops"></div>
        <div class="mq">
            <div><span>🍕 Fresh dough every morning</span><span>🛵 Free delivery on orders ₱500 and up</span><span>🎟 Use code LOTS10 for 10% off</span><span>📍 Serving Mamburao and nearby barangays</span><span>🍕 Fresh dough every morning</span><span>🛵 Free delivery on orders ₱500 and up</span><span>🎟 Use code LOTS10 for 10% off</span><span>📍 Serving Mamburao and nearby barangays</span><span>🍕 Fresh dough every morning</span><span>🛵 Free delivery on orders ₱500 and up</span><span>🎟 Use code LOTS10 for 10% off</span><span>📍 Serving Mamburao and nearby barangays</span><span>🍕 Fresh dough every morning</span><span>🛵 Free delivery on orders ₱500 and up</span><span>🎟 Use code LOTS10 for 10% off</span><span>📍 Serving Mamburao and nearby barangays</span></div>
        </div>
        <div class="how">
            <div><b>1</b>
                <div class="ic">🍕</div>
                <h3>Pick your pizza</h3>
                <p>Choose a size, add extra cheese, and put it in your cart.</p>
            </div>
            <div><b>2</b>
                <div class="ic">📍</div>
                <h3>Pin your home</h3>
                <p>Drop a pin on the map so the rider finds your door.</p>
            </div>
            <div><b>3</b>
                <div class="ic">🛵</div>
                <h3>Track your rider</h3>
                <p>Watch your order come to you on a live map.</p>
            </div>
        </div>
        <h2 id="menu" class="ttl" style="font-size:40px">Our menu</h2>
        <div class="bar" id="chips"></div>
        <div class="grid" id="grid"></div>
        <div class="ftr">
            <div>
                <h4>Lot's a Pizza</h4>Hot pizza, lots of it.<br>Mamburao, Occidental Mindoro
            </div>
            <div>
                <h4>Hours</h4>Open daily<br>10:00 AM to 11:00 PM
            </div>
            <div>
                <h4>Pay</h4>Cash on delivery<br>GCash
            </div>
        </div>
    </div>

    <div class="v" id="c-orders">
        <h1 style="font-size:36px;margin-bottom:6px">My orders</h1>
        <div class="bar"><button class="chip on" id="oa" onclick="otab('a')">Active</button><button class="chip" id="oh" onclick="otab('h')">History</button></div>
        <div id="ov-a" class="two">
            <div class="pnl">
                <div id="ohead"></div>
                <div class="trk" id="trk"></div>
                <div class="lmap" id="omap"></div>
                <div id="orider"></div>
            </div>
            <div class="pnl" id="osum"></div>
        </div>
        <div id="ov-h" class="pnl" style="display:none"></div>
    </div>
    <div class="v" id="c-profile">
        <h1 style="font-size:36px;margin-bottom:18px">My profile</h1>
        <div class="two">
            <div class="pnl">
                <h3>Account</h3><label>Full name</label><input id="pn"><label>Phone</label><input id="pph"><label>Email</label><input id="pem" disabled><br><br><button class="btn sm" onclick="saveProf()">Save changes</button> <button class="btn sm o" onclick="logout()">Log out</button>
            </div>
            <div class="pnl">
                <h3>Delivery locations</h3>
                <div id="al"></div>
                <div class="lmap" id="pmap"></div>
                <label>Search address</label>
                <div style="display:flex;gap:8px"><input id="ps" placeholder="Street, barangay, Mamburao"><button class="btn sm" onclick="srch()">Search</button></div>
                <label>Label</label><input id="pl" placeholder="Home"><label>House no. and landmark</label><input id="pd">
                <p id="pinfo" style="font-size:13px;color:var(--m);margin:10px 0">Tap the map or drag the pin to your house.</p>
                <button class="btn sm" onclick="saveLoc()">Save location</button> <button class="btn sm o" onclick="gps()">📍 Use my current location</button>
            </div>
        </div>
    </div>
    <div class="dr" id="dr">
        <div class="dh">
            <h2>Your cart</h2><button class="sm" onclick="dr(0)">Close</button>
        </div>
        <div id="ci" style="flex:1;overflow:auto"></div>
        <div class="sum" id="cs"></div>
        <div><button class="btn" style="width:100%" onclick="dr(0);openCO()">Checkout</button></div>
    </div>
    <div class="ov" id="co">
        <div class="box">
            <h2>Checkout</h2><label>Deliver to</label><select id="cd" onchange="cfee()"></select><label>Payment</label><select id="cp" onchange="cfee()">
                <option value="cod">Cash on delivery</option>
                <option value="gcash">GCash</option>
            </select>
            <p style="font-size:12px;color:var(--m);margin-top:6px">GCash: after you place the order you will see the shop's GCash number. Pay in your GCash app and upload the screenshot.</p><label>Promo code</label><input id="cpr" placeholder="LOTS10" onchange="cfee()" style="text-transform:uppercase"><label>Note for rider</label><input id="cnt" maxlength="255" placeholder="Landmark, gate color…">
            <div class="sum" id="cfs" style="margin:16px 0"></div><button class="btn" style="width:100%" id="pob" onclick="placeO()">Place order</button>
            <p style="text-align:center;margin-top:12px"><button class="sm" onclick="cl()">Back</button></p>
        </div>
    </div>
    <div class="ov" id="rate">
        <div class="box">
            <h2>Rate your order</h2><label>The food</label>
            <p class="stars" id="sf" style="font-size:34px;margin:6px 0"></p>
            <div id="rrw"><label>The rider</label>
                <p class="stars" id="sr" style="font-size:34px;margin:6px 0"></p>
            </div><label>Comment</label><input id="rc" maxlength="255" placeholder="Tell us how it was"><br><br><button class="btn" onclick="sendRate()">Submit rating</button> <button class="sm" onclick="cl()">Close</button>
        </div>
    </div>
    <nav class="bnav"><button data-t="home" onclick="tab('home')"><i>🏠</i>Home</button><button data-t="orders" onclick="tab('orders')"><i>🧾</i>Orders</button><button onclick="dr(1)"><i>🛒</i>Cart<b id="cn2">0</b></button><button data-t="profile" onclick="tab('profile')"><i>👤</i>Profile</button></nav>
    <div class="toast" id="ts"></div>
    <?php bootstrap_js(['M' => $menu, 'LOC' => $locs, 'ORDER' => $order, 'HIST' => $hist, 'OPEN' => shop_is_open()]) ?><script src="app.js"></script>
    <script>
        $('who').textContent = user().name;
        const P = 'c',
            TABS = [
                ['home', 'Menu'],
                ['orders', 'Orders'],
                ['profile', 'Profile']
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
            ss.set('lp_tab', t);
            document.querySelectorAll('.v').forEach(v => v.classList.toggle('on', v.id == P + '-' + t));
            $('tabs').innerHTML = TABS.map(x => `<button class="${x[0]==t?'on':''}" onclick="tab('${x[0]}')">${x[1]}</button>`).join('');
            scrollTo(0, 0);
            document.querySelectorAll('.bnav button[data-t]').forEach(b => b.classList.toggle('on', b.dataset.t == t));
            setTimeout(() => (window.MAPS || []).forEach(m => m.invalidateSize()), 60)
        }
        tab(TABS.some(x => x[0] == ss.get('lp_tab')) ? ss.get('lp_tab') : TABS[0][0]);

        let cur = 'All',
            q = '',
            C = {},
            s = 0;
        /* The cart stays when the page reloads (for example when an order status changes). */
        (function() {
            try {
                const S = JSON.parse(ss.get('lp_cart') || '{}');
                for (const id in S) {
                    const m = M.find(x => x.id == id);
                    if (m && !m.off) C[m.i] = S[id]
                }
            } catch (e) {}
        })();

        function saveCart() {
            const S = {};
            for (const i in C)
                if (M[i]) S[M[i].id] = C[i];
            ss.set('lp_cart', JSON.stringify(S))
        }

        function chips() {
            $('chips').innerHTML = ['All', 'Pizza', 'Pasta', 'Sides', 'Drinks', 'Combos'].map(c => `<button class="chip ${c==cur?'on':''}" onclick="cat('${c}')">${c}</button>`).join('') + '<input placeholder="Search the menu" oninput="q=this.value.toLowerCase();grid()">'
        }

        function cat(c) {
            cur = c;
            chips();
            grid();
            $('menu').scrollIntoView({
                behavior: 'smooth'
            })
        }

        function grid() {
            $('grid').innerHTML = M.filter(m => (cur == 'All' || m.c == cur) && (m.n + m.d).toLowerCase().includes(q)).map(m => `<div class="card" onmousemove="tilt(event,this)" onmouseleave="this.style.transform=''">${m.off?'<span class="tag">Sold out</span>':m.t?`<span class="tag">${esc(m.t)}</span>`:''}<div class="pic">${art(m)}</div><h3>${esc(m.n)}</h3><p>${esc(m.d)}</p><div class="meta"><span class="price">${peso(m.p)}</span>${m.off?'<button class="btn sm o" disabled>Sold out</button>':`<button class="btn sm" onclick="add(${m.i},this)">Add</button>`}</div></div>`).join('') || '<p style="color:var(--m)">No match. Try another word.</p>'
        }

        function tilt(e, el) {
            const r = el.getBoundingClientRect(),
                x = (e.clientX - r.left) / r.width - .5,
                y = (e.clientY - r.top) / r.height - .5;
            el.style.transform = `rotateY(${x*16}deg) rotateX(${-y*16}deg) translateY(-6px)`
        }

        function add(i, b, n) {
            if (!M[i] || M[i].off) return toast('That item is sold out');
            C[i] = (C[i] || 0) + (n || 1);
            draw();
            toast(M[i].n + ' added');
            if (b && !matchMedia('(prefers-reduced-motion:reduce)').matches) {
                const a = b.getBoundingClientRect(),
                    z = $('cb').getBoundingClientRect(),
                    f = document.createElement('div');
                f.textContent = typeof M[i].v == 'string' ? M[i].v : '🍕';
                f.style.cssText = `position:fixed;z-index:80;font-size:34px;left:${a.left}px;top:${a.top}px`;
                document.body.append(f);
                f.animate([{
                    transform: 'scale(1)'
                }, {
                    transform: `translate(${z.left-a.left}px,${z.top-a.top}px) scale(.3) rotate(360deg)`,
                    opacity: .4
                }], {
                    duration: 700,
                    easing: 'ease-in'
                }).onfinish = () => f.remove()
            }
        }

        function chg(i, d) {
            C[i] = (C[i] || 0) + d;
            if (C[i] <= 0) delete C[i];
            draw()
        }

        function draw() {
            saveCart();
            const e = Object.entries(C),
                t = e.reduce((a, [i, n]) => a + M[i].p * n, 0),
                f = 0;
            const nn = e.reduce((a, x) => a + x[1], 0);
            $('cn').textContent = nn;
            $('cn2').textContent = nn;
            $('ci').innerHTML = e.length ? '<div style="padding:4px 20px">' + e.map(([i, n]) => `<div class="it"><div class="th">${typeof M[i].v=='string'?M[i].v:'🍕'}</div><div>${esc(M[i].n)}<br><small style="color:var(--m)">${peso(M[i].p)}</small></div><div class="q"><button onclick="chg(${i},-1)">−</button>${n}<button onclick="chg(${i},1)">+</button></div></div>`).join('') + '</div>' : '<p style="padding:24px;color:var(--m)">Your cart is empty. Add a pizza to start.</p>';
            $('cs').style.padding = '12px 20px';
            $('cs').innerHTML = `<div><span>Subtotal</span><span>${peso(t)}</span></div><div><span>Delivery</span><span>${t>=SET.freeOver?'Free':'Set at checkout'}</span></div><div class="t"><span>Total</span><span>${peso(t+f)}</span></div>`
        }

        function dr(o) {
            $('dr').classList.toggle('on', !!o)
        }
        $('pz').insertAdjacentHTML('beforeend', pizza(["#e63b2e", "#c9301c"]));
        addEventListener('scroll', () => $('pz').style.setProperty('--r', scrollY / 3 + 'deg'));
        $('st').onmousemove = e => {
            const r = $('st').getBoundingClientRect();
            $('pz').style.transform = `rotateX(${58-((e.clientY-r.top)/r.height-.5)*22}deg) rotateZ(${scrollY/3+((e.clientX-r.left)/r.width-.5)*20}deg)`
        };

        /* ---------- Orders (real data from PHP) ---------- */
        const ST = ['Received', 'Preparing', 'Ready', 'On the way', 'Delivered'];
        let LOC = LP_LOC;
        const ORDER = LP_ORDER,
            HIST = LP_HIST;
        $('pn').value = user().name;
        $('pph').value = user().phone || '';
        $('pem').value = user().email || '';
        let om, rider, pm, pin, pcur = null,
            rateNo = null,
            rf = 0,
            rr = 0;

        function otab(t) {
            $('ov-a').style.display = t == 'a' ? '' : 'none';
            $('ov-h').style.display = t == 'h' ? '' : 'none';
            $('oa').classList.toggle('on', t == 'a');
            $('oh').classList.toggle('on', t == 'h')
        }

        function histHtml() {
            $('ov-h').innerHTML = '<h3>Past orders</h3>' + (HIST.map(x => `<div class="addr"><div><b>#${esc(x.id)}</b> · ${peso(x.total)} · ${esc(x.date)}${x.status!='delivered'?` · <span style="color:var(--rt)">${x.status=='rejected'?'Rejected':'Cancelled'}</span>`:''}<br><small style="color:var(--m)">${esc(x.items)}</small></div><button class="btn sm" onclick='reorder(${JSON.stringify(x.re)})'>Reorder</button>${x.status=='delivered'&&!x.rated?`<button class="btn sm o" onclick="openRate('${esc(x.id)}',${x.rider?1:0})">Rate</button>`:''}</div>`).join('') || '<p style="color:var(--m)">No past orders yet.</p>')
        }

        function reorder(lines) {
            let n = 0;
            lines.forEach(([i, q]) => {
                if (M[i] && !M[i].off) {
                    C[i] = (C[i] || 0) + q;
                    n++
                }
            });
            draw();
            toast(n ? 'Added to your cart' : 'Those items are not available now');
            if (n) dr(1)
        }

        function orders() {
            histHtml();
            const o = ORDER;
            if (!o) {
                $('ohead').innerHTML = '<h3>No active order</h3><p style="color:var(--m);font-size:14px">When you place an order, you can follow it here.</p>';
                $('trk').innerHTML = '';
                $('orider').innerHTML = '';
                $('omap').style.display = 'none';
                $('osum').innerHTML = '<h3>Order details</h3><p style="color:var(--m);font-size:14px">Nothing here yet.</p>';
                return
            }
            const sub = o.sub;
            $('ohead').innerHTML = `<h3>Order #${esc(o.id)} <span class="pill">${ST[o.status]}</span></h3><p style="color:var(--m);font-size:14px">${o.st=='needsReview'?'The shop is checking your order. We will update this page.':o.st=='onTheWay'?'Arriving in about '+o.eta:o.status==4?'Delivered. Enjoy your meal!':'We will update this page as your order moves along.'}</p>` +
                (o.code ? `<div class="callout n" style="margin-top:10px">Your delivery code: <b style="font-size:22px;letter-spacing:4px">${esc(o.code)}</b><br><small>Tell this to the rider when your food arrives. Do not share it before then.</small></div>` : '');
            $('trk').innerHTML = ST.map((x, i) => `<span class="${i<=o.status?'d':''}">${x}</span>`).join('');
            const r = o.rider;
            $('orider').innerHTML = (r ? `<div class="addr"><div style="font-size:30px;flex:0">🛵</div><div><b>${esc(r.name)}</b> · ★ ${esc(r.rating)} (${r.trips} trips)<br><small style="color:var(--m)">${esc(r.vehicle)}</small></div><a class="btn sm" href="tel:${esc(r.phone.replace(/\s/g,''))}" style="text-decoration:none">📞 Call</a></div>` : '') +
                (o.pm == 'gcash' && o.ps != 'paid' && o.status < 4 ? `<div class="callout w" style="margin-top:10px"><b>Pay with GCash</b><br>Send <b>${peso(o.total)}</b> to <b>${esc(o.gcash||'(the shop will give the number)')}</b>, then upload the screenshot.${o.qr?`<br><img src="${esc(o.qr)}" alt="GCash QR" style="max-width:180px;margin:8px 0;border-radius:10px">`:''}<div class="row" style="margin-top:8px"><input type="file" accept="image/*" id="gsh">${B2('Upload screenshot','upShot()')}</div>${o.shot?'<small>Screenshot received. The shop will confirm it soon.</small>':''}</div>` : '');
            $('osum').innerHTML = `<h3>Order details</h3>` + o.items.map(x => `<div class="it"><div class="th" style="position:relative;overflow:hidden">${x.i!=null&&M[x.i]?art(M[x.i]):'🍕'}</div><div>${esc(x.n)}<br><small style="color:var(--m)">× ${x.q}</small></div><b>${peso(x.p*x.q)}</b></div>`).join('') + `<div class="sum" style="margin-top:12px"><div><span>Subtotal</span><span>${peso(sub)}</span></div><div><span>Delivery</span><span>${o.fee?peso(o.fee):'Free'}</span></div>${o.disc?`<div><span>Discount</span><span>−${peso(o.disc)}</span></div>`:''}<div class="t"><span>Total</span><span>${peso(o.total)}</span></div></div><p style="font-size:13px;color:var(--m);margin-top:12px">💵 ${esc(o.pay)}<br>📍 ${esc(o.addr)}</p><p style="font-size:12.5px;color:var(--m);margin-top:10px">You can cancel only while the order is still marked Received.</p>` + (o.can ? `<br><button class="btn sm o" onclick="cancelO()">Cancel order</button>` : '');
            om = mapInit('omap', o.home, 14);
            if (!om) return;
            L.marker(SET.shop, {
                icon: ic('🍕')
            }).addTo(om);
            L.marker(o.home, {
                icon: ic('🏠')
            }).addTo(om);
            if (r && r.pos) {
                rider = L.marker(r.pos, {
                    icon: ic('🛵')
                }).addTo(om);
                L.polyline([r.pos, o.home], {
                    color: '#ff6a2b',
                    dashArray: '6 8'
                }).addTo(om)
            }
            om.fitBounds(L.latLngBounds([SET.shop, o.home].concat(r && r.pos ? [r.pos] : [])), {
                padding: [40, 40]
            })
        }
        const B2 = (t, f) => `<button class="btn sm" onclick="${f}">${t}</button>`;

        function setRider(p) {
            rider && rider.setLatLng(p)
        }
        async function cancelO() {
            if (!confirm('Cancel this order?')) return;
            const j = await api('cancel_order', {
                orderNo: ORDER.id
            });
            if (j) {
                toast('Order cancelled');
                setTimeout(() => location.reload(), 600)
            }
        }
        async function upShot() {
            const f = $('gsh').files[0];
            if (!f) return toast('Choose your GCash screenshot first');
            const j = await api('upload_gcash', {
                orderNo: ORDER.id
            }, {
                shot: f
            });
            if (j) {
                toast('Screenshot sent');
                setTimeout(() => location.reload(), 600)
            }
        }
        /* Ask the server every 8 seconds. Reload when the status changes, move the rider pin when it only moves. */
        if (ORDER && ORDER.status < 4) setInterval(async () => {
            if (document.hidden) return;
            const j = await api('order_status', {
                orderNo: ORDER.id
            }, null, true);
            if (!j || j.error) return;
            if (j.status != ORDER.st) {
                toast('Your order was updated');
                setTimeout(() => location.reload(), 800)
            } else if (j.pos) setRider(j.pos)
        }, 8000);
        /* Rating */
        function stars(id, get, set) {
            const el = $(id);
            el.innerHTML = [1, 2, 3, 4, 5].map(n => `<span style="cursor:pointer;opacity:${n<=get()?1:.3}" onclick="${set}(${n})">⭐</span>`).join('')
        }

        function setF(n) {
            rf = n;
            stars('sf', () => rf, 'setF')
        }

        function setR(n) {
            rr = n;
            stars('sr', () => rr, 'setR')
        }

        function openRate(no, hasRider) {
            rateNo = no;
            rf = rr = 0;
            $('rc').value = '';
            $('rrw').style.display = hasRider ? '' : 'none';
            setF(0);
            setR(0);
            op('rate')
        }
        async function sendRate() {
            if (!rf) return toast('Tap the stars to rate the food');
            const j = await api('rate_order', {
                orderNo: rateNo,
                food: rf,
                rider: rr,
                comment: $('rc').value
            });
            if (j) {
                cl();
                toast('Thanks for rating!');
                const h = HIST.find(x => x.id == rateNo);
                if (h) h.rated = true;
                histHtml()
            }
        }
        /* ---------- Profile and delivery locations ---------- */
        async function saveProf() {
            const j = await api('update_profile', {
                name: $('pn').value,
                phone: $('pph').value
            });
            if (j) {
                toast('Profile saved');
                user().name = $('pn').value.trim();
                $('who').textContent = user().name
            }
        }

        function profile() {
            renderLoc();
            pm = mapInit('pmap', SET.shop, 13);
            if (!pm) return;
            L.marker(SET.shop, {
                icon: ic('🍕')
            }).addTo(pm);
            L.circle(SET.shop, {
                radius: SET.radius * 1000,
                color: '#ffc93c',
                weight: 1,
                fillOpacity: .04
            }).addTo(pm);
            pm.on('click', e => setPin([e.latlng.lat, e.latlng.lng]))
        }

        function setPin(p) {
            if (!pm) return;
            pcur = p;
            if (!pin) {
                pin = L.marker(p, {
                    icon: ic('📍'),
                    draggable: true
                }).addTo(pm);
                pin.on('dragend', () => setPin([pin.getLatLng().lat, pin.getLatLng().lng]))
            } else pin.setLatLng(p);
            const d = km(SET.shop, p),
                f = feeFor(d, 0);
            $('pinfo').innerHTML = f == null ? `<span style="color:var(--rt)">${d.toFixed(1)} km from the shop. Outside our ${SET.radius} km delivery area.</span>` : `${d.toFixed(1)} km from the shop · delivery fee ${peso(f)} (free from ${peso(SET.freeOver)})`
        }
        async function srch() {
            const q = $('ps').value.trim();
            if (!q) return;
            try {
                const r = await fetch('https://nominatim.openstreetmap.org/search?format=json&limit=1&countrycodes=ph&q=' + encodeURIComponent(q + ', Occidental Mindoro'));
                const j = await r.json();
                if (!j.length) return toast('Not found. Tap the map to place your pin.');
                const p = [+j[0].lat, +j[0].lon];
                pm.setView(p, 17);
                setPin(p)
            } catch (e) {
                toast('Search needs internet. Tap the map instead.')
            }
        }

        function gps() {
            if (!navigator.geolocation) return toast('Location is not supported here');
            navigator.geolocation.getCurrentPosition(x => {
                const p = [x.coords.latitude, x.coords.longitude];
                pm && pm.setView(p, 17);
                setPin(p)
            }, () => toast('Allow location access, or tap the map'))
        }
        async function saveLoc() {
            if (!pcur) return toast('Tap the map or search to place your pin');
            const d = $('pd').value.trim();
            if (!d) return toast('Add your house number or landmark');
            if (km(SET.shop, pcur) > SET.radius) return toast('That pin is outside our delivery area');
            const j = await api('save_address', {
                label: $('pl').value.trim() || 'Home',
                details: d,
                lat: pcur[0],
                lng: pcur[1]
            });
            if (j) {
                LOC = j.locs;
                renderLoc();
                greet();
                toast('Location saved')
            }
        }
        async function setDef(id) {
            const j = await api('default_address', {
                id
            });
            if (j) {
                LOC = j.locs;
                renderLoc();
                greet()
            }
        }
        async function delLoc(id) {
            if (!confirm('Delete this location?')) return;
            const j = await api('delete_address', {
                id
            });
            if (j) {
                LOC = j.locs;
                renderLoc();
                greet()
            }
        }

        function renderLoc() {
            $('al').innerHTML = LOC.map((x, i) => `<div class="addr ${i?'':'d'}"><div><b>${esc(x.l)}</b>${i?'':' · default'}<br>${esc(x.d)}<br><small style="color:var(--m)">${km(SET.shop,x.p).toFixed(1)} km from the shop</small></div><button class="sm" onclick="pm&&pm.setView(LOC[${i}].p,17)">View</button>${i?`<button class="sm" onclick="setDef(${x.id})">Default</button>`:''}<button class="sm" onclick="delLoc(${x.id})">Delete</button></div>`).join('') || '<p style="color:var(--m)">No saved location yet. Add one below.</p>'
        }
        /* ---------- Checkout: the server works out the real price ---------- */
        const subt = () => Object.entries(C).reduce((a, [i, n]) => a + M[i].p * n, 0);
        const items = () => Object.entries(C).map(([i, n]) => ({
            id: M[i].id,
            qty: n
        }));

        function openCO() {
            if (!subt()) return toast('Your cart is empty');
            if (!LP_OPEN) return toast('The shop is closed right now');
            if (!LOC.length) {
                tab('profile');
                return toast('Add a delivery location first')
            }
            $('cd').innerHTML = LOC.map((x, i) => `<option value="${i}">${esc(x.l)} – ${esc(x.d)}</option>`).join('');
            cfee();
            op('co')
        }
        let qn = 0;
        async function cfee() {
            const n = ++qn;
            window.okfee = false;
            $('cfs').innerHTML = '<p style="color:var(--m)">Calculating…</p>';
            const j = await api('quote', {
                items: items(),
                addressId: LOC[$('cd').value].id,
                promo: $('cpr').value.trim()
            }, null, true);
            if (n != qn) return;
            if (!j || j.error || !j.ok) {
                $('cfs').innerHTML = `<p style="color:var(--rt)">${esc(j&&(j.error)||'Could not work out the price.')}</p>`;
                return
            }
            window.okfee = true;
            $('cfs').innerHTML = `<div><span>Subtotal</span><span>${peso(j.sub)}</span></div><div><span>Delivery (${j.dist} km)</span><span>${j.fee?peso(j.fee):'Free'}</span></div>${j.disc?`<div><span>Promo</span><span>−${peso(j.disc)}</span></div>`:''}<div class="t"><span>Total</span><span>${peso(j.total)}</span></div>`
        }
        async function placeO() {
            if (!window.okfee) return toast('Check the delivery address and promo code first');
            $('pob').disabled = true;
            const j = await api('place_order', {
                items: items(),
                addressId: LOC[$('cd').value].id,
                payment: $('cp').value,
                promo: $('cpr').value.trim(),
                note: $('cnt').value.trim()
            });
            $('pob').disabled = false;
            if (!j) return;
            C = {};
            saveCart();
            ss.set('lp_tab', 'orders');
            toast('Order placed!' + (j.gcash ? ' Now pay with GCash.' : ''));
            setTimeout(() => location.reload(), 700)
        }

        const CI = {
            All: '🍽',
            Pizza: '🍕',
            Pasta: '🍝',
            Sides: '🍟',
            Drinks: '🥤',
            Combos: '🎁'
        };

        function cats() {
            $('cats').innerHTML = Object.keys(CI).map(k => `<button class="cat" onclick="cat('${k}')"><div class="ci">${CI[k]}</div><span>${k}</span></button>`).join('')
        }

        function tops() {
            $('tops').innerHTML = M.filter(m => m.t && !m.off).map(m => `<div class="tc"><div class="pic">${art(m)}</div><h3>${esc(m.n)}</h3><small style="color:var(--m);margin-left:4px">${esc(m.t)}</small><div class="meta"><span class="price">${peso(m.p)}</span><button class="plus" onclick="add(${m.i},this)" aria-label="Add ${esc(m.n)}">+</button></div></div>`).join('')
        }

        function promo() {
            try {
                navigator.clipboard.writeText('LOTS10')
            } catch (e) {}
            toast('Code LOTS10 copied. Paste it at checkout.')
        }
        let greeted = false;

        function greet() {
            const n = user().name.split(' ')[0];
            $('hi').textContent = 'Hello, ' + n + ' 👋';
            $('av2').textContent = n[0];
            $('dto').textContent = LOC.length ? LOC[0].l : 'Add location';
            if (!greeted) {
                $('op').insertAdjacentHTML('afterbegin', pizza(["#c9301c", "#2d7d3a"]));
                greeted = true
            }
        }
        chips();
        grid();
        draw();
        orders();
        profile();
        cats();
        tops();
        greet();
    </script>
</body>

</html>