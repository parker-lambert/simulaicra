<?php
/**
 * api/music.php — lists whatever soundtrack files are sitting in view/music/.
 * Read-only, public, no auth — it's a playlist, not a resident endpoint.
 *
 * A file is named NN_title.mp3 (e.g. "01_night_market.mp3") — the leading
 * number sets playback order, everything after it becomes the displayed
 * title by turning underscores into spaces and title-casing the rest.
 * There is deliberately no manifest to hand-maintain: drop a file in with
 * the next number and it appears here on the very next page load.
 */
require_once __DIR__ . '/../lib/api.php';
api_preflight();

$dir = __DIR__ . '/../view/music';
$files = is_dir($dir) ? glob($dir . '/*.mp3') : array();
natsort($files);

$tracks = array();
foreach ($files as $f) {
    $name = basename($f, '.mp3');
    /* Strip a leading "NN_" or "NN-" ordering prefix for the display
       title only — the file itself, and its position in the returned
       list, still carries that number. A file with no such prefix is
       still included, just titled from its whole name. */
    $title = preg_replace('/^\d+[_\-]/', '', $name);
    $title = trim(str_replace(array('_', '-'), ' ', $title));
    $title = $title === '' ? $name : ucwords($title);

    $tracks[] = array(
        'file'  => basename($f),
        'title' => $title,
        'url'   => 'music/' . rawurlencode(basename($f)),
    );
}

api_json(array('tracks' => $tracks));
