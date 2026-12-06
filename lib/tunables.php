<?php
/**
 * lib/tunables.php — the control panel's own backing: a generic override
 * layer sitting on top of goods_table(), buildings_table(), and
 * granary_prices(), plus named preset snapshots. Nothing here is
 * hand-authored per good or building — every numeric leaf in those three
 * functions' own return value gets a key automatically, so a new good or
 * business added later is tunable from the moment it exists, with no
 * separate list to update.
 *
 * require_once'd here even though economy.php is what actually pulls
 * this file in (a few lines down its own file) — confirmed live via
 * db_wiring_report(), the exact diagnostic built to catch this class of
 * fault: every lib/*.php file is checked as though it might be loaded as
 * its own, independent entry point, not merely as whatever the rest of
 * the app happens to load alongside it in practice. This file called
 * db(), goods_table(), buildings_table(), and granary_prices() without
 * ever loading any of them itself — safe today only because economy.php
 * always happens to require this file after already defining what it
 * needs, the same fragile assumption that made a nearly identical fault
 * elsewhere in this project "typically fine from the web and fatal from
 * the cron, which is where standing orders actually run." Reciprocal
 * and circular on paper (economy.php requires this file, this file now
 * requires economy.php back) but genuinely safe: PHP's own require_once
 * guards against re-executing a file already mid-load, so this never
 * loops, and it correctly satisfies db_wiring_report()'s own dependency
 * closure either way this file ends up loaded.
 *
 * A key looks like "tune.building.restaurant.recipes.hamburger.consumes
 * .flour" or "tune.good.flour.weight" or "tune.granary.flour.sell" —
 * the dotted path to the value inside whichever function produced it,
 * with a "tune." prefix so these never collide with the small,
 * hand-picked set of engine constants the existing params table holds
 * (loan_floor, reflex_eat_cal, and the like — untouched, read the same
 * way it always has been, and shown in the control panel alongside
 * these only for convenience, not folded into this same table).
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/economy.php';

/** All current overrides, id => value, fetched once per request and
 *  cached — pass $forceRefresh true (only ever done right after a
 *  save, via tune_overrides_all_reset()) to make the next call refetch
 *  so the same request's own response reflects what was just
 *  written. */
function tune_overrides_all($forceRefresh = false)
{
    static $cache = null;
    if ($forceRefresh) $cache = null;
    if ($cache !== null) return $cache;
    $cache = array();
    try {
        foreach (db()->query('SELECT tune_key, tune_value FROM tunable_overrides') as $r) {
            $cache[$r['tune_key']] = (float)$r['tune_value'];
        }
    } catch (Throwable $e) { /* table not migrated yet on an old schema — behave as empty */ }
    return $cache;
}

function tune_overrides_all_reset()
{
    tune_overrides_all(true);
}

/**
 * Walks $data recursively; every numeric leaf gets checked against the
 * overrides table under $prefix.$key(.$key...) and replaced if present.
 * Strings, booleans, and non-numeric values are left exactly as they
 * were — this is what keeps 'label', 'footprint', 'zones', 'desc', and
 * every boolean flag (happiness_visit, food_venue, drinkable, and the
 * like) untouched and un-tunable, without needing an explicit
 * exclusion list: PHP's is_numeric() already returns false for all of
 * those, and true/false are not numeric either.
 */
function tune_apply($data, $prefix)
{
    $overrides = tune_overrides_all();
    foreach ($data as $k => $v) {
        $path = $prefix . '.' . $k;
        if (is_array($v)) {
            $data[$k] = tune_apply($v, $path);
        } elseif (is_numeric($v) && isset($overrides[$path])) {
            $data[$k] = $overrides[$path];
        }
    }
    return $data;
}

/**
 * Same walk, but instead of substituting values, collects every numeric
 * leaf as a flat list of {key, value, path-derived label pieces}. Used
 * to build both the raw-default list (called against goods_table(false)
 * etc.) and, separately, the live/current list (against the normal,
 * overridden versions) — the control panel diffs the two to show which
 * fields are currently overridden at all.
 */
function tune_collect($data, $prefix, &$out)
{
    foreach ($data as $k => $v) {
        $path = $prefix . '.' . $k;
        if (is_array($v)) {
            tune_collect($v, $path, $out);
        } elseif (is_numeric($v)) {
            $out[$path] = (float)$v;
        }
    }
}

/** A sensible {min, max, step} guess from a field's own dotted path and
 *  its hardcoded default — used only to size a slider sensibly; never
 *  enforced server-side, since an operator experimenting with extreme
 *  values is exactly what "try different configurations" means. */
