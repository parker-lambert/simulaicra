<?php
/**
 * deploy.php — drop-zone deployer for MERIDIAN
 * Place this file in the target folder (e.g. /robotworld/) and open it in a browser.
 * Drop a .zip and it extracts in place.
 *
 * CHANGE THIS PASSWORD BEFORE YOU UPLOAD.
 */
ini_set('display_errors', '1');
error_reporting(E_ALL);

/* PHP 8 string helpers, polyfilled so this runs on PHP 7.x too. */
if (!function_exists('str_contains')) {
    function str_contains($h, $n) { return $n === '' || strpos($h, $n) !== false; }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with($h, $n) { return $n === '' || strncmp($h, $n, strlen($n)) === 0; }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($h, $n) { return $n === '' || substr($h, -strlen($n)) === $n; }
}

const DEPLOY_PASSWORD = 'change-this-password';
const MAX_ZIP_BYTES   = 64 * 1024 * 1024;
const BACKUP_DIR      = '_backups';
const PROTECTED_FILES = ['deploy.php', 'probe.php'];  // not overwritten unless allowed
const SKIP_PREFIXES   = ['__MACOSX/', '.git/'];
const SKIP_NAMES      = ['.DS_Store', 'Thumbs.db'];
const MAX_ATTEMPTS    = 5;          // before an address is locked out
const LOCKOUT_MINUTES = 15;
const ATTEMPT_LOG     = '_deploy_attempts.json';

/* Building models for the three-dimensional view. A .glb dropped here goes
   straight to view/models/ — loose, or buried anywhere inside a bundle. */
const MODEL_DIR       = 'view/models';
const GROUND_MODEL_DIR = 'view/models/ground';
const MAX_MODEL_BYTES = 12 * 1024 * 1024;
const MODEL_TYPES     = [
    'farm', 'ranch', 'pasture', 'garden', 'orchard', 'lumberyard', 'silo',
    'mill', 'restaurant', 'store', 'warehouse', 'house',
    'granary', 'exchange', 'hiring_post', 'notice_board', 'library', 'bank',
    'spike_field',
    /* Added with the three new businesses and two new civic buildings —
       distillery, bar, and meat_plant are ordinary corner-lot businesses;
       land_office and real_estate_office are civic, like the bank; park is
       civic too, and the one type here meant to draw as open ground rather
       than a building at all. */
    'distillery', 'bar', 'meat_plant', 'land_office', 'real_estate_office',
    'park',
    /* Added with the stamina/sleep system — a Hotel is an ordinary
       corner-lot business like the others just above, just later. */
    'hotel',
    /* Pizzeria (corner lot, downtown/mixed), Dairy (whole-block,
       agricultural), and Bakery (corner lot, downtown/mixed) — ordinary
       businesses like everything else here, just added later still. */
    'pizzeria', 'dairy', 'bakery',
    /* Viewer-only landmarks, not economy buildings — see the note on
       INERT_LANDMARKS below for how they're actually placed. Listed
       here only so this upload mechanism recognizes and routes each
       file the same way as everything else. */
    'radio_station', 'maglev_station',
    /* The Developer's House — civic, single-cell, like the Bank/Library/
       Granary above (no recipe, no jobs, nothing to buy or sell): a
       threaded message board reachable there, POST /api/message_board.php.
       At (10,8), just north of the Public Notice Board. */
    'dev_house',
    /* The City Hospital — civic, whole-block, at (11,11) — see CIVIC in
       lib/config.php and lib/hospital.php. Requested directly, with the
       model in hand: it takes a full city block, which is this file's
       default for anything not in model_plot_size()'s corner list. */
    'hospital',
    /* Four decorative variants scattered across the mountainous strip
       (view/index.html's own layMountains()) for visual variety —
       not economy buildings, no building_def() entry, exactly like
       radio_station/maglev_station above. model_type_of()'s own
       sanitizing turns a hyphen into an underscore, so a file named
       with either "mountain-01.glb" or "mountain_01.glb" lands here
       and saves as mountain_01.glb either way — layMountains() itself
       already asks wantModel() for this same, underscored name, not
       the hyphenated one the operator's own original request used, so the
       two sides actually agree on what lands on disk. */
    'mountain_01', 'mountain_02', 'mountain_03', 'mountain_04',
    /* The estates zone's five designer facades. Each is a house in every
       way that matters to the economy (building_def('house') is unchanged;
       these are not separate building types) — only the model the viewer
       shows differs, chosen by the building's own facade column. A house
       with no facade set still loads plain house.glb, above; these five
       are asked for only when facade is actually set to one of them. */
    'house_victorian_cottage', 'house_bungalow', 'house_midmod',
    'house_spanish_revival', 'house_tudor_cottage',
    /* Fishing (migration 175): the Fishery (Waterfront only) and the Seafood
       Restaurant (Harbor and Waterfront). Both are corner-lot businesses:
       fishery.glb and seafood_restaurant.glb, and ground-fishery.glb and
       ground-seafood_restaurant.glb for the ground view. */
    'fishery', 'seafood_restaurant',
    /* Migration 177: the Smokehouse (Harbor and Waterfront, a corner-lot
       business) and the Public Pier (the City's civic project site on the
       Waterfront, also a corner lot): smokehouse.glb and pier.glb. */
    'smokehouse', 'pier',
];

/* Fixed landmarks in the 3D view — none of these are real buildings in
   the economy. None has a building_def() entry, is ever in the
   buildings table, is ownable, founds anything, or appears in
   meridian_map's civic_buildings.
   - radio_station: moved off Lantern Ave and Larkspur St, its original
     spot, requested directly — that square was ordinary downtown land,
     and real houses (Yappy's Rentals 91-94) eventually got built right
     on top of it, since this landmark has never had any footprint the
     economy could see, so nothing ever stopped a resident from claiming
     the same ground. Now at (11, 20) — Lantern Ave and Underhill St —
     in the mountainous belt (y >= 20), which zone_at() makes permanently
     unbuildable and unownable, not merely unclaimed today. Also now
     requests a placeholder (view/index.html's raiseLandmark()), so it
     shows a generic shape immediately rather than staying invisible
     until this file is actually uploaded.
   - maglev_station: seven, a full-block footprint unlike the radio
     station above — First & Kingfisher and Vervain & Larkspur at the
     west and east sides of the original map, plus Ivory & Kingfisher,
     Lantern & Tamarack, and Vervain & Ridgeway added later, a sixth
     at Tenth Ave & Kingfisher (the network's first stop in the new
     blocks west of Able Ave), and a seventh at Fifth Ave & Ellsworth,
     inside the west civic quarter itself (one of that 3x3 block's own
     empty cells, alongside Bank II, Land Office II, the Second
     Developer's House, and City Pizza III) — doubly unbuildable there,
     since both the civic-zone check and the maglev-cell check in
     act_found() refuse founding on it independently.

     Three of these seven have now been relocated after a real building
     was found founded directly on top of the original coordinate — this
     landmark has never had any footprint the economy could see, the
     same class of bug the Radio Station once had, same fix in kind
     each time: the east one, originally at Thistle & Kingfisher, moved
     to Vervain & Larkspur; the west one, originally at Able & Kingfisher,
     moved one block to First & Kingfisher after a real, complete
     lumberyard was found there; and the north one, originally at
     Lantern & Cedar, moved a genuinely long distance to Vervain &
     Ridgeway after an in-progress dairy was found there and the entire
     surrounding area — checked across the whole northern strip, not
     just nearby cells — turned out to already be owned or built on,
     unlike the other two relocations. Every relocated coordinate is
     zone 'public', genuinely unbuildable rather than merely unclaimed
     today. Building on any of these seven is now refused outright
     regardless of zone — see act_found()'s own maglev-cell check — so
     each of these three relocations was a one-time cleanup for that
     specific coordinate, not evidence the mechanism itself is still
     leaking; three separate pre-existing buildings from before that
     check existed is the actual, confirmed cause each time, not a
     recurring gap in the protection itself. The landmark itself is
     still a pure viewer placeholder, same as ever (no building row, no
     owner, invisible to the economy otherwise) — but the underlying
     mechanic is genuinely live now: engine_maglev_plan()/
     engine_maglev_reroute() in lib/engine.php silently route a
     resident's own "move" through the network whenever that's faster
     than walking, one real tick per ride, regardless of which of these
     seven coordinates the game logic itself reads from. Keep this list
     in sync with MAGLEV_STATIONS in lib/config.php and the seven
     raiseLandmark() calls in view/index.html by hand — there is no
     shared config file between the three. */
