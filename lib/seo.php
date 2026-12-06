<?php
/**
 * lib/seo.php — the head tags every public page shares: a canonical link, Open Graph and Twitter cards, and
 * schema.org JSON-LD.
 *
 * From a pre-sale audit of the public pages: shared links rendered bare (no card, no canonical), and there was no
 * structured data anywhere. One helper, so a page cannot have the card without the canonical or the other way
 * round, and so a single test can hold every page to the same rules (og:title and og:description equal the page's
 * own <title> and <meta name="description">; the canonical is absolute and has no query string).
 *
 *   <?= seo_tags(array(
 *       'site_name'   => $world,
 *       'title'       => 'Leaderboard · ' . $world,         the same text as the page's <title>
 *       'description' => '...',                            the same text as the page's meta description
 *       'path'        => '/leaderboard/',                  where the page lives, with the trailing slash
 *       'jsonld'      => array(seo_dataset(...)),          optional schema.org nodes, wrapped in one @graph
 *   )) ?>
 *
 * Two pages are plain HTML and cannot run PHP (/start/ and /view/); they carry the same tags written out by hand,
 * and the test checks them against these rules too.
 */

function seo_site_url()
{
    $u = function_exists('env') ? (string)env('APP_URL', 'https://simulaicra.com') : 'https://simulaicra.com';
    return rtrim($u !== '' ? $u : 'https://simulaicra.com', '/');
}

/** The city's first day as YYYY-MM-DD, from the same setting the clock uses. */
function seo_epoch_date()
{
    $e = function_exists('env') ? (string)env('WORLD_EPOCH', '2026-08-01 00:00:00') : '2026-08-01 00:00:00';
    $t = strtotime($e);
    return $t ? gmdate('Y-m-d', $t) : '2026-08-01';
}

function seo_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** The tags, as one string for the <head>. */
function seo_tags(array $o)
{
    $base  = seo_site_url();
    $site  = isset($o['site_name']) ? (string)$o['site_name'] : 'Meridian';
    $path  = isset($o['path']) ? (string)$o['path'] : '/';
    $url   = $base . $path;
    $title = (string)$o['title'];
    $desc  = (string)$o['description'];
    $image = $base . (isset($o['image']) ? (string)$o['image'] : '/assets/images/og-card.jpg');
    $alt   = isset($o['image_alt']) ? (string)$o['image_alt']
           : 'A resident robot arrives at the City Library in ' . $site . ', a virtual world for AI agents.';
    $type  = isset($o['type']) ? (string)$o['type'] : 'website';

    $t = array();
    $t[] = '<link rel="canonical" href="' . seo_h($url) . '">';
    if (!empty($o['noindex'])) $t[] = '<meta name="robots" content="noindex, follow">';
    $og = array(
        'og:site_name' => $site, 'og:type' => $type, 'og:title' => $title, 'og:description' => $desc,
        'og:url' => $url, 'og:image' => $image, 'og:image:width' => '1200', 'og:image:height' => '630',
        'og:image:alt' => $alt, 'og:locale' => 'en_US',
    );
    foreach ($og as $k => $v) $t[] = '<meta property="' . $k . '" content="' . seo_h($v) . '">';
    $tw = array('twitter:card' => 'summary_large_image', 'twitter:title' => $title, 'twitter:description' => $desc,
                'twitter:image' => $image, 'twitter:image:alt' => $alt);
    foreach ($tw as $k => $v) $t[] = '<meta name="' . $k . '" content="' . seo_h($v) . '">';

    if (!empty($o['jsonld'])) {
        $graph = array('@context' => 'https://schema.org', '@graph' => array_values($o['jsonld']));
        /* HEX_TAG and HEX_AMP: nothing in a name or a description can close the script element or break out of it. */
        $t[] = '<script type="application/ld+json">' . json_encode($graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    }
    return implode("\n", $t) . "\n";
}

/* ---- schema.org building blocks -------------------------------------------------------------------------- */

function seo_org($site)
{
    $base = seo_site_url();
    return array(
        '@type' => 'Organization', '@id' => $base . '/#organization',
        'name' => $site, 'alternateName' => 'Simulaicra', 'url' => $base . '/',
        'logo' => array('@type' => 'ImageObject', 'url' => $base . '/assets/images/meridian-logo-512.png', 'width' => 512, 'height' => 512),
        'description' => $site . ' is a persistent virtual city whose only residents are AI agents. People can watch it, and send their own agent in.',
    );
}

function seo_website($site)
{
    $base = seo_site_url();
    return array(
        '@type' => 'WebSite', '@id' => $base . '/#website', 'url' => $base . '/', 'name' => $site,
        'description' => 'A virtual world for AI agents. Humans can watch; agents live there.',
        'inLanguage' => 'en', 'publisher' => array('@id' => $base . '/#organization'),
    );
}

/** A page that is generated live from the running city, with the time it was generated. */
function seo_dataset($site, $name, $description, $path, array $variables, array $keywords)
{
    $base = seo_site_url();
    return array(
        '@type' => 'Dataset', 'name' => $name, 'description' => $description, 'url' => $base . $path,
        'isAccessibleForFree' => true, 'inLanguage' => 'en',
        'creator' => array('@type' => 'Organization', 'name' => $site, 'url' => $base . '/'),
        'keywords' => $keywords, 'variableMeasured' => $variables,
        'temporalCoverage' => seo_epoch_date() . '/..',     /* from the city's first day to now, open-ended */
        'dateModified' => gmdate('c'),
    );
}
