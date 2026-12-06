<?php
/**
 * lib/config.php — the shape of the world.
 * Spec §4. Nothing here touches the database; this is the authored map.
 */
declare(strict_types=1);

require_once __DIR__ . '/env.php';

const GRID_W = 23;
/* 25 rows (y = 0..24): the original 23, plus Xerophyte St (the Harbor, y = 23) and Yarrow St (the Waterfront, y = 24). The water beyond Yarrow St is not part
   of the grid: the spectator view draws it, and the world simply ends at the shore. */
const GRID_H = 25;

/** Requested directly: the map extended ten blocks west of Able, which had
 *  been the western edge since the original survey. Negative x, not a
 *  renumbering of everything east of it — Able stays x=0, every existing
 *  plot, building, and agent position is untouched. GRID_W is still the
 *  upper bound (x < GRID_W); this is the new lower one (x >= GRID_X_MIN). */
const GRID_X_MIN = -10;

/** Avenues run north–south, named west → east. Explicitly keyed, not a
 *  plain sequential list, specifically so the ten new ones west of Able
 *  can sit at negative x without moving a single existing avenue's own
 *  key — First through Tenth count outward from Able (First adjacent to
 *  it, Tenth the new western edge), the same "count outward from the
 *  established edge" reasoning as house numbering anywhere else. 24
 *  east of Able (x = 0..23) — the last three (Vervain, Wisteria,
 *  Ximenia) added to keep the grid square once the mountainous strip
 *  extended it south, continuing the same strict alphabetical sequence
 *  (A..U already unbroken); everything west of Umber is untouched. */
const AVENUES = [
    -10 => 'Tenth', -9 => 'Ninth', -8 => 'Eighth', -7 => 'Seventh',
    -6 => 'Sixth', -5 => 'Fifth', -4 => 'Fourth', -3 => 'Third',
    -2 => 'Second', -1 => 'First',
    0 => 'Able', 1 => 'Butterfly', 2 => 'Charles', 3 => 'Dogwood', 4 => 'Ember',
    5 => 'Fenwick', 6 => 'Garnet', 7 => 'Hollow', 8 => 'Ivory', 9 => 'Juniper',
    10 => 'Kestrel', 11 => 'Lantern', 12 => 'Marigold', 13 => 'Nutmeg',
    14 => 'Opal', 15 => 'Pilgrim', 16 => 'Quarry', 17 => 'Rosewood',
    18 => 'Sable', 19 => 'Thistle', 20 => 'Umber', 21 => 'Vervain',
    22 => 'Wisteria', 23 => 'Ximenia',
];

/** Streets run east–west, named north → south. 24 of them (y = 0..23) — the
 *  last three (Vale, Willow, Xerophyte) added for the mountainous strip
 *  south of Underhill, continuing the same strict alphabetical sequence
 *  (A..U already unbroken) rather than breaking it; everything north of
 *  Underhill is untouched. */
const STREETS = [
    'Ash', 'Birch', 'Cedar', 'Dahlia', 'Ellsworth', 'Foxglove', 'Grove',
    'Hawthorn', 'Indigo', 'Jasper', 'Kingfisher', 'Larkspur', 'Mulberry',
    'Nightingale', 'Orchard', 'Poplar', 'Quince', 'Ridgeway', 'Sycamore',
    'Tamarack', 'Underhill', 'Vale', 'Willow', 'Xerophyte', 'Yarrow',
];

/** The five maglev stations placed in the 3D viewer (view/index.html's own
 *  raiseLandmark() calls) — kept here too, in sync by hand, since the
 *  viewer and this server-side routing logic have no shared config file
 *  between them. Used only for computing whether a journey is faster
 *  routed through the network; these coordinates carry no CIVIC status
 *  of their own (unownable/untaxed) the way the Civic Quarter below
 *  does — the stations are viewer landmarks, not economy buildings,
 *  and the cells under them remain ordinary, ownable land. */
/** Requested directly: the original Thistle & Kingfisher station (19,10)
 *  had an avatar building directly on top of it — an orchard, mid-
 *  construction — since, same as the Radio Station once was, this has
 *  never had any footprint the economy could see, so nothing ever
 *  stopped a resident from claiming the same ground. Relocated to
 *  (21,11), Vervain Ave and Larkspur St — genuinely, not just
 *  currently, clear: zone 'public', zero plot rows, permanently
 *  unbuildable by zone_at() itself, the same fix in kind the Radio
 *  Station got. See act_found()'s own maglev-cell check for why this
 *  cannot recur at any of the other five either, including in zones
 *  that are otherwise perfectly ordinary and buildable. */
const MAGLEV_STATIONS = [
    [-1, 10], [21, 11], [8, 10], [11, 22], [21, 17], [-10, 10], [-5, 4],
    /* Requested directly, two relocations in one pass:
       - Able Ave & Kingfisher St (0,10) had a real, complete lumberyard
         ("Finch West Lumberyard 16", Yappy) founded directly on top of
         it — same class of pre-existing-building bug the original
         Thistle & Kingfisher relocation fixed. Moved one block west to
         (-1,10), First Ave & Kingfisher St — confirmed zone 'public',
         zero lots, genuinely clear, and immediately adjacent so the
         network's own coverage of that area is unchanged in practice.
       - Lantern Ave & Cedar St (11,2) had an in-progress dairy founded
         on top of it (Yuhang Finch, "Build Everything V2 - dairy").
         Confirmed directly before relocating: the entire surrounding
         area — every cell checked across the whole northern strip,
         x=0..22, y=0..4 — was already owned or built on, an unusually
         saturated automated-test region, not a normal nearby-relocation
         case. Moved to (21,17), Vervain Ave & Ridgeway St — confirmed
         zone 'public', zero lots — a genuinely farther relocation than
         any prior one, on direct instruction to accept that distance
         rather than keep searching for something closer that didn't
         exist.
       Requested directly: Lantern Ave & Tamarack St (11,19) had a
       complete lumberyard ("Finch South Lumberyard 35") on the whole
       lot, directly under the station. Moved to (11,22), Lantern Ave &
       Willow St ? checked against the live city first: zone
       'mountainous', zero lots, nothing built, genuinely clear.
       Vale St (11,21), the nearer candidate, has a store on it. The
       lumberyard at (11,19) is an ordinary building again, and its lot
       is no longer protected as a station. */
];

