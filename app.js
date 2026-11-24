const M = [["Margherita", "Pizza", 299, "Tomato, mozzarella, basil", ["#e63b2e"], ""], ["Pepperoni", "Pizza", 349, "Double pepperoni, mozzarella", ["#c9301c", "#e63b2e"], "Best seller"], ["Hawaiian", "Pizza", 349, "Ham, pineapple, mozzarella", ["#f6d55c", "#f4a6a0"], ""], ["Four Cheese", "Pizza", 389, "Mozzarella, cheddar, parmesan, blue", ["#fff0a8", "#ffe27a"], ""], ["Supreme", "Pizza", 429, "Pepperoni, sausage, peppers, olives", ["#c9301c", "#2d7d3a", "#3b2a1a"], "Popular"], ["BBQ Chicken", "Pizza", 379, "Smoky chicken, onions, BBQ sauce", ["#a4571d", "#e9d3a3"], ""], ["Carbonara", "Pasta", 249, "Creamy sauce, bacon, parmesan", "🍝", ""], ["Baked Lasagna", "Pasta", 279, "Beef ragu, béchamel, mozzarella", "🍝", ""], ["Garlic Bread", "Sides", 129, "Toasted, buttery, herby", "🥖", ""], ["Chicken Wings", "Sides", 229, "6 pcs, Buffalo or honey garlic", "🍗", "Popular"], ["Fries", "Sides", 99, "Crispy, salted", "🍟", ""], ["Iced Tea", "Drinks", 69, "House-brewed, 16 oz", "🧋", ""], ["Cola", "Drinks", 59, "Chilled, 12 oz", "🥤", ""], ["Duo Combo", "Combos", 599, "2 medium pizzas + 2 drinks", "🍕", "Save ₱80"], ["Family Combo", "Combos", 999, "3 large pizzas, wings, 4 drinks", "🍕", "Save ₱200"]].map((a, i) => ({ i, n: a[0], c: a[1], p: a[2], d: a[3], v: a[4], t: a[5] }));
const peso = n => '₱' + n.toLocaleString();
function pizza(cols) {
    let s = '<svg viewBox="0 0 120 120"><circle cx="60" cy="60" r="58" fill="#f0a73a"/><circle cx="60" cy="60" r="48" fill="#e63b2e"/><circle cx="60" cy="60" r="45" fill="#ffd96a"/>';
    [[40, 38], [78, 40], [60, 62], [36, 76], [82, 78], [58, 30], [60, 90], [30, 58], [90, 58]].forEach((p, i) => s += `<circle cx="${p[0]}" cy="${p[1]}" r="7" fill="${cols[i % cols.length]}"/>`);
    return s + '<path d="M60 12V108M12 60H108M26 26L94 94M94 26L26 94" stroke="#e8a92d" stroke-width=".8" opacity=".6"/></svg>'
}
const art = m => typeof m.v == 'string' ? `<span class="em">${m.v}</span>` : pizza(m.v);
const $ = id => document.getElementById(id);
const PAGES = { customer: 'customer.html', admin: 'admin.html', rider: 'rider.html' };
const ld = (k, d) => { try { return JSON.parse(localStorage.getItem(k)) || d } catch (e) { return d } }, sv = (k, v) => { try { localStorage.setItem(k, JSON.stringify(v)) } catch (e) { } };
/* Demo accounts. In PHP the "role" column in the users table decides this. */
const DEMO = { 'customer@demo.com': { name: 'Juan Dela Cruz', role: 'customer', pw: '123456' }, 'admin@demo.com': { name: 'Admin', role: 'admin', pw: '123456' }, 'rider@demo.com': { name: 'Ben R.', role: 'rider', pw: '123456' } };
const accts = () => Object.assign({}, DEMO, ld('lp_accts', {}));
const user = () => ld('lp_user', null);
function guard(role) { const u = user(); if (!u) location.replace('login.html'); else if (u.role != role) location.replace(PAGES[u.role]) }
function logout() { sv('lp_user', null); location.href = 'login.html' }
function op(id) { $(id).classList.add('on') } function cl() { document.querySelectorAll('.ov').forEach(o => o.classList.remove('on')) }
function toast(t) { $('ts').textContent = t; $('ts').classList.add('on'); clearTimeout(toast.t); toast.t = setTimeout(() => $('ts').classList.remove('on'), 2000) }
