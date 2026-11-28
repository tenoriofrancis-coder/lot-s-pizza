# Lot's a Pizza (PHP + MySQL)

Ito ang PHP na bersyon ng HTML prototype mo. Totoo na ang login, menu, orders, rider tracking at admin. Wala na ang sample data at localStorage.

## Paano i-install (XAMPP o hosting)

1. I-copy ang folder na ito sa `htdocs/` (o sa `public_html/`). Kailangan ang PHP 7.4+ at MySQL/MariaDB.
2. Gumawa ng database sa phpMyAdmin, piliin ito, tapos **Import** ang `database.sql`.
3. Buksan ang `config.php` at ilagay ang DB name, user at password.
4. Buksan sa browser ang `setup.php` at gawin ang unang **Admin**. Pagkatapos, **burahin ang `setup.php`**.
5. Mag-login sa Admin → Staff → **+ Add staff** para sa mga empleyado. Ang mga rider ay nag-aapply sa login page, tapos aaprubahan mo sa Admin → Riders.
6. Settings → ilagay ang tamang oras, GCash number, at i-drag ang pin sa mismong shop mo.

Dapat may `HTTPS` ang site kapag live, kasi kailangan ito ng GPS ng rider.

## Subukan kung nakakonekta ang database
Buksan sa browser ang **`db_connect.php`** (hal. `http://localhost/lot-s-pizza-main/db_connect.php`). Sinusuri nito: PHP driver, MySQL, pangalan ng database, ang 20 tables, ang starting data, at kung nakakapag-save. Kapag berde lahat, nakakonekta na. Kapag live na ang site, itakda ang `APP_DEBUG` sa `false` sa `config.php`, o burahin ang pagbukas nito sa publiko.

## Mga file

| File                                   | Gamit                                                         |
| -------------------------------------- | ------------------------------------------------------------- |
| `login.php`, `logout.php`, `setup.php` | Login, sign up, rider application, unang admin                |
| `customer.php`                         | Menu, cart, checkout, orders, profile, mapa                   |
| `staff.php`                            | Order board (nag-a-update ng sarili kada 8 segundo)           |
| `rider.php`                            | Rider app, GPS, delivery code                                 |
| `admin.php`                            | Overview, menu, promo, riders, staff, settings                |
| `api.php`                              | Lahat ng aksyon (may CSRF at role check)                      |
| `doc.php`                              | Ligtas na pagbukas ng ID, lisensya at GCash screenshot        |
| `lib.php`, `config.php`                | Helpers, settings, at login/session                           |
| `db_connect.php`                       | Ang nag-iisang koneksyon sa MySQL, at test page               |
| `private/`                             | ID, lisensya, GCash screenshots. Hindi mabubuksan ng browser. |
| `uploads/`                             | Mga larawan ng menu (public)                                  |

## Ano ang binago sa logic

- **Presyo, delivery fee, promo at distansya ay kinukuwenta ng server.** Hindi pinagkakatiwalaan ang numero mula sa browser.
- Ang order ay may status na `needsReview` kung busy mode, sobra ang COD limit ng bagong customer, GCash na hindi pa bayad, o puno na ang kusina. Kung hindi, `received` agad.
- Pwedeng i-cancel ng customer ang order hanggang `Received` lang.
- **Delivery code** (4 digits) ay nakikita ng customer kapag ready na ang order. Sa server ito chine-check kapag pinindot ng rider ang _Delivered_.
- Lalabas lang sa listahan ng staff ang rider na online at nagpadala ng GPS sa nakaraang 3 minuto.
- Ang mga password ay naka-`password_hash`. May limit sa maling login (8 sa loob ng 15 minuto).

## Hindi pa kasama

- Laki (Small/Medium/Large) at add-ons. Nasa database na ang tables, pero ang UI ay base price lang pa.
- Notifications at email sa password reset. Ang "Reset password" ng admin ay gumagawa ng temporary password na ibibigay mo sa tao.
- Awtomatikong pag-verify ng GCash. Si staff ang tumitingin sa screenshot at pumipindot ng _Mark as paid_.
- Strikes sa COD na tinanggihan. May column na sa database pero walang button pa.
