const M = window.LP_M || []; /* from the database (PHP) */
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
/* PHOTOS: photo uploaded by the Admin (saved on the server) wins. Else images/<name>.jpg. Else the drawing. */
const slug = (n) => n.toLowerCase().replace(/ /g, "-");
const draw0 = (m) =>
  typeof m.v == "string" ? `<span class="em">${m.v}</span>` : pizza(m.v);
const art = (m) => {
  const src = m.photo || "images/" + slug(m.n) + ".jpg";
  return `<img src="${src}" alt="${esc(m.n)}" style="width:100%;height:100%;object-fit:cover;position:absolute;inset:0" onerror="this.outerHTML=this.dataset.f" data-f='${draw0(m).replace(/'/g, "&#39;")}'>`;
};
const $ = (id) => document.getElementById(id);
const PAGES = {
  customer: "customer.php",
  admin: "admin.php",
  staff: "staff.php",
  rider: "rider.php",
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
const user = () => window.LP_ME;
function logout() {
  location.href = "logout.php";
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

/* Delivery settings. The Admin edits these in Settings. PHP puts them in window.LP_SET. */
const SET = window.LP_SET;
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

/* Light / dark mode: remembers the choice, otherwise follows the phone or computer setting */
function toggleTheme() {
  const d = document.documentElement,
    n = d.dataset.theme == "light" ? "dark" : "light";
  d.dataset.theme = n;
  try {
    localStorage.setItem("lp_theme", n);
  } catch (e) {}
  paintTheme();
}
function paintTheme() {
  const b = document.getElementById("thm");
  if (b) {
    b.textContent =
      document.documentElement.dataset.theme == "light" ? "🌙" : "☀️";
    b.title =
      b.getAttribute("aria-label") == "x"
        ? ""
        : "Switch to " +
          (document.documentElement.dataset.theme == "light"
            ? "dark"
            : "light") +
          " mode";
  }
}
(function () {
  const b = document.createElement("button");
  b.id = "thm";
  b.className = "sm thm";
  b.setAttribute("aria-label", "Switch between light and dark mode");
  b.onclick = toggleTheme;
  const h = document.querySelector("header");
  if (h) h.appendChild(b);
  else {
    b.classList.add("fl");
    document.body.appendChild(b);
  }
  paintTheme();
})();

/* ---------- Server calls ---------- */
const esc = (x) =>
  String(x == null ? "" : x).replace(
    /[&<>"']/g,
    (c) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[
        c
      ],
  );
/* api('action',{field:value},{fileField:File},raw). Returns the JSON, or null after showing the error (raw=true returns errors too). */
async function api(action, data, files, raw) {
  const f = new FormData();
  f.append("action", action);
  f.append("csrf", window.LP_CSRF);
  for (const k in data || {}) {
    const v = data[k];
    f.append(k, v !== null && typeof v === "object" ? JSON.stringify(v) : v);
  }
  for (const k in files || {}) if (files[k]) f.append(k, files[k]);
  let j;
  try {
    const r = await fetch("api.php", {
      method: "POST",
      body: f,
      credentials: "same-origin",
    });
    j = await r.json();
  } catch (e) {
    if (raw) return { error: "No connection. Try again." };
    toast("No connection. Try again.");
    return null;
  }
  if (j.error) {
    if (raw) return j;
    toast(j.error);
    if (/log in again/i.test(j.error))
      setTimeout(() => (location.href = "login.php"), 1200);
    return null;
  }
  return j;
}
