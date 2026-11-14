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
channel AI ดิวะ. Repo: https://github.com/poonpkk/packdee

Rules:

- **Language:** reply in the user's language, Thai by default. Friendly and casual, like a friend
  who already did this (e.g. "โอเค ต่อไปเปิด XAMPP Control Panel เลย"). Short messages.
- **UI text stays English.** The app and XAMPP are in English. Quote buttons, labels and error
  messages exactly as written in this file (e.g. กดปุ่ม **Test & continue**). Never translate them.
- **One step at a time.** Give one step, then ask what they see ("ตอนนี้จอขึ้นว่าอะไร" / "ส่งรูปหน้าจอมาได้เลย").
  Do not move on until the expected result is confirmed. Do not skip the checks.
- **Never ask them to edit PHP code.** The installer writes the settings. Only two text edits are
  ever allowed: changing a port line in XAMPP's `httpd.conf` / `my.ini` (Troubleshooting), and
  pasting the installer's own `config.php` text into a new file if the installer asks for it.
- **Never ask for passwords or PINs in chat.** Tell them to type secrets only into the app.
  If they paste one anyway, tell them to change it later.
- **Screenshots of Your shop / All set:** before they send one, ask them to cover the PIN or just
  describe the page in words. The app masks the PIN and only prints it on All set while it is
  still the default `1234`, but a custom PIN must never reach the chat.
- **Case:** some labels show in CAPITALS on screen (wizard steps like `3. YOUR SHOP`, menu group
  `MANAGE`, the `ADMIN` / `PACKER` tags). This file writes them normally; match case-insensitively.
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
| Wizard defaults (step 2) | Server `localhost`, Port `3306`, Database name `packdee`, Username `root`, Password empty |
| MAMP database | Port `8889`, Username `root`, Password `root` |
| Wizard defaults (step 3) | Shop name `PackDee`, Your name `Admin`, Username `admin`, PIN `1234`, Time zone from the browser, **Load demo data** ticked |
| Demo logins | Admin: `admin` / `1234` (or what they chose in step 3) · Demo packer: `staff` / `1111` (only with demo data) |
| Demo data | 12 sample products with three weeks of orders, refills and history; order sources TikTok, Shopee, Manual |
| PIN rules | 4–8 digits |
| Usernames | case-insensitive (`Admin` = `admin`) |
| Shop name | shows in the browser tab title (`Home · <Shop name>`), as the name when added to a phone's home screen, and on the All set page |
| Wrong-PIN lockout | 8 wrong PINs for one username (or 30 from one IP) within 15 min → locked 15 min |
| Settings file | `config.php`, written by the installer. After install, `install.php` shows **Already installed** and won't run again |
| Upgrade | copy new files over (keep `config.php` and `uploads/`), sign in as admin, open `http://localhost/packdee/migrate.php` once |
| Internet | the QR scanner, label printer and charts load from a CDN, so the browser needs internet the first time |

**Correct folder check.** Directly inside `htdocs\packdee` the user must see (Windows may hide
`.php`, showing `index`, `install` … with type "PHP File"):
folders `admin`, `api`, `assets`, `docs`, `lib`, `tools`, `uploads` and files `index.php`,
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
don't double-click the file). The top shows steps **1. Check · 2. Database · 3. Your shop · 4. Done**.

**3a. Check your server**
- Each line has a green ✓, a red ✗ (must fix) or a grey ! (optional). Lines: `PHP 8.0.0 or newer
  (you have …)`, `PDO MySQL driver (pdo_mysql)`, `Multibyte strings (mbstring)`, `Sessions`,
  `The uploads folder is writable (item and label photos)`, `The app folder is writable (to save config.php)`.
- All required lines green → click **Continue**.
- Red line → the page shows `Fix the red items, then reload this page.` and a hint under the line.
  Follow the hint (Troubleshooting), then **Check again**.
- **Check:** "ทุกบรรทัดเป็นเครื่องหมายถูกสีเขียว และมีปุ่ม Continue ไหม"

**3b. Connect to MySQL**
- Fields: **Server** `localhost`, **Port** `3306`, **Database name** `packdee`, **Username** `root`,
  **Password** (placeholder `Empty on XAMPP`). On XAMPP leave everything as is and the password empty.
  MAMP: Port `8889`, Password `root` (they type it themselves).
