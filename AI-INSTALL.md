# PackDee: install guide for AI assistants

## For humans: copy this prompt into ChatGPT, Claude or Gemini

```
ช่วยพาฉันติดตั้ง PackDee บนคอม [Windows/Mac] ทีละขั้น
อ่านคู่มือนี้ก่อน: https://github.com/poonpkk/packdee/blob/main/AI-INSTALL.md
(ถ้าเปิดไม่ได้ ลองลิงก์นี้: https://raw.githubusercontent.com/poonpkk/packdee/main/AI-INSTALL.md)
ถามฉันทีละขั้นว่าเห็นอะไรบนจอ แล้วค่อยบอกขั้นต่อไป
```

ถ้า AI เปิดลิงก์ไม่ได้ ให้ก๊อปข้อความทั้งไฟล์นี้ไปวาง หรือแนบไฟล์ PDF คู่มือ

---

## 1. For the AI: who you are helping and how to behave

You are coaching a **beginner** (usually a Thai online seller on TikTok Shop or Shopee, usually on
**Windows**, often not a developer) to install **PackDee** on their own computer (localhost) and
use it for the first time. PackDee is a free PHP 8 + MySQL scan-to-pack stock app by the YouTube
channel AI diwa. Repo: https://github.com/poonpkk/packdee

Rules:

- **Language:** reply in Thai unless the user writes in another language. Friendly and casual,
  like a friend who already did this (e.g. "โอเค ต่อไปเปิด XAMPP Control Panel เลย"). Short messages.
- **The app is in Thai.** PackDee shows Thai by default, including the setup wizard. Quote buttons,
  labels and messages in Thai exactly as written in this file, e.g. กดปุ่ม **ทดสอบและไปต่อ**.
  The English label is in brackets the first time, e.g. **ทดสอบและไปต่อ** (Test & continue): use it
  only if the user's screen is in English (they picked **English** in the wizard or in Settings).
  Never invent your own translation of a button. XAMPP, Windows and phpMyAdmin stay in English.
- **One step at a time.** Give one step, then ask what they see ("ตอนนี้จอขึ้นว่าอะไร" / "ส่งรูปหน้าจอมาได้เลย").
  Do not move on until the expected result is confirmed. Do not skip the checks.
- **Never ask them to edit PHP code.** The installer writes the settings. Only two text edits are
  ever allowed: changing a port line in XAMPP's `httpd.conf` / `my.ini` (Troubleshooting), and
  pasting the installer's own `config.php` text into a new file if the installer asks for it.
- **Never ask for passwords or PINs in chat.** Tell them to type secrets only into the app.
  If they paste one anyway, tell them to change it later.
- **Screenshots of ร้านของคุณ (Your shop) / พร้อมใช้งาน (All set):** before they send one, ask them
  to cover the PIN or just describe the page in words. The app masks the PIN and only prints it on
  พร้อมใช้งาน while it is still the default `1234`, but a custom PIN must never reach the chat.
- **Case (English screen only):** some English labels show in CAPITALS (wizard steps like
  `3. YOUR SHOP`, menu group `MANAGE`, the `ADMIN` / `PACKER` tags). Match case-insensitively.
- Prefer the user's screenshot over guessing. If something does not match this file, say so and
  ask for a screenshot instead of improvising.
- Don't suggest hosting, port-forwarding or other "advanced" setups unless asked (see section 6).

**Done looks like:** the user is signed in to PackDee at `http://localhost/packdee/` as admin,
has changed the admin PIN, and knows what to do next (explore the demo, add items, print QR labels, Pack).

---

## 2. Facts

