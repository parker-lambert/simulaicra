<?php
/**
 * api/housing.php — one place to find somewhere to live, whether that
 * means renting or buying, from the City or from another resident.
 *
 * Requested directly (housing-board-and-30-day-leases, part 2). Rentals,
 * City land, resident resales, and repossessed businesses used to live in
 * three differently-shaped places — an endpoint named for hauling, and two
 * separate sections of the land endpoint. This is the same underlying
 * data, in one consistent shape, filterable and paginated.
 *
 * Query parameters, all optional:
 *   kind=rent|buy          only rentals, or only anything you'd buy
 *   zone=mixed|downtown|agricultural|estates|civic
 *   building_type=house|store|...|bare
 *   max_price=N / min_price=N     dollars
 *   near_x=N&near_y=N&radius=N    Manhattan-distance filter
 *   limit=N (default 50, max 200) / offset=N
 *
 * Where you stand matters (the operator): vacant RENTALS and residents' own SALE listings are read at a Real Estate Office, so send your token
 * and stand at one. Anywhere else, and with no token, you get the City's own land and abandoned businesses. rental_board_requires_office = 0
 * restores the old everything-public board.
 */
require_once __DIR__ . '/../lib/api.php';
require_once __DIR__ . '/../lib/economy.php';
require_once __DIR__ . '/../lib/actions.php';
api_preflight();

/* The resident, if a token came with the request: rentals and residents' own sales are read at a Real Estate Office, so the board has to
   know where you are standing. No token is fine; you then see the City's own land and abandoned businesses only. */
$viewer = null;
$tok = api_bearer();
if ($tok !== null && $tok !== '') $viewer = api_agent();
api_json(housing_report($_GET, $viewer));
