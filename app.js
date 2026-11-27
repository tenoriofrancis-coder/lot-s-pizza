const M = [
  ["Margherita", "Pizza", 299, "Tomato, mozzarella, basil", ["#e63b2e"], ""],
  [
    "Pepperoni",
    "Pizza",
    349,
    "Double pepperoni, mozzarella",
    ["#c9301c", "#e63b2e"],
    "Best seller",
  ],
  [
    "Hawaiian",
    "Pizza",
    349,
    "Ham, pineapple, mozzarella",
    ["#f6d55c", "#f4a6a0"],
    "",
  ],
  [
    "Four Cheese",
    "Pizza",
    389,
    "Mozzarella, cheddar, parmesan, blue",
    ["#fff0a8", "#ffe27a"],
    "",
  ],
  [
    "Supreme",
    "Pizza",
    429,
    "Pepperoni, sausage, peppers, olives",
    ["#c9301c", "#2d7d3a", "#3b2a1a"],
    "Popular",
  ],
  [
    "BBQ Chicken",
    "Pizza",
    379,
    "Smoky chicken, onions, BBQ sauce",
    ["#a4571d", "#e9d3a3"],
    "",
  ],
  ["Carbonara", "Pasta", 249, "Creamy sauce, bacon, parmesan", "🍝", ""],
  ["Baked Lasagna", "Pasta", 279, "Beef ragu, béchamel, mozzarella", "🍝", ""],
  ["Garlic Bread", "Sides", 129, "Toasted, buttery, herby", "🥖", ""],
  [
    "Chicken Wings",
    "Sides",
    229,
    "6 pcs, Buffalo or honey garlic",
    "🍗",
    "Popular",
  ],
  ["Fries", "Sides", 99, "Crispy, salted", "🍟", ""],
  ["Iced Tea", "Drinks", 69, "House-brewed, 16 oz", "🧋", ""],
  ["Cola", "Drinks", 59, "Chilled, 12 oz", "🥤", ""],
  ["Duo Combo", "Combos", 599, "2 medium pizzas + 2 drinks", "🍕", "Save ₱80"],
  [
    "Family Combo",
    "Combos",
    999,
    "3 large pizzas, wings, 4 drinks",
    "🍕",
    "Save ₱200",
  ],
].map((a, i) => ({ i, n: a[0], c: a[1], p: a[2], d: a[3], v: a[4], t: a[5] }));
const peso = (n) => "₱" + n.toLocaleString();
function pizza(cols) {
  let s =
    '<svg viewBox="0 0 120 120"><circle cx="60" cy="60" r="58" fill="#f0a73a"/><circle cx="60" cy="60" r="48" fill="#e63b2e"/><circle cx="60" cy="60" r="45" fill="#ffd96a"/>';
  [
    [40, 38],
    [78, 40],
    [60, 62],
    [36, 76],
    [82, 78],
    [58, 30],
    [60, 90],
    [30, 58],
    [90, 58],
  ].forEach(
    (p, i) =>
      (s += `<circle cx="${p[0]}" cy="${p[1]}" r="7" fill="${cols[i % cols.length]}"/>`),
  );
  return (
    s +
    '<path d="M60 12V108M12 60H108M26 26L94 94M94 26L26 94" stroke="#e8a92d" stroke-width=".8" opacity=".6"/></svg>'
  );
}
/* PHOTOS: an uploaded photo (saved by admin) wins. Else images/<name>.jpg. Else the drawing. */
const slug = (n) => n.toLowerCase().replace(/ /g, "-");
const photo = (n) => ld("lp_photos", {})[slug(n)];
const draw0 = (m) =>
  typeof m.v == "string" ? `<span class="em">${m.v}</span>` : pizza(m.v);