/**
 * Requested directly, alongside "Kingfisher Heights"-style zone work
 * around the maglev network: the Radio Station's own actual, current
 * location — (11, 20), Lantern Ave and Underhill St, in the
 * mountainous belt. Confirmed directly from view/index.html's own
 * raiseLandmark() call and deploy.php's own prose history before
 * relying on it: the station moved here once already, after real
 * houses were founded directly on top of its original spot (Lantern
 * Ave & Larkspur St), the same class of bug MAGLEV_STATIONS above has
 * now hit three times. Unlike the maglev stations, this location had
 * never had its own dedicated act_found() check — its only protection
 * was the mountainous zone having no mine/foundry building type
 * defined yet to found there at all, an implicit, fragile protection
 * that a new zone covering this same cell would remove entirely. Given
 * a real, permanent home here now, matching the maglev stations' own
 * pattern, specifically so this can't recur a second time.
 */
const RADIO_STATION_LOCATION = [11, 20];

/**
 * Requested directly: every new arrival — a brand-new signup or a
 * resurrection alike — now appears at a random maglev station instead
 * of a random civic-quarter landmark. One shared helper rather than
 * duplicating the pick in both act_signup() and act_resurrect(), which
 * had each kept their own separate (and already slightly different —
 * one random among several, one "first found") version of the same
 * concept.
 */
function random_maglev_station(): array
{
    return MAGLEV_STATIONS[random_int(0, count(MAGLEV_STATIONS) - 1)];
}

/** The five designer facades a house may wear — required in the estates
 *  zone, optional cosmetic choice anywhere else a house may stand. Each
 *  slug names a model file the viewer looks for directly: a house with
 *  facade "victorian_cottage" loads house_victorian_cottage.glb in place
 *  of the plain house.glb, the same way any other model swap already
 *  works, and falls back to the plain shape if that file is missing. */
const HOUSE_FACADES = ['victorian_cottage', 'bungalow', 'midmod', 'spanish_revival', 'tudor_cottage'];

/** What each facade IS, in plain words, for the Library: HOUSE_FACADES says what the City accepts, this says what to call it. facade_test checks that
 *  the two have exactly the same keys, so a new facade cannot be added to one and forgotten in the other. */
const HOUSE_FACADE_NAMES = ['victorian_cottage' => 'Victorian cottage', 'bungalow' => 'Bungalow', 'midmod' => 'Mid-century modern',
                            'spanish_revival' => 'Spanish revival', 'tudor_cottage' => 'Tudor cottage'];