function tune_range($path, $default)
{
    $last = substr($path, strrpos($path, '.') + 1);
    if ($last === 'spoil') return array('min' => 0, 'max' => 1, 'step' => 0.01);
    if ($last === 'weight') return array('min' => 0, 'max' => 10, 'step' => 0.1);
    if ($last === 'cal') return array('min' => 0, 'max' => 3000, 'step' => 10);
    if ($last === 'buy' || $last === 'sell') {
        $hi = max(100, $default * 3);
        return array('min' => 0, 'max' => round($hi, -2), 'step' => max(1, round($hi / 200)));
    }
    if ($last === 'materials' || $last === 'build_ticks' || $last === 'licence'
        || $last === 'slots' || $last === 'ticks') {
        $hi = max(10, $default * 3);
        return array('min' => 0, 'max' => round($hi), 'step' => 1);
    }
    /* Everything else numeric this deep is almost always a recipe
       quantity (consumes/produces) or a category unit-value — small
       integers in practice, so a generous but bounded default range. */
    $hi = max(20, $default * 4);
    return array('min' => 0, 'max' => round($hi), 'step' => ($default == (int)$default) ? 1 : 0.1);
}

/** A human label for a dotted path, without the "tune." prefix or the
 *  raw category noise — "building.restaurant.recipes.hamburger.
 *  consumes.flour" becomes "Restaurant → Hamburger → Flour", the same
 *  three-tier grouping the control panel's own UI renders sections by. */
function tune_label_parts($path)
{
    $parts = explode('.', $path);
    array_shift($parts); // drop leading 'tune'
    $type = array_shift($parts); // 'good' | 'building' | 'granary'
    $subject = array_shift($parts); // the good or building key
    // whatever's left is the field path within that subject
    return array('type' => $type, 'subject' => $subject, 'field_path' => $parts);
}

/**
 * The full schema the control panel renders from: every numeric field
 * across goods, buildings (including every nested recipe), and Granary
 * prices, each with its raw hardcoded default, its current live value
 * (default if never overridden), whether it is currently overridden,
 * and a slider range guess. Grouped into sections by type and subject
 * for the UI, not flattened — a wall of 300 unlabeled sliders helps
 * nobody.
 */
function tune_schema()
{
    $raw = array();
    tune_collect(goods_table(false), 'tune.good', $raw);
    tune_collect(buildings_table(false), 'tune.building', $raw);
    tune_collect(granary_prices(false), 'tune.granary', $raw);

    $overrides = tune_overrides_all();
    $sections = array(); // subject-key => array('type'=>, 'subject'=>, 'label'=>, 'fields'=>array())

    foreach ($raw as $path => $default) {
        $parts = tune_label_parts($path);
        $sectionKey = $parts['type'] . ':' . $parts['subject'];
        if (!isset($sections[$sectionKey])) {
            $sections[$sectionKey] = array(
                'type' => $parts['type'], 'subject' => $parts['subject'],
                'label' => tune_subject_label($parts['type'], $parts['subject']),
                'fields' => array(),
            );
        }
        $current = isset($overrides[$path]) ? $overrides[$path] : $default;
        $range = tune_range($path, $default);
        $sections[$sectionKey]['fields'][] = array(
            'key' => $path,
            'label' => tune_field_label($parts['field_path']),
            'default' => $default,
            'value' => $current,
            'overridden' => isset($overrides[$path]),
            'min' => $range['min'], 'max' => $range['max'], 'step' => $range['step'],
        );
    }

    /* Stable, readable order: goods first, then buildings (alphabetical
       by label), then Granary prices last, since that's roughly the
       order an operator thinks about the economy in — what things ARE,
       then what MAKES them, then what the City itself will pay. */
    $typeOrder = array('good' => 0, 'building' => 1, 'granary' => 2);
    uasort($sections, function ($a, $b) use ($typeOrder) {
        $ta = $typeOrder[$a['type']]; $tb = $typeOrder[$b['type']];
        if ($ta !== $tb) return $ta - $tb;
        return strcmp($a['label'], $b['label']);
    });
    foreach ($sections as &$s) {
        usort($s['fields'], function ($a, $b) { return strcmp($a['label'], $b['label']); });
    }
    return array_values($sections);
}

function tune_subject_label($type, $subject)
{
    if ($type === 'good') {
        $g = goods_table(false);
        return isset($g[$subject]) ? ucwords(str_replace('_', ' ', $subject)) : $subject;
    }
    if ($type === 'building') {
        $b = buildings_table(false);
        return isset($b[$subject]['label']) ? $b[$subject]['label'] : ucwords(str_replace('_', ' ', $subject));
    }
    return ucwords(str_replace('_', ' ', $subject));
}

