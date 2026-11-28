<?php
require __DIR__ . '/lib.php';
require_role('staff', 'admin');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Order board – Lot's a Pizza</title>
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
        <div class="tabs" id="tabs"></div><span class="badge a">Staff</span><span id="who" style="font-size:14px;color:var(--m)"></span><button class="sm" onclick="logout()">Log out</button>
    </header>
    <div class="v on" id="s-board">
        <div class="top">
            <h1>Order board</h1><input id="sq" placeholder="Search order or customer" oninput="render()">
            <div class="sp"><span class="pill b" id="aa"></span><span id="pc" class="pill"></span></div>
            <div class="sp">Busy mode <button class="sw" id="bz" onclick="busy(this)"></button></div>
        </div>
        <div class="board" id="bd"></div>
    </div>
    <div class="toast" id="ts"></div>
    <div id="slip"></div>
    <?php bootstrap_js(['BOARD' => board_data(), 'LIM' => (int)setting('busyThreshold', 10), 'AUTO' => setting('autoAccept', '1') === '1']) ?><script src="app.js"></script>
    <script>
        $('who').textContent = user().name;
        const P = 's',
            TABS = [
                ['board', 'Orders']
            ];

        function tab(t) {
            document.querySelectorAll('.v').forEach(v => v.classList.toggle('on', v.id == P + '-' + t));
            $('tabs').innerHTML = TABS.map(x => `<button class="${x[0]==t?'on':''}" onclick="tab('${x[0]}')">${x[1]}</button>`).join('');
            scrollTo(0, 0)
        }
        tab(TABS[0][0]);
        let OS = LP_BOARD.orders,
            RID = LP_BOARD.riders,
            BUSY = LP_BOARD.busy;
        const LIM = LP_LIM;
        const COLS = [
            ['review', 'Needs review', '#ffc93c'],
            ['preparing', 'Preparing', '#ff6a2b'],
            ['ready', 'Ready for pickup', '#3fbf6f'],
            ['out', 'Out for delivery', '#4aa3ff']
        ];
        const find = id => OS.find(o => o.id == id),
            B = (t, f, c) => `<button class="btn sm ${c||''}" onclick="${f}">${t}</button>`;

        function foot(o) {
            const gp = o.pay == 'GCash' && !o.paid;
            if (o.c == 'review') return gp ? B('Reject', `rej('${o.id}')`, 'o') : B('Accept', `mv('${o.id}','preparing')`, 'g') + B('Reject', `rej('${o.id}')`, 'o');
            if (o.c == 'preparing') return (o.st == 'received' ? B('Start preparing', `mv('${o.id}','preparing')`, 'g') : '') + B('Mark ready', `mv('${o.id}','ready')`, 'y');
            if (o.c == 'ready') return RID.length ? `<select id="as-${o.id}">${RID.map(r=>`<option value="${r.id}">${esc(r.n)} · ★${r.r.toFixed(1)} · ${r.a} active</option>`).join('')}</select>` + B('Assign rider', `asg('${o.id}')`, 'g') : '<span class="pill r">No riders online</span>';
            return o.offered ? `<span class="pill y">🛵 Offered to ${esc(o.offered)} · waiting</span>` : `<span class="pill b">🛵 ${esc(o.rider)}</span>`
        }

        function card(o) {
            const gp = o.pay == 'GCash' && !o.paid;
            return `<div class="oc2"><div class="oh"><b>#${esc(o.id)}</b><span class="age ${o.m>=15?'late':''}">⏱ ${o.m} min</span><span class="pill ${gp?'r':'b'}">${o.pay}${o.pay=='GCash'?(o.paid?' · paid':' · waiting'):''}</span></div>
<div class="cu"><b>${esc(o.who)}</b><a href="tel:${esc(o.ph.replace(/\s/g,''))}">📞 ${esc(o.ph)}</a><div class="ad">📍 ${esc(o.addr)} · ${o.km} km</div></div>
<ul class="li">${o.items.map(i=>`<li><span class="qt">${i[0]}×</span>${esc(i[1])}</li>`).join('')}</ul>
${o.why&&o.c=='review'?`<div class="callout w">⚠ ${esc(o.why)}</div>`:''}
${o.note?`<div class="callout n">📝 ${esc(o.note)}</div>`:''}
${gp?`<div class="callout w">Waiting for GCash payment<div class="row">${B('View screenshot',`shot('${o.id}')`,'o')}${B('Mark as paid',`pay('${o.id}')`,'y')}</div></div>`:''}
<div class="ft"><span class="tt">${peso(o.total)}</span>${foot(o)}</div><button class="btn sm o prt" onclick="prn('${o.id}')"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="vertical-align:-3px;margin-right:6px"><path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="9" rx="2"/><path d="M6 14h12v7H6z"/></svg>Print slip</button></div>`
        }

        function render() {
            const q = ($('sq').value || '').toLowerCase(),
                L = OS.filter(o => (o.id + o.who).toLowerCase().includes(q));
            $('bd').innerHTML = COLS.map(([k, t, c]) => {
                const X = L.filter(o => o.c == k);
                return `<div class="col" style="--cc:${c}"><h3 style="display:flex;justify-content:space-between;align-items:center">${t}<span class="pill">${X.length}</span></h3>${X.map(card).join('')||'<div class="empty">No orders</div>'}</div>`
            }).join('');
            const n = OS.filter(o => o.c == 'preparing').length;
            $('pc').textContent = n + ' / ' + LIM + ' preparing';
            $('pc').className = 'pill ' + (n >= LIM ? 'r' : 'b');
            $('bz').classList.toggle('on', BUSY);
            $('aa').textContent = !LP_AUTO ? 'Auto-accept off' : BUSY ? 'Auto-accept paused (busy)' : 'Auto-accept on'
        }
        async function refresh() {
            const j = await api('board');
            if (!j) return;
            OS = j.orders;
            RID = j.riders;
            BUSY = j.busy;
            render()
        }
        async function go(a, d, msg) {
            const j = await api(a, d);
            if (!j) {
                refresh();
                return
            }
            if (msg) toast(msg);
            refresh()
        }

        function mv(id, to) {
            go('st_move', {
                orderNo: id,
                to
            }, 'Order #' + id + ' moved')
        }

        function pay(id) {
            go('st_paid', {
                orderNo: id
            }, 'Marked as paid')
        }

        function rej(id) {
            const r = prompt('Why are you rejecting this order? (the customer will be told)', '');
            if (r === null) return;
            go('st_reject', {
                orderNo: id,
                reason: r
            }, 'Order rejected')
        }

        function asg(id) {
            const s = $('as-' + id),
                n = s.options[s.selectedIndex].text.split(' · ')[0];
            go('st_assign', {
                orderNo: id,
                riderId: s.value
            }, 'Sent to ' + n + '. Waiting for the rider to accept.')
        }

        function busy(b) {
            const on = !b.classList.contains('on');
            BUSY = on;
            render();
            go('st_busy', {
                on: on ? 1 : 0
            }, on ? 'Busy mode on: auto-accept paused' : 'Busy mode off')
        }

        function shot(id) {
            const o = find(id);
            if (!o.shot) return toast('The customer has not uploaded a screenshot yet.');
            window.open('doc.php?t=gcash&order=' + encodeURIComponent(id), '_blank')
        }

        function prn(id) {
            const o = find(id);
            $('slip').innerHTML = `<b>LOT'S A PIZZA</b><br>Order #${esc(o.id)}<br>------------------------<br>${o.items.map(i=>i[0]+'x '+esc(i[1])).join('<br>')}<br>------------------------<br>Total: ${peso(o.total)}<br>Pay: ${o.pay}${o.pay=='GCash'?(o.paid?' (paid)':' (NOT PAID)'):''}<br>------------------------<br>${esc(o.who)}<br>${esc(o.ph)}<br>${esc(o.addr)}<br>${o.note?'Note: '+esc(o.note):''}`;
            print()
        }
        render();
        /* New orders appear by themselves. Skip the refresh while someone is choosing a rider. */
        setInterval(() => {
            if (document.hidden) return;
            const a = document.activeElement;
            if (a && a.tagName == 'SELECT' && $('bd').contains(a)) return;
            refresh()
        }, 8000);
    </script>
</body>

</html>