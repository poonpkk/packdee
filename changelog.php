<?php
require_once __DIR__ . '/lib/layout.php';
require_login();

// Newest first. Bump APP_VERSION in lib/db.php when you add an entry here.
// Each entry carries both languages; the page shows the shop's.
$log = [
    ['1.1.0', '2026-11-28', [
        'en' => [
            'The app is now in Thai by default, with an English switch in Settings',
            'New camera scanner on Pack, Check, Count and the Orders and History scan button: faster, and reads labels that are slightly blurry or further away',
            'Only the code inside the viewfinder is read, so a code next to it is never picked up by mistake',
            'Camera: 1× / 2× zoom and a light button, on phones that support them',
            'Pack: no Single / Group switch. Tap any mix of items, + for two of the same, then scan the label',
            'Pack: what you tapped stays for every label after it until Clear',
            'Pack: Last scanned shows your latest parcel, even after a reload, and glows green when a scan goes through. Undo is right on it',
            'Pack: Scan history splits today’s parcels into sessions, each with its time and count',
            'Pack: the ? sheet has a Scan button that reads the label again',
            'Pack: the viewfinder is taller',
            'The scan beep plays on iPhones set to silent',
            'Orders and History still show Single or Group for each parcel',
        ],
        'th' => [
            'แอปเป็นภาษาไทยโดยค่าเริ่มต้น และสลับเป็น English ได้ในตั้งค่า',
            'สแกนเนอร์กล้องใหม่ในหน้าตัดสต็อก เช็ก นับกล่อง และปุ่มสแกนในออเดอร์และประวัติ: เร็วขึ้น อ่านป้ายที่เบลอเล็กน้อยหรืออยู่ไกลได้',
            'อ่านเฉพาะโค้ดที่อยู่ในกรอบ โค้ดที่วางอยู่ข้าง ๆ จะไม่ถูกอ่านผิด',
            'กล้อง: ซูม 1× / 2× และปุ่มเปิดไฟ บนมือถือที่รองรับ',
            'ตัดสต็อก: ไม่ต้องเลือกชิ้นเดียว / หลายชิ้นแล้ว แตะสินค้าได้ทุกแบบ กด + เมื่อมีสินค้าเดียวกันสองชิ้น แล้วสแกนใบปะหน้า',
            'ตัดสต็อก: สินค้าที่แตะไว้อยู่ต่อทุกใบปะหน้าจนกว่าจะกดล้าง',
            'ตัดสต็อก: สแกนล่าสุดแสดงกล่องล่าสุดของคุณแม้โหลดหน้าใหม่ และเรืองสีเขียวเมื่อสแกนสำเร็จ กดย้อนกลับได้ที่ตรงนั้นเลย',
            'ตัดสต็อก: ประวัติการสแกนแบ่งพัสดุของวันนี้เป็นรอบ แต่ละรอบมีเวลาและจำนวน',
            'ตัดสต็อก: หน้าต่าง ? มีปุ่มสแกนเพื่ออ่านใบปะหน้าอีกครั้ง',
            'ตัดสต็อก: ช่องกล้องสูงขึ้น',
            'เสียงสแกนดังบน iPhone ที่เปิดโหมดเงียบ',
            'ออเดอร์และประวัติยังแสดงชิ้นเดียวหรือหลายชิ้นของแต่ละกล่อง',
        ],
    ]],
    ['1.0.0', '2026-11-14', [
        'en' => [
            'First public release of PackDee, a free app by AI diwa',
            'Pack: tap the items going in the box, then scan the shipping label with the phone camera; stock comes off the packing rack and every parcel is logged',
            'Stock in several locations per item, with Refill racks to move it between shelves and Count to check sealed parcels before handover',
            'Check: scan a rack QR or a shipping label to see stock or an order, without changing anything',
            'History: a full audit trail of who changed what and when, with editing, undo and CSV export',
            'Analytics: units packed, best sellers and order sources over any date range',
            'Printable QR labels for racks and shelves, CSV import and export for items',
        ],
        'th' => [
            'PackDee เปิดให้ใช้ครั้งแรก แอปฟรีโดย AI ดิวะ',
            'ตัดสต็อก: แตะสินค้าที่ใส่กล่อง แล้วสแกนใบปะหน้าด้วยกล้องมือถือ สต็อกตัดจากชั้นแพ็คและบันทึกทุกกล่อง',
            'สินค้าหนึ่งรายการเก็บได้หลายที่วาง มีเติมสินค้าสำหรับย้ายของระหว่างชั้น และนับกล่องสำหรับเช็กพัสดุที่ปิดแล้วก่อนส่ง',
            'เช็ก: สแกน QR ชั้นวางหรือใบปะหน้าเพื่อดูสต็อกหรือออเดอร์ โดยไม่เปลี่ยนข้อมูล',
            'ประวัติ: บันทึกครบว่าใครเปลี่ยนอะไรเมื่อไร แก้ไข ย้อนกลับ และส่งออก CSV ได้',
            'สถิติ: จำนวนชิ้นที่ตัดสต็อก สินค้าขายดี และช่องทางขาย ตามช่วงวันที่เลือก',
            'พิมพ์ป้าย QR สำหรับชั้นวางและชั้นสต็อก นำเข้าและส่งออกสินค้าด้วย CSV',
        ],
    ]],
];

$cur  = defined('APP_VERSION') ? APP_VERSION : '';
$lang = current_lang();
header_html(t('changelog.title'), '', base_url('index.php'));
?>
<div class="bar"><h1><?= te('changelog.title') ?></h1>
  <a class="btn ghost" href="<?= e(base_url('index.php')) ?>"><?= te('common.back') ?></a></div>

<?php foreach ($log as [$ver, $date, $text]): $items = $text[$lang] ?? $text['en']; ?>
  <div class="card">
    <div style="display:flex;align-items:baseline;gap:10px;margin-bottom:8px">
      <strong style="font-size:17px">v<?= e($ver) ?></strong>
      <?php if ($ver === $cur): ?><span class="tag"><?= te('changelog.current') ?></span><?php endif; ?>
      <span class="note" style="margin-left:auto"><?= e($date) ?></span>
    </div>
    <ul style="margin:0;padding-left:18px;line-height:1.7">
      <?php foreach ($items as $it): ?><li><?= e($it) ?></li><?php endforeach; ?>
    </ul>
  </div>
<?php endforeach; ?>
<?php footer_html();