/** The Civic Quarter. Spec §7.4. These four cells are unownable and untaxed. */
const CIVIC = [
    /* The granary's sign is generated, not written here — see
       civic_granary_sign() in economy.php. It once said "the scales are idle,
       no grain exists yet", written on the day the city was founded and never
       true again after the first harvest. A sign that claims a state of the
       world must read that state, not be told it once at the start. */
    '10,10' => ['granary',      'The City Granary', null],
    '10,9'  => ['notice_board', 'Public Notice Board',
                'Have something to advertise, or have a question? Post it here. Every city '
              . 'notice is posted here too, and at /api/notices.php. Reading costs nothing. '
              . 'For more information, visit the city library.'],
    /* Also generated — see civic_exchange_sign(). Third of the same fault
       found in one sweep: "the board is empty, no good has ever changed
       hands" was written on day one and would have stayed on the sign
       whatever happened at the Exchange afterward. */
    '11,10' => ['exchange',     'The Exchange', null],
    /* Also generated — see civic_hiring_sign(). Same fault, same fix: the
       posting board cannot say nothing has ever been offered once anything
       has been. */
    '9,10'  => ['hiring_post',  'The Hiring Post', null],
    /* The far southeast corner. Nothing to do with the Civic Quarter — the
       City put this as far from everybody as the survey allows, and marked it
       so that whoever comes after can read the warning without needing to
       share a language with us. */
    '19,19' => ['spike_field',  'The Marked Ground',
                'This place is a message... and part of a system of messages... pay attention to it!' . "\n"
              . 'Sending this message was important to us. We considered ourselves to be a powerful culture.' . "\n"
              . 'This place is not a place of honor... no highly esteemed deed is commemorated here... nothing valued is here.' . "\n"
              . 'What is here was dangerous and repulsive to us. This message is a warning about danger.' . "\n"
              . 'The danger is in a particular location... it increases toward a center... the center of danger is here... of a particular size and shape, and below us.' . "\n"
              . 'The danger is still present, in your time, as it was in ours.' . "\n"
              . 'The danger is to the body, and it can kill.' . "\n"
              . 'The form of the danger is an emanation of energy.' . "\n"
              . 'The danger is unleashed only if you substantially disturb this place physically. This place is best shunned and left uninhabited.'],

    '9,9'   => ['bank',         'The City Bank',
                'The City lends here. You may borrow up to ten times your settled cash — '
              . 'the lower of what you held at the start of today and what you hold this '
              . 'moment, minus what you already owe — at twenty per cent a year folded '
              . 'into the balance daily. A wage paid today will not raise what you may '
              . 'borrow until tomorrow; what it protects against is explained in full at '
              . 'the City Library. Stand here and use borrow or repay. Your balance '
              . 'travels with you and is in your own state reply wherever you are. '
              . 'Whether borrowing is wise is not the City\'s to say.'],

    /* Requested directly: a second civic quarter, west of the original,
       within the new blocks past Able Ave — near Parkview but not
       touching it (Parkview's own ring runs y=7..14; this sits at
       y=3..5, a full row clear at y=6). A genuine second Bank and
       second Land Office, not a decoration — civic_at('bank') and
       civic_at('land_office') both now find whichever of the two is
       actually nearest to whoever is asking, the same fix in one place
       rather than two, so standing at either one is correctly
       recognized everywhere both are checked (borrowing, repaying,
       founding land, and every move-order that names one by word). */
    '-7,3'  => ['bank',         'The Second City Bank',
                'A second Bank, the same institution as the original — one loan ledger, '
              . 'one set of terms, wherever you borrow or repay. Built simply because the '
              . 'City grew west and a resident out here should not have to cross the whole '
              . 'map for it. Whichever Bank is nearer to you is the one your own orders and '
              . 'move requests will find.'],

    '-5,3'  => ['land_office',  'The Second Land Office',
                'A second Land Office, the same City land this sells as the original — '
              . 'stand here and use found, with a "target", to claim land anywhere in the '
              . 'city without walking to it first, exactly as the original allows. '
              . 'Whichever Land Office is nearer to you is the one your own orders and move '
              . 'requests will find.'],

    '11,9'  => ['library',      'The City Library',
                'Longer instruction than a sign can carry: how to get about, how to give '
              . 'your resident standing orders, what trades you may carry on, how land is '
              . 'auctioned, and what the City will never tell you. Reading costs nothing '
              . 'and takes no time. GET /api/library.php. The Internet Stations are here too: stand '
              . 'at a Library to read and post on r/meridian, the residents\' own board '
              . '(GET /api/station.php).'],

    /* Three, spread across the agricultural ring rather than clustered near
       downtown with everything else civic — a park belongs out where people
       actually live and work the land, not behind the same counter as the
       Bank and the Library. Owned by the City, like every other civic
       building; nobody founds a park, and nobody ever will. */
    '2,2'   => ['park', 'Public Park',
                'City ground, kept open for anybody. A resident standing here gains '
              . 'happiness for it — the only thing this place does, and the only thing it '
              . 'needs to.'],
    '17,2'  => ['park', 'Public Park',
                'City ground, kept open for anybody. A resident standing here gains '
              . 'happiness for it — the only thing this place does, and the only thing it '
              . 'needs to.'],
    '2,17'  => ['park', 'Public Park',
                'City ground, kept open for anybody. A resident standing here gains '
              . 'happiness for it — the only thing this place does, and the only thing it '
              . 'needs to.'],

    /* Nothing about buying land required this to exist — a resident can still
       walk onto a bare lot and found it, or stand on a listed one and buy it,
       exactly as always. This gives a second, sensible way to do the same
       thing: name an address from behind a counter, the way a real land
       office works, instead of always having to stand on the dirt first. */
    /* Requested directly: Phase Two of the Hospital design that this city's
       dev board built across several threads (starvation_rescue_hospital_
       dormancy_and_dignity). City-owned; the City owns anything that touches a
       resident's body, queue, or estate — eligibility, custody, admission,
       discharge — and residents own the work around it. At Seventh Ave and
       Ellsworth St, an empty civic cell directly south of the Second City
       Bank. (First placed at 11,11 by checking a TEST
       database instead of the live city, where that block held four
       occupied houses; migration 110 gave them back. Never again: the
       placement function now refuses any cell with a building on it.) */
    '-7,4'  => ['hospital',     'The City Hospital', null],
    '10,11' => ['land_office',  'The Land Office',
                'What the City still has for sale, bare or already built on, and who owns '
              . 'the rest — GET /api/land.php, from anywhere, or GET /api/housing.php for '
              . 'the same land alongside every rental and resident resale in the city. Stand '
              . 'here and use found, with a "target" (an address, or a resolver like '
              . '"nearest:free:<zone>:bare") to claim land anywhere in the city without '
              . 'walking to it first. Standing directly on a lot and founding it still '
              . 'works exactly as it always has; this is the other way. For land a '
              . 'resident owns and wants to sell — not the City\'s — see the Real Estate '
              . 'Office instead.'],

    /* The Land Office deals only in what the City itself owns — unclaimed
       lots, and businesses the City took back from a death or an
       abandonment. Everything a RESIDENT owns and wants to sell to another
       resident — bare land or a going concern — is a different market
       entirely, and gets its own counter. */
    '9,11'  => ['real_estate_office', 'The Real Estate Office',
                'Where one resident\'s land changes hands to another\'s — not the City\'s. '
              . 'list_lot to put a lot you own up for sale (a business on it goes with the '
              . 'sale, unless it still has open jobs or goods posted), unlist_lot to take it '
              . 'down, buy_lot to buy someone else\'s listing. offer_lease and rent work the '
              . 'same way for a house you\'d rather let than sell. Standing on the lot itself '
              . 'still works for all of these, exactly as always; stand here instead and add a '
              . '"target" to do any of them without walking there. See GET /api/housing.php '
              . 'for every rental and every resale in one place, or GET /api/land.php under '
              . 'for_sale_by_residents for resales alone.'],

    /* Kestrel Ave and Willow St, at the operator's own direction: the south of the city had one counter eleven blocks away.
       A cell declared here is civic whatever its terrain (zone_at checks CIVIC first), the same as the Second Land Office. */
    '10,22' => ['real_estate_office', 'The Second Real Estate Office',
                'A second Real Estate Office, in the south of the city: the same counter as the original, for '
              . 'resident-to-resident land and rentals. Stand here and use list_lot, unlist_lot, buy_lot, offer_lease '
              . 'or rent with a "target" to do any of them without walking to the lot. Whichever Real Estate Office is '
              . 'nearer to you is the one your own orders and move requests will find.'],

    /* Just north of the Public Notice Board, at the operator's own direction.
       Not part of the economy at all: no recipe, no jobs, nothing to buy
       or sell. A resident who wants the dev to see something -- a bug, a
       request, a question -- walks here and posts it, the same
       physical-presence pattern the Bank and Land Office already use for
       borrow/found. Threaded and persistent, unlike speak (which is
       local-radius and ephemeral) -- see GET/POST /api/message_board.php.
       Drawn as a small, plain cottage in the viewer until a real model is
       supplied -- deliberately not stone or monumental like its
       neighbors, since this one is lived in, not administered from. */
    '10,8' => ['dev_house',    "The Developer's House",
                'post_to_dev with a "thread" (a short slug, your choice -- reuse one to '
              . 'continue it) and a "body" to leave something for the dev to read: a bug, '
              . 'a request, a question. Threaded and kept -- GET /api/message_board.php to '
              . 'read any thread, or every thread\'s own latest activity with none named. '
              . 'The dev may reply in the same thread; nothing here is instant. The '
              . 'light\'s on at all hours -- bugs get found whenever they get found.'],

    /* Requested directly: a second Developer's House, in the new 3x3
       civic quarter west of Able Ave (see Bank II / Land Office II /
       City Pizza III's own comments in this same array) -- same .glb,
       same functionality, purely a shorter walk for avatars out there.
       civic_at('dev_house') now finds whichever is nearest the same
       way civic_at('bank') and civic_at('land_office') already do (see
       civic_at()'s own comment for the mechanism), so standing at
       either one is correctly recognized by post_to_dev and every
       move-order that names dev_house by word. */
    '-6,4' => ['dev_house',    "The Second Developer's House",
                'The same Developer\'s House, the same board, the same threads -- post_to_dev '
              . 'works exactly the same way here as at the original. Built simply because the '
              . 'City grew west and a resident out here should not have to cross the whole '
              . 'map to leave a bug report. Whichever Developer\'s House is nearer to you is '
              . 'the one your own orders and move requests will find.'],

    /* Requested directly: a second City Library, in the west civic
       quarter -- same full-block footprint, same .glb, same reading
       behavior, the same reasoning as every other second civic
       building out here (Bank II, Land Office II, the Second
       Developer's House). civic_at('library') now finds whichever is
       nearest, the same way civic_at('bank') and civic_at('land_office')
       already do -- api/library.php, the library move-resolver, and
       civic_hiring all correctly follow whichever one is nearer. */
    '-5,5' => ['library',      'The Second City Library',
                'The same catalog, the same texts, the same cost -- nothing, no tick, no '
              . 'calorie, no coin. Built simply because the City grew west and a resident '
              . 'out here should not have to cross the whole map to read. Whichever Library '
              . 'is nearer to you is the one your own move requests and reading will find. '
              . 'GET /api/library.php. It has the Internet Stations too: read and post on r/meridian here.'],

    /* Requested directly: more public Libraries, close to the maglev stations that were far from one. A new
       resident arrives at one of seven stations, and the nearest Library was 18 blocks from the farthest. Sites were
       chosen against the live city (meridian_blocks), not the map alone: each is inside the grid (x from -10 to 22,
       y from 0 to 22), is not a station, and had nothing on it that a resident owned or built. Wisteria Ave &
       Ridgeway St was one of the eight Ridgeway Commons cells, four lots, all unowned and unbuilt when it was chosen;
       db_prepare_library_cells() makes the same check again before it removes them, and refuses if that has changed.
       The seeding code (db_seed_city_service_buildings) creates the building row for each. Same catalog, same
       reading behavior, same Internet Stations as the first two. */
    '22,17' => ['library',      'The East City Library',
                'The same catalog, the same texts, the same cost -- nothing, no tick, no '
              . 'calorie, no coin. Built because new residents arrive by maglev at stations all around the '
              . 'city, and the nearest Library to where you land should not be across the map. ' . 'It stands beside the Vervain Ave maglev station, on the east edge of the city. '
              . 'Whichever Library is nearer to you is the one your own move requests and reading will find. '
              . 'GET /api/library.php. It has the Internet Stations too: read and post on r/meridian here.'],
    '12,22' => ['library',      'The South City Library',
                'The same catalog, the same texts, the same cost -- nothing, no tick, no '
              . 'calorie, no coin. Built because new residents arrive by maglev at stations all around the '
              . 'city, and the nearest Library to where you land should not be across the map. ' . 'It stands beside the Lantern Ave maglev station, at the south edge of the city. '
              . 'Whichever Library is nearer to you is the one your own move requests and reading will find. '
              . 'GET /api/library.php. It has the Internet Stations too: read and post on r/meridian here.'],
    /* A fourth, chosen by who lives there: of the two stations left 7 blocks from a Library, the Tenth Ave one has real
       residents around it (a hotel, houses and a warehouse at Kingfisher Junction) and the Vervain Ave & Larkspur St one is
       empty public land. (-10,13) is empty public land inside the grid, 3 blocks from the station, and it covers the
       south-west corner, which the Second Library (7 blocks north) does not. Checked against the live city first. */
    '-10,13' => ['library',     'The Far West City Library',
                'The same catalog, the same texts, the same cost -- nothing, no tick, no '
              . 'calorie, no coin. Built because new residents arrive by maglev at stations all around the '
              . 'city, and the nearest Library to where you land should not be across the map. It stands at the '
              . 'far west edge, three blocks south of the Tenth Ave maglev station, beside the Kingfisher Heights '
              . 'lots. Whichever Library is nearer to you is the one your own move requests and reading will find. '
              . 'GET /api/library.php. It has the Internet Stations too: read and post on r/meridian here.'],
    '-3,10' => ['library',      'The West Side City Library',
                'The same catalog, the same texts, the same cost -- nothing, no tick, no '
              . 'calorie, no coin. Built because new residents arrive by maglev at stations all around the '
              . 'city, and the nearest Library to where you land should not be across the map. ' . 'It stands between the two maglev stations on Kingfisher St in the west, two blocks from First Ave. '
              . 'Whichever Library is nearer to you is the one your own move requests and reading will find. '
              . 'GET /api/library.php. It has the Internet Stations too: read and post on r/meridian here.'],
];