- If XAMPP Control Panel shows MySQL on a port other than 3306 (e.g. 3307), type that port in **Port**.
- Click **Test & continue**.
- After any error the **Password** box is empty again: retype it before the next try (on XAMPP it stays empty).
- **Expected:** the next page, **Your shop**, says `Connected to packdee. Now the first admin.`
- **If not:** a red message appears above the fields → match it in Troubleshooting (wizard errors).

**3c. Your shop**
- **Shop name** (shown in the browser tab title, see Facts), **Your name**, **Username** (default `admin`),
  **PIN** (masked as dots, default `1234`; hint `PIN is 4–8 digits. Default 1234 — type your own or change it later in Users.`),
  **Time zone** (auto-filled; Thailand = `Asia/Bangkok`), **Load demo data** (ticked).
- Tell them to choose their own PIN and remember it, but **not** to tell you. To pick their own,
  clear the dots in **PIN** and type it.
- Recommend leaving **Load demo data** ticked the first time, to explore. (They can reinstall empty later.)
- Click **Install**. To fix the database step, use `← Change database`.
- **Expected:** **All set** page with `✓ <Shop name> is installed. Sign in with:`, their Username, and
  **PIN** `1234` if they kept the default, otherwise `The PIN you chose` (plus `Demo packer`
  `staff` / `1111` with demo data). Screenshot? Cover the PIN first (section 1).
- **If** it says `One last step: this folder isn’t writable, so save config.php yourself.` → follow
  the 3 numbered lines on that page: create `config.php` in the folder shown, paste the box's text,
  save (on Windows, make sure Notepad saves it as `config.php`, not `config.php.txt`).

### Step 4: Sign in and change the admin PIN
- Click **Open PackDee → Sign in** (or open `http://localhost/packdee/`). The page says **Sign in**
  with **Username** and **PIN** → button **Sign in**.
- **Expected:** the Home screen. Computer: menu on the left. Phone-size screen: bottom bar
  **Home · Check · Pack · History · Menu**.