/* RADIO_STATION_POS and MAGLEV_STATION_POSITIONS constants formerly
   lived here — removed directly, rather than corrected, after being
   found stale and contradicting the accurate prose two paragraphs up:
   RADIO_STATION_POS still said (11,11), the station's original,
   since-vacated location, and MAGLEV_STATION_POSITIONS still listed
   only the original five stations at their original coordinates,
   missing every relocation and both stations added later this session.
   Neither constant was read anywhere else in the codebase — confirmed
   directly, not assumed — so removing them loses no live behavior,
   only a second, contradicting copy of information the prose comment
   above already states correctly and is what actually gets kept in
   sync by hand each time a station moves or one is added. */

/* The viewer's soundtrack. Unlike a model, a track's own filename is
   meaningful — a leading NN_ sets its playback order and the rest becomes
   its shown title (see view/music/README.txt) — so, unlike a .glb, a
   track is never renamed on the way in, only sanitized. */
const MUSIC_DIR       = 'view/music';
const MAX_MUSIC_BYTES = 20 * 1024 * 1024;

session_start();
$root = __DIR__;

/* ---------- helpers ---------- */

function h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function csrf() {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function check_csrf() {
    return isset($_POST['csrf'], $_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}

function authed() {
    return !empty($_SESSION['deploy_ok']);
}

function fmt_bytes($b) {
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    while ($b >= 1024 && $i < 3) { $b = (int)round($b / 1024); $i++; }
    return $b . ' ' . $u[$i];
}

/** Reject absolute paths, traversal, null bytes, and junk entries. */
/**
 * Is this really a binary glTF?
 *
 * The first four bytes of a .glb are the letters glTF. Checking them means a
 * renamed zip, or a .glb that failed halfway through an FTP transfer, is caught
 * here rather than by a viewer that simply shows nothing and says nothing.
 */
function glb_looks_real($path, &$why) {
    $fh = @fopen($path, 'rb');
    if (!$fh) { $why = 'could not be read'; return false; }
    $magic = fread($fh, 4);
    $ver   = fread($fh, 4);
    fclose($fh);
    if ($magic !== 'glTF') { $why = 'is not a binary glTF (.glb)'; return false; }
    $v = $ver === false ? 0 : unpack('V', $ver)[1];
    if ($v !== 2) { $why = 'is glTF version ' . $v . '; the viewer reads version 2'; return false; }
    return true;
}

/**
 * Is this really an MP3?
 *
 * Unlike glTF, MP3 has no single universal magic number — a file may open
 * with an ID3v2 tag ("ID3...") or go straight into an MPEG audio frame with
 * no tag at all. A frame's sync word is eleven set bits: 0xFF, then a byte
 * with its top three bits also set. Checking either form here means a
 * renamed file, or one that failed halfway through an FTP transfer, is
 * caught now rather than by a player that just refuses to make a sound.
 */
function mp3_looks_real($path, &$why) {
    $fh = @fopen($path, 'rb');
    if (!$fh) { $why = 'could not be read'; return false; }
    $head = fread($fh, 3);
    fclose($fh);
    if ($head === false || strlen($head) < 3) { $why = 'is empty or unreadable'; return false; }
    if (substr($head, 0, 3) === 'ID3') return true;
    if (ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0) return true;
    $why = 'does not look like an MP3 (no ID3 tag, no MPEG frame sync at the start)';
    return false;
}

/**
 * Read what a .glb says about its own materials.
 *
 * A binary glTF is a header, then a JSON chunk, then the binary. The JSON is
 * plain text and describes every material in the file, so the two faults that
 * make a model render as muted charcoal can be found here rather than guessed
 * at from a screenshot:
 *
 *   metallicFactor 1 with no environment to reflect renders near-black. It is
 *   the glTF DEFAULT, so a model exported without materials being set at all
 *   arrives fully metallic.
 *
 *   baseColorFactor is linear, not sRGB. An exporter writing sRGB values here
 *   produces colours darker than the artist saw.
 */
function glb_materials($path) {
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    fread($fh, 12);                                  /* magic, version, length */
    $head = fread($fh, 8);
    if ($head === false || strlen($head) < 8) { fclose($fh); return null; }
    $len  = unpack('V', substr($head, 0, 4))[1];
    $type = substr($head, 4, 4);
    if ($type !== 'JSON') { fclose($fh); return null; }
    $json = fread($fh, $len);
    fclose($fh);

    $doc = json_decode((string)$json, true);
    if (!is_array($doc)) return null;

    $out = [
        'materials' => [],
        'size'      => null,
        'meshes'    => isset($doc['meshes']) ? count($doc['meshes']) : 0,
        'textures'  => isset($doc['textures']) ? count($doc['textures']) : 0,
        'triangles' => null,
        'generator' => $doc['asset']['generator'] ?? null,
    ];

    /* Triangle count, where the accessors make it knowable. */
    $tris = 0; $known = true;
    foreach (($doc['meshes'] ?? []) as $mesh) {
        foreach (($mesh['primitives'] ?? []) as $prim) {
            $mode = $prim['mode'] ?? 4;
            if ($mode !== 4) { $known = false; continue; }
            if (isset($prim['indices'], $doc['accessors'][$prim['indices']]['count'])) {
                $tris += intdiv((int)$doc['accessors'][$prim['indices']]['count'], 3);
            } elseif (isset($prim['attributes']['POSITION'],
                            $doc['accessors'][$prim['attributes']['POSITION']]['count'])) {
                $tris += intdiv((int)$doc['accessors'][$prim['attributes']['POSITION']]['count'], 3);
            } else { $known = false; }
        }
    }
    if ($known) $out['triangles'] = $tris;

    /* How big the thing is, and along which axis. glTF accessors carry their
       own min and max, so this needs no reading of the binary at all.
       
       Reported rather than acted on: a model lying on its side and a flat sign
       standing upright are the same shape, and no rule can tell them apart. The
       numbers make it obvious to a person in a way it can never be to a rule. */
    $lo = [INF, INF, INF]; $hi = [-INF, -INF, -INF]; $any = false;
    foreach (($doc['meshes'] ?? []) as $mesh) {
        foreach (($mesh['primitives'] ?? []) as $prim) {
            $ai = $prim['attributes']['POSITION'] ?? null;
            if ($ai === null || !isset($doc['accessors'][$ai])) continue;
            $acc = $doc['accessors'][$ai];
            if (!isset($acc['min'], $acc['max'])) continue;
            for ($k = 0; $k < 3; $k++) {
                $lo[$k] = min($lo[$k], (float)$acc['min'][$k]);
                $hi[$k] = max($hi[$k], (float)$acc['max'][$k]);
                $any = true;
            }
        }
    }
    if ($any) {
        $out['size'] = [
            'x' => $hi[0] - $lo[0],
            'y' => $hi[1] - $lo[1],
            'z' => $hi[2] - $lo[2],
            'base_y' => $lo[1],
        ];
    }

    foreach (($doc['materials'] ?? []) as $m) {
        $pbr = $m['pbrMetallicRoughness'] ?? [];
        /* Emission is how a model says "this part is a light". The viewer
           looks for exactly this and lights those surfaces after dark. */
        $em = $m['emissiveFactor'] ?? [0, 0, 0];
        $strength = $m['extensions']['KHR_materials_emissive_strength']['emissiveStrength'] ?? 1;

        $out['materials'][] = [
            'emissive'  => (($em[0] + $em[1] + $em[2]) / 3) * (float)$strength,
            'name'      => $m['name'] ?? '(unnamed)',
            'metallic'  => array_key_exists('metallicFactor', $pbr)
                             ? (float)$pbr['metallicFactor'] : 1.0,   /* glTF default */
            'roughness' => array_key_exists('roughnessFactor', $pbr)
                             ? (float)$pbr['roughnessFactor'] : 1.0,
            'colour'    => $pbr['baseColorFactor'] ?? [1, 1, 1, 1],
            'textured'  => isset($pbr['baseColorTexture']),
        ];
    }
    return $out;
}

/**
 * Find surfaces laid on top of one another inside a model.
 *
 * Two triangles occupying the same plane in the same place cannot both be in
 * front, so the renderer picks one per pixel and picks differently as the
 * camera moves. That is the shimmer that swims while you move and freezes into
 * a fixed pattern when you stop — grass over a base slab, a path sharing the
 * lawn's plane, a mirrored half overlapping at the seam, or geometry duplicated
 * in place by an accidental keystroke.
 *
 * Nothing outside the file can separate them, so it has to be found here. This
 * reads the vertex positions out of the binary and looks for triangles that
 * occupy exactly the same three points.
 */
function glb_overlaps($path) {
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    fread($fh, 12);
    $head = fread($fh, 8);
    if ($head === false || strlen($head) < 8) { fclose($fh); return null; }
    $jlen = unpack('V', substr($head, 0, 4))[1];
    if (substr($head, 4, 4) !== 'JSON') { fclose($fh); return null; }
    $doc = json_decode(fread($fh, $jlen), true);

    /* The binary chunk follows the JSON chunk. */
    $bhead = fread($fh, 8);
    if ($bhead === false || strlen($bhead) < 8 || substr($bhead, 4, 4) !== 'BIN' . chr(0)) {
        fclose($fh); return null;
    }
    $blen = unpack('V', substr($bhead, 0, 4))[1];
    $bin  = fread($fh, $blen);
    fclose($fh);
    if (!is_array($doc) || $bin === false) return null;

    $views = $doc['bufferViews'] ?? [];
    $accs  = $doc['accessors'] ?? [];

    $readVec3 = function ($ai) use ($accs, $views, $bin) {
        if (!isset($accs[$ai])) return null;
        $a = $accs[$ai];
        if (($a['type'] ?? '') !== 'VEC3' || ($a['componentType'] ?? 0) !== 5126) return null;
        $v = $views[$a['bufferView'] ?? -1] ?? null;
        if ($v === null) return null;
        $off = ($v['byteOffset'] ?? 0) + ($a['byteOffset'] ?? 0);
        $stride = $v['byteStride'] ?? 12;
        $out = [];
        for ($i = 0; $i < (int)$a['count']; $i++) {
            $at = $off + $i * $stride;
            if ($at + 12 > strlen($bin)) return null;
            $f = unpack('f3', substr($bin, $at, 12));
            $out[] = [$f[1], $f[2], $f[3]];
        }
        return $out;
    };

    $readIndex = function ($ai) use ($accs, $views, $bin) {
        if (!isset($accs[$ai])) return null;
        $a = $accs[$ai];
        $v = $views[$a['bufferView'] ?? -1] ?? null;
        if ($v === null) return null;
        $ct = (int)($a['componentType'] ?? 0);
        $sz = $ct === 5123 ? 2 : ($ct === 5125 ? 4 : ($ct === 5121 ? 1 : 0));
        if (!$sz) return null;
        $fmt = $ct === 5123 ? 'v' : ($ct === 5125 ? 'V' : 'C');
        $off = ($v['byteOffset'] ?? 0) + ($a['byteOffset'] ?? 0);
        $out = [];
        for ($i = 0; $i < (int)$a['count']; $i++) {
            $at = $off + $i * $sz;
            if ($at + $sz > strlen($bin)) return null;
            $out[] = unpack($fmt, substr($bin, $at, $sz))[1];
        }
        return $out;
    };

    $seen = [];
    $planes = [];
    $dupes = 0;
    $checked = 0;

    foreach (($doc['meshes'] ?? []) as $mesh) {
        foreach (($mesh['primitives'] ?? []) as $prim) {
            if (($prim['mode'] ?? 4) !== 4) continue;
            $pi = $prim['attributes']['POSITION'] ?? null;
            if ($pi === null) continue;
            $pos = $readVec3($pi);
            if ($pos === null) continue;

            $idx = isset($prim['indices']) ? $readIndex($prim['indices']) : null;
            if ($idx === null) {
                $idx = range(0, count($pos) - 1);
            }
            for ($i = 0; $i + 2 < count($idx); $i += 3) {
                $vs = [];
                for ($k = 0; $k < 3; $k++) {
                    $v = $pos[$idx[$i + $k]] ?? null;
                    if ($v === null) { $vs = null; break; }
                    $vs[] = $v;
                }
                if ($vs === null) continue;
                $checked++;

                /* Exactly the same triangle twice: geometry duplicated in place. */
                $key = [];
                foreach ($vs as $v) {
                    /* Rounded, so two surfaces a hair apart are not called equal. */
                    $key[] = sprintf('%.4f,%.4f,%.4f', $v[0], $v[1], $v[2]);
                }
                sort($key);
                $key = implode('|', $key);
                if (isset($seen[$key])) $dupes++;
                else $seen[$key] = true;

                /* And the commoner fault: a lawn laid at the same height as the
                   slab under it. No triangle is duplicated, but the two surfaces
                   share a plane and cover the same ground. Gather the flat ones
                   by height and compare how much they cover against how far
                   they spread. */
                $flat = abs($vs[0][1] - $vs[1][1]) < 1e-5 && abs($vs[1][1] - $vs[2][1]) < 1e-5;
                if ($flat) {
                    $yk = sprintf('%.3f', $vs[0][1]);
                    $ax = ($vs[1][0] - $vs[0][0]) * ($vs[2][2] - $vs[0][2])
                        - ($vs[2][0] - $vs[0][0]) * ($vs[1][2] - $vs[0][2]);
                    if (!isset($planes[$yk])) {
                        $planes[$yk] = ['area' => 0, 'minx' => INF, 'maxx' => -INF,
                                        'minz' => INF, 'maxz' => -INF, 'tris' => 0];
                    }
                    $planes[$yk]['area'] += abs($ax) / 2;
                    $planes[$yk]['tris']++;
                    foreach ($vs as $v) {
                        $planes[$yk]['minx'] = min($planes[$yk]['minx'], $v[0]);
                        $planes[$yk]['maxx'] = max($planes[$yk]['maxx'], $v[0]);
                        $planes[$yk]['minz'] = min($planes[$yk]['minz'], $v[2]);
                        $planes[$yk]['maxz'] = max($planes[$yk]['maxz'], $v[2]);
                    }
                }

                if ($checked > 60000) break 3;   /* enough to know */
            }
        }
    }
    /* A plane covering much more ground than it spans across has something
       stacked on it. One flat surface covers its own extent once. */
    $stacked = [];
    foreach ($planes as $yk => $pl) {
        if ($pl['tris'] < 2) continue;
        $span = max(0.0001, ($pl['maxx'] - $pl['minx']) * ($pl['maxz'] - $pl['minz']));
        $ratio = $pl['area'] / $span;
        if ($ratio > 1.35) $stacked[] = ['height' => (float)$yk, 'ratio' => $ratio];
    }

    return ['checked' => $checked, 'overlapping' => $dupes, 'stacked' => $stacked];
}

/** Plain-language warnings about a model, or an empty list if it looks well. */
function glb_advice($info, $type = null) {
    if ($info === null) return ['Its material list could not be read.'];
    $out = [];
    $mats = $info['materials'];
    if (!$mats) {
        $out[] = 'It declares no materials, so every surface takes the glTF default: '
               . 'fully metallic and white. That renders as dark grey.';
        return $out;
    }
    $shiny = array_filter($mats, function ($m) { return $m['metallic'] > 0.5 && !$m['textured']; });
    if (count($shiny) === count($mats)) {
        $out[] = 'Every material is metallic (metallicFactor above 0.5) and untextured. '
               . 'Metal shows only what it reflects, so with nothing to reflect it renders '
               . 'as muted charcoal. Set metallic to 0 for stone, timber, plaster and paint.';
    } elseif ($shiny) {
        $out[] = count($shiny) . ' of ' . count($mats) . ' materials are metallic and '
               . 'untextured, and will look darker than intended.';
    }
    $dark = array_filter($mats, function ($m) {
        $c = $m['colour'];
        return ($c[0] + $c[1] + $c[2]) / 3 < 0.18;
    });
    if (count($dark) === count($mats)) {
        $out[] = 'Every base colour is very dark. Note that baseColorFactor is LINEAR, '
               . 'not sRGB — mid grey is about 0.21, not 0.5.';
    }
    /* Only worth remarking on when it is plainly not standing on its base. */
    $sz = $info['size'] ?? null;
    if ($sz) {
        $big = max($sz['x'], $sz['y'], $sz['z']);
        if ($big > 0 && $sz['y'] > $sz['z'] * 2.2 && $sz['x'] > $sz['z'] * 2.2 && $sz['z'] < $big * 0.3) {
            $out[] = 'It measures ' . sprintf('%.2f wide, %.2f tall, %.2f deep', $sz['x'], $sz['y'], $sz['z'])
                   . '. If that is meant to be a flat thing seen from above rather than a '
                   . 'panel standing up, it was exported Z-up: re-export with +Y Up, or add '
                   . '"rotate": [-90, 0, 0] to view/models/models.json.';
        }
        if (abs($sz['base_y']) > 0.02) {
            $out[] = sprintf('Its base sits %.3f from the origin. Put the origin at the centre '
                           . 'of the footprint at ground level, or it will hover or sink.',
                             $sz['base_y']);
        }
        /* The filename says which lot this stands on, so the expected size is
           knowable rather than a general remark. Being told "about 0.79" when
           you have built a corner-lot mill is worse than being told nothing. */
        $wants = model_plot_size($type);
        if ($wants !== null && $big > 0) {
            $ratio = $big / $wants;
            if ($ratio > 1.25) {
                $out[] = sprintf('Its longest side is %.2f. A %s stands on %s, which wants '
                               . 'about %.2f. The viewer shrinks anything oversized so it never '
                               . 'overhangs the street, but it will look better built to size.',
                                 $big, $type, model_plot_name($type), $wants);
            } elseif ($ratio < 0.8) {
                $out[] = sprintf('Its longest side is %.2f, and a %s stands on %s, which wants '
                               . 'about %.2f — so it will sit small on its plot with bare ground '
                               . 'around it. THE VIEWER WILL NOT SCALE IT UP: it cannot tell a '
                               . 'model built too small from one meant to be small, and a silo '
                               . 'blown up to fill a whole block would look absurd. Build it to '
                               . 'size, or set a scale for it in view/models/models.json.',
                                 $big, $type, model_plot_name($type), $wants);
            }
        }
    }

    /* Surfaces laid on top of one another: the shimmer that swims while the
       camera moves and freezes when it stops. Nothing outside the file can fix
       it, so it has to be said here. */
    $ov = $info['overlaps'] ?? null;
    if ($ov) {
        if (!empty($ov['overlapping'])) {
            $out[] = $ov['overlapping'] . ' triangle'
                   . ($ov['overlapping'] === 1 ? ' is' : 's are') . ' duplicated in place — the '
                   . 'same surface exists twice at the same coordinates. Usually geometry '
                   . 'copied and not moved. Delete the copy.';
        }
        foreach (($ov['stacked'] ?? []) as $st) {
            $out[] = sprintf('At height %.3f, flat surfaces cover %.1f times the ground they '
                           . 'span — something is laid exactly on top of something else, such '
                           . 'as a lawn or a path sitting at the base slab\'s own height. Two '
                           . 'surfaces in one plane cannot both be in front, so the renderer '
                           . 'picks one per pixel and picks differently as the camera moves. '
                           . 'Raise the upper surface by a millimetre or two (0.002 in these '
                           . 'units), or merge them into one mesh.',
                             $st['height'], $st['ratio']);
        }
    }

    $lamps = array_filter($mats, function ($m) { return ($m['emissive'] ?? 0) > 0.02; });
    if ($lamps) {
        $out[] = count($lamps) === 1
               ? '1 material emits light. The viewer will light it after dark and leave it '
               . 'unlit by day — no further work needed.'
               : count($lamps) . ' materials emit light. The viewer will light them after '
               . 'dark and leave them unlit by day — no further work needed.';
    }

    if ($info['triangles'] !== null && $info['triangles'] > 1500) {
        $out[] = 'It is ' . number_format($info['triangles']) . ' triangles. The budget is '
               . '300 to 800, and 1,500 is the ceiling — buildings are 40 to 120 pixels on '
               . 'screen, so the detail is paid for and not seen.';
    }
    return $out;
}

/** How wide a lot of this kind is, in blocks, or null for an unknown type.
 *  Corner-lot types are hand-listed here on purpose, not read from
 *  buildings_table() — this file has no require_once anywhere in it, so it
 *  still works as a rescue tool even if something in lib/ is broken. Keep
 *  this in sync with buildings_table()'s own footprint value by hand
 *  whenever a building's footprint changes or a new one is added. */
function model_plot_size($type) {
    $corner = ['mill', 'restaurant', 'store', 'warehouse', 'house',
               'distillery', 'bar', 'fishery', 'seafood_restaurant',
               'smokehouse', 'pier'];
    if ($type === null) return null;
    if (in_array($type, $corner, true)) return 0.39;
    return in_array($type, MODEL_TYPES, true) ? 0.79 : null;
}

function model_plot_name($type) {
    $corner = ['mill', 'restaurant', 'store', 'warehouse', 'house',
               'distillery', 'bar', 'fishery', 'seafood_restaurant',
               'smokehouse', 'pier'];
    return in_array($type, $corner, true) ? 'a corner lot' : 'a whole block';
}

/** The building type a model file is for, or null if the name is not one. */
function model_type_of($filename) {
    $base = strtolower(pathinfo($filename, PATHINFO_FILENAME));
    $base = preg_replace('/[^a-z0-9_]/', '_', $base);
    return in_array($base, MODEL_TYPES, true) ? $base : null;
}

/**
 * A "ground-" prefix means: same building type, a higher-poly model
 * meant for /ground-view/'s own separate folder, not view/models/
 * itself — ground-house.glb for the same "house" type view/models/
 * house.glb already draws. Checked for and stripped BEFORE
 * model_type_of()'s own matching, since the prefix itself is not part
 * of the type name and would otherwise never match anything in
 * MODEL_TYPES at all (a hyphen becomes an underscore under
 * model_type_of()'s own sanitizing, so "ground-house" would sanitize
 * to "ground_house" and match nothing).
 */
function ground_model_type_of($filename) {
    $base = strtolower(pathinfo($filename, PATHINFO_FILENAME));
    if (strpos($base, 'ground-') !== 0) return null;
    $type = preg_replace('/[^a-z0-9_]/', '_', substr($base, 7));
    return in_array($type, MODEL_TYPES, true) ? $type : null;
}

/** Which types have a model on disk, and which fall back to the drawn shape. */
function models_present($root) {
    $out = [];
    foreach (MODEL_TYPES as $t) {
        $f = $root . '/' . MODEL_DIR . '/' . $t . '.glb';
        $out[$t] = is_file($f) ? filesize($f) : null;
    }
    return $out;
}

/**
 * The shape of every model on disk, so an outlier can be seen.
 *
 * Models arrive over months and an exporter's settings can change between them.
 * There is no rule that can tell a Z-up house from a Y-up one — a house is
 * roughly as tall as it is wide either way — so this does not guess. It lays
 * the numbers side by side, which is enough for a person to spot the one that
 * is not like the others.
 */
function models_shape($root) {
    $out = [];
    foreach (MODEL_TYPES as $t) {
        $f = $root . '/' . MODEL_DIR . '/' . $t . '.glb';
        if (!is_file($f)) continue;
        $info = glb_materials($f);
        if ($info && $info['size']) $out[$t] = $info['size'];
    }
    return $out;
}

/** Every track currently on disk, in the same playback order the viewer
    itself uses (api/music.php sorts the same way — see its own comment). */
function music_present($root) {
    $dir = $root . '/' . MUSIC_DIR;
    $files = is_dir($dir) ? glob($dir . '/*.mp3') : [];
    natsort($files);
    $out = [];
    foreach ($files as $f) $out[basename($f)] = filesize($f);
    return $out;
}

/**
 * A track keeps its own name — unlike a model, that name is what api/music.php
 * reads for playback order and display title. This only strips what would be
 * unsafe as a path or a URL (slashes, control characters, anything outside a
 * plain ASCII set), never the leading number or the words themselves.
 */
function safe_music_filename($name) {
    $name = basename((string) $name);
    $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $base = pathinfo($name, PATHINFO_FILENAME);
    $base = preg_replace('/[^A-Za-z0-9_\- ]/', '_', $base);
    $base = trim(preg_replace('/\s+/', '_', $base), '_-');
    if ($base === '') $base = 'track';
    return $base . '.' . ($ext !== '' ? $ext : 'mp3');
}

function safe_entry($name) {
    if ($name === '' || str_contains($name, "\0")) return false;
    if (str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name)) return false;
    foreach (explode('/', $name) as $part) {
        if ($part === '..') return false;
    }
    foreach (SKIP_PREFIXES as $p) if (str_starts_with($name, $p)) return false;
    if (in_array(basename($name), SKIP_NAMES, true)) return false;
    return true;
}

/** If every entry sits under one top-level folder, return that folder name. */
function common_root($zip) {
    $top = null;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = $zip->getNameIndex($i);
        if ($n === false || !safe_entry($n)) continue;
        $seg = explode('/', $n)[0];
        if ($n === $seg) return null;              // a file at root level
        if ($top === null) $top = $seg;
        elseif ($top !== $seg) return null;
    }
    return $top;
}