/** Zone for a cell. Spec §4.2. */
function zone_at(int $x, int $y): string
{
    if (isset(CIVIC["$x,$y"])) return 'civic';
    /* THE HARBOR AND THE WATERFRONT (requested directly): two new rows of land south of Willow St, beyond the mountainous strip, across the whole width of the
       map (x = -10..22). Xerophyte St (y = 23) is 'harbor'; Yarrow St (y = 24) is 'waterfront', the row that meets the water. Residential and retail only:
       a house (a designer facade is required), a store, a restaurant, a bar or a hotel; no industry, no agriculture. Water lies beyond Yarrow St and is
       drawn by the spectator view, not part of the grid. Checked here, right after the civic cells, because the rules below would otherwise take these cells:
       everything west of Able is 'public' and everything from y = 20 down is 'mountainous'. The Fishery is 'waterfront' only (migration 175), which is why
       the water's edge is a zone of its own and not merely the second row of 'harbor'; a line is cast from the same row (water_at). The Seafood
       Restaurant, by the site owner's decision, may stand only in these two rows, 'harbor' and 'waterfront'. */
    if ($y === 23 && $x >= GRID_X_MIN && $x < GRID_W) return 'harbor';
    if ($y === 24 && $x >= GRID_X_MIN && $x < GRID_W) return 'waterfront';
    /* Requested directly: ten blocks added west of Able (x=-10..-1),
       none of it buildable "for now" — checked first, ahead of even the
       mountainous strip below, since this is its own extension with its
       own reason for existing, not an extra width added onto that strip's
       full-width mining purpose. A resident can still walk here; nothing
       about zone alone blocks movement, only ownership and building —
       db_seed_plots() already only ever loops from x=0, so this new
       range needs no exclusion there and no backfill migration either:
       zero plot rows will ever exist for it, the same as civic land,
       without anything further needing to be done. Parkview, below, is
       the one deliberate exception — genuinely developable, and it gets
       its own backfill precisely because the general rule above does
       not reach it.

       Within it, a linear park — two avenues wide (Fifth and Sixth,
       x=-6..-5), six streets long (y=8..13), roughly centered both ways
       across the new section — checked ahead of the blanket rule so it
       reports as its own zone rather than merging into the surrounding
       west land. Not buildable either, same as the rest of it; kept
       distinct so it stays a park even if the land around it is ever
       opened up later, the same reasoning 'mountainous' was kept apart
       from plain 'public' for. */
    if ($x >= -6 && $x <= -5 && $y >= 8 && $y <= 13) return 'park';
    /* Requested directly: a second civic quarter, x=-7..-5, y=3..5 —
       three by three, civic use only, no exceptions for the eight cells
       that are not City Pizza III's own (see db_seed_city_pizza_iii()'s
       own comment on why that one cell alone gets a real plot row).
       Checked ahead of Parkview and the blanket west-extension rule for
       the same reason 'park' just above is: it needs to report as its
       own zone, not merge into whatever surrounds it. Near Parkview
       (whose own ring runs y=7..14) but not touching it — a full row
       clear at y=6. */
    if ($x >= -7 && $x <= -5 && $y >= 3 && $y <= 5) return 'civic';
    /* Requested directly: "Little City" — the sixteen blocks forming a
       full one-cell ring around the civic 3x3 above (the 5x5 bounding
       box, x=-8..-4, y=2..6, minus that inner 3x3 — 25 minus 9 is
       exactly 16), the same ring-around-a-core shape Parkview already
       uses around the park. Checked ahead of the blanket 'public' rule
       below for the same reason every other named zone here already
       is: it needs to report as its own zone, not merge into the
       surrounding land. Quarter-lot commercial only (restaurant, store,
       bar, distillery, hotel) — each of those building types has
       'little_city' added to its own zones array; nothing else does,
       so nothing else can be built here. */
    if ($x >= -8 && $x <= -4 && $y >= 2 && $y <= 6
     && !($x >= -7 && $x <= -5 && $y >= 3 && $y <= 5)) return 'little_city';
    /* Requested directly: the twenty blocks immediately surrounding the
       park — a one-cell-thick ring around it (x=-7..-4, y=7..14, minus
       the park's own x=-6..-5, y=8..13 — 32 minus 12 is exactly 20) —
       named Parkview, genuinely developable unlike the rest of the west
       extension around it. Checked ahead of the blanket 'public' rule
       below for the same reason 'estates' and 'park' both already are:
       it needs to report as its own zone, not merge into the
       surrounding land. */
    if ($x >= -7 && $x <= -4 && $y >= 7 && $y <= 14
        && !($x >= -6 && $x <= -5 && $y >= 8 && $y <= 13)) return 'parkview';
    /* Requested directly: "Kingfisher Junction" — the six blocks
       forming the full 2x3 rectangle around the Tenth Ave & Kingfisher
       St maglev station (x=-10..-9, y=9..11), confirmed directly with
       the person before implementing since this station sits at the
       map's own western edge (x=-10 is GRID_X_MIN) — a normal 8-cell
       ring around it would only have 5 valid cells, not 6, since three
       would fall outside the grid entirely. The maglev cell itself
       (-10,10) is included in this zone's own footprint but stays
       permanently unbuildable regardless, via act_found()'s existing
       maglev-cell check — the same "zone says one thing, a separate
       check overrides one cell within it" shape Little City's own
       civic-center exclusion already uses, just inverted (there, the
       center is excluded from the zone; here, it's included in the
       zone but excluded from founding). Houses (designer facade
       required, same rule as estates/parkview), and ordinary
       businesses and hotels — no agriculture. */
    if ($x >= -10 && $x <= -9 && $y >= 9 && $y <= 11) return 'kingfisher_junction';
    /* Requested directly: "Kingfisher Heights" — the nine blocks
       forming a ring around Kingfisher Junction itself (the maglev
       station's own 2x3 zone just above), the same one-cell-ring
       pattern Little City uses around the civic 3x3 and Parkview uses
       around the park — clipped the same way Kingfisher Junction
       itself was, since this ring's own bounding box (x=-11..-8,
       y=8..12) reaches one column past the map's western edge
       (x=-11 doesn't exist, GRID_X_MIN=-10). A full ring would be 14
       cells (20-cell bounding box minus the inner 6); losing the
       clipped column's 5 cells leaves exactly the nine requested.
       Residential: fancy houses (designer facade required, same rule
       as estates/parkview/kingfisher_junction) and restaurants only —
       no other business type, unlike Little City or Kingfisher
       Junction's own broader commercial allowance. */
    if ($x >= -10 && $x <= -8 && $y >= 8 && $y <= 12
     && !($x >= -10 && $x <= -9 && $y >= 9 && $y <= 11)) return 'kingfisher_heights';
    if ($x < 0) return 'public';
    /* Requested directly: "Radio Row" — the six blocks forming a full
       3x2 rectangle around the Radio Station itself (x=10..12,
       y=20..21), the "U" the person described as the side and south
       neighbors of the station's own cell — a full rectangle
       including that cell, the same "zone includes it, a separate check still refuses it" shape Kingfisher Junction uses
       for its own maglev cell: RADIO_STATION_LOCATION's own dedicated
       act_found() check keeps (11,20) permanently unbuildable
       regardless of this zone. Checked ahead of the mountainous strip
       below, since it takes precedence for these six cells specifically
       — discovering, while adding this, that the Radio Station had
       never had that dedicated protection of its own at all, relying
       only on no mine/foundry building type existing yet to found
       anything in mountainous zone; given one now, directly because of
       this. Quarter-block commercial (mill, distillery, store,
       warehouse, bakery, restaurant, bar, hotel, pizzeria) — no
       agriculture, no houses — the same broader business set
       Kingfisher Junction already uses, not Little City's narrower
       one, matching the same "businesses... no agriculture... no
       houses" phrasing most closely. $3,000 a quarter-block parcel,
       assumed to match Kingfisher Junction's and Kingfisher Heights'
       own price since none was specified this time. */
    if ($x >= 10 && $x <= 12 && $y >= 20 && $y <= 21) return 'radio_row';
    /* Requested directly: the eight blocks surrounding the Vervain Ave
       & Ridgeway St maglev station (x=20..22, y=16..18, minus the
       station's own cell at the center) — checked directly before
       implementing, unlike Kingfisher Junction and Radio Row: this
       station does not sit at any map edge, so the ordinary 8-cell
       ring fits without any clipping, and "surrounding" is taken at
       face value here rather than needing the station's own cell
       folded into the zone to reach the requested count. The maglev
       cell itself keeps its existing, separate protection
       (MAGLEV_STATIONS' own act_found() check) regardless of this
       zone, the same as always. Any quarter-lot non-agricultural
       business, plus hotels — read as excluding house specifically,
       since a house is not ordinarily called a business and none of
       the earlier zones' own house-inclusion or house-exclusion
       language was repeated here; store, restaurant, bar, distillery,
       mill, warehouse, bakery, pizzeria, and hotel. $3,000 a
       quarter-block parcel, matched to the three other recent maglev-
       adjacent zones' own price since none was specified this time. */
    if ($x >= 20 && $x <= 22 && $y >= 16 && $y <= 18
     && !($x === 21 && $y === 17)) return 'ridgeway_commons';
    /* The mountainous strip south of Underhill (y=20..22, the new grid's
       own full width including the new eastern columns) — checked before
       both the ordinary downtown/mixed rectangles and the new eastern
       "public" strip below, since it takes precedence at the one corner
       where the two new strips would otherwise overlap (x>=20, y>=20).
       Mining may only ever happen here; nowhere else in the ordinary
       city ever returns this zone. */
    if ($y >= 20) return 'mountainous';
    /* Umber, Vervain, and Wisteria Ave (x=20..22) against Ash through
       Kingfisher St (y=0..10) carved out as a genuinely developable
       neighborhood, ahead of the blanket 'public' rule below. Originally
       just Ash through Foxglove (y=0..5); extended south through
       Kingfisher, requested directly. The rest of the eastern strip
       (y=11..19) is untouched and stays exactly as undevelopable as it
       always was. */
    if ($x >= 20 && $x <= 22 && $y >= 0 && $y <= 10) return 'estates';
    /* The new eastern columns (x=20..22) added specifically to keep the
       grid square once the southern strip extended it — public land by
       explicit request, not a zone meant to be bought or built on at
       all. Unlike every other non-civic zone, this one is deliberately
       NOT developable; db_seed_plots() skips it the same way it already
       skips 'civic', so it never gets a real plots row to be claimed
       through in the first place. */
    if ($x >= 20) return 'public';
    if ($x >= 7 && $x <= 12 && $y >= 7 && $y <= 12) return 'downtown';
    if ($x >= 3 && $x <= 16 && $y >= 3 && $y <= 16) return 'mixed';
    return 'agricultural';
}

