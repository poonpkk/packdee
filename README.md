<p align="center"><img src="docs/logo.png" alt="PackDee by AI ดิวะ" width="460"></p>

# PackDee

แอปแพ็กของฟรีสำหรับร้านออนไลน์ แตะสินค้าที่ใส่กล่อง สแกนใบปะหน้า สต็อกตัดเอง ทุกอย่างมีประวัติ

A free scan-to-pack stock app for small online shops, by AI ดิวะ. Plain PHP +
MySQL, runs on XAMPP.

> **ให้ AI ช่วยติดตั้ง:** ส่งลิงก์ไฟล์ [AI-INSTALL.md](AI-INSTALL.md) ให้ ChatGPT / Claude / Gemini แล้วพิมพ์ว่า "ช่วยติดตั้งให้หน่อย" ·
> **Let an AI install it with you:** give ChatGPT, Claude or Gemini the link to [AI-INSTALL.md](AI-INSTALL.md).

On **Pack** you tap the items going into the box, then scan the shipping label
with the phone camera. Stock comes off the packing rack and the parcel is logged
with who packed it, what, from which rack and when. Each packing rack holds one
product (1 rack = 1 SKU) and carries a QR label; you scan those rack labels in
**Check**, **Refill racks** and **Count**.

## Screenshots

| Home | Pack | Check |
|---|---|---|
| ![Home](docs/screenshots/home.png) | ![Pack](docs/screenshots/pack.png) | ![Check](docs/screenshots/check.png) |

| Inventory | Analytics | QR labels |
|---|---|---|
| ![Inventory](docs/screenshots/inventory.png) | ![Analytics](docs/screenshots/analytics.png) | ![Labels](docs/screenshots/labels.png) |

## What's inside

- **Pack:** tap the items, scan the shipping label, next parcel. Single and
  multi-item orders, one parcel per label, a warning if a label was already
  packed. No camera? Type the tracking number, or pack without a label.
- **Check:** scan a rack QR, a shelf or a shipping label to see stock or the
  order. It never changes anything.
- **Refill racks:** move stock from a shelf to its packing rack. The item total
  stays the same and the move is logged.
- **Count:** scan sealed parcels before handover to see what each one holds.
- **Orders** with cancel and return (stock goes back), **History** with filters,
  corrections and CSV export, **Inventory** with locations, low-stock flags,
  photos, CSV import/export and printable QR labels, and **Analytics**.
- **Users:** sign in with a username and a 4–8 digit PIN. Two roles: Admin and Packer.
- One codebase for phone and desktop. Add it to your phone's home screen.

## Quick start (XAMPP)