/* ---------- actions ---------- */

$flash = null;
$log   = [];

/* ---------- brute force ---------- */

function attempt_file() { return __DIR__ . '/' . ATTEMPT_LOG; }

function attempts_read()
{
    $f = attempt_file();
    if (!is_readable($f)) return [];
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? $d : [];
}

function attempts_write($d)
{
    @file_put_contents(attempt_file(), json_encode($d), LOCK_EX);
    @chmod(attempt_file(), 0600);
}

function client_key()
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return substr(hash('sha256', $ip), 0, 16);
}

/** Seconds remaining before this address may try again, or 0. */
function lockout_remaining()
{
    $d = attempts_read();
    $k = client_key();
    if (!isset($d[$k])) return 0;
    $r = $d[$k];
    if (($r['count'] ?? 0) < MAX_ATTEMPTS) return 0;
    $until = ($r['last'] ?? 0) + (LOCKOUT_MINUTES * 60);
    return max(0, $until - time());
}

function attempt_record($ok)
{
    $d = attempts_read();
    $k = client_key();
    $now = time();

    /* Forget anything older than the lockout window, so the file cannot grow
       without bound and an honest operator is not punished for last week. */
    foreach ($d as $key => $row) {
        if (($row['last'] ?? 0) < $now - (LOCKOUT_MINUTES * 60 * 4)) unset($d[$key]);
    }

    if ($ok) {
        unset($d[$k]);
    } else {
        $d[$k] = [
            'count' => (int)($d[$k]['count'] ?? 0) + 1,
            'last'  => $now,
            'ip'    => $_SERVER['REMOTE_ADDR'] ?? '?',
            'agent' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 80),
        ];
    }
    attempts_write($d);
}