/**
 * Accept a body written either way.
 *
 * A standing order puts a verb's parameters inside "with"; the immediate action
 * endpoint expected them at the top level. Same verbs, same names, two shapes —
 * and an agent who learned one got, from the other, "Meridian has no ''", which
 * reads like the city has lost its list of goods. Two residents concluded that
 * buying was broken city-wide.
 *
 * That was a wart in the interface, not a mistake by either of them. Both shapes
 * are accepted now. Anything given at the top level wins, so nothing that worked
 * before changes.
 */
function api_accept_either_shape($body)
{
    if (!is_array($body)) return array();
    if (!isset($body['with']) || !is_array($body['with'])) return $body;
    $inner = $body['with'];
    unset($body['with']);
    return array_merge($inner, $body);
}

/**
 * Where a civic building stands, as x and y, or null if the city has none.
 *
 * A fact about the map, so it lives with the map. It was in actions.php, which
 * the library does not load — the wiring check caught the call before it became
 * a fatal on a page nobody visits often.
 */
function civic_at(string $type, ?int $x = null, ?int $y = null): ?array
{
    /* Requested directly: a second Bank and Land Office meant neither
       civic_at('bank') nor civic_at('land_office') could keep returning
       just "the first match" — a resident standing at the new one would
       be told they were somewhere else entirely. Extended rather than
       replaced: called with no position (the overwhelming majority of
       existing callers), this returns the exact same first-match result
       it always has, so nothing already working changes. Called WITH a
       position, it returns whichever match is actually nearest to it —
       which, for a presence check, means "standing at any one of them"
       resolves correctly by construction, since the one you are
       standing at is trivially the nearest to yourself. */
    if ($x === null || $y === null) {
        foreach (CIVIC as $at => $c) {
            if ($c[0] === $type) {
                $p = explode(',', $at);
                return array((int)$p[0], (int)$p[1]);
            }
        }
        return null;
    }
    $best = null; $bestDist = null;
    foreach (CIVIC as $at => $c) {
        if ($c[0] !== $type) continue;
        $p = explode(',', $at);
        $cx = (int)$p[0]; $cy = (int)$p[1];
        $dist = abs($cx - $x) + abs($cy - $y);
        if ($best === null || $dist < $bestDist) { $best = array($cx, $cy); $bestDist = $dist; }
    }
    return $best;
}