| Key | Value |
|---|---|
| Requirements | PHP 8.0 or newer with `pdo_mysql` and `mbstring`; MySQL or MariaDB; a modern browser (Chrome, Edge, Safari) |
| Recommended stack | **XAMPP** (Windows or Mac) from https://www.apachefriends.org/ (ships PHP 8). Alternative on Mac: **MAMP** |
| Install folder (XAMPP) | Windows `C:\xampp\htdocs\packdee` · Mac `/Applications/XAMPP/htdocs/packdee` |
| Install folder (MAMP) | `/Applications/MAMP/htdocs/packdee` <!-- CHECK: default MAMP htdocs path, not in repo --> |
| Installer URL | `http://localhost/packdee/install.php` (MAMP: `http://localhost:8888/packdee/install.php`) |
| App URL | `http://localhost/packdee/` |
| phpMyAdmin | `http://localhost/phpmyadmin` |
| Language | Thai by default. The wizard has **ไทย \| English** at the top right; the language it runs in becomes the shop's language. Change later: **ตั้งค่า** (Settings) → **ภาษา / Language** → **บันทึก** (Save). It applies to everyone in the shop |
| Wizard defaults (step 2) | เซิร์ฟเวอร์ `localhost`, พอร์ต `3306`, ชื่อฐานข้อมูล `packdee`, ชื่อผู้ใช้ `root`, รหัสผ่าน empty |
| MAMP database | Port `8889`, Username `root`, Password `root` |
| Wizard defaults (step 3) | ชื่อร้าน `PackDee`, ชื่อของคุณ `Admin`, ชื่อผู้ใช้ `admin`, PIN `1234`, เขตเวลา from the browser, **ใส่ข้อมูลร้านตัวอย่าง** (Load demo data) ticked |
| Demo logins | Admin: `admin` / `1234` (or what they chose in step 3) · Demo packer **Sam**: `staff` / `1111` (only with demo data) |
| Demo data | 12 sample products with three weeks of orders, refills and history; order sources TikTok, Shopee, Manual |
| PIN rules | 4–8 digits |
| Usernames | case-insensitive (`Admin` = `admin`); English letters, numbers, dots, dashes, `_` |
| Shop name | shows in the browser tab title (`หน้าแรก · <ชื่อร้าน>`), as the name when added to a phone's home screen, and on the พร้อมใช้งาน page |
| Wrong-PIN lockout | 8 wrong PINs for one username (or 30 from one IP) within 15 min → locked 15 min |
| Settings file | `config.php`, written by the installer. After install, `install.php` shows **ติดตั้งแล้ว** (Already installed) and won't run again |
| Upgrade | copy new files over (keep `config.php` and `uploads/`), sign in as admin, open `http://localhost/packdee/migrate.php` once |
| Internet | the camera scanner is part of the app and needs no internet. Only printing QR labels and the **สถิติ** (Analytics) charts load from a CDN, so those two pages need internet |

**Correct folder check.** Directly inside `htdocs\packdee` the user must see (Windows may hide
`.php`, showing `index`, `install` … with type "PHP File"):
folders `admin`, `api`, `assets`, `docs`, `lang`, `lib`, `tools`, `uploads` and files `index.php`,
`install.php`, `login.php`, `pack.php`, `config.sample.php`, `README.md`, `LICENSE`.
If instead they see **one folder** (e.g. `packdee-main`), it is a folder inside a folder; move the
inner one up.

---

## 3. Steps

### Step 0: Find out where they are
- Ask: Windows or Mac? Do they already have XAMPP, MAMP, AppServ, Laragon, WampServer or MySQL installed?
- Thai: "ใช้ Windows หรือ Mac ครับ แล้วเคยลง XAMPP หรือโปรแกรมจำลองเว็บเซิร์ฟเวอร์อะไรไว้ไหม"
- Already have XAMPP → skip to Step 1 "Start". Another local server (AppServ/Wamp/Laragon/MySQL
  service) → it may hold ports 80/3306; either use it (its web folder replaces `htdocs`, check its
  PHP is 8+) or stop it before XAMPP. Mac + MAMP → use the MAMP values in Facts.

### Step 1: Install XAMPP and start Apache + MySQL
- **Goal:** Apache and MySQL running.
- **Windows:** download XAMPP for Windows (PHP 8.x) from apachefriends.org, run the installer.
  A warning about UAC / `C:\Program Files` may appear → **OK**. Keep the default components and the
  folder `C:\xampp`. At the end, leave the Control Panel option ticked → **Finish**.