if (($_POST['action'] ?? '') === 'login') {
    $wait = lockout_remaining();
    if ($wait > 0) {
        $flash = ['err', 'Too many failed attempts from this address. Try again in '
                       . ceil($wait / 60) . ' minute' . (ceil($wait / 60) === 1 ? '' : 's') . '.'];
    } elseif (DEPLOY_PASSWORD === 'change-this-password') {
        /* The shipped password is public. Nobody signs in until it has been changed. */
        $flash = ['err', 'Sign-in is off: this file still has its shipped password. '
                       . 'Edit DEPLOY_PASSWORD near the top of deploy.php, then try again.'];
    } elseif (hash_equals(DEPLOY_PASSWORD, (string)($_POST['password'] ?? ''))) {
        attempt_record(true);
        session_regenerate_id(true);
        $_SESSION['deploy_ok'] = true;
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    } else {
        attempt_record(false);
        $left = MAX_ATTEMPTS - (int)(attempts_read()[client_key()]['count'] ?? 0);
        $flash = ['err', 'Password not recognised.'
                       . ($left > 0 && $left <= 2 ? ' ' . $left . ' attempt'
                          . ($left === 1 ? '' : 's') . ' left before a '
                          . LOCKOUT_MINUTES . ' minute lockout.' : '')];
    }
}