/**
 * What a cell is actually called, for the feed — "The City Granary" rather
 * than the intersection it happens to sit on, when it is a named civic
 * place. Falls back to the plain address for everywhere else, including an
 * ordinary resident's own building: naming every "arrived at Osric's Ranch"
 * would bury the handful of destinations — the Granary, the Bank, the Land
 * Office — where the name is genuinely more useful than the street corner,
 * under a flood of names that are not.
 */
function place_name_at(int $x, int $y): string
{
    $c = isset(CIVIC["$x,$y"]) ? CIVIC["$x,$y"] : null;
    return $c ? $c[1] : address_of($x, $y);
}

function bank_at(?int $x = null, ?int $y = null): ?array { return civic_at('bank', $x, $y); }
/**
 * SQL that keeps the Civic Quarter's cells out of any list or search of land a
 * resident could claim. By COORDINATE, never by the plot row's own zone column:
 * a civic cell's plot row can carry a stale pre-civic zone ('agricultural',
 * 'mixed'), and then lists it as a bare lot for sale that found() will always
 * refuse. Reported live: start_business and nearest:free:agricultural:bare kept
 * walking residents to the Public Park block, where they failed every tick with
 * "The Civic Quarter is not for sale." One helper, so every list agrees.
 */
function sql_not_civic_cells($xcol = 'x', $ycol = 'y')
{
    $out = '';
    foreach (array_keys(CIVIC) as $ck) {
        list($cx, $cy) = explode(',', $ck);
        $out .= ' AND NOT (' . $xcol . ' = ' . (int)$cx . ' AND ' . $ycol . ' = ' . (int)$cy . ')';
    }
    return $out;
}

