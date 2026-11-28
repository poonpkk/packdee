(function () {
  var dash = document.getElementById('dash');
  if (!dash) return;

  var esc = QP.esc;                        // shared helper (assets/app.js)
  function T(k, v) { return QP.t('js.analytics.' + k, v); }
  // Monday first; date.dow.* is Sunday = 0.
  var WD = [1, 2, 3, 4, 5, 6, 0].map(function (i) { return QP.t('date.dow.' + i); });
  // PackDee palette: graphite for data, stamp red only for what needs attention.
  var ACCENT = '#1F2228', MUTED = '#6B7079', LINE = '#E6E5E0', STAMP = '#D42A2F';

  // Chart.js defaults tuned for a phone: no chart junk, readable ticks.
  if (window.Chart) {
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    Chart.defaults.font.size = 11;
    Chart.defaults.color = MUTED;
    Chart.defaults.plugins.legend.labels.boxWidth = 10;
    Chart.defaults.plugins.legend.labels.usePointStyle = true;
    Chart.defaults.maintainAspectRatio = false;
  }

  function el(id) { return document.getElementById(id); }
  function fmt(n) { return Number(n || 0).toLocaleString(); }
  function pct(n) { return (n > 0 ? '+' : '') + n + '%'; }
  // "12 units" with the number formatted; plural picked from the raw count.
  function units(n) { return T('units', { n: +n }).replace(String(+n), fmt(n)); }
  function dayLabel(iso) { return iso.slice(8, 10) + '/' + iso.slice(5, 7); }

  /** A tiny table builder — most of this dashboard is tables, not charts.
      Always wrapped in its own scroller: a wide table must scroll inside itself,
      never make the whole page scroll sideways. */
  function table(cols, rows, opts) {
    opts = opts || {};
    if (!rows.length) return '<p class="hint">' + esc(opts.empty || T('nothing_here')) + '</p>';
    var h = '<div class="scrollx"><table class="an-table"><thead><tr>';
    cols.forEach(function (c) { h += '<th' + (c.num ? ' class="num"' : '') + '>' + esc(c.label) + '</th>'; });
    h += '</tr></thead><tbody>';
    rows.forEach(function (r) {
      h += '<tr' + (r._cls ? ' class="' + r._cls + '"' : '') + '>';
      cols.forEach(function (c) { h += '<td' + (c.num ? ' class="num"' : '') + '>' + c.get(r) + '</td>'; });
      h += '</tr>';
    });
    return h + '</tbody></table></div>';
  }

  /** Colour for a source, from pick_sources so charts match the app's chips. */
  function srcColors(sources) {
    var m = {};
    sources.forEach(function (s) { m[s.label] = s.color || MUTED; });
    return m;
  }

  function kpis(d) {
    var t = d.totals, p = d.prev;
    function delta(now, was) {
      if (!was) return '';
      var pc = Math.round((now - was) / was * 100);
      if (!isFinite(pc) || pc === 0) return '<span class="an-flat">' + esc(T('no_change')) + '</span>';
      return '<span class="an-' + (pc > 0 ? 'up' : 'down') + '">' + pct(pc) + '</span>';
    }
    // Thai short weekdays (ส.) are too terse for a headline number: use the full name.
    var busiest = t.busiest === null ? '—' : (QP.lang === 'th'
      ? QP.t('date.dowl.' + [1, 2, 3, 4, 5, 6, 0][t.busiest]).replace(/^วัน/, '') : WD[t.busiest]);
    var cards = [
      { ic: QP.icon('pack'), big: fmt(t.units), small: esc(T('k_units')) + ' ' + delta(t.units, p.units) },
      { ic: QP.icon('orders'), big: fmt(t.orders), small: esc(T('k_orders')) + ' ' + delta(t.orders, p.orders) },
      { ic: QP.icon('chart'), big: t.basket ? t.basket : '—', small: esc(T('k_avg')) },
      { ic: QP.icon('clock'), big: esc(busiest), small: esc(T('k_busy')) }
    ];
    el('kpis').innerHTML = cards.map(function (c) {
      return '<div class="scard"><div class="ic">' + c.ic + '</div><b>' + c.big + '</b>'
           + '<small>' + c.small + '</small></div>';
    }).join('');
    el('kpis').hidden = false;
  }

  /**
   * Best sellers — the ranked answer to "which item actually sold" for the range.
   *
   * Horizontal bars: an item name is a left-to-right word and a rank is a length,
   * so the order reads without a legend and without turning your head. Built from
   * d.velocity, which is already sorted by units for the selected range, so this
   * costs no extra query and follows the date chips and channel filter for free.
   *
   * Capped at the top 8, and it SAYS when it caps — a truncated ranking that does
   * not admit it reads as "these are all the items".
   */
  function best(d) {
    var rows = (d.velocity || []).filter(function (r) { return +r.units > 0; });
    var box = el('chBest').closest('.chartbox');
    if (!rows.length) {
      box.innerHTML = '<p class="hint">' + esc(T('nothing')) + '</p>';
      el('bestNote').textContent = '';
      return;
    }

    var TOP = 8, top = rows.slice(0, TOP);
    var total = rows.reduce(function (a, r) { return a + (+r.units); }, 0);

    // .chartbox is a fixed 260px, which suits a time axis. A ranked list needs a
    // row each instead, or three items get three fat bars and eight get slivers.
    box.style.height = Math.max(150, 46 + top.length * 34) + 'px';

    new Chart(el('chBest'), {
      type: 'bar',
      data: {
        labels: top.map(function (r) { return r.name; }),
        datasets: [{
          label: T('units_lbl'), data: top.map(function (r) { return +r.units; }),
          backgroundColor: ACCENT, borderWidth: 0, borderRadius: 3
        }]
      },
      options: {
        indexAxis: 'y',
        scales: {
          x: { beginAtZero: true, grid: { color: LINE }, ticks: { precision: 0 } },
          y: { grid: { display: false }, ticks: { autoSkip: false } }
        },
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: function (c) {
                var p = total > 0 ? Math.round(c.parsed.x / total * 100) : 0;
                return units(c.parsed.x) + ' · ' + p + '%';
              }
            }
          }
        }
      }
    });

    var lead = rows[0];
    el('bestNote').textContent = T('best_note', { name: lead.name, units: units(lead.units) })
      + (rows.length > TOP ? ' · ' + T('top_of', { top: TOP, n: rows.length }) : '');
  }

  function dailyChart(d) {
    var days = d.daily.days, colors = srcColors(d.sources);
    // One stacked dataset per channel that actually appears in the window.
    var seen = {};
    days.forEach(function (r) { Object.keys(r.by_src).forEach(function (s) { seen[s] = 1; }); });
    var srcs = Object.keys(seen);
    var datasets = srcs.map(function (s) {
      return {
        label: s, stack: 'u', backgroundColor: colors[s] || MUTED, borderWidth: 0,
        data: days.map(function (r) { return r.by_src[s] || 0; })
      };
    });
    if (!srcs.length) {
      datasets = [{ label: T('units_lbl'), stack: 'u', backgroundColor: ACCENT, borderWidth: 0,
                    data: days.map(function (r) { return r.units; }) }];
    }
    // Spike days get a marker — they nearly always have a cause worth remembering.
    var spikes = days.map(function (r) { return r.spike ? r.units : null; });
    if (spikes.some(function (v) { return v !== null; })) {
      datasets.push({
        type: 'line', label: T('spike'), data: spikes,
        showLine: false, pointStyle: 'triangle', pointRadius: 6,
        pointBackgroundColor: STAMP, borderColor: STAMP
      });
    }

    new Chart(el('chDaily'), {
      type: 'bar',
      data: { labels: days.map(function (r) { return dayLabel(r.date); }), datasets: datasets },
      options: {
        scales: {
          x: { stacked: true, grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 12 } },
          y: { stacked: true, beginAtZero: true, grid: { color: LINE }, ticks: { precision: 0 } }
        },
        plugins: {
          legend: { display: srcs.length > 1 },
          tooltip: {
            callbacks: {
              afterBody: function (items) {
                var r = days[items[0].dataIndex];
                return r.orders ? T('orders', { n: r.orders }) : '';
              }
            }
          }
        }
      }
    });
    var total = days.reduce(function (a, r) { return a + r.units; }, 0);
    el('dailyNote').textContent = T('daily_note', { units: units(total), n: days.length });
  }

  function heatmap(d) {
    var rows = d.heatmap;
    if (!rows.length) { el('heatmap').innerHTML = '<p class="hint">' + esc(T('nothing')) + '</p>'; return; }
    var max = 0;
    rows.forEach(function (r) { r.cells.forEach(function (c) { if (c > max) max = c; }); });

    var h = '<table class="an-table heat"><thead><tr><th>' + esc(T('item')) + '</th>';
    WD.forEach(function (w) { h += '<th class="num">' + esc(w) + '</th>'; });
    h += '<th class="num">' + esc(T('total')) + '</th></tr></thead><tbody>';
    rows.forEach(function (r) {
      h += '<tr><td class="nm">' + esc(r.name) + '</td>';
      r.cells.forEach(function (c) {
        // Alpha carries the value; a number alone in 7 columns is hard to scan.
        var a = max ? (c / max) : 0;
        h += '<td class="num heatcell" style="background:rgba(31,34,40,' + (a * 0.5).toFixed(3) + ')'
           + '">' + (c || '') + '</td>';
      });
      h += '<td class="num tot">' + fmt(r.total) + '</td></tr>';
    });
    el('heatmap').innerHTML = h + '</tbody></table>';
  }

  function stockRisk(d) {
    var s = d.stock;
    el('stockNote').textContent = T('last_days', { n: s.window });

    var rows = s.risk.slice(0, 12).map(function (r) {
      r._cls = (r.days_left !== null && r.days_left < 14) || r.low ? 'warn' : '';
      return r;
    });
    var html = table([
      { label: T('item'),        get: function (r) { return '<span class="nm">' + esc(r.name) + '</span>'; } },
      { label: T('in_stock'),    num: true, get: function (r) { return fmt(r.qty); } },
      { label: T('per_day'),     num: true, get: function (r) { return r.per_day; } },
      { label: T('days_left'),   num: true, get: function (r) {
          return r.days_left === null ? '—'
               : '<b class="' + (r.days_left < 14 ? 'low' : '') + '">' + r.days_left + '</b>'; } },
      { label: T('next7'), num: true, get: function (r) { return fmt(r.week_need); } }
    ], rows, { empty: T('no_forecast') });

    // The actionable bit: what to carry to the packing bay for the coming week.
    var need = s.risk.filter(function (r) { return r.week_need > 0; });
    if (need.length) {
      html += '<div class="an-action"><b>' + esc(T('refill7')) + '</b><span>'
            + need.map(function (r) { return esc(r.name) + ' × ' + r.week_need; }).join(' · ')
            + '</span></div>';
    }
    if (s.dead.length) {
      html += '<div class="an-dead"><b>' + esc(T('dead', { n: s.dead.length, days: s.window })) + '</b> '
            + s.dead.map(function (r) { return esc(r.name); }).join(' · ') + '</div>';
    }
    el('stockRisk').innerHTML = html;
  }

  /**
   * Share of units by item, for whatever range is selected — including Today and
   * Yesterday, which is the point: "what did we mostly pack today" is a proportion,
   * not a count. Built from d.velocity, which is already per-item for the range, so
   * this costs no extra query.
   *
   * Everything past the top slices becomes one "Other" wedge. A pie with fifteen
   * slivers communicates less than a pie with six and a footnote.
   */
  function share(d) {
    var rows = (d.velocity || []).filter(function (r) { return +r.units > 0; });
    var box = el('chShare').closest('.chartbox');
    if (!rows.length) {
      box.innerHTML = '<p class="hint">' + esc(T('nothing')) + '</p>';
      el('shareNote').textContent = '';
      return;
    }

    var total = rows.reduce(function (a, r) { return a + (+r.units); }, 0);
    var TOP = 6, top = rows.slice(0, TOP), rest = rows.slice(TOP);
    var labels = top.map(function (r) { return r.name; });
    var data   = top.map(function (r) { return +r.units; });
    if (rest.length) {
      labels.push(T('other', { n: rest.length }));
      data.push(rest.reduce(function (a, r) { return a + (+r.units); }, 0));
    }

    // The best seller is the one red slice; the rest walk graphite to fog so the
    // order of the slices is legible even without reading the legend.
    var COLORS = [STAMP, '#1F2228', '#4A4E56', '#6B7079', '#9A9EA5', '#C2C4C8', '#E2E2DE'];

    new Chart(el('chShare'), {
      type: 'doughnut',
      data: { labels: labels,
              datasets: [{ data: data, backgroundColor: COLORS, borderColor: '#fff', borderWidth: 2 }] },
      options: {
        cutout: '52%',
        plugins: {
          legend: { position: 'bottom' },
          tooltip: { callbacks: { label: function (c) {
            var p = total > 0 ? Math.round(c.parsed / total * 100) : 0;
            return c.label + ': ' + units(c.parsed) + ' · ' + p + '%';
          } } }
        }
      }
    });

    var lead = rows[0];
    el('shareNote').textContent = T('share_note', { units: units(total), name: lead.name,
      p: Math.round(lead.units / total * 100) });
  }

  function velocity(d) {
    el('velocity').innerHTML = table([
      { label: T('item'),  get: function (r) { return '<span class="nm">' + esc(r.name) + '</span>'; } },
      { label: T('units_lbl'), num: true, get: function (r) { return fmt(r.units); } },
      { label: T('before'), num: true, get: function (r) { return fmt(r.prev); } },
      { label: T('change'), num: true, get: function (r) {
          if (r.delta_pct === null) return '<span class="an-up">' + esc(T('new')) + '</span>';
          if (r.delta_pct === 0) return '<span class="an-flat">–</span>';
          return '<span class="an-' + (r.delta_pct > 0 ? 'up' : 'down') + '">' + pct(r.delta_pct) + '</span>'; } }
    ], d.velocity.slice(0, 12), { empty: T('nothing') });
  }

  function pairs(d) {
    el('pairs').innerHTML = table([
      { label: T('two'), get: function (r) {
          return '<span class="nm">' + esc(r.a) + '</span> <span class="an-plus">+</span> '
               + '<span class="nm">' + esc(r.b) + '</span>'; } },
      { label: T('parcels'), num: true, get: function (r) { return r.together; } },
      { label: T('share_col'),  num: true, get: function (r) { return r.share + '%'; } }
    ], d.pairs, { empty: T('no_pairs') });
  }

  function baskets(d) {
    var rows = d.baskets;
    if (!rows.length) { el('chBaskets').closest('.chartbox').innerHTML = '<p class="hint">' + esc(T('nothing')) + '</p>'; return; }
    new Chart(el('chBaskets'), {
      type: 'bar',
      data: {
        labels: rows.map(function (r) { return T('units', { n: r.units }); }),
        datasets: [{ label: T('orders_col'), data: rows.map(function (r) { return +r.n; }),
                     backgroundColor: ACCENT, borderWidth: 0 }]
      },
      options: {
        plugins: { legend: { display: false } },
        scales: { x: { grid: { display: false } },
                  y: { beginAtZero: true, grid: { color: LINE }, ticks: { precision: 0 } } }
      }
    });
  }

  function rhythm(d) {
    var grid = d.rhythm, max = 0, any = false;
    Object.keys(grid).forEach(function (w) {
      Object.keys(grid[w]).forEach(function (h) { any = true; if (grid[w][h] > max) max = grid[w][h]; });
    });
    if (!any) { el('rhythm').innerHTML = '<p class="hint">' + esc(T('nothing')) + '</p>'; return; }

    // Only the hours a small shop actually works — 24 columns is unreadable on a phone.
    var hours = []; for (var h = 8; h <= 23; h++) hours.push(h);
    var out = '<table class="an-table heat"><thead><tr><th></th>';
    hours.forEach(function (h) { out += '<th class="num">' + h + '</th>'; });
    out += '</tr></thead><tbody>';
    for (var w = 0; w < 7; w++) {
      out += '<tr><td class="nm">' + esc(WD[w]) + '</td>';
      hours.forEach(function (hh) {
        var v = (grid[w] && grid[w][hh]) || 0;
        var a = max ? v / max : 0;
        out += '<td class="num heatcell" style="background:rgba(31,34,40,' + (a * 0.5).toFixed(3) + ')'
             + '">' + (v || '') + '</td>';
      });
      out += '</tr>';
    }
    el('rhythm').innerHTML = out + '</tbody></table>';
  }

  function health(d) {
    var h = d.health;
    el('cancelNote').textContent = h.total
      ? T('cancel_note', { c: h.cancelled, n: h.total, p: h.rate })
      : '';
    el('health').innerHTML = table([
      { label: T('source'),    get: function (r) { return '<span class="nm">' + esc(r.source) + '</span>'; } },
      { label: T('orders_col'),    num: true, get: function (r) { return fmt(r.total); } },
      { label: T('cancelled'), num: true, get: function (r) {
          return r.cancelled ? '<b class="low">' + r.cancelled + '</b>' : '0'; } }
    ], h.by_source, { empty: T('nothing') });
  }

  function flow(d) {
    var rows = d.flow;
    if (!rows.length) { el('chFlow').closest('.chartbox').innerHTML = '<p class="hint">' + esc(T('nothing')) + '</p>'; return; }
    new Chart(el('chFlow'), {
      type: 'bar',
      data: {
        labels: rows.map(function (r) { return dayLabel(r.wk_start); }),
        datasets: [
          { label: T('packed'),    data: rows.map(function (r) { return +r.picked; }),    backgroundColor: ACCENT,     borderWidth: 0 },
          { label: T('restocked'), data: rows.map(function (r) { return +r.restocked; }), backgroundColor: '#B9BCC2', borderWidth: 0 }
        ]
      },
      options: {
        scales: { x: { grid: { display: false } },
                  y: { beginAtZero: true, grid: { color: LINE }, ticks: { precision: 0 } } }
      }
    });
  }

  fetch(dash.dataset.api + '?from=' + encodeURIComponent(dash.dataset.from)
        + '&to=' + encodeURIComponent(dash.dataset.to)
        + '&src=' + encodeURIComponent(dash.dataset.src), { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      el('dashLoading').hidden = true;
      if (!d.ok) { el('dashLoading').hidden = false; el('dashLoading').textContent = d.error || T('err'); return; }
      kpis(d); best(d); dailyChart(d); heatmap(d); stockRisk(d); share(d); velocity(d);
      pairs(d); baskets(d); rhythm(d); health(d); flow(d);
      el('foot').textContent = T('foot', { gen: d.generated, from: d.range.prev_from, to: d.range.prev_to });
    })
    .catch(function () {
      el('dashLoading').textContent = T('err');
    });
})();