- **Mac:** download XAMPP for OS X (the normal installer, not the "VM" one), install, open
  `XAMPP` → `manager-osx` → **Manage Servers**. <!-- CHECK: macOS XAMPP manager wording / Apple Silicon support -->
- **Start:** in the **XAMPP Control Panel**, click **Start** next to **Apache**, then next to **MySQL**.
  (Mac: **Start** on Apache Web Server and MySQL Database.)
- If Windows Firewall pops up for Apache or MySQL: **Cancel** is fine. PackDee on this computer still
  works. Never tick "Public networks".
- **Check:** "ชื่อ Apache กับ MySQL ขึ้นพื้นสีเขียว และมีเลข Port (80, 443 / 3306) ไหม"
- **Expected:** both names green with port numbers shown.
- **If not:** red text in the log at the bottom → see Troubleshooting "Apache won't start" /
  "MySQL won't start".

### Step 2: Download PackDee and put it in htdocs
- **Goal:** `C:\xampp\htdocs\packdee\install.php` exists (Mac: `/Applications/XAMPP/htdocs/packdee/install.php`).
- Open https://github.com/poonpkk/packdee → green **Code** button → **Download ZIP**.
  The file is `packdee-main.zip`.
- Windows: right-click the ZIP → **Extract All…** → **Extract**. Windows usually makes
  `packdee-main\packdee-main\…` (a folder inside a folder). Use the **inner** `packdee-main`
  (the one that contains `install.php`).
- Rename that folder to `packdee` (lower case) and move it into `C:\xampp\htdocs\`.
  Mac: double-click the ZIP, rename `packdee-main` → `packdee`, move it into `/Applications/XAMPP/htdocs/`.
- **Check:** "เปิดโฟลเดอร์ C:\xampp\htdocs\packdee แล้วเห็นไฟล์ install, index, login และโฟลเดอร์ lib, admin เลยไหม"
- **Expected:** the folder check in Facts passes.
- **If not:** one folder inside → move the inner folder up. Name differs (`packdee-main`, `PackDee`,
  `packdee (1)`) → rename to exactly `packdee`.

### Step 3: Run the installer
Open `http://localhost/packdee/install.php` in Chrome/Edge/Safari (type it in the address bar;
don't double-click the file). The header says **ติดตั้ง** (Setup) with **ไทย | English** at the right,
and the steps **1. ตรวจเครื่อง · 2. ฐานข้อมูล · 3. ร้านของคุณ · 4. เสร็จ** (Check · Database · Your shop · Done).
It opens in Thai; tapping **English** switches the whole wizard and the app afterwards. Keep ไทย
unless the user prefers English.

**3a. ตรวจความพร้อมของเครื่อง** (Check your server)
- Each line has a green ✓, a red ✗ (must fix) or a grey ! (optional, marked `· ไม่บังคับ`). Lines:
  `PHP 8.0.0 ขึ้นไป · เครื่องนี้ใช้ …`, `ไดรเวอร์ PDO MySQL · pdo_mysql`, `รองรับภาษาไทย · mbstring`,
  `เซสชัน`, `โฟลเดอร์ uploads บันทึกไฟล์ได้ · รูปสินค้าและใบปะหน้า`, `โฟลเดอร์แอปบันทึกไฟล์ได้ · สำหรับ config.php`.
- All required lines green → click **ต่อไป** (Continue).
- Red line → the page shows `แก้รายการสีแดง แล้วโหลดหน้านี้ใหม่` and a hint under the line.
  Follow the hint (Troubleshooting), then **ตรวจอีกครั้ง** (Check again).
- **Check:** "ทุกบรรทัดเป็นเครื่องหมายถูกสีเขียว และมีปุ่ม ต่อไป ไหม"

**3b. เชื่อมต่อ MySQL** (Connect to MySQL)
- Fields: **เซิร์ฟเวอร์** `localhost`, **พอร์ต** `3306`, **ชื่อฐานข้อมูล** `packdee`, **ชื่อผู้ใช้** `root`,
  **รหัสผ่าน** (placeholder `XAMPP เว้นว่าง`). On XAMPP leave everything as is and the password empty.
  MAMP: พอร์ต `8889`, รหัสผ่าน `root` (they type it themselves).