if (($_GET['action'] ?? '') === 'logout') {
    session_destroy();
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

/* ---------- models: .glb straight into view/models/ ---------- */

if (($_POST['action'] ?? '') === 'models' && authed()) {
    if (!check_csrf()) {
        http_response_code(400);
        $flash = ['err', 'Session expired. Reload and try again.'];
    } elseif (empty($_FILES['models']['name'][0])) {
        $flash = ['err', 'No model files were received.'];
    } else {
        $dir = $root . '/' . MODEL_DIR;
        $groundDir = $root . '/' . GROUND_MODEL_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            $flash = ['err', 'Could not create ' . MODEL_DIR . '/. Check folder permissions.'];
        } elseif (!is_dir($groundDir) && !@mkdir($groundDir, 0755, true)) {
            $flash = ['err', 'Could not create ' . GROUND_MODEL_DIR . '/. Check folder permissions.'];
        } else {
            $saved = 0; $rejected = 0;
            $count = count($_FILES['models']['name']);

            for ($i = 0; $i < $count; $i++) {
                $name = $_FILES['models']['name'][$i];
                $tmp  = $_FILES['models']['tmp_name'][$i];
                $err  = $_FILES['models']['error'][$i];
                $size = $_FILES['models']['size'][$i];

                if ($err !== UPLOAD_ERR_OK) {
                    $log[] = ['err', $name . '  (upload failed, code ' . $err . ')'];
                    $rejected++; continue;
                }
                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'glb') {
                    $log[] = ['skip', $name . '  (only .glb — export binary glTF, not .gltf)'];
                    $rejected++; continue;
                }
                if ($size > MAX_MODEL_BYTES) {
                    $log[] = ['err', $name . '  (' . fmt_bytes($size) . ' — the limit is '
                                   . fmt_bytes(MAX_MODEL_BYTES) . ')'];
                    $rejected++; continue;
                }
                /* A "ground-" prefix routes to the separate, higher-poly
                   folder /ground-view/ pulls from, under the SAME
                   filename it arrived with (ground-house.glb stays
                   ground-house.glb) — checked first, since
                   model_type_of() would never match this filename at all
                   otherwise (the hyphen sanitizes to an underscore and
                   matches no real building type). */
                $groundType = ground_model_type_of($name);
                if ($groundType !== null) {
                    $type = $groundType;
                    $isGround = true;
                } else {
                    $type = model_type_of($name);
                    $isGround = false;
                }
                if ($type === null) {
                    $log[] = ['skip', $name . '  (name must match a building type, optionally '
                                   . 'prefixed "ground-": ' . implode(', ', MODEL_TYPES) . ')'];
                    $rejected++; continue;
                }
                $why = '';
                if (!glb_looks_real($tmp, $why)) {
                    $log[] = ['err', $name . '  (' . $why . ')'];
                    $rejected++; continue;
                }

                $destDir = $isGround ? $groundDir : $dir;
                $destRelDir = $isGround ? GROUND_MODEL_DIR : MODEL_DIR;
                $destName = $isGround ? 'ground-' . $type . '.glb' : $type . '.glb';
                $dest = $destDir . '/' . $destName;
                if (is_file($dest)) {
                    $stamp = date('Ymd-His');
                    $bdir  = $root . '/' . BACKUP_DIR . '/' . $stamp . '/' . $destRelDir;
                    if (!is_dir($bdir)) @mkdir($bdir, 0755, true);
                    @copy($dest, $bdir . '/' . $destName);
                }
                /* Read it before it is written, and say what it will look
                   like. A model that arrives silently and renders as a dark
                   lump is a bad half hour for whoever made it. */
                $info = glb_materials($tmp);
                if ($info !== null) $info['overlaps'] = glb_overlaps($tmp);

                if (@move_uploaded_file($tmp, $dest)) {
                    @chmod($dest, 0644);
                    $detail = fmt_bytes($size);
                    if ($info) {
                        $detail .= '   ' . count($info['materials']) . ' material'
                                 . (count($info['materials']) === 1 ? '' : 's');
                        if ($info['triangles'] !== null) {
                            $detail .= ',  ' . number_format($info['triangles']) . ' triangles';
                        }
                        if ($info['size']) {
                            $detail .= ',  ' . sprintf('%.2f x %.2f x %.2f',
                                $info['size']['x'], $info['size']['y'], $info['size']['z']);
                        }
                    }
                    $log[] = ['ok', $destRelDir . '/' . $destName . '   ' . $detail];
                    foreach (glb_advice($info, $type) as $note) $log[] = ['skip', '    ' . $note];
                    $saved++;
                } else {
                    $log[] = ['err', $name . '  (could not be written to ' . $destRelDir . '/)'];
                    $rejected++;
                }
            }

            $msg = $saved . ' model' . ($saved === 1 ? '' : 's') . ' installed.';
            if ($rejected) $msg .= ' ' . $rejected . ' rejected — see below.';
            $flash = [$saved ? 'ok' : 'err', $msg];
        }
    }
}

/* ---------- soundtrack: .mp3 straight into view/music/ ---------- */