1. Install [XAMPP](https://www.apachefriends.org/) (PHP 8 or newer).
2. Download this repository (green **Code** button → **Download ZIP**), unzip it
   and name the folder `packdee`.
3. Put it in XAMPP's `htdocs` folder:
   - Windows: `C:\xampp\htdocs\packdee`
   - Mac: `/Applications/XAMPP/htdocs/packdee`
4. Open the **XAMPP Control Panel** and **Start** Apache and MySQL.
5. Open <http://localhost/packdee/install.php>.
6. Follow the three steps. The XAMPP defaults are already filled in (server
   `localhost`, port `3306`, user `root`, empty password, database `packdee`).
   Leave **Load demo data** ticked to get a sample shop.
7. Click **Open PackDee → Sign in**.

Demo logins (with demo data):

| Who | Username | PIN | Role |
|---|---|---|---|
| You | `admin` (or what you chose) | `1234` (or what you chose) | Admin |
| Demo packer | `staff` | `1111` | Packer |

**MAMP (Mac):** use MAMP's `htdocs` and <http://localhost:8888/packdee/install.php>;
on the database step use port `8889` and password `root`.
**Web hosting:** upload the folder, create a MySQL database in your control
panel, then open `install.php` on your domain.

## Use it on your phone

Phones only allow the camera on **HTTPS** pages. `http://localhost/packdee/`
works on the computer itself, but `http://192.168.x.x/...` on the Wi-Fi does not.
The quickest fix is a free [Cloudflare Tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/do-more-with-tunnels/trycloudflare/):

```
cloudflared tunnel --url http://localhost:80
```

Open the `https://….trycloudflare.com` address it prints, plus `/packdee/`, on
your phone. Press **Ctrl + C** to stop it when you're done.

- Anyone with the link can reach your sign-in page while the tunnel runs. Don't
  post it anywhere public.
- Through the tunnel every phone reaches the app from the same address, so the
  wrong-PIN lockout is shared: a few wrong PINs on one phone can lock that
  account on every phone for 15 minutes.

The QR scanner, label printer and charts load from a CDN, so the browser needs
internet the first time.

## Good to know

- **Packing racks:** the locations Pack takes stock from are set in
  **Settings → Packing racks**. If a new rack doesn't show up on Pack or Home,
  check that it's ticked there.
- **Deleting items:** only items with no history can be deleted. For anything
  else, untick **Active** on the item instead; its history stays intact.
- **Change the demo PINs** (`1234`, `1111`) in **Users** before you use it for real.
- **Editing CSS or JS?** Bump `APP_VERSION` in `lib/db.php`, or phones keep the
  old cached files.

## Forgot the admin PIN

Another admin can set a new PIN in **Users**. If you are the only admin:

1. Make a new PIN hash (replace `1234` with the PIN you want). In a Command Prompt:

   ```
   C:\xampp\php\php.exe -r "echo password_hash('1234', PASSWORD_DEFAULT);"
   ```

   (Mac XAMPP: `/Applications/XAMPP/xamppfiles/bin/php -r "…"`.) Copy the whole
   line it prints; it starts with `$2y$`.
2. Open phpMyAdmin (<http://localhost/phpmyadmin>) → database `packdee` → table
   `users` → **Edit** on your admin row.
3. Paste it into `pin_hash` in place of the old value and click **Go**.
4. Sign in with that PIN, then change it in **Users**.

Last resort: reinstall (below). That deletes all data.

## Backup, update, reinstall

- **Backup:** phpMyAdmin → database `packdee` → **Export** → **Go**. Keep the
  `.sql` file and your `uploads/` folder.
- **Update to a new version:** back up first. Replace the app files with the new
  ones, but keep your `config.php` and `uploads/`. Sign in as an admin and open
  <http://localhost/packdee/migrate.php> once. Running it twice is safe.
- **Reinstall:** delete `config.php`, then in phpMyAdmin open `packdee` →
  **Operations** → **Drop the database**, and open `install.php` again.

To add the demo shop to an empty install later: `php tools/seed-demo.php`
(Windows XAMPP: `C:\xampp\php\php.exe tools\seed-demo.php`).

## For developers

- No framework, no build step, no Composer. PHP 8 + PDO, vanilla JS, one
  stylesheet (`assets/app.css`, design tokens at the top).
- `lib/migrations.php` is the schema. Add a numbered step at the end of
  `schema_steps()`; never edit a step that has shipped.
- Every stock change writes a row to `movements`; `items.qty` is always the total
  of that item's `item_locations`.
- `config.php` holds your database password and is git-ignored.
- Fonts are IBM Plex Sans Thai and IBM Plex Mono, self-hosted in `assets/fonts/`
  under the SIL Open Font License.

## Credits

PackDee by AI ดิวะ — @aidiwa, YouTube: [link]

## License

[PolyForm Shield 1.0.0](LICENSE). Copyright (c) 2026 poonpkk.

In plain words: **use it free, don't resell it.** You can use and change PackDee
for any purpose, including running your own shop or business. What you
can't do is sell it, rebrand it, or offer it (paid or free) as a competing stock
app or service. The [LICENSE](LICENSE) file is the legal text; this summary is not.

**ภาษาไทย:** ใช้ฟรี แก้ไขได้ ใช้กับร้านหรือธุรกิจของคุณเองได้ แต่ห้ามนำไปขาย
เปลี่ยนชื่อแบรนด์ หรือแจกจ่ายเป็นแอปสต็อกคู่แข่ง