const art = (m) => {
  const src = photo(m.n) || "images/" + slug(m.n) + ".jpg";
  return `<img src="${src}" alt="${m.n}" style="width:100%;height:100%;object-fit:cover;position:absolute;inset:0" onerror="this.outerHTML=this.dataset.f" data-f='${draw0(m).replace(/'/g, "&#39;")}'>`;
};
function savePhoto(name, file, done) {
  if (!file) return;
  const r = new FileReader();
  r.onload = () => {
    const im = new Image();
    im.onload = () => {
      const k = Math.min(1, 800 / Math.max(im.width, im.height)),
        c = document.createElement("canvas");
      c.width = im.width * k;
      c.height = im.height * k;
      c.getContext("2d").drawImage(im, 0, 0, c.width, c.height);
      try {
        const P = ld("lp_photos", {});
        P[slug(name)] = c.toDataURL("image/jpeg", 0.82);
        localStorage.setItem("lp_photos", JSON.stringify(P));
        toast("Photo saved for " + name);
        done && done();
      } catch (e) {
        toast("Storage is full. Use smaller photos.");
      }
    };
    im.onerror = () => toast("That file is not an image");
    im.src = r.result;
  };
  r.readAsDataURL(file);
}
function removePhoto(name, done) {
  const P = ld("lp_photos", {});
  delete P[slug(name)];
  sv("lp_photos", P);
  toast("Photo removed");
  done && done();
}
const $ = (id) => document.getElementById(id);
const PAGES = {
  customer: "customer.html",
  admin: "admin.html",
  staff: "staff.html",
  rider: "rider.html",
};
const ld = (k, d) => {
    try {
      return JSON.parse(localStorage.getItem(k)) || d;
    } catch (e) {
      return d;
    }
  },
  sv = (k, v) => {
    try {
      localStorage.setItem(k, JSON.stringify(v));
    } catch (e) {}
  };
const accts = () => ld("lp_accts", {});
const user = () => ld("lp_user", null);
function guard(role) {
  const u = user();
  if (!u) location.replace("login.html");
  else if (u.role != role && !(role == "staff" && u.role == "admin"))
    location.replace(PAGES[u.role]);
}
function logout() {
  sv("lp_user", null);
  location.href = "login.html";
}
function op(id) {
  $(id).classList.add("on");
}
function cl() {
  document.querySelectorAll(".ov").forEach((o) => o.classList.remove("on"));
}
function toast(t) {
  $("ts").textContent = t;
  $("ts").classList.add("on");
  clearTimeout(toast.t);
  toast.t = setTimeout(() => $("ts").classList.remove("on"), 2000);
}

/* Delivery settings. The Admin edits these in Settings; PHP will load them from the database. */
const SET = {
  shop: [13.2225, 120.5964],
  radius: 10,
  base: 39,
  baseKm: 2,
  perKm: 10,
  freeOver: 500,
};
window.MAPS = [];
function km(a, b) {
  const r = (x) => (x * Math.PI) / 180,
    d = r(b[0] - a[0]),
    e = r(b[1] - a[1]),
    h =
      Math.sin(d / 2) ** 2 +
      Math.cos(r(a[0])) * Math.cos(r(b[0])) * Math.sin(e / 2) ** 2;
  return 12742 * Math.asin(Math.sqrt(h));
}
function feeFor(d, sub) {
  if (d > SET.radius) return null;
  if (sub >= SET.freeOver) return 0;
  return SET.base + Math.max(0, Math.ceil(d - SET.baseKm)) * SET.perKm;
}
const ic = (e) =>
  L.divIcon({
    html: e,
    className: "mk",
    iconSize: [34, 34],
    iconAnchor: [17, 30],
  });
function mapInit(id, c, z) {
  if (!window.L) {
    $(id).innerHTML =
      '<p style="padding:20px;color:#a8957f">The map needs an internet connection.</p>';
    return null;
  }
  const m = L.map(id).setView(c, z || 14);
  L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
    maxZoom: 19,
    attribution: "© OpenStreetMap",
  }).addTo(m);
  MAPS.push(m);
  return m;
}