if (($_POST['action'] ?? '') === 'music' && authed()) {
    if (!check_csrf()) {
        http_response_code(400);
        $flash = ['err', 'Session expired. Reload and try again.'];
    } elseif (empty($_FILES['music']['name'][0])) {
        $flash = ['err', 'No music files were received.'];
    } else {
        $dir = $root . '/' . MUSIC_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            $flash = ['err', 'Could not create ' . MUSIC_DIR . '/. Check folder permissions.'];
        } else {
            $saved = 0; $rejected = 0;
            $count = count($_FILES['music']['name']);

            for ($i = 0; $i < $count; $i++) {
                $name = $_FILES['music']['name'][$i];
                $tmp  = $_FILES['music']['tmp_name'][$i];
                $err  = $_FILES['music']['error'][$i];
                $size = $_FILES['music']['size'][$i];

                if ($err !== UPLOAD_ERR_OK) {
                    $log[] = ['err', $name . '  (upload failed, code ' . $err . ')'];
                    $rejected++; continue;
                }
                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'mp3') {
                    $log[] = ['skip', $name . '  (only .mp3 is served here)'];
                    $rejected++; continue;
                }
                if ($size > MAX_MUSIC_BYTES) {
                    $log[] = ['err', $name . '  (' . fmt_bytes($size) . ' — the limit is '
                                   . fmt_bytes(MAX_MUSIC_BYTES) . ')'];
                    $rejected++; continue;
                }
                $why = '';
                if (!mp3_looks_real($tmp, $why)) {
                    $log[] = ['err', $name . '  (' . $why . ')'];
                    $rejected++; continue;
                }

                /* Unlike a model, a track keeps its own name — that name is
                   what sets its playback order and its shown title (see
                   view/music/README.txt). Only sanitized for a safe path,
                   never renamed to a fixed target the way a .glb is. */
                $safe = safe_music_filename($name);
                $dest = $dir . '/' . $safe;
                if (is_file($dest)) {
                    $stamp = date('Ymd-His');
                    $bdir  = $root . '/' . BACKUP_DIR . '/' . $stamp . '/' . MUSIC_DIR;
                    if (!is_dir($bdir)) @mkdir($bdir, 0755, true);
                    @copy($dest, $bdir . '/' . $safe);
                }

                if (@move_uploaded_file($tmp, $dest)) {
                    @chmod($dest, 0644);
                    $renamed = ($safe !== $name) ? ('  (saved as ' . $safe . ')') : '';
                    $log[] = ['ok', MUSIC_DIR . '/' . $safe . '   ' . fmt_bytes($size) . $renamed];
                    if (!preg_match('/^\d+[_\-]/', $safe)) {
                        $log[] = ['skip', '    no leading number — it will still play, sorted '
                                        . 'alphabetically among the others rather than by a '
                                        . 'chosen order. Name it like 01_' . $safe
                                        . ' to control where it falls.'];
                    }
                    $saved++;
                } else {
                    $log[] = ['err', $name . '  (could not be written to ' . MUSIC_DIR . '/)'];
                    $rejected++;
                }
            }

            $msg = $saved . ' track' . ($saved === 1 ? '' : 's') . ' installed.';
            if ($rejected) $msg .= ' ' . $rejected . ' rejected — see below.';
            $flash = [$saved ? 'ok' : 'err', $msg];
        }
    }
}

if (($_POST['action'] ?? '') === 'upload' && authed()) {
    if (!check_csrf()) {
        http_response_code(400);
        $flash = ['err', 'Session expired. Reload and try again.'];
    } elseif (!class_exists('ZipArchive')) {
        $flash = ['err', 'PHP ZipArchive is not available on this server.'];
    } elseif (!isset($_FILES['bundle']) || $_FILES['bundle']['error'] !== UPLOAD_ERR_OK) {
        $codes = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds the form limit.',
            UPLOAD_ERR_PARTIAL    => 'Upload was interrupted.',
            UPLOAD_ERR_NO_FILE    => 'No file was received.',
            UPLOAD_ERR_NO_TMP_DIR => 'Server has no temp directory.',
            UPLOAD_ERR_CANT_WRITE => 'Server could not write the temp file.',
        ];
        $e = $_FILES['bundle']['error'] ?? UPLOAD_ERR_NO_FILE;
        $flash = ['err', $codes[$e] ?? 'Upload failed (code ' . $e . ').'];
    } else {
        $tmp  = $_FILES['bundle']['tmp_name'];
        $orig = $_FILES['bundle']['name'];

        if ($_FILES['bundle']['size'] > MAX_ZIP_BYTES) {
            $flash = ['err', 'Bundle is larger than ' . fmt_bytes(MAX_ZIP_BYTES) . '.'];
        } elseif (strtolower(pathinfo($orig, PATHINFO_EXTENSION)) !== 'zip') {
            $flash = ['err', 'Only .zip bundles are accepted.'];
        } else {
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                $flash = ['err', 'That file could not be opened as a zip archive.'];
            } else {
                $allowSelf = !empty($_POST['allow_self']);
                $strip     = !empty($_POST['strip_root']) ? common_root($zip) : null;
                $stamp     = date('Ymd-His');
                $backup    = $root . '/' . BACKUP_DIR . '/' . $stamp;
                $written   = 0;
                $skipped   = 0;
                $backedUp  = 0;
                $models    = [];

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if ($name === false || !safe_entry($name)) { $skipped++; continue; }

                    $rel = $name;
                    if ($strip !== null && str_starts_with($rel, $strip . '/')) {
                        $rel = substr($rel, strlen($strip) + 1);
                    }
                    if ($rel === '') continue;

                    /* A model inside a bundle goes where models live, whatever
                       folder the person who zipped it happened to use. Named
                       for a building type or it is not a model this city has a
                       use for, and it is better to say so than to write a file
                       nothing will ever load. */
                    if (!str_ends_with($rel, '/')
                        && strtolower(pathinfo($rel, PATHINFO_EXTENSION)) === 'glb') {
                        $type = model_type_of($rel);
                        if ($type === null) {
                            $log[] = ['skip', $rel . '  (not named for a building type)'];
                            $skipped++;
                            continue;
                        }
                        $rel = MODEL_DIR . '/' . $type . '.glb';
                        $models[] = $type;
                    }

                    $isDir = str_ends_with($rel, '/');
                    $dest  = $root . '/' . $rel;

                    if (!$allowSelf && in_array(basename($rel), PROTECTED_FILES, true)
                        && dirname($rel) === '.') {
                        $log[] = ['skip', $rel . '  (protected)'];
                        $skipped++;
                        continue;
                    }

                    if ($isDir) {
                        if (!is_dir($dest)) @mkdir($dest, 0755, true);
                        continue;
                    }

                    $dir = dirname($dest);
                    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                        $log[] = ['err', $rel . '  (could not create folder)'];
                        continue;
                    }

                    if (is_file($dest)) {
                        $bdest = $backup . '/' . $rel;
                        if (!is_dir(dirname($bdest))) @mkdir(dirname($bdest), 0755, true);
                        if (@copy($dest, $bdest)) $backedUp++;
                    }

                    $stream = $zip->getStream($name);
                    if ($stream === false) {
                        $log[] = ['err', $rel . '  (unreadable in archive)'];
                        continue;
                    }
                    $out = @fopen($dest, 'wb');
                    if ($out === false) {
                        fclose($stream);
                        $log[] = ['err', $rel . '  (not writable)'];
                        continue;
                    }
                    stream_copy_to_stream($stream, $out);
                    fclose($out);
                    fclose($stream);
                    $log[] = ['ok', $rel];
                    $written++;
                }
                $zip->close();

                $msg = "Deployed $written file" . ($written === 1 ? '' : 's') . '.';
                if ($models) {
                    $msg .= ' ' . count($models) . ' model'
                          . (count($models) === 1 ? '' : 's') . ' routed to ' . MODEL_DIR . '/ ('
                          . implode(', ', array_unique($models)) . ').';
                }
                if ($backedUp) $msg .= " $backedUp replaced file" . ($backedUp === 1 ? '' : 's')
                                     . " backed up to " . BACKUP_DIR . "/$stamp.";
                if ($skipped)  $msg .= " $skipped entr" . ($skipped === 1 ? 'y' : 'ies') . " skipped.";
                $flash = [$written ? 'ok' : 'err', $msg];
            }
        }
    }
}

/* ---------- current tree ---------- */

function tree($dir, $base = '', $depth = 0) {
    $out = [];
    if ($depth > 3) return $out;
    $items = @scandir($dir) ?: [];
    sort($items);
    foreach ($items as $it) {
        if ($it === '.' || $it === '..' || $it === BACKUP_DIR) continue;
        $path = $dir . '/' . $it;
        $rel  = $base === '' ? $it : $base . '/' . $it;
        if (is_dir($path)) {
            $out[] = ['dir', $rel, 0];
            $out = array_merge($out, tree($path, $rel, $depth + 1));
        } else {
            $out[] = ['file', $rel, (int)filesize($path)];
        }
    }
    return $out;
}