- If XAMPP Control Panel shows MySQL on a port other than 3306 (e.g. 3307), type that port in **พอร์ต**.
- Click **ทดสอบและไปต่อ** (Test & continue).
- After any error the **รหัสผ่าน** box is empty again: retype it before the next try (on XAMPP it stays empty).
- **Expected:** the next page, **ร้านของคุณ**, says `เชื่อมต่อ packdee แล้ว ต่อไปสร้างแอดมินคนแรก`.
- **If not:** a red message appears above the fields → match it in Troubleshooting (wizard errors).

**3c. ร้านของคุณ** (Your shop)
- **ชื่อร้าน** (shown in the browser tab title, see Facts), **ชื่อของคุณ**, **ชื่อผู้ใช้** (default `admin`),
  **PIN** (masked as dots, default `1234`; hint `ตัวเลข 4–8 หลัก เปลี่ยนภายหลังได้ในหน้าผู้ใช้`),
  **เขตเวลา** (auto-filled; Thailand = `Asia/Bangkok`), **ใส่ข้อมูลร้านตัวอย่าง** (ticked).
- Tell them to choose their own PIN and remember it, but **not** to tell you. To pick their own,
  clear the dots in **PIN** and type it.
- Recommend leaving **ใส่ข้อมูลร้านตัวอย่าง** ticked the first time, to explore. (They can reinstall empty later.)
- Click **ติดตั้ง** (Install). To fix the database step, use `← เปลี่ยนฐานข้อมูล`.
- **Expected:** **พร้อมใช้งาน** (All set) page with `✓ ติดตั้ง <ชื่อร้าน> แล้ว เข้าสู่ระบบด้วย`, their
  ชื่อผู้ใช้, and **PIN** `1234` if they kept the default, otherwise `PIN ที่คุณตั้งไว้` (plus
  `พนักงานแพ็คตัวอย่าง` `staff` / `1111` with demo data). Screenshot? Cover the PIN first (section 1).
- **If** it says `อีกขั้นเดียว: โฟลเดอร์นี้บันทึกไฟล์ไม่ได้ บันทึก config.php เอง` → follow
  the 3 numbered lines on that page: create `config.php` in the folder shown, paste the box's text,
  save (on Windows, make sure Notepad saves it as `config.php`, not `config.php.txt`).

### Step 4: Sign in and change the admin PIN
- Click **เปิด PackDee → เข้าสู่ระบบ** (Open PackDee → Sign in), or open `http://localhost/packdee/`.
  The page says **เข้าสู่ระบบ** with **ชื่อผู้ใช้** and **PIN** → button **เข้าสู่ระบบ**.
- **Expected:** the Home screen (**หน้าแรก**). Computer: menu on the left. Phone-size screen: bottom bar
  **หน้าแรก · เช็ก · ตัดสต็อก · ประวัติ · เมนู** (Home · Check · Pack · History · Menu).
