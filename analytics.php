<?php
/** Analytics dashboard. Read-only: every number here comes from movements and
 *  orders, nothing is written. Charts render client-side from one JSON payload. */
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/analytics.php';   // an_end_bound() / an_src_clause()
require_admin();

/** Same validation as the API, so the chips render in the state the data will use. */
function dash_date(?string $v, string $fallback): string {
    if (!$v) return $fallback;
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : $fallback;
}

/*
 * Default range is TODAY, not the last 30 days.
 *
 * The everyday question this page gets opened for is "how did today go" — it is
 * opened between packing runs, not to review a month. A 30-day default meant
 * the first thing on screen was always a month-shaped answer to a today-shaped
 * question, and the packed summary underneath disagreed with it.
 */
$to   = dash_date($_GET['to']   ?? null, date('Y-m-d'));
$from = dash_date($_GET['from'] ?? null, date('Y-m-d'));
if (strtotime($from) > strtotime($to)) [$from, $to] = [$to, $from];
$src  = trim((string)($_GET['src'] ?? ''));

$sources = get_pick_sources(false);
$known   = array_map(fn($s) => $s['label'], $sources);
if ($src !== '' && !in_array($src, $known, true)) $src = '';

/**
 * The same day $n months back, clamped to that month's last day.
 *
 * strtotime('-6 month') from 31 August asks for 31 February, which PHP rolls forward
 * to 3 March — so "Last 6 months" run at month end (exactly when a review gets run)
 * came up days short. Step back from the 1st, then put the day back, capped.
 */
function months_ago(int $n): string {
    $t   = new DateTime('today');
    $day = (int)$t->format('j');
    $t->modify('first day of this month')->modify("-{$n} month");
    $t->setDate((int)$t->format('Y'), (int)$t->format('n'), min($day, (int)$t->format('t')));
    return $t->format('Y-m-d');
}

// All time starts at the oldest stock movement: the whole history, not an arbitrary
// far-back date. Falls back to today on an empty database.
$firstDay = (string)(db()->query("SELECT DATE(MIN(created_at)) FROM movements")->fetchColumn() ?: date('Y-m-d'));

