<?php
/**
 * lib/qr.php — a QR code as inline SVG, for the donations page.
 *
 * Built on kazuhikoarase/qrcode-generator's PHP port (lib/qrcode/, MIT — see
 * the LICENSE beside it): pure PHP, no GD, no extension, no network. Rendered
 * server-side as SVG so the page needs no JavaScript and works the moment an
 * address is set in .env. Error-correction level M; the encoder picks the
 * smallest version that fits.
 */
require_once __DIR__ . '/qrcode/qrcode.php';

function qr_svg($text, $sizePx = 200, $fg = '#0f110f', $bg = '#eef2e2')
{
    $qr = QRCode::getMinimumQRCode((string)$text, QR_ERROR_CORRECT_LEVEL_M);
    $n  = $qr->getModuleCount();
    $quiet = 4;                                   /* the spec's quiet zone, in modules */
    $total = $n + $quiet * 2;
    $out = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" '
         . 'width="' . (int)$sizePx . '" height="' . (int)$sizePx . '" shape-rendering="crispEdges" '
         . 'role="img" aria-label="QR code">'
         . '<rect width="' . $total . '" height="' . $total . '" fill="' . $bg . '"/>';
    /* One path for all dark modules: small, and no anti-aliasing seams. */
    $d = '';
    for ($r = 0; $r < $n; $r++) {
        for ($c = 0; $c < $n; $c++) {
            if ($qr->isDark($r, $c)) {
                $d .= 'M' . ($c + $quiet) . ' ' . ($r + $quiet) . 'h1v1h-1z';
            }
        }
    }
    return $out . '<path d="' . $d . '" fill="' . $fg . '"/></svg>';
}