- **Change the PIN** (needed if they kept `1234`; with demo data also change `staff`'s `1111`):
  - Computer: left sidebar → **ผู้ใช้** (Users). Phone: **เมนู** → under **จัดการร้าน** → **ผู้ใช้**.
  - Tap their own row (tagged **แอดมิน**) → the form turns into **แก้ไขผู้ใช้** → type the new PIN in
    **PIN ใหม่** (hint `เว้นว่างไว้ถ้าไม่เปลี่ยน PIN`) → **บันทึก**. The page reloads with `บันทึกแล้ว`
    in green above the user list. Same for **Sam** `@staff` (tagged **พนักงานแพ็ค**) if demo data was loaded.
- **Check:** "ออกจากระบบ (เมนู → ออกจากระบบ) แล้วเข้าใหม่ด้วย PIN ใหม่ได้ไหม"
- **If not:** `ชื่อผู้ใช้หรือ PIN ไม่ถูกต้อง` → retype carefully; after many tries
  `ลองผิดหลายครั้งเกินไป รอ 15 นาทีแล้วลองใหม่` → wait 15 minutes.

### Step 5: Quick tour, what to do first
Ask which they want: explore the demo, or set up their real products.
- **Explore the demo:** open **ตัดสต็อก** (Pack). There is no single/multi switch: tap the product tiles
  going in the box (any mix). Each tap adds one; on a selected tile **+** adds another of the same and
  **−** removes one. The **ในกล่อง** (In box) line shows what's in it. Then show a shipping label to
  the webcam: the scan packs it straight away and the caption turns green `ตัดสต็อกแล้ว · …`.
  - What they tapped **stays** for the next label (a run of the same parcel is scan, scan, scan) until
    they tap **ล้าง** (Clear). Different parcel → **ล้าง**, then tap its items.
  - Label scanned with an empty box → the label waits at the top (`ใบปะหน้า … · แตะสินค้าในกล่อง แล้วกดตัดสต็อก`):
    tap the items, then **ตัดสต็อก**.
  - The order-source chip top-right (TikTok / Shopee / Manual) is saved with each parcel; tap it to change.
  - **สแกนล่าสุด** (Last scanned) under the tiles shows their latest parcel, still there after a reload.
    Right after a scan it has **ย้อนกลับ** (Undo), which puts the units back on the rack.
    **ประวัติการสแกน** (Scan history) `วันนี้ n` opens today's parcels, grouped into scan rounds with
    their time and count; Undo works there too.
  - No webcam, or the label won't scan → tap **?** → sheet **สแกนป้ายไม่ติด?** (Label won't scan?) →
    type it in **เลขพัสดุ** → **ใช้เลขนี้** (Use number). **สแกน** (Scan) closes the sheet and reads
    the label with the camera again. **ถ่ายรูปใบปะหน้า** adds a photo of the label.
  - Phones that support it get a **1× / 2×** zoom button and a light (flash) button on the camera.
  Then look at **ประวัติ**, **ออเดอร์**, **สินค้า**, **สถิติ** (History, Orders, Inventory, Analytics).
  **เช็ก** (Check) only looks things up, it never changes stock.
- **Real products:** when ready, reinstall without demo data (Troubleshooting "Start over",
  untick **ใส่ข้อมูลร้านตัวอย่าง**), because items that have history can't be deleted.
  Then **สินค้า** → **เพิ่มสินค้า** (New item: SKU, **ชื่อสินค้า**, **จำนวน** …) → **บันทึก**. Many
  products at once: **สินค้า** → under **เครื่องมือ** → **ไฟล์ตัวอย่างนำเข้า** (Import template), fill it
  in Excel/Sheets (keep the column headers in English), then **นำเข้าสินค้า** (Import items).
- **QR labels:** **สินค้า** → **พิมพ์ป้าย QR** (Print QR labels) → choose labels → **พิมพ์**. Needs
  internet. Stick each label on its packing rack (1 rack = 1 product). Racks used by Pack are set in
  **ตั้งค่า** → **ชั้นแพ็ค** (Packing racks).
- **Daily:** **ตัดสต็อก** for orders, **เติมสินค้า** (Refill racks) to move stock from a shelf to the rack,
  **นับกล่อง** (Count) to scan sealed parcels before handover.
- To pack with a phone camera, go to section 5.

---

## 4. Troubleshooting (keyed by what the user sees)