// Preset ranges, so the common questions are one tap.
$presets = [
    // Single days first: the everyday question is "how did today go", and after a
    // late session, "how did yesterday go" — both are one tap now.
    'today'     => [t('analytics.p.today'),     date('Y-m-d'),                     date('Y-m-d'), t('analytics.pw.today')],
    'yesterday' => [t('analytics.p.yesterday'), date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day')), t('analytics.pw.yesterday')],
    '7d'    => [t('analytics.p.7d'),    date('Y-m-d', strtotime('-6 day')),  date('Y-m-d'), t('analytics.pw.7d')],
    '30d'   => [t('analytics.p.30d'),   date('Y-m-d', strtotime('-29 day')), date('Y-m-d'), t('analytics.pw.30d')],
    '90d'   => [t('analytics.p.90d'),   date('Y-m-d', strtotime('-89 day')), date('Y-m-d'), t('analytics.pw.90d')],
    '6m'    => [t('analytics.p.6m'),  months_ago(6),                       date('Y-m-d'), t('analytics.pw.6m')],
    '12m'   => [t('analytics.p.12m'), months_ago(12),                      date('Y-m-d'), t('analytics.pw.12m')],
    // 4th field: how the Packed heading says it.
    'ytd'   => [t('analytics.p.ytd'),      date('Y-01-01'),                     date('Y-m-d'), t('analytics.pw.ytd')],
    'all'   => [t('analytics.p.all'),       $firstDay,                           date('Y-m-d'), t('analytics.pw.all')],
];

/** Whichever preset is selected, so the packed panel can name its own window. */
$activePreset = null;
$activeWord   = null;
foreach ($presets as $pk => $p) {
    if ($from === $p[1] && $to === $p[2]) { $activePreset = $pk; $activeWord = $p[3]; break; }
}
// "Packed today" / "Packed last 7 days" / "Packed 31 Jul – 29 Aug".
$rangeWord = $activePreset !== null
    ? $activeWord
    : ($from === $to ? tdate('j M', strtotime($from))
                     : tdate('j M', strtotime($from)) . ' – ' . tdate('j M', strtotime($to)));


/**
 * Packed in the selected range, per item — the reconciliation panel.
 *
 * This used to be hard-wired to CURDATE() while the chips above drove everything
 * else, so picking "Last 30 days" left a panel headed "Packed today" sitting on
 * top of a month of charts. It now follows the same range and channel filter as
 * the rest of the page, and says which window it is showing.
 *
 * Picks only. Returns used to sit in a "+N back" column here and read as part of
 * the day's packing, which is what made it confusing — 122 units "back in" against
 * 67 out looked like the day's biggest number. Stock History carries returns.
 */
$pkEnd  = an_end_bound($to);
$pkSrc  = $src !== '' ? $src : null;

$args = [$from, $pkEnd];
$sql  = "SELECT i.name, i.sku,
                COALESCE(SUM(-m.delta), 0) AS out_units,
                COUNT(DISTINCT CASE WHEN m.tracking IS NOT NULL AND m.tracking <> ''
                                    THEN m.tracking END) AS parcels
         FROM movements m JOIN items i ON i.id = m.item_id
         WHERE m.type = 'pick' AND m.created_at >= ? AND m.created_at < ?"
      . an_src_clause($pkSrc, $args)
      . " GROUP BY i.id, i.name, i.sku
          HAVING out_units > 0
          ORDER BY out_units DESC, i.name";
$st = db()->prepare($sql); $st->execute($args);
$packedRows = $st->fetchAll();

$packedOut = array_sum(array_map(fn($r) => (int)$r['out_units'], $packedRows));

/*
 * Shares that add up to 100.
 *
 * Rounding each one on its own gives 79 + 10 + 10 = 99, and a list of shares that
 * does not make a whole reads as a bug in the numbers rather than as rounding.
 * Largest remainder: floor everything, then hand the leftover points to whichever
 * rows lost the most in the flooring.
 */
$packedShare = [];
if ($packedOut > 0) {
    $rem = [];
    $sum = 0;
    foreach ($packedRows as $i => $r) {
        $exact = (int)$r['out_units'] / $packedOut * 100;
        $packedShare[$i] = (int)floor($exact);
        $rem[$i] = $exact - $packedShare[$i];
        $sum += $packedShare[$i];
    }
    arsort($rem);
    foreach (array_keys($rem) as $i) {
        if ($sum >= 100) break;
        $packedShare[$i]++; $sum++;
    }
}

// Distinct labels across the whole range, so two items in one parcel count once.
$args = [$from, $pkEnd];
$sql  = "SELECT COUNT(DISTINCT m.tracking) FROM movements m
         WHERE m.type = 'pick' AND m.created_at >= ? AND m.created_at < ?
           AND m.tracking IS NOT NULL AND m.tracking <> ''"
      . an_src_clause($pkSrc, $args);
$st = db()->prepare($sql); $st->execute($args);
$packedParcels = (int)$st->fetchColumn();

/*
 * A pick with no shipping label (a manual or bay pick) adds units without belonging
 * to any parcel at all, so the panel says how many when there are any.
 */
$args = [$from, $pkEnd];
$sql  = "SELECT COALESCE(SUM(-m.delta), 0) FROM movements m
         WHERE m.type = 'pick' AND m.created_at >= ? AND m.created_at < ?
           AND (m.tracking IS NULL OR m.tracking = '')"
      . an_src_clause($pkSrc, $args);
$st = db()->prepare($sql); $st->execute($args);
$unlabelledUnits = (int)$st->fetchColumn();

header_html(t('analytics.title'), 'analytics', base_url('menu.php'), ['i18n' => ['js.analytics.']]);
?>
<div class="bar"><h1><?= te('analytics.title') ?></h1></div>

<div class="chips">
  <?php // Plain links, not submit buttons — a preset replaces the dates rather than
        // submitting whatever is currently in the two date inputs.
        foreach ($presets as [$label, $pf, $pt]):
    $on = ($from === $pf && $to === $pt);
    $q  = ['from' => $pf, 'to' => $pt] + ($src !== '' ? ['src' => $src] : []); ?>
    <a class="chip-btn <?= $on ? 'on' : '' ?>"
       href="<?= e(base_url('analytics.php') . '?' . http_build_query($q)) ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</div>

<form class="an-range" method="get">
  <div class="an-custom">
    <input type="date" name="from" value="<?= e($from) ?>" max="<?= e(date('Y-m-d')) ?>">
    <span><?= icon('arrow') ?></span>
    <input type="date" name="to" value="<?= e($to) ?>" max="<?= e(date('Y-m-d')) ?>">
    <select name="src">
      <option value=""><?= te('analytics.all_sources') ?></option>
      <?php foreach ($sources as $s): ?>
        <option value="<?= e($s['label']) ?>" <?= $src === $s['label'] ? 'selected' : '' ?>><?= e($s['label']) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn ghost tiny" type="submit"><?= te('analytics.apply') ?></button>
  </div>
</form>

<?php /* Below the range controls on purpose: it is driven by them, and a panel that
         renames itself sitting above the thing that renames it reads as unrelated. */ ?>
<section id="packed" class="an-today">
  <div class="section-h"><h2><?= te('analytics.packed', ['range' => $rangeWord]) ?></h2>
    <span class="note"><?= te('analytics.parcels', ['n' => (int)$packedParcels]) ?> ·
      <?= te('analytics.units', ['n' => (int)$packedOut]) ?></span></div>
  <?php if (!$packedRows): ?>
    <p class="hint"><?= $activePreset === 'today'
        ? te('analytics.none_yet')
        : te('analytics.none') ?></p>
  <?php else: ?>
    <?php /* No per-item parcel column. It counted the labels an item appears on, so a
             box holding two items landed in two rows and the column read 14 + 4 + 2 = 20
             under a heading saying 17. Explaining that in a note underneath did not help:
             the numbers sit next to each other and the eye adds them up before it reads
             anything. Every number on this panel now belongs to a set that adds up —
             units to 20, shares to 100, and the parcel split below to 17. */ ?>
    <div class="tdy-list no-parcels">
      <?php foreach ($packedRows as $i => $r): ?>
        <?php // Share of the range's units, so an item's weight reads without arithmetic. ?>
        <div class="tdy-row">
          <span class="tdy-name"><?= e($r['name']) ?></span>
          <b class="tdy-out"><?= (int)$r['out_units'] ?></b>
          <span class="tdy-share"><?= (int)($packedShare[$i] ?? 0) ?>%</span>
        </div>
      <?php endforeach; ?>
    </div>
    <?php /* No write-up under the list. It described a list that reads itself, and the
             single/mixed split answered a question that stopped existing when the
             per-item parcel column came out. Label-less picks keep their line: those
             units genuinely belong to no parcel, and that is worth knowing. */ ?>
    <?php if ($unlabelledUnits > 0): ?>
      <p class="hint"><?= te('analytics.unlabelled', ['n' => (int)$unlabelledUnits]) ?></p>
    <?php endif; ?>
  <?php endif; ?>
</section>

<div id="dash"
     data-api="<?= e(base_url('api/analytics.php')) ?>"
     data-from="<?= e($from) ?>" data-to="<?= e($to) ?>" data-src="<?= e($src) ?>">
  <p class="hint" id="dashLoading"><?= te('common.loading') ?></p>

  <div class="summary" id="kpis" hidden></div>

  <?php /* Ranked rather than time-shaped. "How much went out" is answered by the
           chart below; "which item actually sold" was only answerable by reading
           down the Movers table. Horizontal bars, because an item name is a
           left-to-right word and a rank is a length. Follows the date chips and the
           channel filter like everything else on the page. */ ?>
  <div class="section-h"><h2><?= te('analytics.best') ?></h2><span class="note" id="bestNote"></span></div>
  <div class="chartbox"><canvas id="chBest" height="240"></canvas></div>

  <div class="section-h"><h2><?= te('analytics.daily') ?></h2><span class="note" id="dailyNote"></span></div>
  <div class="chartbox"><canvas id="chDaily" height="220"></canvas></div>

  <div class="section-h"><h2><?= te('analytics.heat') ?></h2><span class="note"><?= te('analytics.units_word') ?></span></div>
  <div id="heatmap" class="scrollx"></div>

  <div class="section-h"><h2><?= te('analytics.low') ?></h2><span class="note" id="stockNote"></span></div>
  <div id="stockRisk"></div>

  <?php /* Share of units for whatever range is selected above — Today and Yesterday
           included, which is what makes it answer "what did we mostly pack today". */ ?>
  <div class="section-h"><h2><?= te('analytics.share') ?></h2><span class="note" id="shareNote"></span></div>
  <div class="chartbox"><canvas id="chShare" height="240"></canvas></div>

  <div class="section-h"><h2><?= te('analytics.trend') ?></h2><span class="note"><?= te('analytics.trend_note') ?></span></div>
  <div id="velocity"></div>

  <div class="section-h"><h2><?= te('analytics.pairs') ?></h2><span class="note"><?= te('analytics.pairs_note') ?></span></div>
  <div id="pairs"></div>

  <div class="section-h"><h2><?= te('analytics.basket') ?></h2><span class="note"><?= te('analytics.basket_note') ?></span></div>
  <div class="chartbox"><canvas id="chBaskets" height="180"></canvas></div>

  <div class="section-h"><h2><?= te('analytics.rhythm') ?></h2><span class="note"><?= te('analytics.rhythm_note') ?></span></div>
  <div id="rhythm" class="scrollx"></div>

  <div class="section-h"><h2><?= te('analytics.health') ?></h2><span class="note" id="cancelNote"></span></div>
  <div id="health"></div>

  <div class="section-h"><h2><?= te('analytics.flow') ?></h2><span class="note"><?= te('analytics.flow_note') ?></span></div>
  <div class="chartbox"><canvas id="chFlow" height="180"></canvas></div>

  <p class="note an-foot" id="foot"></p>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script src="<?= e(asset_url('assets/analytics.js')) ?>"></script>
<?php footer_html('analytics');