function tune_field_label($fieldPathParts)
{
    /* consumes.flour -> "Uses: Flour"; produces.hamburger -> "Makes: Hamburger";
       recipes.hamburger.consumes.flour -> "Hamburger — Uses: Flour";
       recipes.hamburger.produces.hamburger -> "Hamburger — Makes: Hamburger";
       buy -> "Granary buy price"; sell -> "Granary sell price";
       a bare field (weight, cal, spoil, materials, ...) -> itself, titled. */
    $p = $fieldPathParts;
    if (count($p) === 1) {
        $field = $p[0];
        $known = array('buy' => 'Granary buy price', 'sell' => 'Granary sell price',
            'materials' => 'Materials to build', 'build_ticks' => 'Ticks to build',
            'licence' => 'License cost', 'slots' => 'Worker slots',
            'weight' => 'Weight (per unit)', 'cal' => 'Calories (per unit)',
            'spoil' => 'Spoilage rate');
        return isset($known[$field]) ? $known[$field] : ucwords(str_replace('_', ' ', $field));
    }
    if (count($p) === 2 && ($p[0] === 'consumes' || $p[0] === 'produces')) {
        $verb = $p[0] === 'consumes' ? 'Uses' : 'Makes';
        return $verb . ': ' . ucwords(str_replace('_', ' ', $p[1]));
    }
    if (count($p) >= 3 && $p[0] === 'recipes') {
        $recipe = ucwords(str_replace('_', ' ', $p[1]));
        $verb = $p[2] === 'consumes' ? 'Uses' : 'Makes';
        $good = ucwords(str_replace('_', ' ', $p[3]));
        return $recipe . ' — ' . $verb . ': ' . $good;
    }
    return ucwords(str_replace('_', ' ', implode(' ', $p)));
}

/** Save a batch of {key => value}. Deletes the override entirely when a
 *  value is set back to exactly its hardcoded default, so the table
 *  only ever holds genuine deviations — a control panel that has been
 *  used for months does not accumulate thousands of rows that all just
 *  restate the shipped defaults. */
function tune_save_batch($values)
{
    $raw = array();
    tune_collect(goods_table(false), 'tune.good', $raw);
    tune_collect(buildings_table(false), 'tune.building', $raw);
    tune_collect(granary_prices(false), 'tune.granary', $raw);

    $pdo = db();
    $now = date('Y-m-d H:i:s');
    foreach ($values as $key => $val) {
        if (!isset($raw[$key])) continue; // not a real, known tunable — ignore silently
        $val = (float)$val;
        if (abs($val - $raw[$key]) < 0.00001) {
            $pdo->prepare('DELETE FROM tunable_overrides WHERE tune_key = ?')->execute(array($key));
        } else {
            $pdo->prepare('INSERT INTO tunable_overrides (tune_key, tune_value, updated_at)
                            VALUES (?, ?, ?)
                            ON DUPLICATE KEY UPDATE tune_value = VALUES(tune_value),
                                                     updated_at = VALUES(updated_at)')
                ->execute(array($key, $val, $now));
        }
    }
    tune_overrides_all_reset();
}

/** Every param-table row too, so a preset is a genuinely complete
 *  snapshot — not just the auto-generated tunables, but the small,
 *  hand-picked engine constants alongside them. */
function tune_preset_save($name)
{
    $data = array('tunables' => array(), 'params' => array());
    foreach (db()->query('SELECT tune_key, tune_value FROM tunable_overrides') as $r) {
        $data['tunables'][$r['tune_key']] = (float)$r['tune_value'];
    }
    foreach (db()->query('SELECT name, value FROM params') as $r) {
        $data['params'][$r['name']] = (float)$r['value'];
    }
    db()->prepare('INSERT INTO param_presets (name, data, created_at) VALUES (?, ?, ?)')
        ->execute(array(trim($name) !== '' ? trim($name) : 'unnamed', json_encode($data),
                        date('Y-m-d H:i:s')));
}

function tune_preset_list()
{
    return db()->query('SELECT id, name, created_at FROM param_presets
                          ORDER BY created_at DESC LIMIT 100')->fetchAll();
}

/** Loading a preset REPLACES every current override and every current
 *  param value with whatever the snapshot recorded — including
 *  clearing an override the live table has that the preset does not,
 *  since "load configuration B" should mean B, exactly, not B merged
 *  on top of whatever was already there. */
function tune_preset_load($id)
{
    $row = db()->prepare('SELECT data FROM param_presets WHERE id = ?');
    $row->execute(array((int)$id));
    $r = $row->fetch();
    if (!$r) return false;
    $data = json_decode($r['data'], true);
    if (!is_array($data)) return false;

    $pdo = db();
    $pdo->exec('DELETE FROM tunable_overrides');
    $now = date('Y-m-d H:i:s');
    if (!empty($data['tunables'])) {
        $ins = $pdo->prepare('INSERT INTO tunable_overrides (tune_key, tune_value, updated_at)
                               VALUES (?, ?, ?)');
        foreach ($data['tunables'] as $k => $v) $ins->execute(array($k, (float)$v, $now));
    }
    if (!empty($data['params'])) {
        $upd = $pdo->prepare('UPDATE params SET value = ?, updated_at = ? WHERE name = ?');
        foreach ($data['params'] as $k => $v) $upd->execute(array((float)$v, $now, $k));
    }
    tune_overrides_all_reset();
    return true;
}