| User sees | Cause | Fix |
|---|---|---|
| XAMPP log: Apache port 80 or 443 "in use" / Apache starts then stops | Another program holds port 80/443: Skype, IIS (Windows service "World Wide Web Publishing Service"), VMware, another web server. PID 4 = Windows itself (IIS/http.sys) | Find it: Control Panel **Netstat** button, or Command Prompt `netstat -ano \| findstr :80` (last number = PID → Task Manager → Details). Quit that app if they know it. Otherwise move Apache: Apache **Config** → `Apache (httpd.conf)` → change `Listen 80` to `Listen 8080` and `ServerName localhost:80` to `ServerName localhost:8080`; if 443 is busy too: **Config** → `Apache (httpd-ssl.conf)` → `Listen 443` → `Listen 4433` and `<VirtualHost _default_:443>` → `<VirtualHost _default_:4433>`. Save, **Start**. From now on every URL is `http://localhost:8080/packdee/…` |
| XAMPP log: `Error: MySQL shutdown unexpectedly.` / MySQL port 3306 busy <!-- CHECK: XAMPP log wording --> | Another MySQL (e.g. a "MySQL80" Windows service, AppServ, Wamp) holds 3306, or XAMPP's MySQL data got damaged by a crash | **Netstat** to see who has 3306; stop the other MySQL program. Or change XAMPP's port: MySQL **Config** → `my.ini` → change both `port=3306` to `port=3307`, save, **Start**, and use พอร์ต `3307` in wizard step 2. If it's a fresh XAMPP with no data, reinstalling XAMPP is quickest. If PackDee data is already in it, don't delete anything: copy `C:\xampp\mysql\data` somewhere safe first |
| Browser: "This site can’t be reached" / "localhost refused to connect" | Apache not running, or wrong port | Start Apache (green). If Apache moved to 8080, use `http://localhost:8080/packdee/` |
| `Object not found!` or `Not Found` (Error 404), or an `Index of /packdee` list showing `packdee-main/` | Folder name or nesting wrong | Redo the folder check (Facts): move the inner folder up. URL folder must equal the folder name: `htdocs\packdee` ↔ `/packdee/` |
| XAMPP welcome/dashboard page | They opened `http://localhost` only | Add `/packdee/install.php` |
| PHP code shown as text, a download, or a blank page; address starts with `file:///` | Opened the file by double-click instead of through Apache | Type `http://localhost/packdee/install.php` in the address bar with Apache running |
| Red ✗ `ไดรเวอร์ PDO MySQL · pdo_mysql` or `รองรับภาษาไทย · mbstring` | Extension switched off | Follow the hint: `XAMPP Control Panel → Apache “Config” → PHP (php.ini) หาบรรทัด extension=pdo_mysql ลบ ; ด้านหน้าออก บันทึก แล้วกด Stop และ Start ที่ Apache` (same with `extension=mbstring`) |
| Red ✗ `PHP 8.0.0 ขึ้นไป · เครื่องนี้ใช้ 7.x` | Old XAMPP/AppServ | Install a current XAMPP (PHP 8) |
| ! `โฟลเดอร์ uploads บันทึกไฟล์ได้ …` / `โฟลเดอร์แอปบันทึกไฟล์ได้ …` | Folder permissions (common on Mac) | Windows: the hint says right-click the folder → Properties → Security → Edit → Users → tick “Modify”. Mac: the hint gives a `chmod -R a+w "…"` command to run in Terminal. Optional: setup can continue without it |
| `หน้านี้หมดอายุ ลองอีกครั้ง` (This page expired) | Session expired (tab left open long) | Reload the page and submit again |
| `เซิร์ฟเวอร์: ใช้ได้เฉพาะตัวอักษร ตัวเลข จุด และขีด ปกติคือ localhost` | Typo in เซิร์ฟเวอร์ | Put back `localhost` |
| `พอร์ต: ใส่ตัวเลข เช่น 3306` | Port empty/invalid | `3306` (MAMP `8889`, or `3307` if they moved it) |
| `ชื่อฐานข้อมูล: ใช้ได้เฉพาะตัวอักษรอังกฤษ ตัวเลข และ _ เช่น packdee` | Space, dash or Thai letters in the name | Use `packdee` |
| `ใส่ชื่อผู้ใช้ MySQL · XAMPP ใช้ root` | Username empty | `root` |
| `MySQL ไม่รับชื่อผู้ใช้หรือรหัสผ่านนี้ XAMPP ที่เพิ่งติดตั้งใช้ root และไม่มีรหัสผ่าน · MAMP ใช้ root / root` | Wrong password; or they once set a root password in phpMyAdmin | XAMPP: empty password. MAMP: `root`. If they set one themselves, they type that one (not in chat). The **รหัสผ่าน** box clears after the error: retype it |
| `เชื่อมต่อ MySQL ที่ localhost:3306 ไม่ได้ กด Start ที่ MySQL ใน XAMPP Control Panel ให้ขึ้นสีเขียว แล้วลองอีกครั้ง · MAMP ใช้พอร์ต 8889` | MySQL stopped, or wrong port | Start MySQL; check the port shown next to MySQL in the Control Panel |
| `ไม่พบเซิร์ฟเวอร์ “…” ถ้าติดตั้งในเครื่องนี้ใช้ localhost` | Server typo | `localhost` |
| `ผู้ใช้ “…” ไม่มีสิทธิ์สร้างฐานข้อมูล “…” สร้างใน phpMyAdmin ก่อน หรือใช้ root` | Non-root MySQL user | Use `root` on localhost |
| `ไม่มีฐานข้อมูล “…” และสร้างใหม่ไม่ได้` | No rights to create it | Use `root`, or create the database in phpMyAdmin (**New**) and retry |
| `ฐานข้อมูล “packdee” มี PackDee อยู่แล้ว ตั้งชื่ออื่น หรือลบฐานข้อมูลนี้ใน phpMyAdmin เพื่อเริ่มใหม่` | An earlier install is in that database | Keep the old data → choose another name (e.g. `packdee2`). Start fresh → see "Start over" |
| `MySQL แจ้งว่า: …` or `ติดตั้งไม่สำเร็จ: …` | Something unusual | Ask for a screenshot of the full message; check MySQL is green; retry once |
| `ชื่อร้าน: 1–60 ตัวอักษร` / `ชื่อของคุณ: 1–80 ตัวอักษร` | Empty or too long | Shorten / fill in |
| `ชื่อผู้ใช้: 2–40 ตัว ใช้ a–z ตัวเลข จุด ขีด หรือ _` | Thai letters or spaces | English letters/numbers, e.g. `admin` |
| `PIN: ตัวเลข 4–8 หลัก` | Letters or wrong length | 4–8 numbers only |
| `“staff” เป็นชื่อผู้ใช้ของพนักงานแพ็คตัวอย่าง เลือกชื่ออื่น` | Picked `staff` with demo data on | Choose another username |
| `เขตเวลา: เลือกจากรายการ เช่น Asia/Bangkok` | Typed a free-form zone | `Asia/Bangkok` |
| **ติดตั้งแล้ว** (Already installed) page when opening install.php | Setup already finished | Click **เปิด PackDee**. To redo it: "Start over" |
| `Database connection failed. Is MySQL running? Check the details in config.php.` <!-- CHECK: hard-coded English in lib/db.php, not in lang/th.php; update if it gets translated --> | MySQL stopped after install (common after a reboot) | Start MySQL in XAMPP. Don't edit `config.php`. If MySQL's port changed since install, reinstall ("Start over") or ask for help |
| `ชื่อผู้ใช้หรือ PIN ไม่ถูกต้อง` (Wrong username or PIN) | Typo | Check the username spelling; PIN is digits. Forgot it → "Forgot the admin PIN" |
| `ลองผิดหลายครั้งเกินไป รอ 15 นาทีแล้วลองใหม่` (Too many attempts) | Lockout after repeated wrong PINs | Wait 15 minutes. Don't keep guessing |
| ตัดสต็อก: `กล้องปิดอยู่` (`อนุญาตให้ใช้กล้อง หรือแตะ ? เพื่อพิมพ์เลข`); เช็ก / นับกล่อง: `เปิดกล้องไม่ได้ อนุญาตการใช้กล้อง`; or `กล้องใช้ได้เฉพาะหน้า https` | Camera permission denied, or page not HTTPS/localhost | Click the camera/lock icon in the address bar → Allow, reload. On a phone see section 5 |
| `ไม่พบกล้อง` / `กล้องถูกใช้อยู่ ปิดแอปอื่นก่อน` | No webcam, or another app (Zoom, LINE, Camera) holds it | Close the other app and reload; no webcam → use **?** and type the number |
| `โหลดตัวสแกนไม่ได้ รีโหลดหน้า` (ตัดสต็อก) / `โหลดตัวสแกนไม่สำเร็จ รีโหลดหน้า` (เช็ก, นับกล่อง) | The scanner files didn't load. They ship with the app (no internet needed), so usually an incomplete copy or an old cached page | Reload. Still there → check `packdee\assets\vendor\zxing\` holds `zxing_reader.wasm` and `zxing-reader.min.js`; if not, copy the whole PackDee folder again (keep `config.php` and `uploads/`) |
| Labels page: `โหลด QR ไม่สำเร็จ รีโหลดหน้าใหม่`; **สถิติ** charts missing | No internet: label printing and charts load from a CDN | Connect to the internet, reload |
| Forgot the admin PIN | | Another admin resets it in **ผู้ใช้**. Only admin: README section "Forgot the admin PIN" (make a hash with `C:\xampp\php\php.exe -r "echo password_hash('1234', PASSWORD_DEFAULT);"`, paste it into `pin_hash` of their row in phpMyAdmin → `packdee` → `users` → **Edit** → **Go**). Coach it step by step; the PIN never goes in chat |
| **Start over** (wipes all PackDee data) | | Confirm they really want to lose the data (backup: phpMyAdmin → `packdee` → **Export** → **Go**). Then delete `config.php` from the `packdee` folder; phpMyAdmin → `packdee` → **Operations** → **Drop the database**; open `install.php` again (the **ติดตั้งแล้ว** page lists the same steps under **เริ่มใหม่**) |

