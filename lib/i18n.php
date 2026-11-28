<?php
/**
 * Thai / English UI text.
 *
 * lang/th.php and lang/en.php return key => string arrays. Keys are short dotted ids
 * (area.what), e.g. 'pack.title'. t() looks the key up in the shop's language, falls
 * back to English, then to the key itself, so a missing string never blanks a page.
 *
 *   t('pack.parcels', ['n' => 3])   // '{n} parcel|{n} parcels' → "3 parcels"
 *
 * Plural: an English value with a "|" picks the left side when {n} is 1, else the
 * right. Thai values have no "|". Placeholders are {name}; the values are inserted
 * as they are, so escape the result (te()) when it goes into HTML.
 *
 * The language is shop-wide: app_settings key 'lang' ('th' default). The setup wizard
 * runs before the database exists, so there it comes from ?lang= / a cookie.
 */

const I18N_LANGS   = ['th', 'en'];
const I18N_DEFAULT = 'th';
const I18N_COOKIE  = 'pd_lang';

/** The language for this request: 'th' or 'en'. */
function current_lang(): string {
    static $lang = null;
    if ($lang !== null) return $lang;
    if (defined('PACKDEE_INSTALLER')) {
        $q = (string)($_GET['lang'] ?? '');
        if (in_array($q, I18N_LANGS, true)) {
            if (!headers_sent()) setcookie(I18N_COOKIE, $q, ['expires' => time() + 86400 * 365, 'path' => '/', 'samesite' => 'Lax']);
            return $lang = $q;
        }
        $c = (string)($_COOKIE[I18N_COOKIE] ?? '');
        return $lang = in_array($c, I18N_LANGS, true) ? $c : I18N_DEFAULT;
    }
    if (defined('PACKDEE_DB_DOWN')) return $lang = I18N_DEFAULT;
    $v = function_exists('get_setting') ? (string)get_setting('lang', I18N_DEFAULT) : I18N_DEFAULT;
    return $lang = in_array($v, I18N_LANGS, true) ? $v : I18N_DEFAULT;
}

/** Display names for the language picker (each in its own language). */
function i18n_lang_names(): array { return ['th' => 'ไทย', 'en' => 'English']; }

/** The dictionary for one language (cached). */
function i18n_dict(string $lang): array {
    static $d = [];
    if (!isset($d[$lang])) {
        $f = __DIR__ . '/../lang/' . $lang . '.php';
        $a = is_file($f) ? require $f : [];
        $d[$lang] = is_array($a) ? $a : [];
    }
    return $d[$lang];
}

/** Local runs log a missing key once, so a forgotten string shows up in the server log. */
function i18n_is_dev(): bool {
    static $dev = null;
    if ($dev === null) {
        $h = strtolower((string)($_SERVER['SERVER_NAME'] ?? ''));
        $dev = PHP_SAPI === 'cli-server' || in_array($h, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($h, '.test');
    }
    return $dev;
}

function i18n_raw(string $key): string {
    $lang = current_lang();
    $d = i18n_dict($lang);
    if (isset($d[$key])) return $d[$key];
    static $logged = [];
    if (i18n_is_dev() && !isset($logged[$lang . $key])) {
        $logged[$lang . $key] = true;
        error_log('PackDee i18n missing [' . $lang . '] ' . $key);
    }
    $en = i18n_dict('en');
    return $en[$key] ?? $key;
}

/** Fill {name} placeholders; "one|many" picks by {n}. */
function i18n_fill(string $s, array $vars): string {
    if (array_key_exists('n', $vars) && strpos($s, '|') !== false) {
        [$one, $many] = explode('|', $s, 2);
        $s = ((int)$vars['n'] === 1) ? $one : $many;
    }
    if (!$vars) return $s;
    $map = [];
    foreach ($vars as $k => $v) $map['{' . $k . '}'] = (string)$v;
    return strtr($s, $map);
}

function t(string $key, array $vars = []): string {
    return i18n_fill(i18n_raw($key), $vars);
}

/** t(), HTML-escaped. */
function te(string $key, array $vars = []): string {
    return htmlspecialchars(t($key, $vars), ENT_QUOTES, 'UTF-8');
}

/**
 * The strings a page's scripts need, as a JSON object for window.QP_I18N.
 * $prefixes are key prefixes such as 'js.pack.' or 'status.'; only those keys are sent.
 */
function i18n_js_json(array $prefixes): string {
    $prefixes = array_values(array_unique(array_merge(['js.app.', 'date.'], $prefixes)));
    $out = [];
    foreach ([i18n_dict('en'), i18n_dict(current_lang())] as $dict) {
        foreach ($dict as $k => $v) {
            foreach ($prefixes as $p) {
                if (strncmp($k, $p, strlen($p)) === 0) { $out[$k] = $v; break; }
            }
        }
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}';
}

/**
 * date() with day and month names in the shop's language. Only D, l, M and F are
 * translated; everything else is date() as usual. A year shown next to a month name
 * is Buddhist Era in Thai (2026 → 2569); numeric dates keep the Gregorian year.
 */
function tdate(string $format, ?int $ts = null): string {
    $ts = $ts ?? time();
    $th = current_lang() === 'th';
    $wordMonth = (bool)preg_match('/(?<!\\\\)[MF]/', $format);
    $out = '';
    $len = strlen($format);
    for ($i = 0; $i < $len; $i++) {
        $c = $format[$i];
        if ($c === '\\' && $i + 1 < $len) { $out .= $format[++$i]; continue; }
        switch ($c) {
            case 'D': $out .= t('date.dow.' . date('w', $ts)); break;
            case 'l': $out .= t('date.dowl.' . date('w', $ts)); break;
            case 'M': $out .= t('date.mon.' . date('n', $ts)); break;
            case 'F': $out .= t('date.monl.' . date('n', $ts)); break;
            case 'Y': $out .= ($th && $wordMonth) ? (string)((int)date('Y', $ts) + 543) : date('Y', $ts); break;
            default:  $out .= date($c, $ts);
        }
    }
    return $out;
}

/** An item's unit for display: the default "pcs" reads as the shop's word for pieces;
 *  a unit the shop typed stays as typed (English adds an s for more than one). */
function unit_label(string $unit, int $qty = 2): string {
    if ($unit === 'pcs' || $unit === '') return t('items.unit_pcs');
    if (current_lang() !== 'en' || !preg_match('/^[A-Za-z ]+$/', $unit)) return $unit;   // a Thai unit gets no English “s”
    // A unit already written as a plural ("units") must not become "unitss".
    return $unit . ($qty === 1 || substr($unit, -1) === 's' ? '' : 's');
}