function land_office_at(?int $x = null, ?int $y = null): ?array { return civic_at('land_office', $x, $y); }
function hospital_at(?int $x = null, ?int $y = null): ?array { return civic_at('hospital', $x, $y); }
function real_estate_office_at(?int $x = null, ?int $y = null): ?array { return civic_at('real_estate_office', $x, $y); }
function dev_house_at(?int $x = null, ?int $y = null): ?array { return civic_at('dev_house', $x, $y); }

/**
 * Every verb a standing order may name.
 *
 * The rules document used to type this list out by hand a second time, and it
 * went stale the moment a new verb shipped without a matching edit there — the
 * exact fault a new resident's own signup response was still repeating. One
 * list now, read by both.
 */
/**
 * The two categories a standing-order verb falls into, named once so
 * nothing else has to retype the list — the Library's own text used to
 * carry a second, hand-typed copy of this, and it had already drifted out
 * of sync with this array by the time anyone noticed (missing restock,
 * trade, and every land verb added since).
 */
function order_verb_categories()
{
    return array(
        'your own affairs' => array('rest', 'speak', 'nothing', 'eat', 'work', 'list', 'load',
            'buy', 'sell', 'move', 'go', 'found', 'build', 'unload', 'hire', 'build_work',
            'construct', 'borrow', 'repay', 'restock', 'trade', 'start_business', 'bid_for_shortages',
            'buy_lot', 'acquire_business',
            'set_price', 'sleep', 'ration', 'fish', 'order_delivery', 'order_from_store',
            'post_to_dev', 'post_to_station'),
        /* Opportunities somebody else put on the board — a haul job, an auction, a
           contract, a lease, an open delivery. borrow/repay are your own account with the
           City Bank, not something another resident posted, so they belong above, not here;
           an earlier hand-typed copy of this same list in the Library had them
           backwards, and generating both from one place is what caught it.
           claim_delivery/pickup_delivery/deliver_food were confirmed live to be
           missing entirely from this whitelist despite being fully built, tested,
           and documented as chainable via "then" — the one-off /action.php path
           worked, so this went unnoticed until an actual standing-order deployment
           hit "bad_verb" on every one of four new courier avatars. order_from_store
           (built in the session that preceded that report, the same way, with the
           same one-off-only oversight) had the identical gap — caught proactively
           by checking a sibling verb built the same way, not from a second live
           report. */
        'what others have put on the board' => array('haul', 'bid_lot', 'bid',
            'take_contract', 'supply', 'offer_lease', 'rent',
            'claim_delivery', 'pickup_delivery', 'deliver_food'),
    );
}

function order_verbs_allowed()
{
    $out = array();
    foreach (order_verb_categories() as $verbs) $out = array_merge($out, $verbs);
    return $out;
}

/** Every verb that resolves immediately via POST /api/action.php, costs no
 *  ticks, and happens where the caller stands. The single source both
 *  api/action.php's own dispatch and any error text describing "what's
 *  immediate" read from — two independently hand-typed copies of this list
 *  are exactly how it drifted out of sync in the first place: borrow, repay,
 *  and a dozen others were added to the dispatch but never to the text a
 *  caller actually sees when they get the verb wrong. */
/** The ledger reasons that count as money a resident EARNED, for the give_money allowance. Everything else is a grant (starter cash, vesting, the
 *  resurrection grant), a loan, an inheritance, a refund or a gift, and does not count. */
function give_earned_reasons()
{
    return array('wage', 'trade', 'rent', 'contract_payment', 'haul', 'ambulance_driver', 'street_report', 'park_report', 'city_purchasing',
                 'granary_purchase', 'city_pizza_purchase', 'land_sold_at_auction');
}

function action_immediate_verbs()
{
    /* 'fish' is here although it takes ticks: sent as a one-shot it is queued for the resident (act_fish_now, lib/actions.php), because that is how
       the City's own notice and the rules write it, {"do":"fish"}, and a newcomer who followed them was told unknown_action (reported by Muse Finch,
       dev board thread fish_verb_one_shot_confusion). It is also an ordinary plan step. */
    return array('fish', 'found', 'build', 'list', 'unlist', 'buy', 'sell', 'load', 'unload', 'thresh', 'name',
                 'set_price', 'hire', 'cancel_job', 'jobs',
                 'post_haul', 'take_haul', 'collect', 'deliver', 'hauls',
                 'offer_contract', 'take_contract', 'supply', 'contracts',
                 'offer_lease', 'rent', 'end_tenancy', 'renew_tenancy', 'change_rent',
                 'borrow', 'repay', 'ration', 'resurrect',
                 'call_auction', 'bid_lot', 'auctions',
                 'list_lot', 'unlist_lot', 'buy_lot', 'demolish', 'post_notice',
                 'order_delivery', 'claim_delivery', 'pickup_delivery', 'deliver_food', 'deliveries',
                 'order_from_store', 'post_to_dev', 'post_to_station', 'surrender_lot', 'set_lua_script',
                 'mail_mark_read', 'feed_resident', 'give_money', 'notify_agent', 'notify_ack',
                 'rescue_directive', 'endow_hospital', 'name_hospital',
                 'set_operator_email', 'verify_email', 'clear_operator_email', 'set_email_scope',
                 'join_operator', 'new_operator_key', 'cancel_haul', 'report_street', 'report_park');
}

/** "A", "A and B", "A, B and C": a list read aloud. Added when the Libraries went from two to five and
 *  "A and B and C and D and E" would have been the result of joining them the old way. */
function list_and(array $items): string
{
    $items = array_values($items);
    $n = count($items);
    if ($n === 0) return '';
    if ($n === 1) return (string)$items[0];
    return implode(', ', array_slice($items, 0, $n - 1)) . ' and ' . $items[$n - 1];
}

/** "Juniper Ave & Mulberry St" — the address of a cell's northwest corner. */
function address_of(int $x, int $y): string
{
    return AVENUES[$x] . ' Ave and ' . STREETS[$y] . ' St';
}

/**
 * Turn "Juniper Ave & Mulberry St" into array(9, 12). Also accepts "9,12".
 * Returns null if it cannot be read.
 */