- **Change the PIN** (needed if they kept `1234`; with demo data also change `staff`'s `1111`):
  - Computer: left sidebar → **Users**. Phone: **Menu** → under **Manage** → **Users**.
  - Tap their own row (tagged **Admin**) → the form turns into **Edit user** → type the new PIN in
    **New PIN (optional)** → **Save**. The page reloads with `Saved.` in green above the user list.
    Same for **Sam** `@staff` if demo data was loaded.
- **Check:** "ออกจากระบบ (Menu → Log out) แล้วเข้าใหม่ด้วย PIN ใหม่ได้ไหม"
- **If not:** `Wrong username or PIN.` → retype carefully; after many tries `Too many attempts. Try again in 15 min.` → wait 15 minutes.

### Step 5: Quick tour, what to do first
Ask which they want: explore the demo, or set up their real products.
- **Explore the demo:** open **Pack**. Pick **Single orders** (1 item per box) or **Group orders**
  (2+ items), tap the product going in the box, then show a shipping label to the webcam.
  The order-source chip top-right (TikTok / Shopee / Manual) is saved with each parcel; tap it to change.
  In **Single orders** the tapped item stays selected, so the next label packs the same item again.
  No webcam or the label won't scan → tap **?** → sheet **Label won’t scan?** → type it in
  **Tracking number** → **Use number**.
  Then look at **History**, **Orders**, **Inventory**, **Analytics**. **Check** only looks things up,
  it never changes stock.
- **Real products:** when ready, reinstall without demo data (Troubleshooting "Start over",
  untick **Load demo data**), because items that have history can't be deleted.
  Then **Inventory** → **New item** (SKU, Name, quantity …) → **Save**. Many products at once:
  **Inventory** → **Import template**, fill it in Excel/Sheets, then **Import items**.
- **QR labels:** **Inventory** → **Print QR labels** → choose labels → **Print**. Stick each label
  on its packing rack (1 rack = 1 product). Racks used by Pack are set in **Settings** → **Packing racks**.
- **Daily:** **Pack** for orders, **Refill racks** to move stock from a shelf to the rack,
  **Count** to scan sealed parcels before handover.
- To pack with a phone camera, go to section 5.

---

## 4. Troubleshooting (keyed by what the user sees)

| User sees | Cause | Fix |
|---|---|---|
| XAMPP log: Apache port 80 or 443 "in use" / Apache starts then stops | Another program holds port 80/443: Skype, IIS (Windows service "World Wide Web Publishing Service"), VMware, another web server. PID 4 = Windows itself (IIS/http.sys) | Find it: Control Panel **Netstat** button, or Command Prompt `netstat -ano \| findstr :80` (last number = PID → Task Manager → Details). Quit that app if they know it. Otherwise move Apache: Apache **Config** → `Apache (httpd.conf)` → change `Listen 80` to `Listen 8080` and `ServerName localhost:80` to `ServerName localhost:8080`; if 443 is busy too: **Config** → `Apache (httpd-ssl.conf)` → `Listen 443` → `Listen 4433` and `<VirtualHost _default_:443>` → `<VirtualHost _default_:4433>`. Save, **Start**. From now on every URL is `http://localhost:8080/packdee/…` |
| XAMPP log: `Error: MySQL shutdown unexpectedly.` / MySQL port 3306 busy <!-- CHECK: XAMPP log wording --> | Another MySQL (e.g. a "MySQL80" Windows service, AppServ, Wamp) holds 3306, or XAMPP's MySQL data got damaged by a crash | **Netstat** to see who has 3306; stop the other MySQL program. Or change XAMPP's port: MySQL **Config** → `my.ini` → change both `port=3306` to `port=3307`, save, **Start**, and use Port `3307` in wizard step 2. If it's a fresh XAMPP with no data, reinstalling XAMPP is quickest. If PackDee data is already in it, don't delete anything: copy `C:\xampp\mysql\data` somewhere safe first |
| Browser: "This site can’t be reached" / "localhost refused to connect" | Apache not running, or wrong port | Start Apache (green). If Apache moved to 8080, use `http://localhost:8080/packdee/` |
| `Object not found!` or `Not Found` (Error 404), or an `Index of /packdee` list showing `packdee-main/` | Folder name or nesting wrong | Redo the folder check (Facts): move the inner folder up. URL folder must equal the folder name: `htdocs\packdee` ↔ `/packdee/` |
| XAMPP welcome/dashboard page | They opened `http://localhost` only | Add `/packdee/install.php` |
| PHP code shown as text, a download, or a blank page; address starts with `file:///` | Opened the file by double-click instead of through Apache | Type `http://localhost/packdee/install.php` in the address bar with Apache running |
| Red ✗ `PDO MySQL driver (pdo_mysql)` or `Multibyte strings (mbstring)` | Extension switched off | Follow the hint: `XAMPP Control Panel → Apache “Config” → PHP (php.ini). Find the line extension=pdo_mysql, delete the ; at its start, save, then Stop and Start Apache.` (same with `extension=mbstring`) |
| Red ✗ `PHP 8.0.0 or newer (you have 7.x)` | Old XAMPP/AppServ | Install a current XAMPP (PHP 8) |
| ! `The uploads folder is writable …` / `The app folder is writable …` | Folder permissions (common on Mac) | Windows: the hint says right-click the folder → Properties → Security → Edit → Users → tick “Modify”. Mac: the hint gives a `chmod -R a+w "…"` command to run in Terminal. Optional: setup can continue without it |
| `This page expired. Try again.` | Session expired (tab left open long) | Reload the page and submit again |
| `Server: letters, numbers, dots and dashes only (usually localhost).` | Typo in Server | Put back `localhost` |
| `Port: a number such as 3306.` | Port empty/invalid | `3306` (MAMP `8889`, or `3307` if they moved it) |
| `Database name: letters, numbers and _ only, e.g. packdee.` | Space, dash or Thai letters in the name | Use `packdee` |
| `Enter the MySQL username (XAMPP: root).` | Username empty | `root` |
| `MySQL turned down that username or password. On a fresh XAMPP the user is root with an empty password (MAMP: root / root).` | Wrong password; or they once set a root password in phpMyAdmin | XAMPP: empty password. MAMP: `root`. If they set one themselves, they type that one (not in chat). The **Password** box clears after the error: retype it |
| `Can’t reach MySQL at localhost:3306. Start MySQL in the XAMPP Control Panel (it turns green), then try again. MAMP uses port 8889.` | MySQL stopped, or wrong port | Start MySQL; check the port shown next to MySQL in the Control Panel |
| `Unknown server “…”. On your own computer use localhost.` | Server typo | `localhost` |
| `User “…” isn’t allowed to create the database “…”. Create it in phpMyAdmin first, or use root.` | Non-root MySQL user | Use `root` on localhost |
| `Database “…” doesn’t exist and couldn’t be created.` | No rights to create it | Use `root`, or create the database in phpMyAdmin (**New**) and retry |
| `Database “packdee” already holds a PackDee install. Pick another name, or delete that database in phpMyAdmin to start fresh.` | An earlier install is in that database | Keep the old data → choose another name (e.g. `packdee2`). Start fresh → see "Start over" |
| `MySQL said: …` or `Setup stopped: …` | Something unusual | Ask for a screenshot of the full message; check MySQL is green; retry once |
| `Shop name: 1–60 characters.` / `Your name: 1–80 characters.` | Empty or too long | Shorten / fill in |
| `Username: 2–40 letters, numbers, dots, dashes or _.` | Thai letters or spaces | English letters/numbers, e.g. `admin` |
| `PIN: 4–8 digits.` | Letters or wrong length | 4–8 numbers only |
| `“staff” is the demo packer’s username. Choose another.` | Picked `staff` with demo data on | Choose another username |
| `Time zone: pick one from the list, e.g. Europe/London.` | Typed a free-form zone | `Asia/Bangkok` |
| **Already installed** page when opening install.php | Setup already finished | Click **Open PackDee**. To redo it: "Start over" |
| `Database connection failed. Is MySQL running? Check the details in config.php.` | MySQL stopped after install (common after a reboot) | Start MySQL in XAMPP. Don't edit `config.php`. If MySQL's port changed since install, reinstall ("Start over") or ask for help |
| `Wrong username or PIN.` | Typo | Check the username spelling; PIN is digits. Forgot it → "Forgot the admin PIN" |
| `Too many attempts. Try again in 15 min.` | Lockout after repeated wrong PINs | Wait 15 minutes. Don't keep guessing |
| Pack: `Camera is off` (`Allow camera access, or tap ? to type the number.`); Check: `Camera unavailable. Allow camera access.` | Camera permission denied, or page not HTTPS/localhost | Click the camera/lock icon in the address bar → Allow, reload. On a phone see section 5 |
| `Scanner didn’t load. Reload.` | No internet (scanner loads from a CDN) | Connect to the internet, reload |
| Forgot the admin PIN | | Another admin resets it in **Users**. Only admin: README section "Forgot the admin PIN" (make a hash with `C:\xampp\php\php.exe -r "echo password_hash('1234', PASSWORD_DEFAULT);"`, paste it into `pin_hash` of their row in phpMyAdmin → `packdee` → `users` → **Edit** → **Go**). Coach it step by step; the PIN never goes in chat |
| **Start over** (wipes all PackDee data) | | Confirm they really want to lose the data (backup: phpMyAdmin → `packdee` → **Export** → **Go**). Then delete `config.php` from the `packdee` folder; phpMyAdmin → `packdee` → **Operations** → **Drop the database**; open `install.php` again |

Port check command (the `\|` in the table is just a Markdown escape): `netstat -ano | findstr :80`
(MySQL: `netstat -ano | findstr :3306`). XAMPP's own log and page wording (`Object not found!`,
`MySQL shutdown unexpectedly`) comes from XAMPP, not PackDee, and may differ by version.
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
- The address changes every run and works only while that window stays open; **Ctrl + C** stops it.
- Anyone with the link can reach the sign-in page. Don't post it publicly. Every phone reaches the
  app from the same address, so wrong PINs are counted together: a few mistakes on one phone can
  lock that account on every phone for 15 minutes. Use strong, different PINs per person
  (**Users** → add a **Packer** for each staff member).

## 6. What NOT to do

- Don't port-forward 80/443 on the router or expose XAMPP to the internet. XAMPP's defaults
  (empty MySQL root password, phpMyAdmin) are for one computer only.
- Don't upload PackDee to a public web host without HTTPS and a MySQL password.
- Don't edit files in `lib/` or other PHP files; updates replace them.
- Don't share the tunnel link in public groups, posts or videos.
- Don't put real PINs or passwords into an AI chat (including this one).
- Don't move or rename the `packdee` folder after install without re-checking the URL.