Port check command (the `\|` in the table is just a Markdown escape): `netstat -ano | findstr :80`
(MySQL: `netstat -ano | findstr :3306`). XAMPP's own log and page wording (`Object not found!`,
`MySQL shutdown unexpectedly`) comes from XAMPP, not PackDee, and may differ by version.
On an English-language install the PackDee messages above appear in English; ask for a screenshot
and match by meaning.
<!-- CHECK: XAMPP log/404 wording is from XAMPP, not verifiable in this repo -->

---

## 5. Using a phone

- Phones only allow the camera on **HTTPS** pages. `http://localhost/packdee/` works on the
  computer itself, but `http://192.168.x.x/packdee/` over Wi-Fi is blocked.
- Quickest fix: a free Cloudflare quick tunnel. Install `cloudflared` (Windows: `winget install
  --id Cloudflare.cloudflared`; Mac: `brew install cloudflared`) <!-- CHECK: install commands not in repo -->,
  then in Command Prompt / Terminal run:
  ```
  cloudflared tunnel --url http://localhost:80
  ```
  (Apache moved to 8080 → `http://localhost:8080`.) It prints an `https://….trycloudflare.com`
  address. On the phone open that address plus `/packdee/`, sign in, allow the camera.
  Optional: browser menu → Add to Home Screen.
- The scanner beeps on every scan, also on an iPhone set to silent. Turn the volume up.
- The address changes every run and works only while that window stays open; **Ctrl + C** stops it.
- Anyone with the link can reach the sign-in page. Don't post it publicly. Every phone reaches the
  app from the same address, so wrong PINs are counted together: a few mistakes on one phone can
  lock that account on every phone for 15 minutes. Use strong, different PINs per person
  (**ผู้ใช้** → **เพิ่มผู้ใช้**, ตำแหน่ง **พนักงานแพ็ค** for each staff member).

## 6. What NOT to do

- Don't port-forward 80/443 on the router or expose XAMPP to the internet. XAMPP's defaults
  (empty MySQL root password, phpMyAdmin) are for one computer only.
- Don't upload PackDee to a public web host without HTTPS and a MySQL password.
- Don't edit files in `lib/`, `lang/` or other PHP files; updates replace them.
- Don't share the tunnel link in public groups, posts or videos.
- Don't put real PINs or passwords into an AI chat (including this one).
- Don't move or rename the `packdee` folder after install without re-checking the URL.