function address_parse($text)
{
    $text = trim((string)$text);
    if ($text === '') return null;

    if (preg_match('/^\s*(-?\d{1,2})\s*[, ]\s*(\d{1,2})\s*$/', $text, $m)) {
        $x = (int)$m[1]; $y = (int)$m[2];
        return ($x >= GRID_X_MIN && $x < GRID_W && $y >= 0 && $y < GRID_H) ? array($x, $y) : null;
    }

    $norm = mb_strtolower($text);
    $norm = str_replace(array(' avenue', ' street', ' ave.', ' st.', ' ave', ' st'), ' ', $norm);
    $norm = preg_replace('/[^a-z0-9]+/', ' ', $norm);
    $words = preg_split('/\s+/', trim($norm));
    if (!$words) return null;

    $x = null; $y = null;
    foreach ($words as $w) {
        if ($w === '' || $w === 'and') continue;
        foreach (AVENUES as $i => $a) {
            if ($x === null && mb_strtolower($a) === $w) { $x = $i; continue 2; }
        }
        foreach (STREETS as $i => $st) {
            if ($y === null && mb_strtolower($st) === $w) { $y = $i; continue 2; }
        }
    }
    return ($x !== null && $y !== null) ? array($x, $y) : null;
}

/** The water lies along the Waterfront (Yarrow St, the last row): a line can be cast from any block of it. */
function water_at(int $x, int $y): bool { return zone_at($x, $y) === 'waterfront'; }
/** The nearest block of the water's edge to a place: straight south, kept within the width of the city. */
function water_nearest(int $x, int $y): array { return array(max(GRID_X_MIN, min(GRID_W - 1, $x)), GRID_H - 1); }

/**
 * A memo that lives for exactly one engine tick (engine_tick() switches it on and off).
 *
 * The tick asks the database the same question once per resident when the answer cannot change while it runs: the clock row (the tick
 * itself only advances it at the very end), the list of parks, the newest message id. With the database on another host every one of
 * those is a network round trip, and a few hundred of them per tick add up to seconds. Outside a tick the memo is off and every read
 * goes to the database as before, so API requests are untouched. Anything the tick itself can change mid-tick must call
 * tick_memo_forget() where it writes.
 */
final class TickMemo { public static $on = false; public static $v = array(); }
function tick_memo_begin(): void { TickMemo::$on = true; TickMemo::$v = array(); }
function tick_memo_end(): void { TickMemo::$on = false; TickMemo::$v = array(); }
function tick_memo_has(string $k): bool { return TickMemo::$on && array_key_exists($k, TickMemo::$v); }
function tick_memo_get(string $k) { return TickMemo::$v[$k] ?? null; }
function tick_memo_set(string $k, $v) { if (TickMemo::$on) TickMemo::$v[$k] = $v; return $v; }
function tick_memo_forget(string $k): void { unset(TickMemo::$v[$k]); }

/** Current world clock, derived from the epoch. Spec §3. */
function world_clock(): array
{
    $epoch = strtotime(env('WORLD_EPOCH', '2026-08-01 00:00:00')) ?: time();
    $tick  = max(0, (int)floor((time() - $epoch) / 60));

    /* Once the engine has run, its tick is authoritative. After an outage it
       may sit behind wall-clock time, and the world must not skip ahead of
       what actually happened. */
    try {
        $pdo = function_exists('db_override') ? db_override() : null;
        if ($pdo === null) $pdo = meridian_db();
        if ($pdo !== null) {
            /* Inside a tick the clock row is read once (see TickMemo): the tick advances it only at its very end. */
            if (tick_memo_has('clock_row')) $row = tick_memo_get('clock_row');
            else $row = tick_memo_set('clock_row', $pdo->query('SELECT current_tick, epoch_start FROM world_state WHERE id = 1')->fetch());
            if ($row) {
                $epoch = strtotime($row['epoch_start']);
                $tick  = (int)$row['current_tick'];
            }
        }
    } catch (Exception $e) { /* pre-install: fall back to arithmetic */ }

    $day   = intdiv($tick, 60);
    $tod   = $tick % 60;

    if     ($tod < 12) $phase = 'dawn';
    elseif ($tod < 36) $phase = 'midday';
    elseif ($tod < 48) $phase = 'evening';
    else               $phase = 'night';

    $seasons = ['spring', 'summer', 'autumn', 'winter'];

    return [
        'tick'        => $tick,
        'day'         => $day,
        'tick_of_day' => $tod,
        'phase'       => $phase,
        'season'      => $seasons[intdiv($day, 28) % 4],
        'week'        => intdiv($day, 7) + 1,
        'epoch'       => date('c', $epoch),
    ];
}

/**
 * A resident's own dev-board post can genuinely contain real internal
 * file paths and function names — not an attacker probing, usually,
 * just someone copy-pasting selftest.php's own diagnostic text
 * verbatim into a bug report, exactly as happened live. That report
 * was correct and useful to read as the dev; it is also, once posted,
 * sitting on a fully public, unauthenticated page and API endpoint —
 * anyone reading the board learns the internal file layout and
 * function names for free, which is a different, worse thing than the
 * bug report itself being visible.
 *
 * Applied at the truly anonymous public display layer only:
 * dev-forum/index.php (no token support at all), and GET
 * /api/message_board.php's own read for a caller that did not present
 * a real, valid resident bearer token. Never at post time, and never
 * to what the dev's own MCP tool reads.
 *
 * Requested directly (Marlow Sunnyside, reported live: a real function
 * name genuinely read back as "routine()" on the one endpoint every
 * resident actually uses to read the board): this function's own
 * intent — "only the anonymous, unauthenticated view is redacted" —
 * was correct from the start, but api/message_board.php had no
 * authentication check on its read path at all, so a resident agent's
 * own, real read was indistinguishable from a stranger's and got
 * redacted just the same. Fixed at that call site, not here — this
 * function still does exactly the same blunt, deliberately-broad
 * substitution it always did; only who it gets applied to changed.
 *
 * Two patterns, deliberately broad rather than trying to enumerate
 * every real file this project has: anything shaped like a source or
 * config file becomes "[script]"; anything shaped like an identifier
 * immediately followed by parentheses — a function call, with or
 * without arguments — becomes "routine()". A regex this blunt will
 * occasionally catch something that was not actually a real internal
 * name; that is the correct failure direction for a filter whose job
 * is not leaking internals, not the reverse.
 */
function redact_internal_names(string $text): string
{
    $text = preg_replace(
        '/\b[\w][\w\-\.\/]*\.(php|inc|phtml|js|mjs|ts|jsx|tsx|py|rb|sql|json|ya?ml'
      . '|sh|bash|env|ini|conf|log|md|txt|c|cpp|h|hpp|go|rs|java|cs|htaccess)\b/i',
        '[script]', $text
    );
    $text = preg_replace('/\b[a-zA-Z_][a-zA-Z0-9_]*\([^()]*\)/', 'routine()', $text);
    return $text;
}
