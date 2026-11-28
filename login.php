<?php
require __DIR__ . '/lib.php';
$u = me();
if ($u) {
    header('Location: ' . home_for($u['role']));
    exit;
}
try {
    if (!one("SELECT id FROM users WHERE role='admin' LIMIT 1")) {
        header('Location: setup.php');
        exit;
    }
} catch (Throwable $e) {
    header('Location: setup.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Log in – Lot's a Pizza</title>
    <script>
        try {
            var t = localStorage.getItem('lp_theme') || (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');
            document.documentElement.dataset.theme = t
        } catch (e) {}
    </script>
    <link rel="stylesheet" href="style.css">
</head>

<body>
    <div class="lg">
        <div class="l">
            <div>
                <div class="logo" style="font-size:34px;margin-bottom:10px">Lot's a Pizza</div>
                <div class="st" style="min-height:330px">
                    <div class="pz" id="pz" style="width:300px"><i></i><i></i><i></i></div>
                </div>
                <h1 style="font-size:34px">Hot pizza, lots of it.</h1>
                <p style="color:var(--m);margin-top:8px">Mamburao, Occidental Mindoro</p>
            </div>
        </div>
        <div class="r">
            <div class="fm">
                <h2 id="t" style="font-size:30px">Welcome back</h2>
                <div class="seg"><button class="on" id="b1" onclick="mode('in')">Log in</button><button id="b2" onclick="mode('up')">Sign up</button></div>
                <div id="nm" style="display:none"><label>Full name</label><input id="n"></div><label>Email</label><input id="e" type="email" autocomplete="email"><label>Password</label><input id="p" type="password" autocomplete="current-password">
                <div id="ph" style="display:none"><label>Phone</label><input id="pn" inputmode="tel" placeholder="09xx xxx xxxx"></div>
                <div id="rf" style="display:none"><label>Vehicle</label><select id="vh">
                        <option>Motorcycle</option>
                        <option>Bicycle</option>
                    </select><label>Plate number</label><input id="pl"><label>Photo of your ID</label><input type="file" accept="image/*" id="idf"><label>Photo of your driver's license</label><input type="file" accept="image/*" id="lic"></div>
                <label class="chk" id="cf" style="display:none"><input type="checkbox" id="ck">I agree that Lot's a Pizza may store my name, phone, location and documents to process orders and deliveries.</label>
                <div class="err" id="err"></div><br><button class="btn" style="width:100%" id="go" onclick="submit()">Log in</button>
                <p style="text-align:center;margin-top:18px;font-size:14px;color:var(--m)" id="ap">Want to deliver for us? <a href="#" style="color:var(--yt)" onclick="mode('rider');return false">Apply as a rider</a></p>
            </div>
        </div>
    </div>
    <div class="toast" id="ts"></div><?php bootstrap_js() ?><script src="app.js"></script>
    <script>
        $('pz').insertAdjacentHTML('beforeend', pizza(["#e63b2e", "#c9301c"]));
        let mo = 'in';

        function mode(m) {
            mo = m;
            const up = m != 'in';
            $('b1').classList.toggle('on', m == 'in');
            $('b2').classList.toggle('on', m == 'up');
            $('nm').style.display = $('ph').style.display = $('cf').style.display = up ? 'block' : 'none';
            $('rf').style.display = m == 'rider' ? 'block' : 'none';
            $('ap').style.display = m == 'in' ? 'block' : 'none';
            $('go').textContent = m == 'in' ? 'Log in' : m == 'up' ? 'Create account' : 'Send application';
            $('t').textContent = m == 'in' ? 'Welcome back' : m == 'up' ? 'Join Lot\'s a Pizza' : 'Apply as a rider';
            $('err').textContent = '';
            $('err').style.color = 'var(--rt)'
        }
        async function submit() {
            const E = x => {
                $('err').style.color = 'var(--rt)';
                $('err').textContent = x
            };
            const e = $('e').value.trim().toLowerCase(),
                p = $('p').value;
            if (!/\S+@\S+\.\S+/.test(e) || p.length < 6) return E('Enter a valid email and a password of at least 6 characters.');
            if (mo != 'in') {
                if (!$('n').value.trim()) return E('Enter your full name.');
                if (!/^09\d{9}$/.test($('pn').value.replace(/\s/g, ''))) return E('Enter a valid phone number, like 0917 123 4567.');
                if (mo == 'rider' && (!$('pl').value.trim() || !$('idf').files[0] || !$('lic').files[0])) return E('Add your plate number, ID photo and license photo.');
                if (!$('ck').checked) return E('Please agree to the privacy notice.')
            }
            const d = {
                email: e,
                password: p
            };
            let files = {},
                act = 'login';
            if (mo != 'in') {
                act = 'register';
                Object.assign(d, {
                    mode: mo == 'up' ? 'customer' : 'rider',
                    name: $('n').value.trim(),
                    phone: $('pn').value.trim(),
                    privacy: 1
                });
                if (mo == 'rider') {
                    Object.assign(d, {
                        vehicle: $('vh').value,
                        plate: $('pl').value.trim()
                    });
                    files = {
                        idphoto: $('idf').files[0],
                        license: $('lic').files[0]
                    }
                }
            }
            $('go').disabled = true;
            const j = await api(act, d, files, true);
            $('go').disabled = false;
            if (!j || j.error) return E(j ? j.error : 'Something went wrong.');
            if (j.pending) {
                mode('in');
                $('err').style.color = 'var(--bt)';
                return $('err').textContent = j.msg
            }
            const app = {
                customer: 'the ordering page',
                admin: 'the Admin panel',
                staff: 'the order board',
                rider: 'the Rider app'
            } [j.role];
            $('err').style.color = 'var(--bt)';
            $('err').textContent = 'Welcome, ' + j.name + '. Opening ' + app + '…';
            setTimeout(() => location.href = j.url, 700)
        }
        document.addEventListener('keydown', e => {
            if (e.key == 'Enter' && e.target.tagName == 'INPUT' && e.target.type != 'file' && e.target.type != 'checkbox') submit()
        });
    </script>
</body>

</html>