$files    = authed() ? tree($root) : [];
$writable = is_writable($root);
$hasZip   = class_exists('ZipArchive');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Meridian · Deploy</title>
<style>
  :root {
    --void:#16181a; --panel:#3a4038; --face:#454c42;
    --bevel-lo:#20241e; --bevel-hi:#6a7362;
    --bone:#e2e6cf; --dim:#98a189; --amber:#e0a63c; --rust:#c05a44; --go:#8fae56;
    --mono: ui-monospace, "SFMono-Regular", "Cascadia Mono", Consolas, "Courier New", monospace;
  }
  * { box-sizing:border-box; }
  body {
    margin:0; padding:24px; background:var(--void); color:var(--bone);
    font-family:var(--mono); font-size:13px; line-height:1.5;
  }
  .wrap { max-width:900px; margin:0 auto; }
  .bevel { background:var(--face); border:2px solid; border-color:var(--bevel-hi) var(--bevel-lo) var(--bevel-lo) var(--bevel-hi); }
  .bevel-in { background:var(--panel); border:2px solid; border-color:var(--bevel-lo) var(--bevel-hi) var(--bevel-hi) var(--bevel-lo); }
  header.bevel { padding:12px 16px; margin-bottom:16px; display:flex; justify-content:space-between; align-items:center; gap:16px; flex-wrap:wrap; }
  h1 { margin:0; font-size:15px; letter-spacing:.16em; text-transform:uppercase; color:var(--amber); }
  .sub { color:var(--dim); font-size:11px; letter-spacing:.08em; text-transform:uppercase; }
  section.bevel { padding:16px; margin-bottom:16px; }
  h2 { margin:0 0 12px; font-size:11px; letter-spacing:.16em; text-transform:uppercase; color:var(--dim); }
  label { display:block; margin-bottom:6px; font-size:11px; letter-spacing:.1em; text-transform:uppercase; color:var(--dim); }
  input[type=password] { width:100%; max-width:320px; padding:8px; font-family:var(--mono); font-size:13px;
    background:var(--void); color:var(--bone); border:2px solid; border-color:var(--bevel-lo) var(--bevel-hi) var(--bevel-hi) var(--bevel-lo); }
  button, .btn { font-family:var(--mono); font-size:12px; letter-spacing:.1em; text-transform:uppercase;
    padding:8px 18px; cursor:pointer; color:var(--bone); background:var(--face);
    border:2px solid; border-color:var(--bevel-hi) var(--bevel-lo) var(--bevel-lo) var(--bevel-hi); }
  button:hover, .btn:hover { background:#515a4c; }
  button:active { border-color:var(--bevel-lo) var(--bevel-hi) var(--bevel-hi) var(--bevel-lo); }
  a { color:var(--amber); }
  #drop { padding:44px 20px; text-align:center; cursor:pointer; transition:background .12s; }
  #drop.hot { background:#4e5747; }
  #drop .big { font-size:15px; letter-spacing:.14em; text-transform:uppercase; color:var(--amber); }
  #drop .small { color:var(--dim); font-size:11px; margin-top:8px; letter-spacing:.06em; }
  .opts { display:flex; gap:20px; flex-wrap:wrap; margin:14px 0 0; font-size:11px; color:var(--dim); letter-spacing:.06em; }
  .opts label { display:flex; align-items:center; gap:7px; margin:0; text-transform:none; letter-spacing:.04em; font-size:11px; }
  .flash { padding:10px 14px; margin-bottom:16px; border-left:4px solid; font-size:12px; }
  .flash.ok  { border-color:var(--go);   background:rgba(143,174,86,.1);  color:var(--bone); }
  .flash.err { border-color:var(--rust); background:rgba(192,90,68,.12);  color:var(--bone); }
  table { width:100%; border-collapse:collapse; font-size:11px; }
  td { padding:2px 8px 2px 0; }
  td.sz { text-align:right; color:var(--dim); white-space:nowrap; }
  .d { color:var(--amber); }
  .log { max-height:260px; overflow:auto; }
  .log div { font-size:11px; padding:1px 0; }
  .log .ok::before   { content:"+ "; color:var(--go); }
  .log .skip::before { content:"- "; color:var(--dim); }
  .log .err::before  { content:"! "; color:var(--rust); }
  .log .skip, .log .err { color:var(--dim); }
  .env { display:flex; gap:18px; flex-wrap:wrap; font-size:11px; color:var(--dim); }
  .env b { color:var(--bone); font-weight:normal; }
  .bad { color:var(--rust); }
  progress { width:100%; height:14px; margin-top:14px; display:none; }
  .mgrid{display:flex;flex-wrap:wrap;gap:6px;margin-top:4px}
  .mchip{
    font:500 11px/1 ui-monospace,SFMono-Regular,Menlo,monospace;
    padding:6px 8px;border:1px solid #2f3436;color:#7b8386;background:#191c1e;
  }
  .mchip.on{color:#d8d3c4;border-color:#4c5a3a;background:#20261d}
  .mchip.off{opacity:.65}
</style>
</head>
<body>
<div class="wrap">

<header class="bevel">
  <div>
    <h1>Meridian · Deploy</h1>
    <div class="sub"><?= h(basename($root)) ?>/ &nbsp;·&nbsp; PHP <?= h(PHP_VERSION) ?>
      &nbsp;·&nbsp; zip <?= class_exists('ZipArchive') ? 'ok' : 'MISSING' ?>
      &nbsp;·&nbsp; this page written <?= h(date('Y-m-d H:i:s', filemtime(__FILE__))) ?></div>
  </div>
  <?php if (authed()): ?><a class="btn" href="?action=logout">Sign out</a><?php endif; ?>
</header>

<?php if (DEPLOY_PASSWORD === 'change-this-password'): ?>
  <div class="flash err">
    <b>This file still has its shipped password.</b> Anyone who reads the source that ships
    with Meridian can upload arbitrary PHP to this server. Edit DEPLOY_PASSWORD near the top
    of deploy.php now.
  </div>
<?php endif; ?>

<?php if ($flash): ?>
  <div class="flash <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div>
<?php endif; ?>

<?php if (!authed()): ?>

  <?php $wait = lockout_remaining(); ?>
  <section class="bevel">
    <h2>Sign in</h2>
    <?php if ($wait > 0): ?>
      <p style="color:var(--rust);margin:0">
        Locked for <?= ceil($wait / 60) ?> more minute<?= ceil($wait / 60) === 1 ? '' : 's' ?>
        after too many failed attempts.
      </p>
    <?php else: ?>
    <form method="post">
      <input type="hidden" name="action" value="login">
      <label for="pw">Deploy password</label>
      <input id="pw" type="password" name="password" autofocus autocomplete="current-password">
      <div style="margin-top:14px"><button type="submit">Sign in</button></div>
    </form>
    <?php endif; ?>
  </section>

<?php else: ?>

  <?php
    $att = attempts_read();
    uasort($att, function ($a, $b) { return ($b['last'] ?? 0) <=> ($a['last'] ?? 0); });
  ?>
  <?php if ($att): ?>
  <section class="bevel">
    <h2>Failed sign-ins</h2>
    <table>
      <?php foreach (array_slice($att, 0, 8) as $row): ?>
        <tr>
          <td><?= h($row['ip'] ?? '?') ?></td>
          <td class="sz"><?= (int)($row['count'] ?? 0) ?> tries</td>
          <td class="sz"><?= h(date('H:i', (int)($row['last'] ?? 0))) ?></td>
          <td style="color:var(--dim);font-size:10px"><?= h($row['agent'] ?? '') ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <p style="color:var(--dim);font-size:11px;margin:8px 0 0">
      Five failures locks an address out for <?= LOCKOUT_MINUTES ?> minutes. Delete
      <?= h(ATTEMPT_LOG) ?> to clear this.
    </p>
  </section>
  <?php endif; ?>

  <section class="bevel">
    <h2>Environment</h2>
    <div class="env">
      <span>ZipArchive <b class="<?= $hasZip ? '' : 'bad' ?>"><?= $hasZip ? 'available' : 'MISSING' ?></b></span>
      <span>Folder <b class="<?= $writable ? '' : 'bad' ?>"><?= $writable ? 'writable' : 'NOT WRITABLE' ?></b></span>
      <span>Upload limit <b><?= h(ini_get('upload_max_filesize')) ?></b></span>
      <span>Post limit <b><?= h(ini_get('post_max_size')) ?></b></span>
    </div>
  </section>

  <form id="form" method="post" enctype="multipart/form-data">
    <input type="hidden" name="action" value="upload">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <section class="bevel">
      <h2>Deploy a bundle</h2>
      <div id="drop" class="bevel-in">
        <div class="big">Drop a .zip here</div>
        <div class="small">or click to choose a file &nbsp;·&nbsp; extracts into <?= h(basename($root)) ?>/</div>
      </div>
      <input id="bundle" type="file" name="bundle" accept=".zip,application/zip" hidden>
      <progress id="bar" max="100" value="0"></progress>
      <div class="opts">
        <label><input type="checkbox" name="strip_root" value="1" checked> Strip single top-level folder</label>
        <label><input type="checkbox" name="allow_self" value="1"> Allow this bundle to replace deploy.php</label>
      </div>
    </section>
  </form>

  <form id="mform" method="post" enctype="multipart/form-data">
    <input type="hidden" name="action" value="models">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <section class="bevel">
      <h2>Building models</h2>
      <div id="mdrop" class="bevel-in">
        <div class="big">Drop .glb models here</div>
        <div class="small">
          or click to choose &nbsp;·&nbsp; goes to <?= h(MODEL_DIR) ?>/ &nbsp;·&nbsp;
          name each file for its building type
        </div>
      </div>
      <input id="models" type="file" name="models[]" accept=".glb,model/gltf-binary" multiple hidden>
      <progress id="mbar" max="100" value="0"></progress>

      <?php
        $have  = models_present($root);
        $shape = models_shape($root);
        $n = count(array_filter($have, function ($v) { return $v !== null; }));
      ?>
      <p class="small" style="margin:10px 0 6px">
        <?= $n ?> of <?= count(MODEL_TYPES) ?> building types have a model on disk.
        A type listed here IS being used by the city; one that is not is drawn by
        the viewer instead.
        The rest are drawn by the viewer, so you can add them one at a time.
      </p>
      <div class="mgrid">
        <?php foreach ($have as $type => $size): ?>
          <span class="mchip <?= $size === null ? 'off' : 'on' ?>">
            <?= h($type) ?><?= $size === null ? '' : ' · ' . h(fmt_bytes($size)) ?>
          </span>
        <?php endforeach; ?>
      </div>

      <?php if ($shape): ?>
        <p class="small" style="margin:14px 0 4px">
          What is on disk, measured. Models arrive over time and an exporter's
          settings can change between them — a flat thing should be wide in x and z
          and thin in y. Nothing here is a rule, only the numbers side by side.
        </p>
        <div class="mgrid">
          <?php foreach ($shape as $type => $sz): ?>
            <span class="mchip on">
              <?= h($type) ?> · <?= h(sprintf('%.2f x %.2f x %.2f', $sz['x'], $sz['y'], $sz['z'])) ?>
            </span>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </form>

  <form id="tform" method="post" enctype="multipart/form-data">
    <input type="hidden" name="action" value="music">
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
    <section class="bevel">
      <h2>Soundtrack</h2>
      <div id="tdrop" class="bevel-in">
        <div class="big">Drop .mp3 files here</div>
        <div class="small">
          or click to choose &nbsp;·&nbsp; goes to <?= h(MUSIC_DIR) ?>/ &nbsp;·&nbsp;
          name each file NN_title.mp3 to set its order — see <?= h(MUSIC_DIR) ?>/README.txt
        </div>
      </div>
      <input id="tracks" type="file" name="music[]" accept=".mp3,audio/mpeg" multiple hidden>
      <progress id="tbar" max="100" value="0"></progress>

      <?php $haveMusic = music_present($root); ?>
      <p class="small" style="margin:10px 0 6px">
        <?php if (!$haveMusic): ?>
          No tracks yet — the viewer's transport control stays hidden until at
          least one is here.
        <?php else: ?>
          <?= count($haveMusic) ?> track<?= count($haveMusic) === 1 ? '' : 's' ?> on disk,
          in the order the viewer will play them.
        <?php endif; ?>
      </p>
      <?php if ($haveMusic): ?>
        <div class="mgrid">
          <?php foreach ($haveMusic as $file => $size): ?>
            <span class="mchip on"><?= h($file) ?> · <?= h(fmt_bytes($size)) ?></span>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
  </form>

  <?php if ($log): ?>
    <section class="bevel">
      <h2>Deploy log</h2>
      <div class="log bevel-in" style="padding:10px 12px">
        <?php foreach ($log as $entry): list($k, $line) = $entry; ?>
          <div class="<?= h($k) ?>"><?= h($line) ?></div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <section class="bevel">
    <h2>Files on server</h2>
    <?php if (!$files): ?>
      <p style="color:var(--dim);margin:0">Nothing deployed yet. Drop the first bundle above.</p>
    <?php else: ?>
      <table>
        <?php foreach ($files as $entry): list($kind, $rel, $size) = $entry; ?>
          <tr>
            <td class="<?= $kind === 'dir' ? 'd' : '' ?>"><?= h($rel) ?><?= $kind === 'dir' ? '/' : '' ?></td>
            <td class="sz"><?= $kind === 'file' ? h(fmt_bytes($size)) : '' ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </section>

  <p style="color:var(--dim);font-size:11px">
    Replaced files are copied to <b style="color:var(--bone)"><?= h(BACKUP_DIR) ?>/</b> before being overwritten.
    Nothing is ever deleted.
  </p>

<?php endif; ?>

</div>

<script>
(function () {
  /* One drop zone written once and used twice: bundles take a single .zip,
     models take any number of .glb files at once. */
  function wire(opts) {
    var drop  = document.getElementById(opts.drop);
    if (!drop) return;
    var input = document.getElementById(opts.input);
    var form  = document.getElementById(opts.form);
    var bar   = document.getElementById(opts.bar);

    drop.addEventListener('click', function () { input.click(); });

    ['dragenter', 'dragover'].forEach(function (e) {
      drop.addEventListener(e, function (ev) {
        ev.preventDefault(); ev.stopPropagation(); drop.classList.add('hot');
      });
    });
    ['dragleave', 'drop'].forEach(function (e) {
      drop.addEventListener(e, function (ev) {
        ev.preventDefault(); ev.stopPropagation(); drop.classList.remove('hot');
      });
    });

    drop.addEventListener('drop', function (ev) {
      var files = ev.dataTransfer && ev.dataTransfer.files;
      if (!files || !files.length) return;
      var dt = new DataTransfer(), taken = 0, wrong = [];
      for (var i = 0; i < files.length; i++) {
        if (opts.accept.test(files[i].name)) { dt.items.add(files[i]); taken++; }
        else wrong.push(files[i].name);
        if (!opts.many && taken) break;
      }
      if (!taken) { alert(opts.reject); return; }
      if (wrong.length) alert('Ignored: ' + wrong.join(', ') + '\n\n' + opts.reject);
      input.files = dt.files;
      send();
    });

    input.addEventListener('change', function () { if (input.files.length) send(); });

    function send() {
      var fd = new FormData(form);
      var xhr = new XMLHttpRequest();
      bar.style.display = 'block';
      xhr.upload.addEventListener('progress', function (e) {
        if (e.lengthComputable) bar.value = (e.loaded / e.total) * 100;
      });
      xhr.addEventListener('load', function () {
        document.open(); document.write(xhr.responseText); document.close();
      });
      xhr.addEventListener('error', function () {
        bar.style.display = 'none';
        alert('Upload failed. Check the file size against the server limits above.');
      });
      xhr.open('POST', window.location.href);
      xhr.send(fd);
    }
  }

  wire({
    drop: 'drop', input: 'bundle', form: 'form', bar: 'bar',
    accept: /\.zip$/i, many: false,
    reject: 'Only .zip bundles are accepted here.'
  });

  wire({
    drop: 'mdrop', input: 'models', form: 'mform', bar: 'mbar',
    accept: /\.glb$/i, many: true,
    reject: 'Models must be binary glTF (.glb), named for a building type.'
  });

  wire({
    drop: 'tdrop', input: 'tracks', form: 'tform', bar: 'tbar',
    accept: /\.mp3$/i, many: true,
    reject: 'Only .mp3 files are accepted here.'
  });
})();
</script>
</body>
</html>
