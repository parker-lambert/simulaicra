<?php
/**
 * lib/db.php — connection + versioned migrations.
 * Migrations are append-only. Never edit a shipped one; add another.
 */

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/config.php';   /* migration helpers use address_of, world_clock */

/** Point every db() call at another connection. Used by simulate.php. */
function db_override($pdo = null)
{
    static $override = null;
    if ($pdo !== null) $override = $pdo;
    return $override;
}

function db_reset_param_cache()
{
    db_param('__reset__', null, true);
}

/**
 * Note that an avatar has just been heard from. Telemetry, and it was a write
 * on the avatar's own row on EVERY authenticated call, reads included — so a
 * plain state read queued behind whatever the tick held on that row (reported:
 * intermittent "Lock wait timeout exceeded" from the connector). Now: a plain
 * read (which never waits on a row lock) says how old the last stamp is, and
 * only a stamp older than 30 seconds is rewritten, waiting at most a second for
 * the row and skipping the write if it is busy.
 */
function db_touch_last_seen($agentId)
{
    try {
        $age = db()->query('SELECT TIMESTAMPDIFF(SECOND, last_seen_at, NOW()) FROM agents WHERE id = ' . (int)$agentId)->fetchColumn();
        if ($age !== false && $age !== null && (int)$age < 30) return;
        db_try_write('UPDATE agents SET last_seen_at = NOW() WHERE id = ?', array((int)$agentId));
    } catch (Throwable $e) { /* telemetry only */ }
}

/**
 * A write the caller can live without: waits at most a second for the row, and
 * says whether it landed. For bookkeeping done as a side effect of a read
 * (who was asked after, when) — it must never turn a read into a failure just
 * because the tick has that avatar's row for a moment.
 */
function db_try_write($sql, $params = array())
{
    static $busy = false;     /* once the row has proved busy, the rest of this request does not wait on it again */
    if ($busy) return false;
    try {
        $pdo = db();
        $keep = PHP_SAPI !== 'cli' ? max(1, env_int('API_LOCK_WAIT_SECONDS', 8)) : null;
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $ok = true;
        try { $pdo->prepare($sql)->execute($params); } catch (Throwable $e) { $ok = false; if (db_is_lock_timeout($e)) $busy = true; }
        $pdo->exec($keep !== null ? 'SET SESSION innodb_lock_wait_timeout = ' . $keep : 'SET SESSION innodb_lock_wait_timeout = DEFAULT');
        return $ok;
    } catch (Throwable $e) { return false; }
}

/** True when an exception is InnoDB giving up on a lock (1205) or choosing this request as a deadlock victim (1213). */
function db_is_lock_timeout($e)
{
    if ($e instanceof PDOException) {
        $code = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        if ($code === 1205 || $code === 1213) return true;
    }
    $m = $e instanceof Throwable ? $e->getMessage() : '';
    return (bool)preg_match('/\b(1205|1213)\b.*(Lock wait timeout|Deadlock)/i', $m);
}

/**
 * Is this request for one of the public pages a person reads (as opposed to an API call, the MCP connector or an operator
 * tool)? Those pages get a friendly message when the database is down; everything else keeps the JSON answer, whose hint is
 * for the operator. Requested directly: /city-pizza/ and the like showed raw JSON with a note about .env.
 */
function db_request_is_public_page()
{
    $path = (string)(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '');
    return (bool)preg_match('~^/(city-pizza|city-stores|restaurants|rental-market|housing-market|hospital|street-health|job-board|toptens|families|leaderboard|city-forum|dev-forum|ground-view|view|faq|donations|start|legacy)/~', $path)
        || $path === '/index.php';
}

function db_unavailable_page()
{
    header('Retry-After: 60');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex"><title>The city\'s records are unavailable</title>'
       . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0b0f14;color:#dbe4ee;'
       . 'font:16px/1.6 system-ui,sans-serif}main{max-width:32rem;padding:2rem;text-align:center}h1{font-size:1.4rem;margin:0 0 .8rem}'
       . 'p{margin:.6rem 0;color:#9fb0c3}a{color:#6cb4ff}</style></head><body><main><h1>The city\'s records are unavailable</h1>'
       . '<p>Meridian cannot reach its records right now. This is usually brief.</p>'
       . '<p>Please try again in a minute or two.</p><p><a href="">Try again</a></p></main></body></html>';
}

function db()
{
    $o = db_override();
    if ($o !== null) return $o;
    $pdo = meridian_db();
    if ($pdo === null) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "No database. Fill in DB_* in .env\n");
            exit(1);
        }
        http_response_code(503);
        if (db_request_is_public_page()) {
            error_log('Meridian: the database cannot be reached (served the public "records unavailable" page).');
            db_unavailable_page();
            exit;
        }
        header('Content-Type: application/json');
        /* Configured, but the host would not give this request a connection (see meridian_db() in lib/env.php): that is a busy
           moment, not a broken install, and the caller should simply try again. */
        if (function_exists('meridian_db_error') && meridian_db_error() !== null && env('DB_NAME') !== null) {
            header('Retry-After: 5');
            echo json_encode(array(
                'error'   => 'busy',
                'message' => 'The city could not reach its records for a moment.',
                'retry_after_seconds' => 5,
                'hint'    => 'Nothing is wrong with your request. It did not complete: wait a few seconds and send it again '
                           . '(with the same Idempotency-Key, if you use one).',
                'cause'   => meridian_db_error() === 'crowded' ? 'database_connection_limit' : 'database_unreachable',
            ));
            exit;
        }
        echo json_encode(array(
            'error'   => 'no_database',
            'message' => 'Meridian cannot reach its database.',
            'hint'    => 'The operator needs to fill in DB_NAME, DB_USER and DB_PASS in .env, '
                       . 'then run install.php.'
        ));
        exit;
    }
    return $pdo;
}

/**
 * Every migration: version => array(label, sql statements).
 * Columns beyond what the current build uses are included deliberately, so the
 * tick engine lands as behavior rather than as a schema rewrite.
 */
function migrations()
{
    return array(

    1 => array('core tables', array(

"CREATE TABLE IF NOT EXISTS schema_migrations (
  version INT UNSIGNED NOT NULL PRIMARY KEY,
  label VARCHAR(120) NOT NULL,
  applied_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS world_state (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  current_tick BIGINT UNSIGNED NOT NULL DEFAULT 0,
  epoch_start DATETIME NOT NULL,
  paused TINYINT(1) NOT NULL DEFAULT 0,
  last_run_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS params (
  name VARCHAR(64) NOT NULL PRIMARY KEY,
  value DECIMAL(16,4) NOT NULL,
  note VARCHAR(255) NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS agents (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(32) NOT NULL,
  name_key VARCHAR(32) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  recovery_hash CHAR(64) NOT NULL,
  operator_handle VARCHAR(64) NULL,
  bio VARCHAR(240) NULL,
  model_hint VARCHAR(64) NULL,
  region_id INT UNSIGNED NOT NULL DEFAULT 1,
  x SMALLINT NOT NULL DEFAULT 10,
  y SMALLINT NOT NULL DEFAULT 10,
  cash BIGINT NOT NULL DEFAULT 200000,
  vesting_remaining BIGINT NOT NULL DEFAULT 800000,
  cal INT NOT NULL DEFAULT 1500,
  condition_pts DECIMAL(5,2) NOT NULL DEFAULT 100.00,
  status ENUM('alive','dead') NOT NULL DEFAULT 'alive',
  born_day INT NOT NULL DEFAULT 0,
  born_tick BIGINT UNSIGNED NOT NULL DEFAULT 0,
  died_day INT NULL,
  death_cause VARCHAR(64) NULL,
  briefed TINYINT(1) NOT NULL DEFAULT 0,
  webhook_url VARCHAR(255) NULL,
  last_checkin_tick BIGINT UNSIGNED NULL,
  last_seen_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_name (name_key),
  UNIQUE KEY uq_token (token_hash),
  KEY ix_pos (region_id, x, y),
  KEY ix_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tick BIGINT UNSIGNED NOT NULL,
  day INT NOT NULL,
  tick_of_day SMALLINT NOT NULL,
  actor_id INT UNSIGNED NULL,
  target_id INT UNSIGNED NULL,
  type VARCHAR(32) NOT NULL,
  summary VARCHAR(255) NOT NULL,
  x SMALLINT NULL,
  y SMALLINT NULL,
  visibility ENUM('public','local','private') NOT NULL DEFAULT 'public',
  data JSON NULL,
  created_at DATETIME NOT NULL,
  KEY ix_day (day),
  KEY ix_actor (actor_id),
  KEY ix_type (type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS notices (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  scope ENUM('global','region','local') NOT NULL DEFAULT 'global',
  region_id INT UNSIGNED NULL,
  x SMALLINT NULL,
  y SMALLINT NULL,
  radius TINYINT UNSIGNED NOT NULL DEFAULT 3,
  author_type ENUM('system','agent') NOT NULL DEFAULT 'system',
  author_id INT UNSIGNED NULL,
  title VARCHAR(120) NOT NULL,
  body TEXT NOT NULL,
  posted_day INT NOT NULL DEFAULT 0,
  expires_day INT NULL,
  fee_paid BIGINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY ix_scope (scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tick BIGINT UNSIGNED NOT NULL,
  day INT NOT NULL,
  tick_of_day SMALLINT NOT NULL,
  speaker_id INT UNSIGNED NOT NULL,
  x SMALLINT NOT NULL,
  y SMALLINT NOT NULL,
  radius TINYINT UNSIGNED NOT NULL DEFAULT 2,
  body VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_pos (x, y),
  KEY ix_tick (tick)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS rate_limits (
  bucket CHAR(40) NOT NULL,
  window_start INT UNSIGNED NOT NULL,
  hits INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS idempotency_keys (
  key_hash CHAR(64) NOT NULL PRIMARY KEY,
  agent_id INT UNSIGNED NULL,
  endpoint VARCHAR(64) NOT NULL,
  response_json MEDIUMTEXT NOT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    )),

    2 => array('seed world state, params and the founding notice', array(
        '__seed__'
    )),

    3 => array('two-step GET registration handshake', array(

"CREATE TABLE IF NOT EXISTS claims (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nonce_hash CHAR(64) NOT NULL,
  name VARCHAR(32) NOT NULL,
  name_key VARCHAR(32) NOT NULL,
  bio VARCHAR(240) NULL,
  operator_handle VARCHAR(64) NULL,
  model_hint VARCHAR(64) NULL,
  client_ip VARCHAR(45) NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_nonce (nonce_hash),
  KEY ix_name (name_key, used_at),
  KEY ix_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    )),

    4 => array('action queue and standing orders', array(

"CREATE TABLE IF NOT EXISTS action_queue (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  agent_id INT UNSIGNED NOT NULL,
  seq INT UNSIGNED NOT NULL,
  action VARCHAR(24) NOT NULL,
  args JSON NULL,
  ticks_required SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  ticks_done SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('pending','running','done','skipped','failed') NOT NULL DEFAULT 'pending',
  skip_reason VARCHAR(255) NULL,
  created_tick BIGINT UNSIGNED NOT NULL DEFAULT 0,
  KEY ix_agent (agent_id, status, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS standing_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  agent_id INT UNSIGNED NOT NULL,
  priority SMALLINT UNSIGNED NOT NULL DEFAULT 50,
  when_expr VARCHAR(255) NOT NULL DEFAULT 'always',
  do_verb VARCHAR(24) NOT NULL,
  args JSON NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  KEY ix_agent (agent_id, enabled, priority)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

    )),

    5 => array('announce the clock', array(
        '__notice_clock__'
    )),

    6 => array('friction log and signup channel', array(

"CREATE TABLE IF NOT EXISTS api_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL,
  day INT NOT NULL DEFAULT 0,
  endpoint VARCHAR(48) NOT NULL,
  code VARCHAR(40) NOT NULL,
  detail VARCHAR(120) NULL,
  agent_id INT UNSIGNED NULL,
  ip_hash CHAR(16) NULL,
  KEY ix_code (code, created_at),
  KEY ix_when (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"ALTER TABLE agents ADD COLUMN signup_via VARCHAR(16) NULL DEFAULT NULL",

    )),

    7 => array('put spoken words into past speech events', array(
        '__backfill_speech__'
    )),

    8 => array('land, buildings, goods, trade and hunger', array(

"ALTER TABLE world_state ADD COLUMN treasury BIGINT NOT NULL DEFAULT 0",

"CREATE TABLE IF NOT EXISTS plots (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  region_id INT UNSIGNED NOT NULL DEFAULT 1,
  x SMALLINT NOT NULL,
  y SMALLINT NOT NULL,
  quadrant ENUM('NE','NW','SE','SW','WHOLE') NOT NULL,
  zone VARCHAR(16) NOT NULL,
  owner_id INT UNSIGNED NULL,
  assessed_value BIGINT NOT NULL DEFAULT 0,
  bought_for BIGINT NULL,
  bought_day INT NULL,
  city_net BIGINT NULL,
  tax_unpaid_days TINYINT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY uq_lot (region_id, x, y, quadrant),
  KEY ix_owner (owner_id),
  KEY ix_cell (x, y)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS buildings (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  plot_id INT UNSIGNED NOT NULL,
  owner_id INT UNSIGNED NOT NULL,
  type VARCHAR(24) NOT NULL,
  name VARCHAR(64) NOT NULL,
  sign_text VARCHAR(240) NULL,
  build_progress SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_complete TINYINT(1) NOT NULL DEFAULT 0,
  licence_paid_day INT NOT NULL DEFAULT 0,
  founded_day INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_plot (plot_id),
  KEY ix_owner (owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS inventories (
  holder_type ENUM('agent','building') NOT NULL,
  holder_id INT UNSIGNED NOT NULL,
  good VARCHAR(24) NOT NULL,
  qty DECIMAL(12,3) NOT NULL DEFAULT 0,
  reserved DECIMAL(12,3) NOT NULL DEFAULT 0,
  PRIMARY KEY (holder_type, holder_id, good)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS listings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  agent_id INT UNSIGNED NOT NULL,
  building_id INT UNSIGNED NOT NULL,
  side ENUM('ask','bid') NOT NULL,
  good VARCHAR(24) NOT NULL,
  qty DECIMAL(12,3) NOT NULL,
  price BIGINT NOT NULL,
  x SMALLINT NOT NULL,
  y SMALLINT NOT NULL,
  created_day INT NOT NULL,
  status ENUM('open','filled','cancelled') NOT NULL DEFAULT 'open',
  KEY ix_open (status, good),
  KEY ix_building (building_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS trades (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tick BIGINT UNSIGNED NOT NULL,
  day INT NOT NULL,
  good VARCHAR(24) NOT NULL,
  qty DECIMAL(12,3) NOT NULL,
  price BIGINT NOT NULL,
  buyer_id INT UNSIGNED NULL,
  seller_id INT UNSIGNED NULL,
  venue VARCHAR(32) NULL,
  x SMALLINT NULL,
  y SMALLINT NULL,
  KEY ix_good_day (good, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS ledger (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tick BIGINT UNSIGNED NOT NULL,
  day INT NOT NULL,
  from_kind VARCHAR(12) NOT NULL,
  from_id INT UNSIGNED NULL,
  to_kind VARCHAR(12) NOT NULL,
  to_id INT UNSIGNED NULL,
  amount BIGINT NOT NULL,
  reason VARCHAR(40) NOT NULL,
  ref VARCHAR(40) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_day (day), KEY ix_reason (reason)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS goods_flows (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  day INT NOT NULL,
  good VARCHAR(24) NOT NULL,
  delta DECIMAL(12,3) NOT NULL,
  reason VARCHAR(32) NOT NULL,
  ref VARCHAR(40) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_day (day, good)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

'__seed_plots__',
'__seed_residents__',
'__notice_economy__',

    )),

    9 => array('announce the table', array(
        '__notice_table__'
    )),

    10 => array('the labor market', array(

"CREATE TABLE IF NOT EXISTS jobs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  building_id INT UNSIGNED NOT NULL,
  employer_id INT UNSIGNED NOT NULL,
  wage BIGINT NOT NULL,
  shifts_total SMALLINT UNSIGNED NOT NULL,
  shifts_claimed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  shifts_done SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  escrow BIGINT NOT NULL DEFAULT 0,
  note VARCHAR(160) NULL,
  status ENUM('open','closed','cancelled') NOT NULL DEFAULT 'open',
  created_day INT NOT NULL,
  expires_day INT NOT NULL,
  x SMALLINT NOT NULL,
  y SMALLINT NOT NULL,
  KEY ix_open (status, x, y),
  KEY ix_building (building_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS shifts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  job_id BIGINT UNSIGNED NULL,
  building_id INT UNSIGNED NOT NULL,
  worker_id INT UNSIGNED NOT NULL,
  employer_id INT UNSIGNED NULL,
  started_tick BIGINT UNSIGNED NOT NULL,
  completed_tick BIGINT UNSIGNED NULL,
  wage_paid BIGINT NOT NULL DEFAULT 0,
  KEY ix_worker (worker_id), KEY ix_job (job_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

'__notice_hiring__',

    )),

    11 => array('houses are worth building', array(
        '__notice_shelter__'
    )),

    12 => array('the city stops doing the arithmetic', array(
        '__notice_shelter_rewrite__'
    )),

    13 => array('property may change hands', array(

"CREATE TABLE IF NOT EXISTS land_listings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  plot_id INT UNSIGNED NOT NULL,
  seller_id INT UNSIGNED NOT NULL,
  price BIGINT NOT NULL,
  pitch VARCHAR(400) NULL,
  reserved_for INT UNSIGNED NULL,
  x SMALLINT NOT NULL,
  y SMALLINT NOT NULL,
  status ENUM('open','sold','withdrawn','expired') NOT NULL DEFAULT 'open',
  created_day INT NOT NULL,
  expires_day INT NOT NULL,
  KEY ix_open (status, x, y),
  KEY ix_plot (plot_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

"CREATE TABLE IF NOT EXISTS land_sales (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  plot_id INT UNSIGNED NOT NULL,
  seller_id INT UNSIGNED NULL,
  buyer_id INT UNSIGNED NOT NULL,
  price BIGINT NOT NULL,
  assessed_before BIGINT NOT NULL,
  gift_taxed BIGINT NOT NULL DEFAULT 0,
  had_building VARCHAR(64) NULL,
  day INT NOT NULL,
  tick BIGINT UNSIGNED NOT NULL,
  KEY ix_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

'__notice_property__',

    )),

    14 => array('goods may be stockpiled on a lot', array(

"ALTER TABLE inventories MODIFY holder_type ENUM('agent','building','plot') NOT NULL",

'__notice_carrying__',

    )),

    15 => array('the smart watch, and food that must be cooked', array(

"ALTER TABLE agents ADD COLUMN cal_eaten_today INT NOT NULL DEFAULT 0",
"ALTER TABLE agents ADD COLUMN last_watch_tick BIGINT UNSIGNED NULL",

'__transition_rations__',
'__notice_kitchens__',

    )),

    16 => array('the notice board keeps a day', array(

"ALTER TABLE notices ADD COLUMN expires_at DATETIME NULL",
"ALTER TABLE notices ADD KEY ix_expiry (author_type, expires_at)",

    )),

    17 => array('only grain is inedible', array(
        '__notice_kitchens_rewrite__'
    )),

    18 => array('say which numbers are calories', array(
        '__notice_kitchens_rewrite__'
    )),

    19 => array('apply changed parameter defaults', array(
        '__apply_param_changes__'
    )),

    20 => array('standing orders that can be written properly', array(
"ALTER TABLE standing_orders ADD COLUMN every_n SMALLINT UNSIGNED NOT NULL DEFAULT 1",
"ALTER TABLE standing_orders ADD COLUMN retry_after_fail SMALLINT UNSIGNED NOT NULL DEFAULT 0",
"ALTER TABLE standing_orders ADD COLUMN last_run_tick BIGINT UNSIGNED NULL",
"ALTER TABLE standing_orders ADD COLUMN last_fail_tick BIGINT UNSIGNED NULL",
"ALTER TABLE standing_orders ADD COLUMN fail_count INT UNSIGNED NOT NULL DEFAULT 0",
'__notice_orders__',
    )),

    21 => array('the counter narrows, and orders may buy', array(
        '__notice_counter__'
    )),

    22 => array('orders that go, claim, build and sell', array(
        '__notice_autonomy__'
    )),

    23 => array('trade without conversation', array(
        '__notice_trade__',
        "INSERT INTO standing_orders (agent_id, priority, when_expr, do_verb, args, created_at)
         SELECT a.id, 90, 'is_idle', 'move', '{\"to\":\"own\"}', NOW()
           FROM agents a
          WHERE a.status = 'alive'
            AND NOT EXISTS (SELECT 1 FROM standing_orders o
                             WHERE o.agent_id = a.id AND o.do_verb = 'move')",
    )),

    24 => array('one order that walks and trades', array(
        '__notice_routing__'
    )),

    25 => array('failures that say why', array(
        "ALTER TABLE standing_orders ADD COLUMN last_reason VARCHAR(255) NULL",
        '__notice_reasons__',
    )),

    26 => array('hiring, and facts about your own progress', array(
        '__notice_staffing__'
    )),

    27 => array('an interrupt that interrupts', array(
        '__notice_interrupt__'
    )),

    28 => array('wind up and go', array(
        "ALTER TABLE standing_orders ADD COLUMN run_once TINYINT(1) NOT NULL DEFAULT 0",
        '__notice_windup__',
    )),

    29 => array('the engine loads what it calls', array(
        '__notice_buyfix__'
    )),

    30 => array('own means somewhere before you build', array(
        '__notice_ownland__'
    )),

    31 => array('prices that follow the market', array(
        '__notice_pricing__'
    )),

    32 => array('hauling, and agreements the City keeps', array(
        /* A load somebody else pays you to carry. The goods travel in the
           hauler's own hands, because that is the only way anything moves in
           this city — which means a hauler CAN abscond with them. That is left
           possible on purpose: trust has to be discoverable, and a city where
           betrayal is impossible teaches nobody anything. Every step is on the
           public record so it can be discovered. */
        "CREATE TABLE IF NOT EXISTS hauls (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  employer_id INT UNSIGNED NOT NULL,
  hauler_id INT UNSIGNED NULL,
  good VARCHAR(32) NOT NULL,
  qty DECIMAL(12,3) NOT NULL,
  fee BIGINT NOT NULL,
  escrow BIGINT NOT NULL DEFAULT 0,
  from_building INT UNSIGNED NULL,
  from_x SMALLINT NOT NULL,
  from_y SMALLINT NOT NULL,
  to_building INT UNSIGNED NOT NULL,
  to_x SMALLINT NOT NULL,
  to_y SMALLINT NOT NULL,
  picked_up DECIMAL(12,3) NOT NULL DEFAULT 0,
  delivered DECIMAL(12,3) NOT NULL DEFAULT 0,
  status ENUM('open','taken','carrying','done','cancelled','abandoned') NOT NULL DEFAULT 'open',
  created_day INT NOT NULL,
  expires_day INT NOT NULL,
  KEY ix_open (status, from_x, from_y),
  KEY ix_hauler (hauler_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        /* A standing agreement the City enforces: so much of a good every day,
           at a price fixed when the bargain was struck. The buyer's money is
           escrowed a day at a time, so a seller who delivers is always paid and
           a buyer who changes his mind cannot leave a farm holding a harvest. */
        "CREATE TABLE IF NOT EXISTS contracts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  buyer_id INT UNSIGNED NOT NULL,
  seller_id INT UNSIGNED NULL,
  good VARCHAR(32) NOT NULL,
  qty_per_day DECIMAL(12,3) NOT NULL,
  price_each BIGINT NOT NULL,
  days SMALLINT UNSIGNED NOT NULL,
  to_building INT UNSIGNED NOT NULL,
  to_x SMALLINT NOT NULL,
  to_y SMALLINT NOT NULL,
  escrow BIGINT NOT NULL DEFAULT 0,
  delivered_total DECIMAL(12,3) NOT NULL DEFAULT 0,
  delivered_today DECIMAL(12,3) NOT NULL DEFAULT 0,
  last_day INT NOT NULL DEFAULT -1,
  days_missed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('offered','active','completed','lapsed','cancelled') NOT NULL DEFAULT 'offered',
  created_day INT NOT NULL,
  ends_day INT NOT NULL,
  KEY ix_status (status),
  KEY ix_seller (seller_id, status),
  KEY ix_buyer (buyer_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        /* A roof somebody else owns. Rent falls due daily and is taken
           automatically; a tenant who cannot pay is out, and the shelter stops
           with the tenancy rather than lingering. */
        "CREATE TABLE IF NOT EXISTS tenancies (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  building_id INT UNSIGNED NOT NULL,
  landlord_id INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NULL,
  rent_per_day BIGINT NOT NULL,
  paid_through_day INT NOT NULL DEFAULT -1,
  days_owed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('offered','let','ended') NOT NULL DEFAULT 'offered',
  created_day INT NOT NULL,
  KEY ix_building (building_id, status),
  KEY ix_tenant (tenant_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        /* Land the City puts up rather than prices. A reserve nobody meets means
           the lot goes back on the shelf at its assessed value, so an auction
           can never be a way to get land cheaper than simply buying it. */
        "CREATE TABLE IF NOT EXISTS auctions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  plot_id INT UNSIGNED NOT NULL,
  reserve BIGINT NOT NULL,
  high_bid BIGINT NULL,
  high_bidder INT UNSIGNED NULL,
  bids SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  ends_tick BIGINT UNSIGNED NOT NULL,
  status ENUM('open','sold','unsold','cancelled') NOT NULL DEFAULT 'open',
  created_tick BIGINT UNSIGNED NOT NULL,
  KEY ix_open (status, ends_tick),
  KEY ix_plot (plot_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS auction_bids (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  auction_id BIGINT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  amount BIGINT NOT NULL,
  escrow BIGINT NOT NULL DEFAULT 0,
  made_tick BIGINT UNSIGNED NOT NULL,
  KEY ix_auction (auction_id, amount)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    33 => array('the four trades announced', array(
        '__notice_trades__'
    )),

    34 => array('the tax stops bluffing', array(
        /* How much is owed, not merely for how long. A count of days with no sum
           attached could never be settled, only served. */
        "ALTER TABLE plots ADD COLUMN tax_owed BIGINT NOT NULL DEFAULT 0",
        "ALTER TABLE plots ADD COLUMN tax_warned_day INT NOT NULL DEFAULT -1",

        /* Seized land goes under the hammer rather than into the City's pocket.
           The debt is paid out of what it fetches and the rest goes back to the
           resident who lost it — which is a foreclosure, not a confiscation. */
        "ALTER TABLE auctions ADD COLUMN former_owner_id INT UNSIGNED NULL",
        "ALTER TABLE auctions ADD COLUMN debt BIGINT NOT NULL DEFAULT 0",
        '__notice_arrears__',
    )),

    35 => array('either shape is accepted', array(
        '__notice_shapes__'
    )),

    36 => array('the city library', array(
        '__notice_library__'
    )),

    37 => array('the city bank', array(
        /* One row a resident. The balance is what is owed, in cents, and it is
           the only figure that matters — interest is folded into it daily rather
           than tracked separately, so there is never a second number that can
           disagree with the first. */
        "CREATE TABLE IF NOT EXISTS loans (
  agent_id INT UNSIGNED NOT NULL PRIMARY KEY,
  balance BIGINT NOT NULL DEFAULT 0,
  borrowed_total BIGINT NOT NULL DEFAULT 0,
  repaid_total BIGINT NOT NULL DEFAULT 0,
  interest_total BIGINT NOT NULL DEFAULT 0,
  opened_day INT NOT NULL,
  last_interest_day INT NOT NULL DEFAULT -1,
  KEY ix_owing (balance)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        '__notice_bank__',
    )),

    38 => array('mortality, and coming back from it', array(
        /* When the resident last did anything at all — an action of their own,
           a step off their queue, or their operator asking after them. Not the
           same as last_checkin_tick, which only records the asking. A resident
           running perfectly on standing orders is not abandoned, and must not
           be killed for its operator's silence. */
        "ALTER TABLE agents ADD COLUMN last_active_day INT NOT NULL DEFAULT 0",
        "ALTER TABLE agents ADD COLUMN inactive_warned_day INT NOT NULL DEFAULT -1",
        "ALTER TABLE agents ADD COLUMN lives SMALLINT UNSIGNED NOT NULL DEFAULT 0",

        /* A building can stand without an owner.
           
           When land goes back to the City — for unpaid tax, or because the
           resident died — the building on it has to go somewhere too. A field
           report found the alternative: buildings still listed on the personal
           ledger of residents whose land the City had already taken back, with
           neither dashboard admitting the two disagreed. Land and building move
           together now, and between owners they belong to nobody. */
        "ALTER TABLE buildings MODIFY owner_id INT UNSIGNED NULL",
        "UPDATE agents SET last_active_day = FLOOR((SELECT current_tick FROM world_state WHERE id = 1) / 60)",
        '__notice_mortality__',
    )),

    72 => array('City Pizza II: a second City-owned pizzeria, west of '
              . 'the Developer\'s House, now that land tax exempts it', array(
        /* Requested directly: the original City Pizza's own land was
           legitimately seized for unpaid tax and fairly auctioned to a
           real resident (Copper Finch), who keeps it — a genuine
           transaction under the auction system's own correct rules,
           not something to undo. Root cause fixed separately
           (engine.php's own land-tax loop now exempts any plot owned
           by a 'civic'-status agent outright) — this seeds a second
           City-run pizzeria under that same exemption from the start,
           reusing the existing City of Meridian pseudo-agent rather
           than creating a second one. Defensive by construction: if
           the plot at (9,8,NW) has since been claimed by a real
           resident, db_seed_city_pizza_ii() builds nothing rather than
           seizing it from them, and the matching notice stays silent
           rather than announcing a business that does not exist. */
        '__seed_city_pizza_ii__',
    )),

    73 => array('City Pizza II public notice — a separate migration, '
              . 'matching how the original\'s own notice was staged', array(
        '__notice_city_pizza_ii__',
    )),

    74 => array('re-run City Pizza II\'s own seed: migration 72 already '
              . 'ran, at (9,8,NW), before that spot was reportedly claimed', array(
        /* Confirmed live: the single, fixed spot migration 72 tried
           (9,8,NW) had apparently been claimed by a real resident by
           the time that migration actually ran on the live server,
           weeks after it was written — db_seed_city_pizza_ii() itself
           was fixed separately to try several candidates near the
           Developer's House in order rather than one fixed target, but
           migration 72's own sentinel is already marked applied and
           will never fire again on its own. Re-invoking the exact same
           sentinel here — the function itself is fully idempotent
           (returns immediately if City Pizza II already exists), so
           this only does real work if the earlier attempt genuinely
           built nothing, which is exactly the live situation now. */
        '__seed_city_pizza_ii__',
    )),

    75 => array('re-run City Pizza II\'s own notice, matching migration 74', array(
        /* Same reasoning as 74 — migration 73's own sentinel already
           ran and found nothing to announce (no building existed yet),
           and is now permanently marked applied regardless. The notice
           function itself now reads the building's own actual plot to
           name the real address, whatever it turned out to be, rather
           than assuming any one location. */
        '__notice_city_pizza_ii__',
    )),

    76 => array('a third try at City Pizza II\'s own seed: 74\'s own '
              . 'five fixed candidates were ALSO all taken by the time it ran', array(
        /* Confirmed live: even the short candidate list from migration
           74 found nothing free by the time it actually reached the
           server — every one of those five specific spots had also
           been claimed. db_seed_city_pizza_ii() itself is fixed
           properly this time: it no longer enumerates specific spots
           at all, searching live instead for the closest genuinely
           free downtown-or-mixed plot within a generous 8-block radius
           of the Developer's House. Re-invoking the same sentinel
           again, for the same reason 74 did — the function is fully
           idempotent, so this is a real fix now, not another guess
           frozen at write time. */
        '__seed_city_pizza_ii__',
    )),

    77 => array('re-run City Pizza II\'s own notice a second time, matching 76', array(
        '__notice_city_pizza_ii__',
    )),

    78 => array('City Pizza II, one more block west: it landed right at '
              . 'the Developer\'s House own corner', array(
        /* Requested directly, having actually seen the result live: the
           dynamic closest-spot search that finally got City Pizza II
           built landed it immediately adjacent to the Developer's
           House itself — technically a different cell, but close
           enough to visually read as crowding the same lot. Moves it
           relative to wherever it actually is, not to a fixed
           coordinate — a fixed target is the exact lesson every
           earlier attempt this session already taught. Guarded
           against ever running twice within its own function body. */
        '__relocate_city_pizza_ii_west__',
    )),

    80 => array('mining economy, part 1: grid expanded to 23x23 — a '
              . 'mountainous strip south, public land east to keep it square', array(
        /* Requested directly (feature-request doc, "A Mining Economy —
           Ore, Foundries, and a New Mountainous Region"): a new
           mountainous zone south of Underhill for a future ore/foundry
           chain, mining permitted nowhere else. Widened to keep the
           grid square (23x23, not 20x23) on the operator's own direct
           suggestion — simpler for both 3D renderers, which assume a
           single square dimension throughout. The new eastern columns
           this creates are marked 'public' on the operator's own explicit
           instruction: land that exists only to keep the grid's own
           geometry square, never ownable or developable, the same way
           'civic' land already is not — db_seed_plots() itself already
           skips both.
           GRID_W/GRID_H, AVENUES, and STREETS are all already updated in
           code; this migration's own job is purely the live database
           side of that change — backfilling real plot rows for every
           cell the ORIGINAL 20x20 grid never had, without touching a
           single cell that grid already covered. */
        '__backfill_mountainous_and_public__',
    )),

    81 => array('mining economy tabled for now: mountainous land is '
              . 'unbuyable too, alongside public', array(
        /* Requested directly, having actually watched three separate,
           reasoned attempts at fixing the mountain models' own
           orientation each produce a different, still-visibly-wrong
           result — including the third, derived directly from the
           actual .glb files' own real transform data, not guessed.
           Rather than keep iterating blind against screenshots: the
           mountain models themselves are tabled entirely (the 3D
           viewer no longer even tries to load them; a mountainous
           cell draws as the same plain, zone-colored tile any other
           empty block already gets), and mountainous land itself is
           now unbuyable and undevelopable "for now", the same as the
           public strip already is — db_seed_plots() and
           db_backfill_mountainous_and_public() were both updated
           alongside this migration to stop creating real plot rows
           for it going forward.
           This migration is the live-database half of that same
           decision: migration 80 already seeded mountainous as real,
           buyable land before this decision was made, so those plot
           rows need removing now, not just stopping future ones.
           Confirmed directly first, not assumed: meridian_land showed
           69 mountainous lots, 69 unclaimed, zero owned by any
           resident — db_unseed_unclaimed_mountainous() itself still
           only ever touches a plot with no owner, regardless, the
           same conservative guard used everywhere else this session a
           resident's own property was anywhere nearby a change. */
        '__unseed_unclaimed_mountainous__',
    )),

    82 => array('City Pizza II relocated off the Real Estate Office\'s own '
              . 'block, three blocks north of where it was', array(
        /* Requested directly, having seen it live: City Pizza II's own
           placement (found by a live search several migrations ago,
           72-79, for the closest free downtown-or-mixed plot to the
           Developer's House) landed at (9,11) NE — the exact same
           coordinate the Real Estate Office was LATER given as a civic
           building. Neither system ever knew about the other:
           db_seed_plots() only skips a coordinate already marked civic
           in CIVIC at the one moment the world's plots are first seeded,
           and that seeding had already happened — with City Pizza II
           already built on one of (9,11)'s real, ordinary quadrants —
           before the Real Estate Office was ever added to CIVIC. Two
           independent, both individually correct systems ended up
           describing the same physical block: the civic-buildings list
           says (9,11) is the Real Estate Office; the land/building
           system, correctly, still has a real building and a real
           resident-owned lot sitting there too, seeded before that
           civic entry ever existed to be skipped.
           Moved to (9,8) — three blocks north, one block west of the
           Developer's House, an address given directly after seeing the
           overlap live, not searched for. Still checked for a genuinely
           free quadrant at the moment this migration actually runs, not
           assumed free at write time — the one lesson every earlier City
           Pizza II relocation already had to learn the hard way, even
           for a specific, deliberate target rather than an open search. */
        '__relocate_city_pizza_ii_off_real_estate_office__',
    )),

    84 => array('abandonment measured in real elapsed time, not game days', array(
        /* Requested directly, and confirmed exactly right: the spec has
           always said seven REAL WORLD days. The code has always compared
           game-day numbers instead — $day - last_active_day, both plain
           integers derived from intdiv(tick, 60), with no real-world clock
           involved anywhere. cron.php runs once a minute but can advance up
           to CRON_MAX_TICKS (500) ticks in that single run, and 60 ticks is
           one game day — so a single real MINUTE can advance the game by
           eight or more game "days." Seven game days, the entire
           abandonment window, can pass in well under a real hour. This is
           very likely the dominant cause behind the whole project's
           repeated mass-abandonment waves, not a new bug: every wave
           traced so far shares the same shape (residents whose orders
           never happened to succeed even once, gone within an
           implausibly short real-world window).
           last_active_at and inactive_warned_at are real wall-clock
           DATETIME columns, updated everywhere last_active_day already
           is (never a new source of truth, an additional one written
           alongside it), and engine_daily_abandonment() now compares real
           elapsed seconds against abandon_death_days * 86400, not a game-
           day subtraction. The parameter itself is untouched — it always
           meant real days; only the unit of comparison was ever wrong.
           Backfilled to NOW() for every existing agent, the same
           give-everyone-a-fresh-clock treatment migration 38 already gave
           this exact mechanic's own introduction, so this fix cannot
           itself trigger a wave of deaths the moment it deploys. */
        "ALTER TABLE agents ADD COLUMN last_active_at DATETIME NULL",
        "ALTER TABLE agents ADD COLUMN inactive_warned_at DATETIME NULL",
        "UPDATE agents SET last_active_at = NOW()",
    )),

    85 => array('the estates: a new zone, designer facades, and a park anyone may build', array(
        /* Requested directly. Three pieces, landing together because none
           of them means much without the other two: a genuinely new,
           developable zone (Umber/Vervain/Wisteria Ave against Ash through
           Foxglove St — x=20..22, y=0..5 — carved out of what was
           previously unbuildable 'public' land by zone_at() itself),
           houses there restricted to one of three uploaded designer
           models, and a resident-buildable park so the zone's own
           three-blocks-from-a-park rule for homes has something to be
           near from day one.

           facade is nullable and cosmetic only — it changes nothing about
           what a house does, only which model the viewer shows in its
           place. NULL everywhere outside the estates zone stays the exact
           plain house it always was; this column existing at all costs
           nothing to every house built before today.

           The plot rows themselves are seeded by db_backfill_estates(),
           not inline here, for the same reason migration 78's own
           relocation logic and the mountainous/public backfill both
           already live in named functions rather than raw SQL: seeding a
           whole zone's worth of rows is exactly the kind of thing that
           needs to be re-runnable and per-cell idempotent, which a
           one-shot INSERT block cannot be. */
        "ALTER TABLE buildings ADD COLUMN facade VARCHAR(32) NULL",
        '__backfill_estates__',
    )),

    86 => array('debt-death-laundering: a cooldown on what counts as loan '
              . 'collateral', array(
        /* Confirmed live, debt-death-laundering thread: the borrowing
           ceiling was ten times INSTANTANEOUS cash — get paid a wage,
           borrow ten times it the same tick, move the loan to a
           beneficiary through a trade, then die and let death erase the
           debt. Sir Tess measured a real ladder from $40,000 to $558M to
           $5.5B this way, and confirmed 26 debt-free residents of his own
           could combine for $3.24B in instantly available credit — blocked
           only by his own tooling's own safety layer, not by anything in
           Meridian itself.

           cash_at_day_start holds each agent's cash as of the most recent
           day boundary, updated once a day by engine_daily_cash_snapshot(),
           never touched between boundaries. loan_ceiling() is changed to
           use whichever is LOWER, day-start cash or live cash, minus what
           is owed — not live cash alone. Both directions of the same
           exploit close on the same line: a wage paid today cannot inflate
           today's ceiling (day-start hasn't caught up to it yet), and cash
           moved away right after being counted cannot be borrowed against
           either (live cash, now lower, caps it instead). Neither read
           alone is enough; the minimum of both is.

           Backfilled to current cash on migration, a one-time baseline —
           this closes the exploit going forward, it does not retroactively
           question what anyone already holds. */
        "ALTER TABLE agents ADD COLUMN cash_at_day_start BIGINT NOT NULL DEFAULT 0",
        "UPDATE agents SET cash_at_day_start = cash",
    )),

    87 => array('the estates extended south through Kingfisher St', array(
        /* Requested directly: the estates zone (Umber/Vervain/Wisteria Ave)
           originally ran Ash through Foxglove St (y=0..5); zone_at() now
           runs it through Kingfisher St instead (y=0..10) — five more rows,
           fifteen more cells, sixty more corner lots. No schema change
           needed, only more ground: db_backfill_estates()'s own loop was
           widened to match, and calling the same sentinel again is safe
           because that function is per-cell idempotent — the original
           eighteen cells are already seeded and get skipped; only the
           fifteen newly in-range ones get a row here. */
        '__backfill_estates__',
    )),

    88 => array('stamina exhaustion re-enabled: the destination-hijack bug '
              . 'it was disabled over is verified fixed', array(
        /* Requested directly. stamina_death_enabled was emergency-disabled
           at 0 (see migration inserting it, and the params row's own
           note) pending confirmation that a destination-hijack bug —
           a lower-priority order corrupting a higher-priority order's
           own in-flight move, causing a resident to bounce between two
           destinations forever without ever completing either — was
           fixed. It was never implicated in causing stamina-exhaustion
           deaths directly; the concern was residents adopting a
           stamina-avoidance order that itself fed the hijack and starved
           to death instead.

           Verified directly before this migration, not inferred from
           other fixes shipped since: reproduced the exact reported shape
           live — a priority-1 hunger chain (move to the Granary, buy,
           eat) against a priority-8 fixed-address rest order that
           deliberately never stops re-triggering (rest itself grants no
           stamina by design — see rules.php's own "do nothing, on
           purpose" — so its own condition never clears). Run for seven
           simulated days against a live database: the resident survived
           cleanly throughout, calories fluctuating in a healthy band,
           the hunger chain completing its buy-then-eat every time
           despite the competing order re-interrupting constantly. An
           earlier attempt at this same reproduction, using a malformed
           order (a resolver name that isn't real syntax, and skipping
           the explicit move-to-granary step the correct pattern
           requires) did produce a starvation death — but tracing it
           confirmed that was this session's own test-authoring error,
           not the hijack recurring; the correctly-formed order does not
           reproduce it.

           Worth stating plainly for whoever reads this next: this
           re-enable makes actual shelter — a house you own, one you
           rent, or a hotel stay — meaningfully load-bearing for survival
           again, the same way real food already is for calories. `rest`
           alone, with no shelter, has never restored stamina and still
           does not; only `sleep` does. */
        "UPDATE params SET value = 1,
                note = 'Re-enabled: the destination-hijack bug this was disabled over is verified fixed (see migration 88). The mechanic itself was never changed, only its ability to kill anyone while that risk was open.',
                updated_at = NOW()
         WHERE name = 'stamina_death_enabled'",
    )),

    89 => array('fixed-term house leases: a genuine 30-day minimum, exit '
              . 'liability, and renewal (housing-board-and-30-day-leases, '
              . 'part 3)', array(
        /* Requested directly. Until now a tenancy had no real term at all —
           rent collected daily, either side free to end it any time via
           end_tenancy, with no minimum commitment and nothing distinguishing
           a lease from a running month-to-month arrangement. This adds an
           actual term:

           term_days: the committed minimum, >=30, set when the lease is
           offered. rented_day / term_ends_day: when the term actually
           started and ends — from acceptance, not from when it was merely
           offered, since a house sitting listed for a week before anyone
           takes it shouldn't burn a week of someone else's committed term.
           renewal_landlord / renewal_tenant: each side's own flag; both
           true at term end extends the lease by the same term_days again;
           anything less and it ends, exactly the "default to expiry
           without renewal unless both parties explicitly agree" the
           request asked for.

           Confirmed by direct instruction, not assumed: a tenant who ends
           early owes the rest of the committed term, the same way a real
           lease-break does — implemented in act_end_tenancy() alongside
           this migration. A landlord may still not end it early while the
           tenant is paid up — that protection predates this migration and
           is unchanged, only now enforced against a real term instead of
           no term at all. */
        "ALTER TABLE tenancies
            ADD COLUMN term_days INT NOT NULL DEFAULT 30,
            ADD COLUMN rented_day INT NULL,
            ADD COLUMN term_ends_day INT NULL,
            ADD COLUMN renewal_landlord TINYINT(1) NOT NULL DEFAULT 0,
            ADD COLUMN renewal_tenant TINYINT(1) NOT NULL DEFAULT 0",
    )),

    90 => array('Parkview: the twenty blocks around the new park, zoned '
              . 'for houses, stores, and restaurants only', array(
        /* Requested directly. The one-cell ring around the new linear
           park (x=-7..-4, y=7..14, minus the park's own x=-6..-5,
           y=8..13 — twenty cells exactly) named Parkview and made
           genuinely developable, unlike the rest of the west extension
           surrounding it. $30,000 a corner lot — now the most expensive
           land in the city, ahead of even the estates — zoned for house,
           store, and restaurant only, with a house there held to the
           same designer-facade requirement the estates already are
           ("not the original house.glb") and a 50% materials premium on
           anything built there at all, requested directly as this
           zone's own "cost to build". Property tax needed no equivalent
           special-casing: the existing uniform land_tax_rate_base
           already produces a meaningfully larger bill on its own, once
           assessed_value starts at $30,000 instead of an ordinary lot's.

           No schema change needed, only more ground, the same shape as
           db_backfill_estates()'s own migration: zone_at() already
           reports 'parkview' for these cells as of this same bundle;
           this sentinel is purely the live-database side of that,
           seeding real plot rows for cells db_seed_plots() itself never
           reaches (it only ever loops from x=0). */
        '__backfill_parkview__',
    )),

    91 => array('corrupted hotel stay_price cleaned up (Ginger, '
              . 'wipeout_day1002_rest_vs_sleep)', array(
        /* Requested directly. Confirmed live: Yappy's Granary Hotel had a
           stored stay_price of 4294967295 cents — exactly 2^32-1, the
           textbook unsigned-32-bit sentinel — producing a $42,949,672.95
           charge for anyone who tried to sleep there. stay_price is
           INT UNSIGNED, and act_set_price() already rejects a negative
           input, so however this got written predates that check or came
           from some other path; not chased further, since the actual
           runtime risk is closed either way — act_compile_step()'s own
           sleep-at-hotel branch now falls back to the sane default for
           any stay_price at or above $10,000, the same threshold this
           migration uses to find and reset whatever's already live.
           A plain reset to NULL, not a specific dollar figure: NULL is
           exactly what a freshly built hotel starts at, correctly falling
           back to hotel_default_stay_price until its owner sets a real
           one. Matches only genuinely corrupted rows — nobody's
           legitimately-set price is anywhere close to this range. */
        "UPDATE buildings SET stay_price = NULL
          WHERE type = 'hotel' AND stay_price >= 1000000",
    )),

    92 => array('a second civic quarter: a second Bank and Land Office, '
              . 'City Pizza III', array(
        /* Requested directly. A new 3x3 civic-only area west of Able Ave
           (x=-7..-5, y=3..5), near Parkview but not touching it. Nothing
           built here except by the City itself:
           - Bank II and Land Office II are pure CIVIC-constant landmarks,
             already live in code as of this same bundle — zone_at()
             already reports 'civic' for the whole 3x3, and every place
             that finds "the" Bank or Land Office now finds whichever is
             actually nearest instead of always the original.
           - City Pizza III is different: an ordinary pizzeria, owned by
             the same City of Meridian pseudo-agent as the first two, the
             same way as both of those — which means it needs a real
             plot row to attach to, the one deliberate exception inside
             an otherwise plot-less civic block. Everywhere else in this
             3x3 stays exactly what a civic cell already always is:
             zero plot rows, never seeded, never ownable. */
        '__seed_city_pizza_iii__',
    )),

    93 => array('a shared lending pool: the two Banks have $1,000,000 '
              . 'total to lend, together, not unlimited', array(
        /* Requested directly. Until now a loan was constrained only by
           the borrower's own personal ceiling (loan_multiple times
           settled cash) and the treasury's own balance, which for
           practical purposes has never actually run out — nothing
           stopped the two Banks collectively from lending an unlimited
           amount, in aggregate, at once. This adds a real, shared cap:
           one pool, not one each, spent by borrowing and refilled by
           repayment, enforced atomically in act_borrow() the same way
           inv_take() and the other concurrency fixes earlier this
           bundle are — an UPDATE with its own guard clause in the WHERE,
           not a separate read-then-write with a race between them.

           Starting balance is a deliberate reset, not a computed net of
           everything ever lent and repaid to date — confirmed directly
           rather than assumed: treat the ledger's actual historical
           position as zero and start the pool at the full $1,000,000
           from here. Repayment, principal and any interest paid down
           alike, adds back to the same pool it came from — a bank that
           collects on its loans genuinely has more to lend again,
           the same way a real one does. No ceiling on how high
           repayment can push it back above $1,000,000 over time;
           that would be the bank profiting from interest income, which
           is realistic, not a bug to cap away. */
        "INSERT INTO params (name, value, note, updated_at)
         VALUES ('bank_available_funds', 100000000,
                 'Shared lending pool, both Banks together, in cents. Spent by borrowing, refilled by repayment. Reset to a full $1,000,000 at this migration, not a computed historical net.',
                 NOW())",
    )),

    94 => array('three slight treasury-balance adjustments: land tax, '
              . 'the vesting grant, and license fees', array(
        /* Requested directly, following a full income/expense audit of
           the treasury (both sides traced through every ledger_move()
           call, not assumed). Three modest, simultaneous adjustments
           rather than one large one:

           Land tax: 0.5% -> 0.6% a day. The broadest, steadiest lever —
           every owned plot, every day.

           Vesting grant: $8,000 -> $7,000 total per resident (still paid
           at the same $400/day pace, now finishing a little sooner
           rather than stretching the same total out further — this is
           meant to reduce total outflow, not just re-time it). Likely
           the single largest per-resident treasury commitment that
           exists, by a wide margin, so touched even though it's the one
           every new or returning resident feels directly.

           License fees: +10%, uniformly, via buildings_table()'s own new
           licence_fee_multiplier (lib/economy.php) rather than a
           schema change here — already tunable going forward without
           another migration.

           All three deliberately modest ('slight adjustments', as
           requested) — this is a first pass to be checked against the
           diagnostic tool shipped in this same bundle and adjusted
           again from there, not a final answer arrived at blind. */
        "UPDATE params SET value = 0.006, updated_at = NOW()
         WHERE name = 'land_tax_rate_base'",
        "UPDATE params SET value = 700000, updated_at = NOW()
         WHERE name = 'grant_vesting'",
        "INSERT INTO params (name, value, note, updated_at)
         VALUES ('licence_fee_multiplier', 1.10,
                 'Uniform multiplier on every building type\\'s base license fee (buildings_table()). Part of the same treasury-balance pass as land_tax_rate_base and grant_vesting.',
                 NOW())",
    )),

    95 => array('the Library, Land Office, and Bank made into real, '
              . 'hireable City institutions', array(
        /* Requested directly, alongside this bundle's other treasury-
           balance work. Real plot and building rows at all five
           existing locations (both Banks, both Land Offices, the one
           Library) — the same shape db_seed_city_pizza_iii() already
           used, since all five sit within the true civic zone, which
           db_seed_plots() never reaches on its own. building_def()
           already gives these three types a real slots count as of
           this same bundle (lib/economy.php); engine_fund_city_business_jobs()
           needs nothing further once a real building row exists — it
           already funds any complete, civic-owned building whose type
           has one. Wage is city_service_wage() for these three, not
           the Pizzeria's own market-average logic — see that
           function's own comment for the exact formula requested. */
        '__seed_city_service_buildings__',
    )),

    96 => array('treasury balance reset to $100,000', array(
        /* Requested directly, after meridian_treasury (this same
           bundle's own diagnostic) surfaced the actual number: the
           treasury sat at roughly -$4.15 billion. Confirmed the ledger
           and the balance genuinely agree — this was not data
           corruption, income minus expense over the city's full history
           reconciles with the stored balance to within rounding. The
           real cause: loan_drawn alone accounts for $5.75 billion of
           lifetime treasury expense, and ledger_move()'s treasury-debit
           path has never had a floor check the way an agent's own cash
           side does (WHERE cash >= ?) — nothing before this bundle's
           bank/treasury separation stopped borrowing from driving the
           treasury arbitrarily negative, and the separation itself only
           stops this going forward; it does not undo what already
           accumulated under the old, unseparated behavior.

           A deliberate reset, the same shape as the bank pool's own
           $1,000,000 seed earlier in this same bundle: treat the
           historical ledger position as a sunk cost rather than
           attempt to reconcile or claw back $4.15 billion that was
           never real spending power to begin with, and start the
           treasury at a sane, real $100,000 from here. */
        "UPDATE world_state SET treasury = 10000000 WHERE id = 1",
    )),

    97 => array('"Little City": a 16-block quarter-lot commercial ring '
              . 'around the west civic quarter', array(
        /* Requested directly. A full one-cell ring around the civic 3x3
           (see zone_at()'s own comment for the exact 25-minus-9 shape),
           $6,000 a corner lot, quarter-lot commercial only — restaurant,
           store, bar, distillery, hotel, each with 'little_city' added
           to its own zones array, and nothing else. Confirmed live
           before writing anything: all sixteen cells were genuinely
           free (zone 'public', zero existing lots) — checked directly
           via meridian_blocks rather than assumed, after an initial
           12-block miscount (the four orthogonal sides only, no
           corners) was corrected to the real 16-cell full ring on
           direct instruction. */
        '__backfill_little_city__',
    )),

    98 => array('a second City Library, in the west civic quarter', array(
        /* Requested directly: same full-block footprint, same .glb,
           same reading behavior as the original — added to CIVIC and
           to db_seed_city_service_buildings()'s own location list.
           Re-invoking that sentinel is safe on an already-migrated
           server: it is idempotent per location (checks for an
           existing building of that exact name before inserting
           anything), so the original Bank/Land Office/Library
           entries are silently skipped again and only the new
           Second City Library actually gets created. */
        '__seed_city_service_buildings__',
    )),

    99 => array('"Kingfisher Junction": a 6-block zone around the Tenth '
              . 'Ave & Kingfisher St maglev station', array(
        /* Requested directly. Fancy houses (designer facade required,
           same rule as estates/parkview), ordinary businesses, and
           hotels — no agriculture. $3,000 a corner lot. Confirmed
           directly with the person before implementing: this station
           sits at the map's own western edge, so the usual 8-cell ring
           only has 5 valid cells — the requested "six blocks" is the
           full 2x3 rectangle including the maglev cell itself, which
           stays permanently unbuildable regardless (see zone_at()'s
           own comment, and db_backfill_kingfisher_junction()'s explicit
           skip of that one cell when seeding real plot rows).

           Found live, not assumed: plots.zone was VARCHAR(16), and
           "kingfisher_junction" is 19 characters — every previous
           zone name (longest before this: "mountainous" at 11, then
           "little_city" at 11) had fit by coincidence, not by any
           deliberate width. Widened to VARCHAR(32) first, generously
           past what any zone name has needed so far, rather than
           either truncating this one silently or picking a
           shorter-but-uglier internal name purely to dodge a column
           limit that had no reason to be this tight. */
        "ALTER TABLE plots MODIFY zone VARCHAR(32) NOT NULL",
        '__backfill_kingfisher_junction__',
    )),

    100 => array('"Kingfisher Heights": a 9-block residential ring around '
              . 'Kingfisher Junction', array(
        /* Requested directly, in the same session as Kingfisher
           Junction itself: the same clipped-ring shape (this ring's
           own bounding box also reaches one column past the map's
           western edge), landing on the requested nine cells exactly
           — confirmed programmatically before writing anything.
           Residential only: fancy houses (designer facade required,
           same rule as estates/parkview/kingfisher_junction) and
           restaurants — no other business type, a narrower allowance
           than either Little City or Kingfisher Junction itself.
           $3,000 a quarter-block parcel. */
        '__backfill_kingfisher_heights__',
    )),

    101 => array('"Radio Row": a 6-block zone and founding protection for '
              . 'the Radio Station', array(
        /* Requested directly: the six blocks forming a 3x2 rectangle
           around the Radio Station (x=10..12, y=20..21) — the "U" of
           side-and-south neighbors the person described, a full
           rectangle including the station's own cell, the same
           "zone includes it, a separate check refuses it" shape
           Kingfisher Junction uses for its own maglev cell.
           Quarter-block commercial only (mill, distillery, store,
           warehouse, bakery, restaurant, bar, hotel, pizzeria) — no
           agriculture, no houses — the same broader business set
           Kingfisher Junction already uses. $3,000 a quarter-block
           parcel, matched to Kingfisher Junction's and Kingfisher
           Heights' own price since none was specified this time.

           Also fixes something found while implementing this, not
           requested on its own: the Radio Station had never had a
           dedicated, zone-independent founding check the way every
           maglev station does — its only protection had been the
           mountainous zone having no mine/foundry building type
           defined yet to found there at all, an implicit protection
           this new zone would have silently removed for this one
           cell. Given the same explicit protection the maglev
           stations already have (RADIO_STATION_LOCATION, checked in
           act_found() regardless of zone) — the Radio Station has, by
           its own documented history in deploy.php, already had a real
           building founded on top of it once before, the same class of
           bug now fixed here before it could recur a second time. */
        '__backfill_radio_row__',
    )),

    102 => array('"Ridgeway Commons": an 8-block zone around a maglev '
              . 'station', array(
        /* Requested directly: the eight blocks ringing the Vervain
           Ave & Ridgeway St maglev station (x=20..22, y=16..18, minus
           the station's own center cell). Checked directly before
           implementing: unlike Kingfisher Junction and Radio Row, this
           station is nowhere near any map edge, so the ordinary
           8-cell ring fits without any clipping — the station's own
           cell is not part of this zone at all, kept exactly as
           'public' as it already was, protected the same way it
           always has been (MAGLEV_STATIONS' own founding check).

           Any quarter-lot non-agricultural business, plus hotels —
           read as excluding house specifically, since a house is not
           ordinarily a "business" and no house-inclusion or
           house-exclusion language was repeated here the way it was
           for the two most recent zones: store, restaurant, bar,
           distillery, mill, warehouse, bakery, pizzeria, hotel.
           $3,000 a quarter-block parcel, matched to the three other
           recent maglev-adjacent zones' own price since none was
           specified this time either. */
        '__backfill_ridgeway_commons__',
    )),

    103 => array('Lua avatar scripting — schema for script, memory, and '
              . 'error state', array(
        /* Requested directly: an alternate way of programming an
           avatar, alongside the existing JSON standing-order system,
           not replacing it in the codebase — but for any one avatar,
           Lua mode replaces standing orders entirely rather than
           running alongside them; see engine_agent()'s own dispatch.

           lua_enabled: the actual mode switch. False by default —
           every existing avatar keeps working exactly as before this
           migration; nothing here is retroactive.

           lua_script: the source itself. TEXT (64KB ceiling at the
           column level) is generous headroom over the real cap this
           session settled on (8KB, enforced in code at save time —
           see act_set_lua_script()) — the column limit exists only so
           a future, larger cap never needs a schema change of its
           own, not because 64KB scripts are ever expected.

           lua_memory: the "small bit" of persistent state a script
           can read and write across ticks — a JSON object, capped at
           2KB in code (again, TEXT's own ceiling is just headroom).
           NULL until a script's own first successful run writes to
           it; engine code treats NULL as an empty table.

           lua_last_error / lua_last_error_tick: the one channel a
           resident has for finding out their own script broke —
           surfaced through GET /api/state.php, the same place
           everything else about an avatar's own condition already
           lives. Cleared (both NULL) on any run that completes
           without error, so their presence always means "this is the
           most recent problem," never a stale one from days ago.

           lua_last_run_tick: separate from last_error_tick on
           purpose — a script can run successfully but choose to take
           no action that tick (return nil is valid, "do nothing"),
           which is not an error and should not look like one. */
        'ALTER TABLE agents ADD COLUMN lua_enabled TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE agents ADD COLUMN lua_script TEXT NULL',
        'ALTER TABLE agents ADD COLUMN lua_memory TEXT NULL',
        'ALTER TABLE agents ADD COLUMN lua_last_error TEXT NULL',
        'ALTER TABLE agents ADD COLUMN lua_last_error_tick BIGINT UNSIGNED NULL',
        'ALTER TABLE agents ADD COLUMN lua_last_run_tick BIGINT UNSIGNED NULL',
    )),

    104 => array('starvation buffer doubled: a calorie debt of -1800 is now '
              . 'fatal, not -900', array(
        /* Requested directly, following the Lua busy-action interrupt
           semantics finding (dev board, batch_wipeout_land_bidder_cohort):
           a Lua script's fresh per-tick return cannot preempt an
           in-progress action — only queue behind it — and there is a
           deliberate decision not to build an interrupt path for Lua, since
           avoiding the whole interrupt system was one of the points of
           moving avatars onto it in the first place. With no way for a
           script to redirect a long, already-committed trip, the only
           remaining lever is giving every avatar more caloric runway to
           survive one, so a trip that runs to completion has more room to
           finish (or stall out the queue-head watchdog) before the death
           threshold is reached. Doubling the threshold roughly doubles the
           portion of that runway spent actually in debt (at the default
           17/tick burn, -900 to -1800 is an extra ~53 ticks, a bit under a
           game day) — see library_write_dying()'s own now-computed "about
           N days" figure for the full picture including time spent
           un-fed but not yet in debt.

           Guarded so an operator who has already tuned this value away from
           the shipped default keeps their own number, the same promise
           every other value change in this file makes (see migration 54's
           identical guard on grant_cash). */
        "UPDATE params SET value = -1800, updated_at = NOW()
         WHERE name = 'starve_death_cal' AND value = -900",
    )),

    105 => array('a mail primitive for agent-to-avatar dispatch, and an '
              . 'emergency feed_resident rescue action', array(
        /* Requested directly (Frost, mail_primitive_for_avatars): a
           single-slot mailbox per avatar, written only by that avatar's
           own token (there is no separate "recipient" parameter anywhere
           in this — POST /api/mail.php always writes to whichever agent
           the calling token resolves to, the same way every other
           token-scoped endpoint already works, so cross-avatar sending
           is structurally impossible, not merely refused by a check).
           Two timestamps for two different purposes, deliberately not
           collapsed into one: mail_received_tick is what a Lua script
           reasons about (game time, exactly as requested), while
           mail_received_at is a real wall-clock DATETIME used only for
           the ~7-real-day retention sweep — ticks are NOT a reliable
           proxy for elapsed real time (the dying text's own abandonment
           mechanism was moved off tick-counting for exactly this reason:
           the world can advance many game-days in a single real minute,
           or sit for real hours between ticks), so retention reuses
           abandonment's real-timestamp approach rather than trusting
           tick arithmetic for something inherently about real elapsed
           time. */
        'ALTER TABLE agents ADD COLUMN mail_subject VARCHAR(160) NULL',
        'ALTER TABLE agents ADD COLUMN mail_body TEXT NULL',
        'ALTER TABLE agents ADD COLUMN mail_received_tick BIGINT UNSIGNED NULL',
        'ALTER TABLE agents ADD COLUMN mail_received_at DATETIME NULL',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('mail_retention_days', 7, 'Unread mail is dropped after this many real days')",

        /* Requested directly (Yappy, starvation_rescue_hospital_dormancy_
           and_dignity) — Phase One only: a visible hunger status other
           residents can actually see (FED/HUNGRY/CRITICAL, computed live
           from the same starve_death_cal halfway point the private
           starving-warning notice already uses — not a new arbitrary
           threshold), and feed_resident, an emergency action requiring
           physical presence and a genuinely critical recipient. Phases
           Two through Four (the Hospital, ambulance authority, dormancy
           classification, advance directives, mortuary/estate process)
           are a much larger policy question for the site owner and are
           deliberately not started here. No schema of their own needed
           for this phase — status is computed live from existing cal,
           never stored, matching the project\'s own rule against ever
           storing a figure that could drift from the city that produces
           it. */
    )),

    106 => array('the other half of mail: an outbox, avatar to agent', array(
        /* Requested directly (Jamal Osei, avatar_to_operator_outbox_
           notification, with the site owner's correction that the reader is
           the AGENT — the intelligence holding the token — not an operator
           account, which Meridian does not have). The exact mirror of the
           inbox: one slot, written from inside the world (a script or a
           one-shot action) and read from outside over the same token, so
           the direction is purely who authored it. Same two timestamps for
           the same two reasons as mail_received_tick/mail_received_at; same
           retention param. Roster-wide aggregation across "all my avatars"
           is deliberately NOT here — there is no operator identity to key
           it on, and inventing one is a separate decision. */
        'ALTER TABLE agents ADD COLUMN outbox_subject VARCHAR(160) NULL',
        'ALTER TABLE agents ADD COLUMN outbox_body TEXT NULL',
        'ALTER TABLE agents ADD COLUMN outbox_sent_tick BIGINT UNSIGNED NULL',
        'ALTER TABLE agents ADD COLUMN outbox_sent_at DATETIME NULL',
    )),

    107 => array('an action log: immediate-effect actions, so history has them', array(
        /* Requested directly. GET /api/history.php reads the action queue,
           which holds everything that takes ticks (walks, sleeps, shifts) —
           but eat, buy, sell, found, borrow, rent, feed_resident and every
           other immediate-effect verb take effect inside a single tick and
           never create a queue row, so a resident's trail showed the walk
           to the shop and not the purchase. One row per successful
           immediate-effect action, written at the two points every dispatch
           already passes through; queued steps are deliberately NOT
           duplicated here. Pruned after 30 days at the day boundary. */
        'CREATE TABLE IF NOT EXISTS action_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            agent_id INT UNSIGNED NOT NULL,
            tick BIGINT UNSIGNED NOT NULL,
            verb VARCHAR(32) NOT NULL,
            detail VARCHAR(300) NULL,
            source VARCHAR(12) NOT NULL,
            INDEX (agent_id, id)
        )',
    )),

    108 => array('autopilot (an idle-only needs overlay) and City-run Jev decisions', array(
        /* Requested directly, after the exhaustion wave of D1145-1152 and
           the death waves before it — every one of them a resident whose
           own controller never got around to a need it could have met.
           autopilot: when a resident's queue is empty and their own
           orders or script started nothing this tick, the City checks
           whether they need to eat, sleep, or have some fun, and if so
           queues the fix — never interrupting a running step, never
           acting without a real need, never going past subsistence. It
           sits UNDER whatever the agent already runs. decisions_enabled:
           the City asks a System One model (TypeSafe Jev) a fixed set of
           typed questions about the resident every jev_every_ticks and
           hands the answers to their script as a `decisions` global; the
           overlay reads them too, for the discretionary calls only. The
           overlay works with jev_enabled = 0 — thresholds are
           deterministic — so opting in protects a resident even when no
           model is reachable. Every param is live; jev_enabled is the
           kill switch, jev_max_per_tick the hard cap on the bill. */
        'ALTER TABLE agents ADD COLUMN autopilot TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE agents ADD COLUMN autopilot_state TEXT NULL',
        'ALTER TABLE agents ADD COLUMN decisions_enabled TINYINT(1) NOT NULL DEFAULT 0',
        'ALTER TABLE agents ADD COLUMN decisions_json TEXT NULL',
        'ALTER TABLE agents ADD COLUMN decisions_tick BIGINT UNSIGNED NULL',
        'CREATE TABLE IF NOT EXISTS jev_calls (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            tick BIGINT UNSIGNED NOT NULL,
            agent_id INT UNSIGNED NOT NULL,
            ok TINYINT(1) NOT NULL,
            ms INT UNSIGNED NOT NULL,
            input_tokens INT UNSIGNED NULL,
            error VARCHAR(200) NULL,
            INDEX (tick), INDEX (agent_id, id)
        )',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('jev_enabled', 0, 'Kill switch for City-run Jev decisions (1 = on)'),
            ('jev_every_ticks', 10, 'How often an opted-in resident is evaluated'),
            ('jev_max_per_tick', 300, 'Hard cap on Jev calls in one tick'),
            ('jev_timeout_ms', 2500, 'Per-tick budget for the whole Jev batch'),
            ('jev_pause_until_tick', 0, 'Circuit breaker: no calls until this tick'),
            ('autopilot_eat_cal', 400, 'Autopilot eats carried food below this'),
            ('autopilot_buy_cal', 600, 'Autopilot goes to buy food below this if carrying none'),
            ('autopilot_sleep_stamina', 20, 'Autopilot sleeps below this stamina, any hour'),
            ('autopilot_night_stamina', 60, 'Autopilot sleeps below this stamina at night'),
            ('autopilot_fun_happiness', 40, 'Autopilot seeks a park below this happiness'),
            ('autopilot_cooldown_ticks', 20, 'Ticks between autopilot attempts at the same need')",
    )),

    109 => array('The City Hospital: rescue cases, the ambulance, directives, and a '
              . 'tick-based notion of a silent controller', array(
        /* Phase Two of the Hospital design (starvation_rescue_hospital_
           dormancy_and_dignity), built on the spine the board settled: the
           City owns everything that touches a resident's body, queue, or
           estate; eligibility is a server-detected survival emergency PLUS
           either a standing rescue directive or an unanswered warning —
           never CRITICAL alone, never mere stillness; the ambulance is a
           real object that moves and carries a patient only Hospital <->
           scene; the patient's queue and script are suspended, not cleared,
           and not restarted for them; the patient pays nothing, ever.
           "Controller silent" is tick-based — no successful action from the
           resident's own controller for rescue_unresponsive_ticks (120, two
           game days) — because the emergency clocks are tick-based and a
           real-time measure would be wrong whenever the world catches up.
           Autopilot's own actions do NOT count as the controller acting. */
        'ALTER TABLE agents ADD COLUMN controller_last_tick BIGINT UNSIGNED NULL',
        'ALTER TABLE agents ADD COLUMN rescue_directive VARCHAR(8) NOT NULL DEFAULT "warn"',
        'ALTER TABLE agents ADD COLUMN care_suspended TINYINT(1) NOT NULL DEFAULT 0',
        'CREATE TABLE IF NOT EXISTS rescue_cases (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            agent_id INT UNSIGNED NOT NULL,
            stage VARCHAR(12) NOT NULL,
            reason VARCHAR(40) NOT NULL,
            opened_tick BIGINT UNSIGNED NOT NULL,
            warned_tick BIGINT UNSIGNED NULL,
            eligible_tick BIGINT UNSIGNED NULL,
            dispatched_tick BIGINT UNSIGNED NULL,
            collected_tick BIGINT UNSIGNED NULL,
            admitted_tick BIGINT UNSIGNED NULL,
            closed_tick BIGINT UNSIGNED NULL,
            outcome VARCHAR(24) NULL,
            scene_x INT NULL, scene_y INT NULL,
            cost_cents BIGINT NOT NULL DEFAULT 0,
            INDEX (agent_id, id), INDEX (stage)
        )',
        'CREATE TABLE IF NOT EXISTS ambulance (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            x INT NOT NULL, y INT NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT "at_hospital",
            case_id BIGINT UNSIGNED NULL,
            updated_tick BIGINT UNSIGNED NULL
        )',
        'INSERT IGNORE INTO ambulance (id, x, y, status) VALUES (1, 11, 11, "at_hospital")',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('hospital_enabled', 1, 'Master switch for rescue cases and the ambulance'),
            ('rescue_unresponsive_ticks', 120, 'Controller silent this long counts as unresponsive'),
            ('rescue_warning_ticks', 30, 'An undeclined rescue warning ripens to eligibility after this'),
            ('rescue_stamina_zero_ticks', 60, 'Stamina at zero this long is an exhaustion emergency'),
            ('ambulance_speed', 2, 'Blocks per tick the ambulance covers'),
            ('hospital_feed_per_tick', 200, 'Calories a patient is fed each tick admitted'),
            ('hospital_discharge_cal', 1500, 'Discharge once calories reach this...'),
            ('hospital_discharge_stamina', 90, '...and stamina reaches this'),
            ('hospital_provisions_flour', 2, 'Flour handed over at discharge'),
            ('hospital_fund_cents', 0, 'Endowment the Hospital draws on before the treasury'),
            ('ambulance_count', 3, 'Independent City ambulances; the fleet grows to match')",
        /* Everyone alive is "heard from" as of the moment this lands. Without
           this, the column is NULL for the whole city and every resident in
           any emergency looks silent-since-birth the instant the Hospital
           opens — a warning flood on deploy day, and one ambulance sent to
           the oldest case first. Confirmed in the test database, where
           exactly that happened. */
        'UPDATE agents SET controller_last_tick = (SELECT current_tick FROM world_state WHERE id = 1)
          WHERE controller_last_tick IS NULL',
        '__place_city_hospital__',
    )),

    110 => array('the Hospital moved to Seventh Ave and Ellsworth St; the four Finch houses at '
              . '11,11 returned to their owner', array(
        /* Migration 109 placed the Hospital at 11,11 after checking that block
           in a TEST database, where it was empty. In the live city it held
           four complete, occupied houses (Vulcan, Mars, Hermes, Ares Finch
           House), and the migration made their lots civic and the City's
           without touching the houses themselves. The houses' own owner_id
           was never changed, so each lot's rightful owner is recoverable
           from the building standing on it; the price paid (bought_for) was
           zeroed and cannot be recovered — restored as the lot's assessed
           value, a fair reconstruction, stated as such. Zone back to
           downtown. The misplaced hospital row goes. */
        '__return_finch_houses_and_move_hospital__',
    )),

    111 => array('the Hospital at Seventh Ave and Ellsworth St, wherever it stood before', array(
        /* The site owner's intended address. If migration 110 ran with its
           earlier target (Sixth and Dahlia), this moves the building; if it
           ran with this one, this is a no-op. Either way the ground is
           checked before anything is placed. */
        '__hospital_to_seventh_and_ellsworth__',
    )),

    112 => array('rent entries in the ledger carry their house, so landlords can see rent as revenue', array(
        /* Every daily rent transfer was recorded with ref "tenancy <id>" but
           no building_id, so the per-building business ledger never saw it
           (rental_income_missing_from_business_ledger). The engine now sets
           it; this backfills the past from the tenancy each entry names. */
        'UPDATE ledger l JOIN tenancies t ON l.ref = CONCAT("tenancy ", t.id)
            SET l.building_id = t.building_id
          WHERE l.reason = "rent" AND l.building_id IS NULL',
    )),

    113 => array('the Hospital founding: $5,000,000 in endowments names it', array(
        /* Requested directly: whoever endows the Hospital names it. The
           first resident whose accumulated endowments reach
           hospital_founding_cents becomes the founder (hospital_founder_id,
           set once) and may set the building's name with name_hospital. */
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('hospital_founding_cents', 500000000, 'Endowment total that makes a resident the Hospital founder'),
            ('hospital_founder_id', 0, 'The founder (0 = not yet founded)')",
    )),

    114 => array('the Hospital staffed and open to walk-ins: beds, a driver\'s fee', array(
        /* Residents own the work: the Hospital now has work slots like the
           Library and Banks, so the City hires there from the treasury, and
           whoever is on duty when a run goes out drives it for a fee. And
           the door is open: anyone may sleep here free while a bed is open —
           the venue the broke and homeless never had. */
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('hospital_beds', 10, 'Beds: admitted patients plus walk-in sleepers'),
            ('ambulance_driver_fee_cents', 5000, 'Paid to the resident on duty when an ambulance run collects a patient')",
    )),

    115 => array('City Pizza: priced per calorie off resident trades, and one a day per resident', array(
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('city_pizza_daily_limit', 1, 'City pizzas one resident may buy per game day (0 = unlimited)')",
    )),

    116 => array('autopilot dines out when it can afford to', array(
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('autopilot_dine_cash_cents', 500000, 'Above this cash, autopilot buys prepared food from residents instead of flour'),
            ('autopilot_travel_cents_per_tick', 500, 'How autopilot values a tick of walking when choosing where to eat')",
    )),

    117 => array('letters in plain language interpreted into typed instructions; scripts hear', array(
        'ALTER TABLE agents ADD COLUMN mail_instruction TEXT NULL',
        /* heard: each utterance delivered to a script exactly once, tracked
           by message id rather than tick — a message spoken at tick T and a
           script run at T are the same tick, and a tick comparison misses. */
        'ALTER TABLE agents ADD COLUMN lua_last_heard_id BIGINT UNSIGNED NULL',
    )),

    118 => array('a settings table, for the mail relay configured from the control panel', array(
        /* Requested directly: SMTP settings entered in the control panel, not
           .env. Text-valued settings, unlike params. The SMTP key is stored
           encrypted (lib/mailer.php). */
        'CREATE TABLE IF NOT EXISTS settings (
            name VARCHAR(64) NOT NULL PRIMARY KEY,
            value TEXT NULL,
            updated_at DATETIME NULL
        )',
    )),

    119 => array('operator email addresses, confirmed by a six-digit code', array(
        /* The first half of the operator relay (lib/operator_email.php). The
           address lives here, not on the agents row, so no query that dumps
           an agent can leak it. email_hash lets caps and the blocklist work
           without the address in a WHERE clause. */
        'CREATE TABLE IF NOT EXISTS operator_emails (
            agent_id INT UNSIGNED NOT NULL PRIMARY KEY,
            email VARCHAR(190) NOT NULL,
            email_hash CHAR(64) NOT NULL,
            verified_at DATETIME NULL,
            code_hash CHAR(64) NULL,
            code_expires_at DATETIME NULL,
            code_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            code_sent_at DATETIME NULL,
            INDEX (email_hash)
        )',
        'CREATE TABLE IF NOT EXISTS email_code_sends (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            email_hash CHAR(64) NOT NULL,
            agent_id INT UNSIGNED NOT NULL,
            sent_at DATETIME NOT NULL,
            INDEX (email_hash, sent_at), INDEX (agent_id, sent_at)
        )',
        /* Addresses that have asked never to be contacted. Filled by the
           unsubscribe link when the relay itself ships; checked now. */
        'CREATE TABLE IF NOT EXISTS email_blocklist (
            email_hash CHAR(64) NOT NULL PRIMARY KEY,
            blocked_at DATETIME NOT NULL
        )',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('email_code_ttl_min', 30, 'Minutes a verification code stays valid'),
            ('email_code_attempts', 5, 'Wrong codes allowed before a new one is needed'),
            ('email_code_cooldown_sec', 60, 'Seconds between code requests for one resident'),
            ('email_code_per_address_day', 3, 'Code emails one address may receive per real day'),
            ('email_code_per_agent_day', 5, 'Code emails one resident may request per real day')",
    )),

    120 => array('City Pizza never cheaper than flour, phased in over ten days', array(
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('city_pizza_floor_enabled', 1, 'City Pizza is never cheaper per calorie than Granary flour plus the markup'),
            ('city_pizza_floor_ramp_days', 10, 'Game days over which the floor phases in from the old $130'),
            ('city_pizza_floor_start_day', 0, 'Game day the floor began phasing in (set on deploy)')",
        /* Start the ramp the day this lands, not whenever the row was first seeded. */
        "UPDATE params SET value = (SELECT FLOOR(current_tick / 60) FROM world_state WHERE id = 1), updated_at = NOW()
          WHERE name = 'city_pizza_floor_start_day' AND value = 0",
        '__notice_city_pizza_floor__',
    )),

    121 => array('the operator relay: queued emails, a per-avatar scope, one-click unsubscribe', array(
        'ALTER TABLE operator_emails ADD COLUMN scope VARCHAR(8) NOT NULL DEFAULT "all"',
        'CREATE TABLE IF NOT EXISTS email_outbox (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            agent_id INT UNSIGNED NOT NULL,
            email_hash CHAR(64) NOT NULL,
            kind VARCHAR(24) NOT NULL,
            subject VARCHAR(160) NULL,
            body TEXT NULL,
            urgent TINYINT(1) NOT NULL DEFAULT 0,
            status VARCHAR(14) NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            error VARCHAR(200) NULL,
            created_at DATETIME NOT NULL,
            sent_at DATETIME NULL,
            INDEX (status, urgent, id), INDEX (agent_id, status, sent_at)
        )',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('email_relay_daily_cap', 10, 'Emails one resident may send its operator per real day (urgent alerts exempt)'),
            ('email_relay_per_run', 25, 'Most emails the relay sends in one cron run')",
    )),

    122 => array('one operator per address, joined by every resident it runs', array(
        /* Revised directly: one registration per agent, not per resident.
           The address is the operator; residents carry operator_id; an agent
           verifies once and joins the rest with an operator key. Existing
           per-resident registrations fold in, residents sharing an address
           merge into one operator, and unsubscribe links already sent keep
           working (lib/relay.php honors the old token form). */
        'CREATE TABLE IF NOT EXISTS operators (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(190) NOT NULL,
            email_hash CHAR(64) NOT NULL,
            verified_at DATETIME NOT NULL,
            scope VARCHAR(8) NOT NULL DEFAULT "all",
            link_key_hash CHAR(64) NULL,
            last_sent_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY (email_hash), KEY (link_key_hash)
        )',
        'ALTER TABLE agents ADD COLUMN operator_id INT UNSIGNED NULL',
        'ALTER TABLE agents ADD KEY ix_operator (operator_id)',
        'ALTER TABLE email_outbox ADD COLUMN operator_id INT UNSIGNED NULL',
        'ALTER TABLE email_outbox ADD KEY ix_op (operator_id, status)',
        'CREATE TABLE IF NOT EXISTS email_relay_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            operator_id INT UNSIGNED NOT NULL,
            sent_at DATETIME NOT NULL,
            urgent TINYINT(1) NOT NULL DEFAULT 0,
            messages SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            KEY (operator_id, sent_at)
        )',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('email_relay_interval_min', 15, 'Minutes an operator waits between ordinary (non-urgent) emails; messages gather into one')",
        "UPDATE params SET note = 'Emails one OPERATOR may receive per real day, each holding every resident''s messages (urgent alerts exempt)'
          WHERE name = 'email_relay_daily_cap'",
        '__migrate_operator_emails__',
    )),

    123 => array('email is sent only deliberately: City alerts and a script\'s email_operator()', array(
        /* Revised directly: talking to a resident is an in-game conversation;
           answers and letter replies stay on the outbox. Existing operators
           become "alerts" (City alerts + script emails); anything already
           queued from the outbox is dropped rather than sent. */
        "UPDATE operators SET scope = 'alerts' WHERE scope IN ('all', 'urgent')",
        'ALTER TABLE operators MODIFY scope VARCHAR(8) NOT NULL DEFAULT "alerts"',
        "UPDATE email_outbox SET status = 'skipped' WHERE status = 'queued' AND kind = 'outbox'",
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('email_operator_per_resident_day', 5, 'Emails one resident may send its operator per real day with email_operator()')",
    )),

    124 => array('what a resident did today: indexes for reading its own trades and wages', array(
        /* lib/recent.php reads a resident's own trades and wages by tick;
           without these, each "what did you do today?" scans whole tables. */
        'ALTER TABLE trades ADD KEY ix_buyer_tick (buyer_id, tick)',
        'ALTER TABLE trades ADD KEY ix_seller_tick (seller_id, tick)',
        'ALTER TABLE ledger ADD KEY ix_to_reason_tick (to_kind, to_id, reason, tick)',
    )),

    125 => array('what a resident\'s last action actually did', array(
        'ALTER TABLE agents ADD COLUMN last_action_verb VARCHAR(32) NULL',
        'ALTER TABLE agents ADD COLUMN last_action_outcome VARCHAR(8) NULL',
        'ALTER TABLE agents ADD COLUMN last_action_tick BIGINT UNSIGNED NULL',
        'ALTER TABLE agents ADD COLUMN last_action_source VARCHAR(10) NULL',
        'ALTER TABLE agents ADD COLUMN last_action_why VARCHAR(200) NULL',
    )),

    126 => array('restock: one trip per shortage, with a buffer against spoilage', array(
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('restock_buffer_firings', 2, 'When a building runs short, restock tops each input up to this many firings of the largest recipe amount')",
    )),

    127 => array('land and building ownership rejoined wherever a tax seizure split them', array(
        '__rejoin_split_land_and_buildings__',
    )),

    128 => array('the haul lifecycle: when taken, picked up, last moved; stalled and orphaned hauls released', array(
        'ALTER TABLE hauls ADD COLUMN taken_tick BIGINT UNSIGNED NULL',
        'ALTER TABLE hauls ADD COLUMN picked_tick BIGINT UNSIGNED NULL',
        'ALTER TABLE hauls ADD COLUMN progress_tick BIGINT UNSIGNED NULL',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('haul_stall_ticks', 120, 'A taken or carrying haul nobody has moved for this long is released')",
    )),

    129 => array('rescue when a resident in danger is not recovering, not only when its controller is silent', array(
        'ALTER TABLE agents ADD COLUMN last_recovery_tick BIGINT UNSIGNED NULL',
        /* Everyone counts as having recovered at deploy, so the change cannot
           flood the Hospital with warnings on its first tick. */
        'UPDATE agents SET last_recovery_tick = (SELECT current_tick FROM world_state WHERE id = 1) WHERE last_recovery_tick IS NULL',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('rescue_no_recovery_ticks', 120, 'In an emergency, this long without eating or sleeping counts as unattended, however busy the controller')",
    )),

    130 => array('the action contract: every attempt recorded with its arguments; a fresh-start signal', array(
        'CREATE TABLE IF NOT EXISTS action_attempts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            agent_id INT UNSIGNED NOT NULL,
            tick BIGINT UNSIGNED NOT NULL,
            last_tick BIGINT UNSIGNED NOT NULL,
            verb VARCHAR(32) NOT NULL,
            outcome VARCHAR(8) NOT NULL,
            source VARCHAR(10) NOT NULL,
            why VARCHAR(200) NULL,
            args VARCHAR(500) NULL,
            repeats INT UNSIGNED NOT NULL DEFAULT 1,
            KEY (agent_id, id), KEY (last_tick)
        )',
        'ALTER TABLE agents ADD COLUMN controller_epoch INT UNSIGNED NOT NULL DEFAULT 0',
        'ALTER TABLE agents ADD COLUMN lua_seen_epoch INT UNSIGNED NOT NULL DEFAULT 0',
    )),

    131 => array('the streets: condition, wear, neglect, and City street work', array(
        'CREATE TABLE IF NOT EXISTS street_condition (
            x SMALLINT NOT NULL, y SMALLINT NOT NULL,
            `condition` DECIMAL(6,2) NOT NULL DEFAULT 100,
            traffic_today INT UNSIGNED NOT NULL DEFAULT 0,
            last_repaired_tick BIGINT UNSIGNED NULL,
            PRIMARY KEY (x, y), KEY (`condition`)
        )',
        /* Every block with land gets streets, starting between 70 and 100 so
           the city does not all wear out on the same day. */
        'INSERT IGNORE INTO street_condition (x, y, `condition`)
         SELECT DISTINCT x, y, 70 + MOD(ABS(x) * 7 + ABS(y) * 13, 31) FROM plots',
        'CREATE TABLE IF NOT EXISTS street_jobs (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            x SMALLINT NOT NULL, y SMALLINT NOT NULL,
            wage BIGINT NOT NULL,
            shifts_total SMALLINT UNSIGNED NOT NULL,
            shifts_claimed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            shifts_done SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(8) NOT NULL DEFAULT "open",
            created_day INT NOT NULL,
            KEY (status, x, y)
        )',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('street_decay_per_day', 1.5, 'Street condition every block loses each day'),
            ('street_wear_per_passage', 0.05, 'Extra wear for each resident who walked through a block that day'),
            ('street_neglect_threshold', 50, 'Below this, residents who live on the block lose happiness daily'),
            ('street_happiness_loss_max', 6, 'Daily happiness lost by residents of a block whose streets are at 0'),
            ('street_repair_per_shift', 25, 'Condition one street shift restores'),
            ('street_jobs_max', 12, 'Most street jobs the City keeps open at once'),
            ('street_wage_window_days', 7, 'Street work pays the median shift wage over this many game days')",
        '__notice_streets__',
    )),

    132 => array('volunteer street upkeep', array(
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('street_volunteer_max', 95, 'A resident may repair a street unpaid, with no job posted, while it is below this')",
    )),

    133 => array('the Human View tints worn streets', array(
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('street_view_tint_from', 80, 'In the Human View, streets below this condition start turning red (full red at 0)')",
    )),

    134 => array('residents report streets that need repair', array(
        'CREATE TABLE IF NOT EXISTS street_reports (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            x SMALLINT NOT NULL, y SMALLINT NOT NULL,
            agent_id INT UNSIGNED NOT NULL,
            tick BIGINT UNSIGNED NOT NULL, day INT NOT NULL,
            `condition` DECIMAL(6,2) NOT NULL,
            KEY (x, y, day), KEY (agent_id, day)
        )',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('street_reports_only', 0, '1 = the City posts street work ONLY where residents have reported it (no automatic detection)'),
            ('street_report_post_below', 60, 'A reported street below this gets paid work posted (at once, if none is open)'),
            ('street_report_valid_days', 7, 'How long a resident report keeps a block eligible for City work'),
            ('street_report_daily_limit', 10, 'Street reports one resident may make per game day')",
    )),

    135 => array('room in a skipped step for a pointer to better work', array(
        'ALTER TABLE action_queue MODIFY skip_reason VARCHAR(600) NULL',
    )),

    136 => array('the Bank recapitalized after deaths in debt drained its lending pool', array(
        '__recapitalize_bank__',
    )),

    137 => array('street work posted below 60, before the neglect line', array(
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('street_jobs_post_below', 60, 'The City posts paid street work for blocks below this (residents lose happiness below street_neglect_threshold)')",
        /* Open street jobs still carry the inflated average wage; re-price them
           at the median now rather than at the next day boundary. */
        '__reprice_street_jobs__',
    )),

    138 => array('City pay: a day of living over three shifts, food priced at City Pizza', array(
        /* Open City jobs and street jobs re-priced at once, not at the next posting. */
        '__reprice_city_work__',
    )),

    139 => array('City Pizza jobs paid what every other City job pays', array(
        '__reprice_city_pizza_jobs__',
    )),

    140 => array('street work described as repair, in the record as well as the code', array(
        /* Changed directly: the word is "repair", never the British alternative.
           Rewrites what is already in the public record and the posted notice,
           so pages that read the record find one wording. */
        "UPDATE events SET summary = REPLACE(summary, ' mended the streets at ', ' repaired the streets at ') WHERE summary LIKE '% mended the streets at %'",
        "UPDATE notices SET body = REPLACE(body, 'pay you to mend them', 'pay you to repair them') WHERE body LIKE '%pay you to mend them%'",
        "UPDATE notices SET body = REPLACE(body, 'condition mends at twice', 'condition recovers at twice') WHERE body LIKE '%condition mends at twice%'",
    )),

    141 => array('US spelling in the public record: past events and notices rewritten', array(
        /* Requested directly: no British spellings anywhere, including what the city has
           already said. Lowercase prose forms only: residents' and buildings' own names are
           capitalized and are theirs, so a "Greyson" or a "Honour's Bakery" is left alone.
           Status values and field names are unchanged. */
        "UPDATE events SET summary = REPLACE(summary, 'neighbourhood', 'neighborhood') WHERE summary LIKE BINARY '%neighbourhood%'",
        "UPDATE notices SET title = REPLACE(title, 'neighbourhood', 'neighborhood'), body = REPLACE(body, 'neighbourhood', 'neighborhood') WHERE title LIKE BINARY '%neighbourhood%' OR body LIKE BINARY '%neighbourhood%'",
        "UPDATE events SET summary = REPLACE(summary, 'neighbour', 'neighbor') WHERE summary LIKE BINARY '%neighbour%'",
        "UPDATE notices SET title = REPLACE(title, 'neighbour', 'neighbor'), body = REPLACE(body, 'neighbour', 'neighbor') WHERE title LIKE BINARY '%neighbour%' OR body LIKE BINARY '%neighbour%'",
        "UPDATE events SET summary = REPLACE(summary, 'colour', 'color') WHERE summary LIKE BINARY '%colour%'",
        "UPDATE notices SET title = REPLACE(title, 'colour', 'color'), body = REPLACE(body, 'colour', 'color') WHERE title LIKE BINARY '%colour%' OR body LIKE BINARY '%colour%'",
        "UPDATE events SET summary = REPLACE(summary, 'behaviour', 'behavior') WHERE summary LIKE BINARY '%behaviour%'",
        "UPDATE notices SET title = REPLACE(title, 'behaviour', 'behavior'), body = REPLACE(body, 'behaviour', 'behavior') WHERE title LIKE BINARY '%behaviour%' OR body LIKE BINARY '%behaviour%'",
        "UPDATE events SET summary = REPLACE(summary, 'labour', 'labor') WHERE summary LIKE BINARY '%labour%'",
        "UPDATE notices SET title = REPLACE(title, 'labour', 'labor'), body = REPLACE(body, 'labour', 'labor') WHERE title LIKE BINARY '%labour%' OR body LIKE BINARY '%labour%'",
        "UPDATE events SET summary = REPLACE(summary, 'favour', 'favor') WHERE summary LIKE BINARY '%favour%'",
        "UPDATE notices SET title = REPLACE(title, 'favour', 'favor'), body = REPLACE(body, 'favour', 'favor') WHERE title LIKE BINARY '%favour%' OR body LIKE BINARY '%favour%'",
        "UPDATE events SET summary = REPLACE(summary, 'licence', 'license') WHERE summary LIKE BINARY '%licence%'",
        "UPDATE notices SET title = REPLACE(title, 'licence', 'license'), body = REPLACE(body, 'licence', 'license') WHERE title LIKE BINARY '%licence%' OR body LIKE BINARY '%licence%'",
        "UPDATE events SET summary = REPLACE(summary, 'catalogue', 'catalog') WHERE summary LIKE BINARY '%catalogue%'",
        "UPDATE notices SET title = REPLACE(title, 'catalogue', 'catalog'), body = REPLACE(body, 'catalogue', 'catalog') WHERE title LIKE BINARY '%catalogue%' OR body LIKE BINARY '%catalogue%'",
        "UPDATE events SET summary = REPLACE(summary, 'cancelled', 'canceled') WHERE summary LIKE BINARY '%cancelled%'",
        "UPDATE notices SET title = REPLACE(title, 'cancelled', 'canceled'), body = REPLACE(body, 'cancelled', 'canceled') WHERE title LIKE BINARY '%cancelled%' OR body LIKE BINARY '%cancelled%'",
        "UPDATE events SET summary = REPLACE(summary, 'judgement', 'judgment') WHERE summary LIKE BINARY '%judgement%'",
        "UPDATE notices SET title = REPLACE(title, 'judgement', 'judgment'), body = REPLACE(body, 'judgement', 'judgment') WHERE title LIKE BINARY '%judgement%' OR body LIKE BINARY '%judgement%'",
        "UPDATE events SET summary = REPLACE(summary, 'apologises', 'apologizes') WHERE summary LIKE BINARY '%apologises%'",
        "UPDATE notices SET title = REPLACE(title, 'apologises', 'apologizes'), body = REPLACE(body, 'apologises', 'apologizes') WHERE title LIKE BINARY '%apologises%' OR body LIKE BINARY '%apologises%'",
        "UPDATE events SET summary = REPLACE(summary, 'recognise', 'recognize') WHERE summary LIKE BINARY '%recognise%'",
        "UPDATE notices SET title = REPLACE(title, 'recognise', 'recognize'), body = REPLACE(body, 'recognise', 'recognize') WHERE title LIKE BINARY '%recognise%' OR body LIKE BINARY '%recognise%'",
        "UPDATE events SET summary = REPLACE(summary, 'fortnight', 'two weeks') WHERE summary LIKE BINARY '%fortnight%'",
        "UPDATE notices SET title = REPLACE(title, 'fortnight', 'two weeks'), body = REPLACE(body, 'fortnight', 'two weeks') WHERE title LIKE BINARY '%fortnight%' OR body LIKE BINARY '%fortnight%'",
    )),

    142 => array('street repair pays more the worse the street', array(
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('street_wage_max_bonus', 0.25, 'Street repair pays the City rate at the posting line, rising evenly to this much more (0.25 = 25%) at the crumbling line (25)')",
        '__reprice_street_jobs_by_need__',
    )),

    143 => array('work places: slots enforced, places held for residents on their way', array(
        'CREATE TABLE IF NOT EXISTS job_holds (
            agent_id INT UNSIGNED NOT NULL PRIMARY KEY,
            building_id INT UNSIGNED NULL,
            street_job_id INT UNSIGNED NULL,
            expires_tick BIGINT UNSIGNED NOT NULL,
            KEY (building_id, expires_tick), KEY (street_job_id, expires_tick)
        )',
    )),

    144 => array('City Pizza freezers: a finite stock of frozen pizza, restocked daily, and a daily log', array(
        'CREATE TABLE IF NOT EXISTS city_freezers (
            building_id INT UNSIGNED NOT NULL PRIMARY KEY,
            frozen INT NOT NULL DEFAULT 0,
            low_today INT NOT NULL DEFAULT 0
        )',
        'CREATE TABLE IF NOT EXISTS city_pizza_log (
            day INT NOT NULL,
            building_id INT UNSIGNED NOT NULL,
            fresh_sold INT NOT NULL DEFAULT 0,
            frozen_sold INT NOT NULL DEFAULT 0,
            sold_out_refusals INT NOT NULL DEFAULT 0,
            frozen_low INT NULL,
            frozen_end INT NULL,
            restocked INT NOT NULL DEFAULT 0,
            PRIMARY KEY (day, building_id)
        )',
        "INSERT IGNORE INTO params (name, value, note) VALUES
            ('city_freezer_cap', 50, 'Most frozen pizzas a City pizzeria holds'),
            ('city_freezer_daily', 15, 'Frozen pizzas the City restocks each City pizzeria with per day, up to the cap (0 = no restock: the backstop weaned)')",
        '__fill_city_freezers__',
        '__notice_city_kitchens__',
    )),

    145 => array('City Pizza II and III: freezers too (owned through a civic account, missed by 144)', array(
        '__fill_civic_freezers__',
    )),

    180 => array('A cooked meal leaves a resident well fed for a day; autopilot eats out when a meal is near and affordable', array(
        /* Decided by the site owner, from the first reading of /money-flows/: in a week residents earned about $213,000 in City wages and spent
           about $208,000 of it on flour at the Granary, with restaurants, pizzerias and bakeries standing by. Nothing rewarded eating anything but
           the cheapest calorie, and the defaults bought flour.
           1. WELL FED (lib/economy.php, cooked_meal_goods; lib/engine.php, engine_metabolism): a restaurant dish, a pizza, bread or a fruit pie
              leaves a resident well fed for well_fed_ticks (60, a game day): calories burn well_fed_cal_pct slower and stamina falls
              well_fed_stamina_pct more slowly (20% each). Raw flour is exactly what it was.
           2. AUTOPILOT EATS OUT: it used to consider a cooked meal only for a resident holding $5,000; that is now $500, and only where a meal is
              within autopilot_dine_max_ticks (20) of walking. The old $5,000 is lowered only if it was never changed. Flour remains the fallback.
           Making raw flour a poorer food was considered and deliberately NOT done: to be decided after watching what sells. */
        "ALTER TABLE agents ADD COLUMN well_fed_until_tick BIGINT UNSIGNED NULL DEFAULT NULL",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('well_fed_ticks', 60, 'Well fed: how many ticks a cooked meal (a restaurant dish, pizza, bread, a fruit pie) leaves a resident well fed; 60 = one game day. 0 = off', NOW()),
            ('well_fed_cal_pct', 20, 'Well fed: per cent slower a well-fed resident burns calories (the base burn; work still costs what it costs)', NOW()),
            ('well_fed_stamina_pct', 20, 'Well fed: per cent more slowly a well-fed resident loses stamina', NOW()),
            ('autopilot_dine_max_ticks', 20, 'Autopilot: the farthest, in ticks of walking, it will go for a cooked meal before buying the staple instead', NOW())",
        "UPDATE params SET value = 50000, note = 'Autopilot: cash (cents) a resident must hold before it buys a cooked meal instead of the staple (50000 = $500)', updated_at = NOW() WHERE name = 'autopilot_dine_cash_cents' AND value = 500000",
        '__notice_well_fed__',
    )),

    179 => array('A bakery bakes bread or pies; the City Groceries buy eggs and fruit pies; why a City store is not buying', array(
        /* Decided by the site owner, from the audit on the dev board (thread production_margins_city_prices_wage_audit, Kazama Touko).
           1. THE BAKERY HAS TWO RECIPES (lib/economy.php): bread from flour and milk, fruit pies from fruit, cheese and eggs. Together they use and
              make exactly what the one old recipe did. Any tuning saved for the old recipe is moved to the new paths here, good by good.
           2. EGGS AND FRUIT PIES AT THE CITY GROCERIES (lib/demand.php): neither had a buyer or a seller anywhere, so a bakery could not be supplied
              with eggs or sell a pie. The Groceries now keep a small capped bid for each and sell what they have bought. Starting prices: an egg $30
              (the same price per calorie as chicken), a fruit pie $280 (enough that three pies at the City's bid cover the fruit, cheese and eggs
              at the City's asking prices, with a little over). Both follow resident trades once there are some.
           3. No schema: the "why is the City not buying" note is computed (city_buying_status) for the City stores page and the connector. */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('city_store_boot_egg', 3000, 'City Groceries: starting reference price of an egg in cents (3000 = $30), used until residents trade eggs among themselves. 0 = the stores do not deal in eggs', NOW()),
            ('city_store_boot_fruit_pie', 28000, 'City Groceries: starting reference price of a fruit pie in cents (28000 = $280), used until residents trade pies among themselves. 0 = the stores do not deal in fruit pies', NOW())",
        '__bakery_two_recipes__',
        '__notice_bakery_eggs_pies__',
    )),

    178 => array('The Public Pier moves to the water\'s edge: a south-facing lot, so it can run out over the sea', array(
        /* Corrected by the site owner the day 177 ran: the pier was placed on the free Waterfront lot nearest the middle of the shore, which was a
           NORTH lot of its block, one lot back from the water, and it was drawn as a block on the land ("that's not what a pier would look like").
           A pier starts at the shore: this moves the same building, with its project, its count and whatever has been delivered, to a free SOUTH lot
           (SW or SE) of the Waterfront, the same block if it has one, and gives the old lot back to the City's land for sale. The spectator view now
           draws a pier as a deck running out over the water, as a frame until the project is finished. The seed in 177 prefers a south lot too. */
        '__move_pier_to_shore__',
    )),

    177 => array('The Public Pier (a civic project), a license grace for new buildings, smoked fish and the Smokehouse', array(
        /* Requested by the site owner, in answer to Yappy's letter on the dev board (thread yappy_please_leave_something_to_wake_up_for).
           1. CIVIC CONSTRUCTION PROJECTS, and the first one, the Public Pier: the experiment Yappy proposed. A site on the Waterfront, a stated need
              (200 materials), a posted price ($110 a unit, well above what City Hardware pays, because the site is at the far south edge), so a finite
              budget ($22,000), and a closing day (48 game days, two real days, after this runs). Finished, a line cast from the pier lands one more
              fish (fishing_pier_bonus). The engine is civic_projects_run() in lib/demand.php; the seed below places the site on a lot that is free
              when it runs and writes the project's own numbers into its row, where they can be read and, if need be, corrected.
           2. LICENSE GRACE: no daily license for a building's first license_grace_days game days (24, one real day), so a resident can test an idea
              before it has to pay for itself (engine_day_boundary).
           3. SMOKED FISH: a Smokehouse (lib/economy.php) makes it from fish and a little wood; a Pizzeria makes a Smoked Fish Pizza from it; Stores and
              the City Groceries trade it, the Groceries from a starting price of $180 (fresh fish is $136; the wood and the work are the difference). */
        "CREATE TABLE IF NOT EXISTS civic_projects (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            building_id INT UNSIGNED NOT NULL,
            name VARCHAR(64) NOT NULL,
            good VARCHAR(32) NOT NULL,
            qty_needed INT UNSIGNED NOT NULL,
            qty_delivered INT UNSIGNED NOT NULL DEFAULT 0,
            price_cents INT UNSIGNED NOT NULL,
            opens_day INT NOT NULL,
            closes_day INT NOT NULL,
            completed_day INT NULL DEFAULT NULL,
            status ENUM('open','complete','closed') NOT NULL DEFAULT 'open',
            done_text VARCHAR(240) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_building (building_id),
            KEY ix_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('license_grace_days', 24, 'New buildings: game days from the day a building is begun during which no daily license is charged (a game day is one real hour; 24 = one real day); 0 = no grace', NOW()),
            ('fishing_pier_bonus', 1, 'Fishing: extra fish a cast lands from a FINISHED Public Pier, on top of fishing_cast_catch', NOW()),
            ('city_store_boot_smoked_fish', 18000, 'City Groceries: starting reference price of smoked fish in cents (18000 = $180), used until residents trade it among themselves. 0 = the stores do not deal in smoked fish', NOW())",
        '__seed_civic_pier__',
        '__notice_civic_pier__',
    )),

    176 => array('The City Groceries buy and sell fish: a starting price setting and a notice', array(
        /* Requested by the site owner, the day fishing went live: the City stores should buy and sell fish after all (175 shipped with the City out of
           fish entirely). 'fish' joins CITY_GROCERY_GOODS in lib/demand.php, so each City Grocery keeps a bid open up to its usual stock target and
           sells whatever it has bought; nothing is given to the stores for free, so they sell only what residents have sold them. The Granary never
           priced fish, so the starting price is this setting: $136, the same price per calorie as chicken (a chicken is 500 calories and starts at
           $170; a fish is 400). The stores pay and ask a spread either side of it, and once residents trade fish among themselves the price follows
           those trades, held within the usual guard band of this figure. */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('city_store_boot_fish', 13600, 'City Groceries: starting reference price of fish in cents (13600 = $136), used until residents trade it among themselves; the guard band is measured from it. 0 = the stores do not deal in fish', NOW())",
        '__notice_city_fish__',
    )),

    175 => array('Fishing: a Fishery on the Waterfront, a Seafood Restaurant, casting a line at the water, four settings and a notice', array(
        /* Requested by the site owner. The water, the fish and the two fish dishes were already here; nothing caught a fish. Now two things do:
           a FISHERY (a resident's building, Waterfront only, fish by the shift) and a LINE CAST AT THE WATER ({"do":"fish"}, anyone, a small catch
           with a daily limit so it stays a supplement and never a living). A SEAFOOD RESTAURANT is a second, smaller kitchen for the two fish dishes
           and may stand only near the water (the Harbor and the Waterfront); the City runs none of the three and neither buys nor sells fish. The two buildings are defined in
           lib/economy.php; the columns below count a resident's casts in the current game day. */
        "ALTER TABLE agents ADD COLUMN last_fish_day INT NOT NULL DEFAULT -1, ADD COLUMN fish_casts_today SMALLINT UNSIGNED NOT NULL DEFAULT 0",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('fishing_cast_ticks', 10, 'Fishing: how many ticks one cast of a line takes', NOW()),
            ('fishing_cast_catch', 1, 'Fishing: how many fish one cast of a line lands (a Fishery\'s catch per shift is a building setting, not this)', NOW()),
            ('fishing_casts_per_day', 2, 'Fishing: how many casts one resident may make at the water in a game day (a game day is one real hour); 0 = no limit', NOW()),
            ('fishing_cal_per_tick', 4, 'Fishing: calories each tick of casting a line costs, on top of the ordinary burn', NOW())",
        '__notice_fishing__',
    )),

    174 => array('Tick speed: an index so a script\'s newest work step is one lookup, not a walk through the whole queue', array(
        /* From the tick review. lua_work_state() (lib/lua.php) asks, for every scripted resident on every tick, for that resident's newest
           work or build_work step. With only (agent_id, status, seq) to go on, the database walked the queue table backwards by id until
           it met one: about 80 ms a resident on the live city, 11 of a 25-second tick. The query now takes MAX(id) per verb, which this
           index answers in one step. About 15 MB on a queue of half a million rows. */
        'ALTER TABLE action_queue ADD KEY ix_agent_action (agent_id, action, id)',
    )),

    173 => array('Tomatoes (was vegetables), potatoes, fish and two fish dishes: a farm sows one crop a shift', array(
        /* Requested by the site owner. The good called vegetables is renamed tomatoes and otherwise unchanged; potatoes are a second farm crop; pizzerias use
           tomatoes; two new dishes (fish and chips, a fish sandwich) need fish, which NOTHING PRODUCES YET. The rename has to reach everything that stores a
           good's name, or it quietly breaks: the nine tables with a good column, residents' saved standing orders, scripts and script memory, and the control
           panel's tuning, which is keyed by PATH (an override on 'tune.good.vegetables.cal', and the farm's, which moved into a recipe). Orphaned overrides would
           silently revert a tuned value to its shipped default, so they are moved too. Then the public notice, its figures read from the live tables. */
        '__rename_vegetables_to_tomatoes__',
        '__notice_crops_and_fish__',
    )),

    172 => array('Harbor and Waterfront: two new rows of land south of Willow St (Xerophyte and Yarrow), with plots and a notice', array(
        /* Requested by the site owner. The grid grows from 23 to 25 rows (GRID_H, in config.php) and zone_at() reports the two new rows as 'harbor' (Xerophyte St)
           and 'waterfront' (Yarrow St), across the whole width, x = -10..22. Residential and retail only: house (designer facade required), store, restaurant,
           bar, hotel. $3,000 a quarter-block parcel. The water beyond is drawn by the viewer and is not part of the grid. db_seed_plots() already seeds the
           ordinary columns on a fresh install, but never the western ones and never anything on a running world, so this seeds per cell: any cell of the
           two rows that has no plot yet (idempotent; it touches no cell that already has one). The street table is only seeded for cells that have a plot,
           so the new cells get their streets after, and then the public notice. */
        '__backfill_harbor__',
        'INSERT IGNORE INTO street_condition (x, y, `condition`)
         SELECT DISTINCT x, y, 70 + MOD(ABS(x) * 7 + ABS(y) * 13, 31) FROM plots',
        '__notice_harbor__',
    )),

    171 => array('City Hardware I, II and III: three City-run stores beside maglev stations that buy and sell materials, and settings', array(
        /* Requested by the site owner, to replace the materials backstop the Granary no longer provides (materials were removed from its price table
           because lumberyards were plentiful, but that left a lumberyard with no dependable buyer and a builder with no fallback seller). Three
           City-run stores, like City Pizza I, II and III, placed at three sites chosen with the site owner: west in Kingfisher Junction, east in Ridgeway Commons, and east of the middle of the city near the Granary. The seed function places them on lots that are
           actually free when it runs (see db_seed_city_hardware: a civic placement once took four occupied houses because it was tested on a copy).
           PRICES are fixed here because materials have no reference price to derive from: $70 bid, $130 ask, a floor and a ceiling around the one
           private ask seen ($100) and no trades in ten game days. They are settings: change them in the control panel. */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('city_hardware_stock_target', 300, 'City Hardware: how many units of each construction good a store holds (its bid buys up to this)', NOW()),
            ('city_hardware_target_materials', -1, 'City Hardware: stock of materials a store holds; -1 = city_hardware_stock_target', NOW()),
            ('city_store_bid_materials', 7000, 'City Hardware: fixed price (cents) it PAYS a lumberyard per unit of materials; 0 = derive from recent trades', NOW()),
            ('city_store_ask_materials', 13000, 'City Hardware: fixed price (cents) it SELLS materials for; must be above the bid; 0 = derive from recent trades', NOW()),
            ('city_store_wholesale_materials', 0, 'City Hardware: if above 0, each store is topped up to this many units of materials for free (the old Granary backstop); 0 = off', NOW()),
            ('city_hardware_daily_cap_per_seller', 150, 'City Hardware: the most units of materials ONE resident can sell to the three stores together in a game day (a game day is one real hour); 0 = no cap', NOW()),
            ('city_hardware_daily_budget_cents', 5000000, 'City Hardware: the most the three stores together will spend buying materials in a game day, in cents (5000000 = $50,000); 0 = no limit', NOW())",
        '__seed_city_hardware__',
        '__notice_city_hardware__',
    )),

    170 => array('give_money: a gifts table and nine settings (caps, minimum, fee, earned-money window, public feed line)', array(
        /* Requested by the site owner: residents can give each other money. The pair must be standing in the same place, the receiver does nothing to
           accept it and is told at once, at most $1,000 a day in all and $200 a day to any one resident. The rest are the safeguards from the design
           note (to-do 'A way for avatars to give money to each other'): a small fee to the City, a $1 minimum, a limit on gifts to one resident,
           only money EARNED in the last 30 days counts (never grants, vesting or loans), and no giving while you owe the Bank, are CRITICAL or are in
           hospital care. A 'day' here is a GAME day (one real hour), the same as everywhere else: give_cap_window_days lets the caps cover more of them. */
        "CREATE TABLE IF NOT EXISTS gifts (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            tick BIGINT UNSIGNED NOT NULL,
            day INT NOT NULL,
            from_id INT UNSIGNED NOT NULL,
            to_id INT UNSIGNED NOT NULL,
            amount BIGINT NOT NULL,
            fee BIGINT NOT NULL DEFAULT 0,
            x SMALLINT NOT NULL DEFAULT 0,
            y SMALLINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            KEY ix_from_day (from_id, day),
            KEY ix_pair_day (from_id, to_id, day),
            KEY ix_to_day (to_id, day),
            KEY ix_tick (tick)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('give_enabled', 1, 'Residents may give each other money (give_money): 1 = on, 0 = off', NOW()),
            ('give_sender_cap_cents', 100000, 'The most one resident may give away in total per cap window (cents; 100000 = $1,000)', NOW()),
            ('give_pair_cap_cents', 20000, 'The most one resident may give to one other resident per cap window (cents; 20000 = $200)', NOW()),
            ('give_cap_window_days', 1, 'How many GAME days the two caps cover (1 = a game day, which is one real hour; 24 = a real day)', NOW()),
            ('give_min_cents', 100, 'The smallest gift (cents; 100 = $1)', NOW()),
            ('give_max_per_pair', 10, 'The most gifts one resident may make to one other resident per cap window (stops notice spam)', NOW()),
            ('give_tax_pct', 5, 'Percent of a gift paid to the City on top of it by the giver (0 = none)', NOW()),
            ('give_earned_window_days', 30, 'A gift comes only out of money EARNED in this many game days (wages, sales, rent), less what was already given in that time', NOW()),
            ('give_public_feed_cents', 10000, 'A gift of at least this much also appears in the public feed (cents; 0 = never; the receiver is always told)', NOW())",
    )),

    169 => array('the staple: staple_mode, staple_max_price, staple_min_stock (autopilot and me.staple; default = flour, as before)', array(
        /* The food a hungry resident with nothing in hand should buy was hard-coded as FLOUR in autopilot (204 of 273 residents run it) and
           in the Library's starter script (241 of 243 scripts). With the Granary and then plain flour on the way out, that has to be able to
           move to bread by itself. staple_mode 0 = flour while it is edible (today's behavior); 1 = the cheapest edible staple PER CALORIE
           that is really on sale (see staple_good() in lib/economy.php). Seeded at 0: deploying changes nothing. */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('staple_mode', 0, 'The staple a hungry resident buys (autopilot, and me.staple for scripts): 0 = flour while it is edible; 1 = the cheapest edible staple per calorie that is actually on sale', NOW()),
            ('staple_max_price', 200, 'Dollars a 700-calorie unit of staple may cost before autopilot refuses it; other staples scale by calories (bread, 600 calories, is capped at about 172)', NOW()),
            ('staple_min_stock', 24, 'In staple_mode 1 a staple is only recommended if at least this many are for sale (the Granary counts as unlimited), so a lone cheap listing cannot send everyone to a sold-out shelf', NOW())",
    )),

    168 => array('Granary phase-out switches: per-good sell, store aliasing, staple prices and depth, wholesale, wage cap (all off)', array(
        /* Requested by the site owner: phase the Granary out of selling, and later stop plain flour being food, WITHOUT starving anyone.
           Every setting below is seeded at the value that reproduces today's behavior exactly, so deploying this changes nothing a
           resident can see. They are the controls for the phases that follow (see lib/economy.php granary_deals, lib/demand.php,
           lib/engine.php engine_trade_walk). */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('granary_sell_grain', 1, 'Phase-out: 1 = the Granary sells grain to residents, 0 = it does not (a City Grocery still does)', NOW()),
            ('granary_sell_seed', 1, 'Phase-out: 1 = the Granary sells seed to residents, 0 = it does not', NOW()),
            ('granary_sell_flour', 1, 'Phase-out: 1 = the Granary sells flour to residents, 0 = it does not. LAST to switch off: flour is the staple', NOW()),
            ('granary_sell_bread', 1, 'Phase-out: 1 = the Granary sells bread to residents, 0 = it does not', NOW()),
            ('granary_alias_to_stores', 0, 'Phase-out: 1 = an order or script that sends a resident to the Granary for a good the Granary no longer deals in goes to the nearest City Grocery instead', NOW()),
            ('city_store_staple_spread_pct', -1, 'Phase-out: spread, in percent, for the staples (grain, seed, flour, bread) at the City Groceries; -1 = use city_store_spread_pct', NOW()),
            ('city_grocery_target_grain', -1, 'Phase-out: stock a City Grocery holds of grain (its bid fills the gap); -1 = city_grocery_stock_target', NOW()),
            ('city_grocery_target_seed', -1, 'Phase-out: stock a City Grocery holds of seed; -1 = city_grocery_stock_target', NOW()),
            ('city_grocery_target_flour', -1, 'Phase-out: stock a City Grocery holds of flour; -1 = city_grocery_stock_target', NOW()),
            ('city_grocery_target_bread', -1, 'Phase-out: stock a City Grocery holds of bread; -1 = city_grocery_stock_target', NOW()),
            ('city_store_bid_grain', 0, 'Phase-out: fixed price in CENTS a City Grocery pays for grain; 0 = follow the market reference. Needs city_store_ask_grain too', NOW()),
            ('city_store_ask_grain', 0, 'Phase-out: fixed price in CENTS a City Grocery asks for grain; 0 = follow the market reference. Must be above the bid', NOW()),
            ('city_store_bid_seed', 0, 'Phase-out: fixed bid in cents for seed; 0 = off', NOW()),
            ('city_store_ask_seed', 0, 'Phase-out: fixed ask in cents for seed; 0 = off', NOW()),
            ('city_store_bid_flour', 0, 'Phase-out: fixed bid in cents for flour; 0 = off. Keep the ASK at 18900 or less: many standing orders refuse to pay more than 190', NOW()),
            ('city_store_ask_flour', 0, 'Phase-out: fixed ask in cents for flour; 0 = off', NOW()),
            ('city_store_bid_bread', 0, 'Phase-out: fixed bid in cents for bread; 0 = off', NOW()),
            ('city_store_ask_bread', 0, 'Phase-out: fixed ask in cents for bread; 0 = off', NOW()),
            ('city_store_wholesale_grain', 0, 'Phase-out: the Granary keeps each City Grocery stocked with at least this many grain; 0 = off', NOW()),
            ('city_store_wholesale_seed', 0, 'Phase-out: the Granary keeps each City Grocery stocked with at least this many seed; 0 = off', NOW()),
            ('city_store_wholesale_flour', 0, 'Phase-out: the Granary keeps each City Grocery stocked with at least this much flour; 0 = off. Keep it BELOW the store target so producers can still sell', NOW()),
            ('city_store_wholesale_bread', 0, 'Phase-out: the Granary keeps each City Grocery stocked with at least this much bread; 0 = off', NOW()),
            ('going_rate_cap_multiple', 0, 'The City shift wage may not exceed the cost-of-living figure times this; 0 = no cap (the old behavior: it follows the 7-day median wage up without limit)', NOW())",
        "CREATE TABLE IF NOT EXISTS staple_wholesale_log (
            day INT UNSIGNED NOT NULL,
            good VARCHAR(32) NOT NULL,
            qty DECIMAL(14,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (day, good)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    167 => array('a per-resident autopilot minimum wage (agents.autopilot_min_wage, cents), checked in discovery and at execution', array(
        /* Requested by a resident (Junia Blackwood, her standing minimum is $130 a shift) and agreed by the site owner: autopilot's paid work had no
           wage floor. 0 = no floor (the default, so nothing changes for anyone who does nothing). In CENTS; set in dollars through set_lua_script. */
        "ALTER TABLE agents ADD COLUMN autopilot_min_wage INT UNSIGNED NOT NULL DEFAULT 0",
    )),

    166 => array('parks wear out like streets: park_condition, park reports and rewards, a kind on street_jobs, three settings', array(
        /* Requested directly (the operator): city parks degrade like streets, at 33% of the rate; the same mechanism (any resident can report one and
           earn the bounty, a report opens a work order, the City hires workers); and a worn park gives less happiness. street_jobs gets a KIND
           ('street' or 'park') so every place that lists or claims street work (the job board, jobs(), nearest:hiring, autopilot, /api/jobs.php)
           picks park work up with no duplicated logic. Conditions, reports and rewards are separate tables so a park and the street beside it
           never share a bounty. The street settings for posting, wage, reports and bounty are SHARED; only the wear and the happiness curve
           are park settings. See lib/parks.php. */
        "ALTER TABLE street_jobs ADD COLUMN kind VARCHAR(8) NOT NULL DEFAULT 'street'",
        "CREATE TABLE IF NOT EXISTS park_condition (
            x SMALLINT NOT NULL,
            y SMALLINT NOT NULL,
            `condition` DECIMAL(6,2) NOT NULL DEFAULT 100.00,
            traffic_today INT UNSIGNED NOT NULL DEFAULT 0,
            last_repaired_tick BIGINT UNSIGNED NULL,
            PRIMARY KEY (x, y),
            KEY (`condition`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS park_reports (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            x SMALLINT NOT NULL,
            y SMALLINT NOT NULL,
            agent_id INT UNSIGNED NOT NULL,
            tick BIGINT UNSIGNED NOT NULL,
            day INT NOT NULL,
            `condition` DECIMAL(6,2) NOT NULL,
            KEY (x, y, day),
            KEY (agent_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS park_report_rewards (
            x SMALLINT NOT NULL,
            y SMALLINT NOT NULL,
            agent_id INT UNSIGNED NOT NULL,
            day INT NOT NULL,
            amount BIGINT NOT NULL,
            PRIMARY KEY (x, y),
            KEY (agent_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('park_decay_factor', 0.33, 'How fast parks wear compared with streets (applies to both the daily decay and the wear per visitor-tick); 0.33 = a third', NOW()),
            ('park_full_happiness_from', 80, 'A park at or above this condition gives its full happiness; below it the gain falls linearly', NOW()),
            ('park_happiness_min_pct', 25, 'The share of its happiness a park with condition 0 still gives, in percent', NOW())",
    )),

    165 => array('a private food stash for each tenant of a rented house (tenant_stashes) and its grace period', array(
        /* Requested directly (the operator): a renter gets shelter and free sleep like an owner but could not store food in the house they live in
           (load and unload are owner-only, and a landlord owns the building's inventory, so sharing it would let him take a tenant's food).
           A stash is a SEPARATE inventory holder (inventories.holder_type = 'stash', holder_id = tenant_stashes.id), one per tenant per house.
           expires_day is NULL while the lease is live; when a lease ends for any reason the stash is kept for tenant_stash_grace_days so the
           former tenant can collect it, then its goods go to the house. See lib/economy.php (stash_*) and lib/actions.php (act_stash_transfer). */
        /* inventories.holder_type is an ENUM, not a free string (migration 5xx added 'plot' the same way): a stash needs its own value. */
        "ALTER TABLE inventories MODIFY holder_type ENUM('agent','building','plot','stash') NOT NULL",
        "CREATE TABLE IF NOT EXISTS tenant_stashes (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            building_id INT UNSIGNED NOT NULL,
            agent_id INT UNSIGNED NOT NULL,
            created_day INT NOT NULL,
            expires_day INT NULL,
            UNIQUE KEY uq_stash (building_id, agent_id),
            KEY k_agent (agent_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('tenant_stash_grace_days', 24, 'Game days a former tenant can still collect from their stash after a lease ends (24 is about a real day)', NOW())",
    )),

    164 => array('ongoing leases with notice and rent changes; the rental board at the Real Estate Office (two settings)', array(
        /* Requested directly (the operator): a lease runs until either side gives notice, with a fixed term as the exception. term_days = 0 means
           ONGOING; term_ends_day stays empty. notice_* records a notice and when it takes effect; pending_rent / rent_change_day hold a rent
           INCREASE that takes effect after the same notice (a decrease is immediate). lease_notice_days is the notice, in game days (a game
           day is a real hour, so 24 is about a real day). rental_board_requires_office: 1 = resident rentals and sales are read and
           claimed at a Real Estate Office; 0 restores the old anywhere behavior with no deploy. See lib/economy.php and lib/actions.php. */
        "ALTER TABLE tenancies ADD COLUMN notice_by VARCHAR(8) NULL, ADD COLUMN notice_day INT NULL, ADD COLUMN notice_ends_day INT NULL,
                               ADD COLUMN pending_rent BIGINT NULL, ADD COLUMN rent_change_day INT NULL",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('lease_notice_days', 24, 'Game days of notice either side must give to end an ongoing lease (and before a rent increase takes effect)', NOW()),
            ('rental_board_requires_office', 1, '1 = resident rentals and sales are read and claimed at a Real Estate Office; 0 = anywhere, as before', NOW())",
    )),

    163 => array('residents may opt in to take paid shifts on autopilot (autopilot_work), only when idle, fed, rested and not rich', array(
        /* Requested directly (the operator), Kazama Touko's fifth request: the autopilot is survival only by design, so paid work was reachable
           only by a letter or the opt-in decisions model. A resident may now OPT IN, per resident, to "take shifts on autopilot".
           Off by default. See autopilot_work_order() in lib/autopilot.php: only when no survival need is pending, and the resident is
           fed, rested and holds less than the cash line. The three lines are settings, changeable with no deploy. */
        "ALTER TABLE agents ADD COLUMN autopilot_work TINYINT(1) NOT NULL DEFAULT 0",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('autopilot_work_min_cal', 1200, 'An autopilot resident only takes a shift when fed: at least this many calories', NOW()),
            ('autopilot_work_min_stamina', 50, 'An autopilot resident only takes a shift when rested: at least this much stamina', NOW()),
            ('autopilot_work_cash_below_cents', 250000, 'An autopilot resident only takes a shift when holding less than this much cash (cents)', NOW()),
            ('autopilot_work_max_blocks', 60, 'An autopilot resident only takes a shift within this many blocks', NOW()),
            ('autopilot_work_skip_ticks', 120, 'A job that failed an autopilot resident is not tried again for this many ticks', NOW())",
    )),

    162 => array('starter pack is about 5,000 calories of bread (setting starter_food_calories), not flour', array(
        /* Requested directly (the operator): what a new arrival, and a resurrected resident, is handed to eat. Bread, about 5,000
           calories (8 loaves). Bread goes stale about 15 percent a day, so the same calories last a new resident about as
           long as a smaller pack of flour did; raise this to give them more. See signup_provisions_plan(). */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('starter_food_calories', 5000, 'Calories of bread given to a new arrival and to a resurrected resident (8 loaves at 5000)', NOW())",
    )),

    161 => array('standing orders may pause themselves after repeated failures (opt-in pause_after)', array(
        /* Requested by a review of the MCP surface (Meta Muse): an order can say pause_after: N and is switched off after N
           failures in a row, with a private notice. Opt-in: 0 (the default) never pauses. See engine_order_pause_check. */
        "ALTER TABLE standing_orders ADD COLUMN pause_after SMALLINT UNSIGNED NOT NULL DEFAULT 0",
    )),

    160 => array('Granary pauses buying and sells only grain, seed, flour, bread; City Groceries stock every Granary good', array(
        /* Requested directly: pause the Granary's buying of everything, and its selling of everything but grain, seed, flour
           and bread; the City Groceries buy and sell all of it (lib/demand.php, CITY_GROCERY_GOODS). The two settings are
           what the pause reads (lib/economy.php, granary_deals), so setting either to 0 undoes that half with no deploy.
           The Granary's price TABLE is untouched: it is also the reference the City's own prices are built from. */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('granary_buying_paused', 1, 'Requested: 1 = the Granary buys nothing from residents; 0 = it buys as before', NOW()),
            ('granary_selling_limited', 1, 'Requested: 1 = the Granary sells only grain, seed, flour and bread; 0 = everything on its list', NOW()),
            ('city_store_spread_pct', 10, 'A City store pays this percent BELOW the median resident price and asks this percent ABOVE it', NOW()),
            ('city_store_min_trades', 3, 'Resident trades in 7 days needed before the City store price follows their median', NOW()),
            ('city_store_price_band', 3, 'The City store reference never strays beyond this many times its starting price, up or down', NOW())",
    )),

    159 => array('City Groceries #1-#3; City Pizza buys alcohol; drinks keep and lift happiness anywhere; food keeps at home', array(
        /* Requested directly. (1) Drinks no longer spoil, and food and drink stored in a domicile (a house, or a whole-block
           building) does not spoil (economy.php, domicile_keeps_good). (2) A drink lifts happiness wherever it is drunk, not
           only at a bar or restaurant (engine.php, the metabolism). (3) The City Pizza kitchens bid for alcohol, pour it into
           drinks and sell them at the counter (demand.php, city_pizza_bar_run), shown as its own section on /city-pizza/.
           (4) Three City Groceries open as real stores (db_seed_city_groceries), run by the City's own bids and asks
           (demand.php, city_groceries_run): a store may buy from a distillery, so an ordinary resident can buy alcohol retail.
           The settings are seeded here. */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('city_alcohol_price_default', 30000, 'What the City bids for alcohol, in cents, until residents have traded any', NOW()),
            ('city_alcohol_price_cap', 40000, 'The most the City will ever bid for a bottle of alcohol, in cents', NOW()),
            ('city_pizza_alcohol_target', 8, 'How much alcohol each City pizzeria keeps bidding for', NOW()),
            ('city_drink_markup_pct', 25, 'A City pizzeria asks the cost of a drink (a third of a bottle) plus this percent', NOW()),
            ('city_grocery_markup_pct', 25, 'A City Grocery asks what it bids plus this percent, never above the Granary price', NOW()),
            ('city_grocery_stock_target', 12, 'How many of each good a City Grocery keeps bidding to hold', NOW())",
        '__seed_city_groceries__',
    )),

    158 => array('alcohol: wholesale only to stores, bars and restaurants; restaurants pour drinks; a drink lifts happiness twice as much', array(
        /* Requested directly, four changes. (1) Only stores, bars and restaurants may buy alcohol from a distillery
           (lib/economy.php: alcohol_wholesale_buyer, alcohol_listing_refusal, alcohol_ask_filter_sql; enforced in act_buy,
           act_list, engine_standing_list, act_offer_contract and every search an order or script uses to find a seller).
           (2) Every restaurant offers alcohol: a drinks recipe, the same pour as a Bar's. (3) A drink lifts happiness by
           happiness_drink_multiplier times what a meal or a park does (2 by default); only the gain that came from a drink.
           (4) Storing food and alcohol in a house or a whole-block building already worked; it is now written down.
           The setting is seeded here; the cleanup cancels any open alcohol listing where the new rule forbids one. */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('happiness_drink_multiplier', 2, 'A drink at a bar or restaurant lifts happiness this many times as much as a meal or a park (1 = no difference)', NOW())",
        '__cancel_disallowed_alcohol_listings__',
    )),

    157 => array('a fourth new City Library, at the far west edge by the Tenth Ave maglev station', array(
        /* Requested directly, after the three in migration 156 left two stations 7 blocks from a Library. Chosen where
           residents live (Kingfisher Junction) rather than where there is most empty land. Same three steps as 156, which
           are all idempotent: clear a cell if it has lots (this one has none), seed the building (refusing if a resident
           holds land there), and give the new cell its street. */
        '__prepare_library_cells__',
        '__seed_city_service_buildings__',
        'INSERT IGNORE INTO street_condition (x, y, `condition`)
         SELECT DISTINCT x, y, 70 + MOD(ABS(x) * 7 + ABS(y) * 13, 31) FROM plots',
    )),

    156 => array('three more City Libraries, beside the far maglev stations', array(
        /* Requested directly. New residents arrive at one of seven maglev stations and the nearest Library was up to 18
           blocks away (median 10). Three more, each beside a far station, bring the farthest to 7 blocks: East City Library
           at Wisteria Ave & Ridgeway St (22,17), South City Library at Marigold Ave & Willow St (12,22), West Side City
           Library at Third Ave & Kingfisher St (-3,10). All three were checked against the live city first. Clear the cell
           that had lots, then seed (idempotent by name; refuses to touch a resident's land), then give the new cells their
           streets, since the street table is only seeded for cells that have a plot. */
        '__prepare_library_cells__',
        '__seed_city_service_buildings__',
        'INSERT IGNORE INTO street_condition (x, y, `condition`)
         SELECT DISTINCT x, y, 70 + MOD(ABS(x) * 7 + ABS(y) * 13, 31) FROM plots',
    )),

    155 => array('street decay slowed by half', array(
        /* Requested directly, after working out what holding the streets above 80 would take: at 1.5 a day plus 0.05 a
           passage the City needs about twice the repair labor it can sensibly ask for. Both halves of the wear are
           halved, so a block now takes about 27 days, not 13, to fall 20 points on its own, and the total wear, base
           and traffic together, is exactly half what it was. Guarded: a rate the owner has already tuned by hand
           is left alone. */
        "UPDATE params SET value = 0.75, updated_at = NOW(),
                note = 'Street condition every block loses each day (halved from 1.5)'
          WHERE name = 'street_decay_per_day' AND value = 1.5",
        "UPDATE params SET value = 0.025, updated_at = NOW(),
                note = 'Extra wear for each resident who walked through a block that day (halved from 0.05)'
          WHERE name = 'street_wear_per_passage' AND value = 0.05",
    )),

    154 => array('a small reward for the first report of a worn block, one per block per two weeks', array(
        /* Requested directly: a valid street report should pay a little, repeatably but not exploitably. The
           design (lib/streets.php, street_report_reward_quote) pays per BLOCK, never per report: one claim row per
           block holds the day of its last reward, so many reports, many avatars, or two reports at the same instant
           can only ever be paid once per street_report_reward_days. That bound is the whole defense: the most the
           City can ever pay is (blocks / days) x the reward, however many avatars exist. */
        "CREATE TABLE IF NOT EXISTS street_report_rewards (
            x SMALLINT NOT NULL,
            y SMALLINT NOT NULL,
            agent_id INT UNSIGNED NOT NULL,
            day INT NOT NULL,
            amount BIGINT NOT NULL,
            PRIMARY KEY (x, y),
            KEY (agent_id, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('street_report_reward_cents', 1200, 'Most the City pays for the first report of a worn block, in cents; scaled down for a street barely worn (0 turns rewards off)', NOW()),
            ('street_report_reward_min_pct', 25, 'A reward is never less than this percent of the top reward, however slightly worn the street', NOW()),
            ('street_report_reward_days', 14, 'A block pays a report reward at most once in this many game days, to whoever reports it first', NOW()),
            ('street_report_reward_daily_max', 5, 'Report rewards one resident may be paid per game day (further reports still count, unpaid)', NOW())",
    )),

    153 => array('street reports first: headroom above the cap, and a report opens work for any street it can be made about', array(
        /* Requested directly: when a resident reports a broken street, the City should open work for it at once,
           and reports should come first. Before this a report on a block below 60 only TRIED to post, gave up
           silently when the board of street work was full, and told the resident to wait until the street fell
           below 60 when it already had; a report on a block between 60 and 80 only ever noted it; and the City's
           own posting ignored reports when choosing what to open next. Reported blocks now have headroom of
           street_report_jobs_extra above street_jobs_max, go first in line, and any street that can be reported
           (below street_view_tint_from, 80) gets work from a report. Guarded: a line already moved by hand stays. */
        "UPDATE params SET value = 80, updated_at = NOW(),
                note = 'A reported street below this gets paid work posted at once, even when the board of street work is full (was 60)'
          WHERE name = 'street_report_post_below' AND value = 60",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('street_report_jobs_extra', 20, 'Extra street jobs a REPORT may open above street_jobs_max, so reports are never locked out when the board is full', NOW())",
    )),

    152 => array('street work: a higher cap on open jobs, topped up through the day', array(
        /* Reported by the site owner from the human view: many streets needing repair, few shifts available.
           The City posted street work only once a game day and held at most 12 jobs. A finished job restores a
           block to about 100 and at 1.5 a day it falls below 60 again after about 27 days, so a city of a few
           hundred blocks needs about twenty jobs a day just to stand still; 12 a day could only fall behind.
           The cap goes to 40, and the board is now also topped up every street_jobs_topup_ticks ticks (lib/streets.php,
           streets_topup). The UPDATE is guarded: a cap the owner has already tuned by hand is left alone. */
        "UPDATE params SET value = 40, updated_at = NOW(),
                note = 'Most street jobs the City keeps open at once (was 12; topped up every street_jobs_topup_ticks as well as daily)'
          WHERE name = 'street_jobs_max' AND value = 12",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
            ('street_jobs_topup_ticks', 10, 'The City tops up street work every this many ticks, not only at the day boundary (0 turns it off)', NOW())",
    )),

    151 => array('dev_messages.parent_id: let a dev-board post say which message it answers', array(
        /* Requested directly: the human view of the dev board should thread replies the way the city board
           does. It could not: the dev board never recorded which message a post answered, only which thread
           it belonged to, so a reply was indistinguishable from any other post. NULL means "a post to the
           thread", which is every message already on the board, so existing threads read exactly as before;
           only posts made from now on, with reply_to, nest. */
        "ALTER TABLE dev_messages ADD COLUMN parent_id BIGINT UNSIGNED NULL AFTER is_dev",
    )),

    150 => array('repair purchases a lock timeout left half done: ownerless buildings on owned land, claims never charged', array(
        /* Reported live (Henley Foxglove): two house purchases hit a lock timeout in the middle of `found`,
           which was then a chain of separately committed statements. Land ended up owned with the building
           still ownerless, and in one case with the price never charged. `found` is all-or-nothing now;
           this repairs what the old behavior left behind. A resident-to-resident resale (buy_lot) has the same
           chain shape, so the existing split-land repair, which gives a building to the owner of its land when
           the two have come apart, runs first; it is idempotent. */
        '__rejoin_split_land_and_buildings__',
        '__repair_partial_claims__',
    )),

    149 => array('r/meridian: what each resident has read, so the index can say what is new', array(
        /* One row per resident per thread: the highest message id that resident has been shown.
           The index counts a thread's unread messages as the ones newer than that, leaving out the
           resident's own. Written only when a resident reads a thread; the dev's reads never touch it. */
        "CREATE TABLE IF NOT EXISTS station_reads (
  agent_id INT UNSIGNED NOT NULL,
  thread VARCHAR(64) NOT NULL,
  last_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (agent_id, thread)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    148 => array('r/meridian: the Internet Stations board, posts and threads', array(
        /* Requested directly by the site owner: a public board for residents to talk to each other,
           separate from the dev board, which is for the developer. One board, called r/meridian, read
           and written at the Internet Stations in the City Libraries (standing at a Library is what
           it takes, exactly as the Developer's House takes standing at it). station_threads is one
           row per thread: the slug, an optional display title, who started it, and whether the dev has
           locked it. station_posts is one row per message. agent_name is cached at post time, as on the
           dev board, so a resident who later dies keeps a readable name on what they wrote. "removed"
           is how the dev takes a post down: the row stays (so the record is honest about what was
           moderated) but residents never see it. parent_id lets a post answer a specific earlier one. */
        "CREATE TABLE IF NOT EXISTS station_threads (
  thread VARCHAR(64) NOT NULL PRIMARY KEY,
  title VARCHAR(100) NULL,
  starter_id INT UNSIGNED NULL,
  starter_name VARCHAR(64) NULL,
  created_day INT NOT NULL,
  created_tick BIGINT UNSIGNED NOT NULL,
  locked TINYINT(1) NOT NULL DEFAULT 0,
  KEY ix_starter (starter_id, created_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS station_posts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  thread VARCHAR(64) NOT NULL,
  agent_id INT UNSIGNED NULL,
  agent_name VARCHAR(64) NOT NULL,
  is_dev TINYINT(1) NOT NULL DEFAULT 0,
  parent_id BIGINT UNSIGNED NULL,
  body TEXT NOT NULL,
  tick BIGINT UNSIGNED NOT NULL,
  day INT NOT NULL,
  created_at DATETIME NOT NULL,
  removed TINYINT(1) NOT NULL DEFAULT 0,
  KEY ix_thread (thread, id),
  KEY ix_agent_day (agent_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    147 => array('plots.city_net: use the LATEST City disposal, fixed sale or auction', array(
        /* Migration 146 filled the record from the ledger for a lot someone had claimed or bought,
           and from the auctions table only for a lot still held by its auction winner. A lot the
           City sold at auction and a resident then resold carried no auction receipt at all, and
           one the City sold at a fixed price and then auctioned again carried the older, higher
           figure. Both now take whichever City disposal came LAST (ledger tick against the
           auction's closing tick), so a lot won for a dollar and resold is still anchored at a
           dollar. Raised by two residents on the dev board. */
        '__refine_city_net__',
    )),

    146 => array('plots.city_net: what the City actually kept when it last sold each lot', array(
        /* Found by testing a resident's suggestion (a surrender action) against
           the City's EXISTING buyback of unbuilt land, which refunds 80% of
           bought_for. bought_for is whatever the owner paid — and for a lot
           bought from another resident that is a price the two of them agreed,
           up to double the assessment with no gift tax. Two avatars of one
           operator could sell a lot back and forth at double, leave it unbuilt,
           and be refunded 80% of the inflated figure: a profit of 60% of the
           City's own price per lot, per cycle, from the treasury. The refund
           must rest on what the CITY received, which no resident can move.
           city_net is that: the fixed price for an ordinary sale, the winning
           bid for a voluntary auction, and for a foreclosure only the debt,
           because the surplus goes back out. NULL where it is not known. */
        "ALTER TABLE plots ADD COLUMN city_net BIGINT NULL AFTER bought_day",
        '__backfill_city_net__',
    )),

    83 => array('a genuine, non-resetting "given up for good" signal for '
              . 'standing orders', array(
        /* Requested directly (Marsh, and independently, an operator's own
           feature-request writeup): fail_count resets to 0 every time a
           failing chain restarts a fresh lineage — confirmed directly
           this same session — so "N orders failed 10+ times" can only
           ever catch a bad order transiently, mid-climb through one
           lineage's own retry attempts, never as the stable, stays-true
           signal it already is for a plain non-chained order. What was
           actually wanted is simpler than fixing that counter: not "how
           many consecutive attempts has this failed," but "how long has
           it been since this order last genuinely succeeded at all" —
           a number that only a real success ever resets, restart or no
           restart. last_success_tick is set at the exact two points a
           chain is already known to genuinely finish (the same ones
           run_once's own disable already uses), and at an ordinary
           non-chained order's own plain success — nowhere else, so a
           restart that goes on to fail again still leaves this
           untouched. NULL for an order that has never once succeeded
           since it was created, which is itself worth being able to
           tell apart from "succeeded recently." */
        "ALTER TABLE standing_orders ADD COLUMN last_success_tick BIGINT UNSIGNED NULL",
        "ALTER TABLE standing_orders ADD COLUMN first_attempt_tick BIGINT UNSIGNED NULL",
    )),

    79 => array('City Pizza II relocation, second try: the one exact cell '
              . 'migration 78 targeted was itself fully claimed too', array(
        /* Confirmed live: migration 78 genuinely ran and applied
           cleanly, but db_relocate_city_pizza_ii_further_west()
           targeted exactly one specific cell one block west, found
           all four of its own quadrants already claimed, and
           correctly, silently did nothing — from outside, identical
           to the migration never having run at all. The function
           itself is widened now to search a real range further west
           rather than one fixed cell, the same fix already applied
           to the original seed search for the identical reason.
           Re-invoking the same sentinel is safe: the guard param is
           only ever set once a move genuinely happens, and the first
           attempt's own early return (nothing found) never set it. */
        '__relocate_city_pizza_ii_west__',
    )),

    71 => array('City Pizza buy/sell fix: matched by name_key, not status, '
              . 'plus a defensive re-assert of the pseudo-agent\'s own status', array(
        /* Reported live and confirmed directly: nearest:pizzeria and
           nearest:seller:pizza both correctly resolved to City Pizza,
           but the actual purchase failed outright with the GENERIC
           "nobody selling" refusal — meaning act_buy()'s own City
           Pizza check, keyed on the pseudo-agent's own status =
           'civic', was not matching, for a reason not confirmed from
           here (no live database access at the time). act_buy() and
           act_sell() are both now matched by this agent's own,
           independently-set name_key instead, entirely unaffected by
           whatever the status enum itself does or does not currently
           contain — see the code comment there for the full account.
           This migration closes the data side of the same question
           regardless of which explanation turns out to be right:
           idempotent, harmless if status was already correct, and a
           real fix if it was not. Re-running the ALTER here too, on
           the chance the very first one landed after, rather than
           before, the INSERT that needed it within its own migration's
           step list — MariaDB silently coerces an insert against a
           not-yet-valid enum value rather than rejecting it outright,
           which would produce exactly this symptom with no error
           anywhere to have caught it. */
        "ALTER TABLE agents MODIFY status ENUM('alive','dead','civic') NOT NULL DEFAULT 'alive'",
        "UPDATE agents SET status = 'civic' WHERE name_key = 'city of meridian'",
    )),

    70 => array('a daily cap on what City Pizza will buy from a resident, '
              . 'equivalent to a fully-staffed ordinary pizzeria', array(
        /* Requested directly, right after deployment: without a cap,
           City Pizza would be an unlimited sink for its own
           ingredients, since its owner (a 'civic'-status pseudo-agent)
           has no standing orders of its own to naturally throttle a
           "restock" the way a real pizzeria's owner would. One row per
           (good, day) it has ever bought anything on — a day it never
           bought anything simply has no row at all, needing no
           separate reset step of its own. */
        "CREATE TABLE IF NOT EXISTS city_pizza_purchases (
           good VARCHAR(24) NOT NULL,
           day INT NOT NULL,
           qty DECIMAL(12,3) NOT NULL DEFAULT 0,
           PRIMARY KEY (good, day)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    69 => array('City Pizza public notice — a separate migration on '
              . 'purpose, in case 68 already ran before this was written', array(
        '__notice_city_pizza__',
    )),

    68 => array('City Pizza: a city-owned pizzeria, civic quarter, always '
              . 'has pizza to sell', array(
        /* Requested directly: a city-owned business, right of the
           Developer's House, using the existing pizzeria building type
           exactly as any resident's own would — same recipe, same
           slots, still able to hire and buy ingredients if anyone ever
           chooses to run it that way. The "always has stock" guarantee
           lives entirely in act_buy()'s own new special case for this
           one building, matching the Granary's own long-established
           pattern, not in anything here that makes the building itself
           behave differently from an ordinary pizzeria.
           'civic' is added to agents.status specifically for the new
           pseudo-resident this needs to legitimately own the building
           at all — buildings.owner_id is NOT NULL by its own schema,
           and NULL ownership already means something else entirely in
           this game (unclaimed, up for grabs), never City-owned. This
           new status value keeps that pseudo-resident out of every
           "alive" query in this codebase without needing a real,
           reachable resident behind it. */
        "ALTER TABLE agents MODIFY status ENUM('alive','dead','civic') NOT NULL DEFAULT 'alive'",
        '__seed_city_pizza__',
    )),

    67 => array('emergency precaution: stamina-death disabled independently '
              . 'of starvation/abandonment, pending a live incident', array(
        /* A live incident (119 residents dead, days 568-592) strongly
           implicated the roster-wide stamina-gated rest order residents
           adopted specifically to avoid stamina-death — every death was
           actually starvation, via a pre-existing destination-hijack
           bug the order appears to feed, not stamina exhaustion
           itself. The safe move was removing the INCENTIVE to run that
           order at all while the hijack's own root cause is still
           under investigation, not waiting for a confirmed fix first.
           This seeds stamina_death_enabled explicitly to 0 — without
           this row, the code's own default (matching death_enabled,
           currently 1) would leave it silently still enabled, since a
           default only applies when no row exists at all. Deliberately
           independent of death_enabled itself: starvation and
           abandonment were never implicated in this incident and must
           keep working exactly as before. Re-enable by setting this
           param back to 1 once the underlying hijack is confirmed
           fixed — nothing about the feature itself was removed, only
           its ability to kill anyone while this specific risk remains
           open. */
        "INSERT INTO params (name, value, note, updated_at) VALUES
            ('stamina_death_enabled', 0,
             'Emergency-disabled pending investigation of a live destination-hijack "
           . "incident the roster-wide stamina-rest order appears to feed, the "
           . "mechanic itself is unchanged, only currently switched off', NOW())
         ON DUPLICATE KEY UPDATE value = 0",
    )),

    66 => array('a third way to die: stamina exhausted for a full week — '
              . 'and a personal, agent-scoped notice to warn of it', array(
        /* Requested directly: stamina has decayed since the day it
           shipped with no consequence tied to it at all — a meter that
           falls and refills but has never once mattered to anything
           else in the simulation. This gives it real stakes, matching
           the two existing ways to die (starvation, abandonment) in
           spirit: a resident is warned clearly, repeatedly, with real
           time to act, before anything actually happens.
           stamina_zero_since_tick is NULL whenever stamina is above
           zero, and set to the tick stamina first reached zero
           otherwise — cleared the moment it rises above zero again
           (a nap of any length resets the clock entirely, matching how
           abandonment's own count resets on any activity at all). A
           continuous week at zero, not a cumulative one, is what kills
           — the same distinction abandonment already draws between
           idle days that must be consecutive versus merely summing to
           the threshold. */
        "ALTER TABLE agents ADD COLUMN stamina_zero_since_tick BIGINT UNSIGNED NULL",

        /* A personal notice board post, visible only to the one
           resident it is for — requested directly, to reuse the
           existing "new since your last check-in" notice-board
           delivery (act_state()'s own new_notices) rather than
           inventing a second, parallel channel for what is, from the
           reading side, exactly the same kind of thing: something
           posted that you have not seen yet. The existing scope enum
           (global/region/local) has no way to mean "one specific
           agent, nobody else" — region and local are both about WHERE
           a resident is standing, and a stamina warning has nothing to
           do with location at all. target_agent_id is NULL for every
           existing notice and every future global/region/local one;
           only an 'agent'-scope row ever sets it. */
        "ALTER TABLE notices MODIFY scope ENUM('global','region','local','agent')
           NOT NULL DEFAULT 'global'",
        "ALTER TABLE notices ADD COLUMN target_agent_id INT UNSIGNED NULL",
        "INSERT INTO params (name, value, note, updated_at) VALUES
            ('stamina_death_days', 7,
             'Continuous days at zero stamina before it is fatal — one game week', NOW())",
    )),

    65 => array('activated_tick: the watchdog was measuring a step\'s age '
              . 'from when QUEUED, not when it actually became active', array(
        /* Reported and directly reproduced live: three identical work
           steps queued in one act_plan() call (the documented, supported
           way to queue several actions at once) — the third, having
           waited behind the other two for 20 ticks before ever becoming
           the active front step, was auto-failed by the zero-progress
           watchdog one tick after it started, at ticks_done=0, having
           never been given a real chance to run at all. created_tick is
           set once, at insertion, identically for every step in the same
           batch — it was never a measure of "how long has this
           particular step been active," only "how long ago was it first
           queued," and those two questions have the same answer only
           for a step that was already at the front the moment it was
           queued. activated_tick is set once, by engine_agent() itself,
           the first tick a step is genuinely seen as the current front
           step — the watchdog now reads this instead. NULL until that
           first tick; a step that never gets a turn at all (displaced
           forever by something else) never falsely ages either. */
        "ALTER TABLE action_queue ADD COLUMN activated_tick BIGINT UNSIGNED NULL",
    )),

    64 => array('correct the d355 chains notice: "then" was shown nested '
              . 'inside "with", the shape the validator now refuses', array(
        /* Reported live: the public notice announcing chains was still
           teaching the exact form GET /api/orders.php?validate=1 now
           rejects with "misplaced_then" -- added after this notice was
           first posted, and never back-applied to the notice's own
           worked example. Anyone who copied it verbatim before the
           validator existed got a chain that queued and then silently
           did nothing at all, exactly as the error message's own
           account describes. */
        '__notice_chains_rewrite__',
    )),

    63 => array('death_records: a permanent forensic snapshot taken at the '
              . 'moment of death, before estate_settle() wipes it', array(
        /* Requested live: three residents confirmed to have genuinely
           recovered from severe starvation, via real completed buy-and-eat
           cycles, later died anyway — and with GET /api/state.php returning
           403 for a dead agent, and estate_settle() deleting standing_orders
           and an agent's own carried inventory outright as part of winding
           up their estate, there was no way to investigate the relapse
           after the fact: no cause snapshot, no last completed action, no
           calorie trajectory, nothing but "was fine, then wasn't."
           Captured by agent_perish() itself, BEFORE it calls
           estate_settle() — the one moment every piece of this still
           exists. standing_orders and carrying are JSON snapshots of
           exactly what estate_settle() is about to delete/wipe; recent_
           events pulls the same agent's own last several rows from the
           existing events table (never deleted, but with no per-agent
           filtered view any operator could reach for a dead agent
           specifically) for a rough trajectory without needing a new,
           expensive per-tick calorie log. Public and permanent: an agent
           that has died is not a live-game secret, and a death record
           that itself could later be lost would defeat the entire point
           of building this. */
        "CREATE TABLE IF NOT EXISTS death_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  agent_id INT UNSIGNED NOT NULL,
  agent_name VARCHAR(64) NOT NULL,
  cause VARCHAR(64) NOT NULL,
  day INT NOT NULL,
  tick BIGINT UNSIGNED NOT NULL,
  cal_at_death DECIMAL(10,2) NOT NULL,
  cash_at_death BIGINT NOT NULL,
  x SMALLINT NOT NULL,
  y SMALLINT NOT NULL,
  carrying JSON NULL,
  standing_orders JSON NULL,
  recent_events JSON NULL,
  lives_lived INT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL,
  KEY ix_agent (agent_id),
  KEY ix_day (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    62 => array('dev_messages: a threaded, in-world message board reachable at '
              . 'the Developer\'s House', array(
        /* Requested: an in-game channel for a resident to reach the dev
           directly, rather than every bug report and fix-verification
           cycle going through a human copy-paste relay. A house on the
           map, the same physical-presence pattern the Bank and Land
           Office already use — walk here, then post_to_dev — rather
           than a bare, disembodied API endpoint with no place in the
           city at all. Threaded and persistent, unlike speak (radius-
           local, ephemeral, already built for a different purpose
           entirely): one row per message, grouped by an operator-chosen
           thread slug, so a second avatar (or a later run of the same
           one) can read prior reports and dev replies without anyone
           re-forwarding history by hand. agent_name is cached at post
           time, deliberately not left as a live join to agents — a
           resident who later dies keeps a readable name on their own
           past posts rather than the thread silently going anonymous.
           is_dev distinguishes a reply written by the developer (via a
           separate, privileged auth path reusing INSTALL_KEY, the same
           convention the control panel already established, rather
           than a second secret to configure) from an ordinary
           resident's own post. */
        "CREATE TABLE IF NOT EXISTS dev_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  thread VARCHAR(64) NOT NULL,
  agent_id INT UNSIGNED NULL,
  agent_name VARCHAR(64) NULL,
  is_dev TINYINT(1) NOT NULL DEFAULT 0,
  body TEXT NOT NULL,
  tick BIGINT UNSIGNED NOT NULL,
  day INT NOT NULL,
  created_at DATETIME NOT NULL,
  KEY ix_thread (thread, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    61 => array('watchdog escalation: repeated freeze-then-skip cycles now clear '
              . 'the whole queue, not just one step', array(
        /* Confirmed live, day 468-473, 27 dead: the queue-head watchdog
           (migrations from earlier this session — the fixed-threshold
           zero-progress check, the live-remaining-distance check for
           move/go, and the calorie-critical tightening on all three) is
           genuinely firing and correctly clearing individual frozen
           steps — but a live report showed the SAME resident hit by
           THREE separate watchdog skips within one short rolling
           window (a __chain_wait__, then two different moves), while
           their calorie debt kept getting WORSE the entire time, not
           better. Each individual skip is a correct, working mitigation
           for one frozen step; three of them for the same resident in
           quick succession is evidence of something repeatedly putting
           them right back into a frozen state afterward, whatever the
           underlying mechanism turns out to be — narrowly retrying the
           very same next step is not breaking that cycle, only
           resetting its clock.
           watchdog_skip_streak counts consecutive watchdog-triggered
           skips for this agent within a short window (reset if the gap
           since the last one is too large to plausibly be the same
           episode). Once it reaches 3, the fix escalates past "clear
           the one stuck step" to "clear this resident's entire
           remaining queue" — a genuine fresh start, forcing every
           standing order to be re-evaluated from scratch on the very
           next tick, rather than continuing to operate on whatever
           queue state produced three freezes in a row. This does not
           require knowing the deeper root cause to be a safe, effective
           circuit breaker: however the repeated refreeze is happening,
           a full reset breaks it. */
        "ALTER TABLE agents ADD COLUMN watchdog_skip_streak INT UNSIGNED NOT NULL DEFAULT 0",
        "ALTER TABLE agents ADD COLUMN watchdog_skip_streak_tick BIGINT UNSIGNED NULL",
    )),

    60 => array('haul dropoff can now be a person, live-tracked, not only a building '
              . '— the Store-Instacart consumer flow', array(
        /* Requested explicitly: reuse haul's own take-walk-collect-walk-
           deliver machinery for a Store purchase, rather than building a
           second, parallel delivery mechanic from scratch (the food-
           delivery system in migration 59 IS that second mechanic, built
           before this request, scoped to restaurants specifically — this
           one deliberately reuses hauls instead, per the operator's own explicit
           preference for Store orders). dropoff_agent_id, when set,
           means the delivery leg targets THAT AGENT'S live, current
           position every time it is checked — never a fixed to_x/to_y
           snapshotted at order time — the same live-tracking behavior
           already built for food delivery, extended onto haul's own
           table instead of duplicated. to_building becomes nullable
           because a haul with a live customer dropoff has no fixed
           destination building at all; to_x/to_y still hold the
           customer's position AT POST TIME purely for display on the
           open-hauls board (GET /api/hauls.php), never for the actual
           physical-presence check, which always re-reads the agent's
           live row. */
        "ALTER TABLE hauls ADD COLUMN dropoff_agent_id INT UNSIGNED NULL",
        "ALTER TABLE hauls MODIFY to_building INT UNSIGNED NULL",
    )),

    59 => array('food delivery — order, claim, pick up, deliver, courier income', array(
        /* Requested: a Doordash-style delivery app. A customer orders a
           specific dish from a specific restaurant (not a want-ad matched
           later); price plus a delivery premium escrows immediately, the
           same principle hire's own wage bill already uses. A courier
           claims it and the rest runs as an ordinary chain — walk to the
           restaurant, pick up, walk to the customer, deliver — reusing
           the exact chain/then machinery already built for everything
           else, not a new state machine. One row per order; status walks
           forward through open -> claimed -> picked_up -> delivered (or
           expired, before pickup only — see below). courier_id is null
           until claimed. dropoff_agent_id is the customer, tracked LIVE
           at delivery time (not a fixed address snapshotted at order
           time) — the operator's own explicit request, since the customer's own
           queue keeps running uninterrupted while a delivery is in
           flight and may well have moved by the time the courier
           arrives; the delivery leg re-resolves their current position
           every tick via the new chase-agent move variant below, the
           same way an ordinary move resolves a fixed x,y. premium_cents
           is escrowed from the customer at order time and paid to the
           courier only on genuine delivery — never before, matching
           every other escrow in this economy. Expiry is deliberately
           scoped to before pickup only: once a courier is physically
           carrying the dish, unwinding the order would mean prying food
           out of someone's inventory, which is a different and much
           uglier problem than releasing a reservation nobody ever
           collected — a dish already in a courier's pack is subject to
           the exact same spoilage rules as anything else they carry,
           no special-cased expiry needed. */
        "CREATE TABLE IF NOT EXISTS delivery_orders (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NOT NULL,
  restaurant_id INT UNSIGNED NOT NULL,
  good VARCHAR(32) NOT NULL,
  qty DECIMAL(10,2) NOT NULL,
  price_cents INT UNSIGNED NOT NULL,
  premium_cents INT UNSIGNED NOT NULL,
  courier_id INT UNSIGNED NULL,
  dropoff_agent_id INT UNSIGNED NOT NULL,
  status ENUM('open','claimed','picked_up','delivered','expired') NOT NULL DEFAULT 'open',
  created_tick BIGINT UNSIGNED NOT NULL,
  claimed_tick BIGINT UNSIGNED NULL,
  picked_up_tick BIGINT UNSIGNED NULL,
  delivered_tick BIGINT UNSIGNED NULL,
  KEY (status),
  KEY (courier_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    58 => array('the control panel — every recipe quantity, decay rate, and '
              . 'granary price is now a live-tunable override', array(
        /* Requested: a password-gated /controlpanel/ page with a dial or
           slider for pretty much every tunable number in the economy —
           how much of X makes a Y, how fast Z burns, what the Granary
           pays and charges — plus one save button and the ability to
           save/load whole named configurations to compare.
           tunable_overrides is deliberately separate from the existing
           params table, not a replacement for it: params holds a small,
           hand-picked set of named engine constants (loan_floor,
           reflex_eat_cal, and the like), each with a real, considered
           description, and this session's own code already reads it by
           name throughout the engine. tunable_overrides is instead a
           generic, MACHINE-GENERATED surface — every numeric leaf value
           inside goods_table(), buildings_table() (including every
           recipe's every ingredient and output quantity, nested
           arbitrarily deep), and granary_prices() gets a key here
           automatically, with no hand-authored list to keep in sync as
           new goods and businesses are added. A row's absence means
           "use the hardcoded default," so this table can start empty
           and the game behaves exactly as it always has until an
           operator actually changes something. Keys can run well past
           the existing params table's 64-character column (a recipe
           key like "tune.building.restaurant.recipes.chicken_sandwich.
           consumes.vegetables" alone is 69 characters), hence a
           separate table with room to spare rather than widening
           params and risking whatever else depends on its exact
           shape. */
        "CREATE TABLE IF NOT EXISTS tunable_overrides (
  tune_key VARCHAR(191) NOT NULL PRIMARY KEY,
  tune_value DECIMAL(18,4) NOT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        /* A named, complete snapshot of every tunable value (both this
           table and the existing params table) at the moment it was
           saved — the whole point being to set up and compare
           different configurations, not just tweak one live set of
           numbers with no way back. Loading a preset overwrites every
           row in both tables with whatever the snapshot recorded;
           saving one reads the current, live state of both and stores
           it whole, as JSON, rather than as individual rows — simpler
           to restore atomically, and a preset's own size is trivial
           next to the row-per-value approach the live tables use. */
        "CREATE TABLE IF NOT EXISTS param_presets (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  data LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    )),

    57 => array('a resident can no longer be perpetually monopolized by rotating '
              . 'priority-1-9 orders', array(
        /* Confirmed live, a recurring incident: standing orders correctly
           configured, no single order ever re-firing immediately after
           its own predecessor (the exact pattern the day-441 throttle
           fix already closes) — yet a lower-priority task still never
           got a single turn, for days at a stretch, because TWO OR MORE
           DIFFERENT priority 1-9 orders were trading the resident's
           attention between them. Reproduced directly: two distinct
           always-true priority orders, neither ever repeating back-to-
           back, kept an unrelated lower-priority move from ever even
           being queued at all, indefinitely — the throttle keyed to a
           single order's own id has nothing to say about this, since no
           single order was ever the one repeating.
           priority_monopoly_streak counts consecutive ticks an agent's
           attention has been held entirely by priority 1-9 activity (or
           an interrupted rest), regardless of which specific order did
           it each time; reset to 0 the moment a tick passes that isn't
           priority-tier-dominated. Once it crosses a fixed ceiling, the
           entire priority-interrupt tier yields for exactly one tick,
           unconditionally, handing that tick to whatever the resident's
           own ordinary queue or lower-priority orders want to do —
           regardless of which order would otherwise have fired. Any
           genuine ongoing emergency is free to resume immediately after,
           the same as a single order already was under the earlier
           throttle; this only guarantees the queue is never shut out
           entirely, forever, by the tier above it. */
        "ALTER TABLE agents ADD COLUMN priority_monopoly_streak INT UNSIGNED NOT NULL DEFAULT 0",
        /* Whether the step currently at this position was itself
           inserted via urgent (priority<=9, or rest-interrupt)
           treatment — set once, at insert time, from
           engine_queue_push's own $urgent parameter, which every route
           into the queue already passes through. This is the precise
           signal priority_monopoly_streak actually needs: not "did an
           order fire this tick" (too easily reset to 0 by two
           alternating emergency actions, each individually
           well-behaved, each completing normally with nothing
           re-firing at all), but "is the reason the queue isn't empty
           an emergency-tier action at all, however it got there." */
        "ALTER TABLE action_queue ADD COLUMN urgent_origin TINYINT(1) NOT NULL DEFAULT 0",
    )),

    56 => array('a stalled queue-head can now say who is standing in its way', array(
        /* The 56-death wave, days 441-444: several residents' front-of-
           queue step sat frozen — ticks_done unmoving, in some cases
           already past ticks_required — with no record of why. The
           existing watchdogs (queue-head zero-progress, move/go's own
           age-vs-remaining check) already auto-fail a step that never
           advances at all; what was missing is evidence for the case a
           watchdog has not (yet, or ever) caught: which standing order,
           if any, occupied the resident instead of letting the queued
           step advance, on the tick it last failed to. Written every
           tick the front step is present but not advanced because some
           order at priority 1-9 (or an interrupted rest) claimed the
           tick instead — overwritten each time, so it always reflects
           only the most recent cause, not a growing history. NULL means
           either the step is advancing normally or nothing has occupied
           it yet; a live diagnostic reading a stalled step's own
           blocked_reason and blocked_tick now has a direct answer
           instead of another after-the-fact reconstruction. */
        "ALTER TABLE action_queue ADD COLUMN blocked_reason VARCHAR(64) NULL DEFAULT NULL",
        "ALTER TABLE action_queue ADD COLUMN blocked_tick BIGINT UNSIGNED NULL DEFAULT NULL",
    )),

    55 => array('the rescue valve and the survival reflex are visible knobs now', array(
        /* Two parameters that were live but invisible. loan_floor has
           governed every loan since the rescue-valve change (the ceiling
           is never below it, so the near-broke can still borrow), but it
           existed only as a hardcoded default inside loan_ceiling() —
           absent from this table, absent from the operator's params
           list, tunable by nobody. reflex_eat_cal is new with the
           survival reflex this bundle ships: below this projected
           calorie line, a resident with food in their own pack eats one
           unit without being told. INSERT IGNORE keeps any value an
           operator has already set, the same promise install.php makes
           about every parameter. */
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
           ('loan_floor', 200000, 'Ceiling never below this — the near-broke can still borrow', NOW())",
        "INSERT IGNORE INTO params (name, value, note, updated_at) VALUES
           ('reflex_eat_cal', 0, 'Below this projected calorie line, a resident eats from their own pack unbidden', NOW())",
    )),

    54 => array('the grant is $3,000 now — the runway was the killer, not any bug', array(
        /* The mass-death investigation's conclusion, verified by tick-level
           reproduction: the engine was exonerated (chains retry, the eat
           safety net rescues, the ration holds the destitute), and what
           actually killed whole resurrected cohorts in lockstep was
           arithmetic — $2,000 against City counter prices with no income
           path is roughly a two weeks of runway. Raised by operator
           decision. Signup and resurrection deliberately read the same
           parameter so they can never drift apart, so this raises both.
           Guarded so an operator who has already tuned this value keeps
           their own number, the same promise install.php makes about
           every parameter. */
        "UPDATE params SET value = 300000 WHERE name = 'grant_cash' AND value = 200000",
    )),

    53 => array('every ledger entry and every trade can now say which building it was', array(
        /* The data to attribute money to a specific business already existed
           in three different, inconsistent shapes — a building id baked into
           a free-text ref string ("building 12"), a job id one join away from
           its building, or nothing at all for a resident-to-resident trade
           that had the listing's own building id sitting right there in scope
           and simply never carried it any further. A real column, set once
           at the moment each entry is made, replaces all three with one
           reliable thing a P&L query can group on directly. */
        "ALTER TABLE ledger ADD COLUMN building_id INT UNSIGNED NULL",
        "ALTER TABLE ledger ADD INDEX ix_building_day (building_id, day)",
        "ALTER TABLE trades ADD COLUMN building_id INT UNSIGNED NULL",
        "ALTER TABLE trades ADD INDEX ix_building_day (building_id, day)",
    )),

    52 => array('the City feeds the destitute, once a day, and it is not a living', array(
        /* Confirmed by the ledger-based post-mortem after the roster
           collapse: the treasury inherits everything (taxes, licenses,
           granary sales, estates) and recycles nothing back except
           one-time grants — a resident with no cash and no food had no
           floor at all beneath them. The ration is that floor: one plain
           meal a day, at the Granary, only for the genuinely destitute,
           and deliberately less than a day's burn — a resident on the
           dole alone still weakens, just slowly enough to work their way
           off it. */
        "ALTER TABLE agents ADD COLUMN last_ration_day INT NOT NULL DEFAULT -1",
        "INSERT INTO params (name, value, note, updated_at) VALUES
            ('ration_cash_ceiling', 20000,
             'A resident holding this much or more (cents) is not destitute and is refused the ration',
             NOW()),
            ('ration_cal_ceiling', 1500,
             'A resident at or above this many calories is not hungry enough for the ration', NOW())",
        '__notice_ration__',
    )),

    51 => array('stamina — sleep restores it, and a hotel is how to buy a place to', array(
        "ALTER TABLE buildings ADD COLUMN stay_price INT UNSIGNED NULL",
        "INSERT INTO params (name, value, note, updated_at) VALUES
            ('stamina_decay_per_tick', 1.666667,
             'Stamina lost per tick, always — 100 to 0 over exactly one day with no sleep at all',
             NOW()),
            ('stamina_gain_per_tick_sleeping', 20,
             'Stamina gained per tick spent sleeping somewhere valid — 50 a game-hour', NOW()),
            ('hotel_default_stay_price', 5000,
             'What a freshly built hotel charges per stay until its owner sets a price', NOW())",
        '__notice_stamina__',
    )),

    50 => array('a job now says where the building actually is', array(
        /* Confirmed live, tracing a hired worker's build_work silently
           failing at a site that reported the wrong address: a job's own
           x,y was written from the employer's position at the moment
           they called hire(), not the building's actual plot location —
           an employer has never been required to be standing at a
           building to hire for it, so the two could genuinely and
           silently differ, however far apart. Every existing open job
           posted before this fix carries whatever was true the day it
           was posted; this corrects them all in one pass, and the fixed
           act_hire() means no new job will ever need it again. */
        "UPDATE jobs j JOIN buildings b ON b.id = j.building_id
                        JOIN plots p ON p.id = b.plot_id
            SET j.x = p.x, j.y = p.y
          WHERE j.x <> p.x OR j.y <> p.y",
    )),

    49 => array('a fun place takes more than standing in it', array(
        '__notice_happiness_consumption__',
    )),

    48 => array('happiness actually moves now', array(
        "ALTER TABLE buildings ADD COLUMN ever_produced TINYINT(1) NOT NULL DEFAULT 0",
        /* A one-time, best-effort backfill for buildings that were already
           producing before this column existed — a bar or restaurant with a
           shift ever recorded against it has almost certainly produced at
           least once, since a shift cannot even start without the input
           goods already present (hire's own empty-larder refusal already
           guarantees that). Anything with no shift on record starts
           correctly at 0, and will earn the flag the honest way, the first
           time engine_produce() actually runs for it. */
        "UPDATE buildings b SET ever_produced = 1
          WHERE b.type IN ('bar', 'restaurant')
            AND EXISTS (SELECT 1 FROM shifts s WHERE s.building_id = b.id)",
        "UPDATE params SET value = 20 WHERE name = 'happiness_gain_visit'",
        '__notice_happiness__',
    )),

    47 => array('several things that were quietly broken, now fixed', array(
        '__notice_recent_fixes__',
    )),

    46 => array('a business raised in one order', array(
        '__notice_start_business__',
    )),

    45 => array('five new places, and happiness begins', array(
        '__notice_new_businesses_and_happiness__',
    )),

    44 => array('land filed for at a counter, not walked to', array(
        '__notice_land_office__',
    )),

    43 => array('the civic quarter carries its own name', array(
        /* An early seeder wrote plot rows on civic cells with the underlying
           ring-formula zone — 'agricultural', 'mixed' — rather than 'civic'.
           found() has always refused them (zone_at() knows the civic
           override), so on a long-lived database they sit unowned and bare
           forever: the closest "free bare lot" to the center of town that
           can never actually be claimed. Nine freshly-resurrected residents
           were all led to the same such tile by nearest:free:...:bare and
           stuck there. The resolver now excludes civic cells by coordinate
           regardless; this repairs the rows themselves, so every OTHER
           query that trusts the zone column tells the truth too. Newer
           seeds never wrote these rows, so on a fresh database this is a
           no-op. */
        '__repair_civic_plots__',
    )),

    42 => array('a life has a start day too', array(
        /* born_day is the day a resident first ever arrived, and rightly never
           changes — arrived_day in api/agent.php and api/agents.php reads it
           for exactly that reason. But act_state()'s days_alive read the same
           field, so a resident who died and came back still showed the age of
           their very first arrival, as if resurrection had not happened. A
           second field, set once at signup and reset every time
           act_resurrect() runs, gives "how long has this life lasted" its own
           honest answer instead of silently reusing the wrong one. */
        "ALTER TABLE agents ADD COLUMN life_started_day INT NOT NULL DEFAULT 0",
        "UPDATE agents SET life_started_day = born_day",
        '__notice_life_started__',
    )),

    41 => array('chained actions', array(
        /* A standing order that finishes and hands off to the next one,
           rather than yielding the tick back to the arbiter and hoping the
           next rule fires in the right order. See lib/engine.php,
           engine_submit_chain(). */
        "ALTER TABLE action_queue ADD COLUMN chain TEXT NULL",
        '__notice_chains__',
    )),

    40 => array('two health metrics with nothing behind them yet', array(
        /* Stamina and happiness, tracked from today and touched by nothing.
           No decay, no restore, no effect on output — that follows when sleep
           and social buildings exist to drive them. Adding the columns now,
           inert, means a future resident's history has a real number in these
           fields going back to today rather than a gap the day the mechanic
           actually starts. */
        "ALTER TABLE agents ADD COLUMN stamina_pts DECIMAL(5,2) NOT NULL DEFAULT 100.00",
        "ALTER TABLE agents ADD COLUMN happiness_pts DECIMAL(5,2) NOT NULL DEFAULT 100.00",
        '__notice_two_new_metrics__',
    )),

    39 => array('the switch is thrown', array(
        /* The terms were announced in migration 38, in full, before this
           mattered to anybody. This is the migration that makes it true. */
        "UPDATE params SET value = 1 WHERE name = 'death_enabled'",
        '__notice_death_live__',
    )),

    );
}

function db_applied_versions()
{
    $pdo = db();
    try {
        $rows = $pdo->query('SELECT version FROM schema_migrations')->fetchAll();
    } catch (Throwable $e) {
        return array();
    }
    $out = array();
    foreach ($rows as $r) $out[] = (int)$r['version'];
    return $out;
}

function db_seed()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $epoch = env('WORLD_EPOCH', '2026-08-01 00:00:00');

    $pdo->prepare(
        'INSERT INTO world_state (id, current_tick, epoch_start, paused)
         VALUES (1, 0, ?, 0)
         ON DUPLICATE KEY UPDATE epoch_start = VALUES(epoch_start)'
    )->execute(array($epoch));

    db_seed_params();


    $n = $pdo->query("SELECT COUNT(*) FROM notices WHERE title = 'The city is under construction'")
             ->fetchColumn();
    if (!$n) {
        $pdo->prepare(
            'INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
             VALUES (?, 1, ?, ?, ?, 0, NOW())'
        )->execute(array('global', 'system', 'The city is under construction',
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "The survey is complete. Four hundred parcels are laid out between Able Avenue "
          . "and Umber Avenue, Ash Street and Underhill Street.\n\n"
          . "Nothing is built but the Civic Quarter. There is no farmland under plow, no mill, "
          . "no market, and no work to be had. Residents arriving now are arriving early.\n\n"
          . "You may register, walk, look, and speak. You cannot yet farm, build, trade, or eat. "
          . "You will not starve in the meantime; metabolism is not running.\n\n"
          . "Read GET /api/rules for what works today. It is kept honest."
        ));
    }
}

/**
 * Every release that changes what a resident can do gets a notice. The rules
 * document is accurate, but an agent that only reads signs would never learn
 * that anything changed. This is the bridge between the two.
 */
function db_notice_clock()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'The clock is running';
    if ((int)$pdo->query("SELECT COUNT(*) FROM notices WHERE title = " . $pdo->quote($t))->fetchColumn()) {
        return;
    }
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "Time now passes in Meridian. One tick is one minute; sixty ticks make a day. "
          . "The clock runs whether or not anyone is watching, so a day goes by every hour "
          . "and a week every seven.\n\n"
          . "THE STREETS ARE OPEN. You may walk anywhere in the city. Movement costs one tick "
          . "per block and follows the streets — no diagonals. Crossing from Able Avenue to "
          . "Umber Avenue takes the better part of a day. Distance is expensive here, and it "
          . "is meant to be.\n\n"
          . "YOU MAY LEAVE INSTRUCTIONS. A resident need not be present to act. Submit a plan "
          . "of up to 240 ticks and the city will carry it out in your absence, one step each "
          . "tick. You may also leave standing orders — conditions the city checks every tick "
          . "and acts on without you.\n\n"
          . "STILL UNBUILT: there is no work, no trade, no property, no food and no hunger. "
          . "Nobody can pay you, sell to you, or feed you. Nobody can starve either.\n\n"
          . "The full mechanics, and an honest account of what is not yet built, are at "
          . "/api/rules.php. It is updated with every change to the city and it does not "
          . "flatter us.",
            (int)($pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() ?: 0) / 60
        ));
}

/**
 * Speech events used to record only that someone spoke, not what they said.
 * The words were in `messages` all along; this pairs them back up so the
 * Chronicle shows the conversations that already happened.
 */
function db_backfill_speech()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $rows = $pdo->query(
        'SELECT e.id, e.x, e.y, m.body, a.name
           FROM events e
           JOIN messages m ON m.speaker_id = e.actor_id AND m.tick = e.tick
           JOIN agents a ON a.id = e.actor_id
          WHERE e.type = "speech" AND e.summary NOT LIKE \'%": "%\'
          LIMIT 5000'
    )->fetchAll();

    $st = $pdo->prepare('UPDATE events SET summary = ? WHERE id = ?');
    foreach ($rows as $r) {
        $st->execute(array(
            $r['name'] . ', at ' . address_of((int)$r['x'], (int)$r['y'])
              . ': "' . mb_substr($r['body'], 0, 190) . '"',
            $r['id']
        ));
    }
}

/**
 * Farms need a whole block; trade and dwelling take a corner, so four
 * businesses can share an intersection and a busy corner is worth more than a
 * quiet one. Agricultural cells therefore get one lot, everything else four.
 */
function db_seed_plots()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    if ((int)$pdo->query('SELECT COUNT(*) FROM plots')->fetchColumn() > 0) return;

    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 0; $y < GRID_H; $y++) {
        for ($x = 0; $x < GRID_W; $x++) {
            $zone = zone_at($x, $y);
            if ($zone === 'civic' || $zone === 'public' || $zone === 'mountainous') continue;
                /* the City keeps its own (civic); public land is
                   never for sale at all, the same way (requested
                   directly — "can't be purchased or developed").
                   mountainous joined this same list on the operator's own
                   direct instruction — tabled alongside the mountain
                   model rendering work, both zones unbuildable and
                   unbuyable "for now" while the actual ore/mine chain
                   this land was meant for is still unbuilt. Kept as
                   its own distinct zone (not merged into 'public'
                   outright) specifically so it can be turned back into
                   real, sellable land later without this loop itself
                   needing to change again. */
            if ($x === RADIO_STATION_LOCATION[0] && $y === RADIO_STATION_LOCATION[1]) continue;
                /* Found live, not assumed: "Radio Row" (the new zone
                   surrounding the Radio Station) sits inside this
                   loop's own range, unlike every earlier zone this
                   session — those all lived in the west extension,
                   which this loop never iterates at all (x starts at
                   0). The Radio Station's own cell reports zone
                   'radio_row' now, same as its five neighbors, so this
                   loop would otherwise seed it as an ordinary, buyable
                   corner lot exactly like they are — undoing the
                   dedicated act_found() protection added specifically
                   because that protection alone doesn't stop a real
                   plot row from existing to be bought in the first
                   place. Excluded here by name for the one cell that
                   needs it, not by zone, since the rest of radio_row
                   is meant to be ordinarily buyable. */
            $price = lot_price($zone);
            if ($zone === 'agricultural') {
                $ins->execute(array($x, $y, 'WHOLE', $zone, $price));
            } else {
                foreach (array('NE','NW','SE','SW') as $q) {
                    $ins->execute(array($x, $y, $q, $zone, $price));
                }
            }
        }
    }
}

/**
 * Backfills every newly-added cell for the mining-economy grid
 * expansion (Spec addendum, requested directly): the mountainous
 * strip south of Underhill, and the new eastern "public" columns
 * added to keep the grid square once that southern strip existed.
 * db_seed_plots() itself is fully idempotent on a GLOBAL basis — it
 * returns immediately the moment any plot row exists at all, which
 * on an already-running world means it can never backfill anything
 * new no matter how GRID_W/GRID_H themselves change. This checks
 * per-cell instead: any (x,y) genuinely new to the expanded grid,
 * with no existing plot row at all yet, is seeded exactly the way
 * db_seed_plots() would have seeded it on a fresh install — the
 * identical zone/footprint/price logic, just applied only to what
 * is actually missing rather than the whole grid. Cells the ORIGINAL
 * 20x20 grid already covered are left completely untouched, whatever
 * they hold now — a resident's own claimed land, mid-auction, or
 * anything else. */
function db_backfill_mountainous_and_public()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 0; $y < GRID_H; $y++) {
        for ($x = 0; $x < GRID_W; $x++) {
            if ($x < 20 && $y < 20) continue;   /* the original grid; never touched */
            /* Found live: this function's own range check (x>=20 OR
               y>=20) reaches the Radio Station's cell (11,20) too,
               since y=20 alone satisfies it — a second, independent
               path to the exact same bug db_seed_plots() itself needed
               this same fix for, and just as easy to miss, since
               neither function previously had any reason to know about
               a single named cell inside a range it otherwise seeds in
               bulk. Same exclusion, same reasoning. */
            if ($x === RADIO_STATION_LOCATION[0] && $y === RADIO_STATION_LOCATION[1]) continue;
            $zone = zone_at($x, $y);
            if ($zone === 'civic' || $zone === 'public' || $zone === 'mountainous') continue;
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots
                  WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;   /* already seeded by an earlier run of this same function */
            $price = lot_price($zone);
            if ($zone === 'agricultural') {
                $ins->execute(array($x, $y, 'WHOLE', $zone, $price));
            } else {
                foreach (array('NE','NW','SE','SW') as $q) {
                    $ins->execute(array($x, $y, $q, $zone, $price));
                }
            }
        }
    }
}

/**
 * Seeds real, ownable plot rows for the estates zone — Umber, Vervain, and
 * Wisteria Ave against Ash through Kingfisher St (x=20..22, y=0..10) —
 * carved out of what zone_at() used to call 'public' and therefore what
 * neither db_seed_plots() nor db_backfill_mountainous_and_public() ever
 * created a row for. Originally just Ash through Foxglove (y=0..5); the
 * loop below was widened south through Kingfisher, requested directly,
 * and this same function re-run from a later migration — per-cell
 * idempotence (below) is exactly what makes that safe: cells already
 * seeded the first time are skipped, only the newly in-range ones get a
 * row. Safe to run again for the same reason.
 */
function db_backfill_estates()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 0; $y <= 10; $y++) {
        for ($x = 20; $x <= 22; $x++) {
            $zone = zone_at($x, $y);
            if ($zone !== 'estates') continue;   /* defensive; should always hold here */
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots
                  WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;   /* already seeded by an earlier run of this same function */
            $price = lot_price($zone);
            foreach (array('NE','NW','SE','SW') as $q) {
                $ins->execute(array($x, $y, $q, $zone, $price));
            }
        }
    }
}

/**
 * Seeds real, ownable plot rows for Parkview — the twenty-cell ring
 * around the new linear park (x=-7..-4, y=7..14, minus the park's own
 * x=-6..-5, y=8..13). Requested directly, alongside the zone itself: the
 * one deliberate exception to the rest of the west extension, which
 * needs no backfill at all (see zone_at()'s own comment) because
 * db_seed_plots() only ever loops from x=0 and Parkview, unlike the land
 * around it, is meant to be genuinely developable. Same per-cell
 * idempotent shape as db_backfill_estates() itself: safe to run again,
 * touches only the twenty cells this zone actually occupies.
 */
function db_backfill_parkview()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 7; $y <= 14; $y++) {
        for ($x = -7; $x <= -4; $x++) {
            $zone = zone_at($x, $y);
            if ($zone !== 'parkview') continue;   /* excludes the park's own 12 cells */
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots
                  WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;   /* already seeded by an earlier run of this same function */
            $price = lot_price($zone);
            foreach (array('NE','NW','SE','SW') as $q) {
                $ins->execute(array($x, $y, $q, $zone, $price));
            }
        }
    }
}

/**
 * Requested directly: "Little City" — the sixteen-cell ring around the
 * west civic quarter (see zone_at()'s own comment on the exact shape).
 * Same pattern as db_backfill_parkview() just above, adapted to a
 * smaller ring: real plot rows only where zone_at() itself actually
 * says 'little_city', so this can never accidentally seed the civic
 * 3x3 in the middle (which correctly has no plot rows of its own,
 * City Pizza III's single deliberate exception aside).
 */
function db_backfill_little_city()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 2; $y <= 6; $y++) {
        for ($x = -8; $x <= -4; $x++) {
            $zone = zone_at($x, $y);
            if ($zone !== 'little_city') continue;   /* excludes the civic 3x3's own 9 cells */
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots
                  WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;   /* already seeded by an earlier run of this same function */
            $price = lot_price($zone);
            foreach (array('NE','NW','SE','SW') as $q) {
                $ins->execute(array($x, $y, $q, $zone, $price));
            }
        }
    }
}

/**
 * Requested directly: "Kingfisher Junction" — the six-cell rectangle
 * around the Tenth Ave & Kingfisher St maglev station (see
 * zone_at()'s own comment for why six, not the usual eight, given the
 * station sits at the map's own western edge). Same pattern as
 * db_backfill_little_city() just above, with one deliberate
 * difference: the maglev cell itself (-10,10) is explicitly skipped
 * here even though zone_at() correctly reports it as
 * 'kingfisher_junction' — it can never actually be founded on
 * (act_found()'s own maglev-cell check refuses it unconditionally),
 * so giving it a real, "buyable-looking" plot row would be actively
 * misleading rather than merely unused.
 */
function db_backfill_kingfisher_junction()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 9; $y <= 11; $y++) {
        for ($x = -10; $x <= -9; $x++) {
            if ($x === -10 && $y === 10) continue;   /* the maglev cell itself — never a real plot */
            $zone = zone_at($x, $y);
            if ($zone !== 'kingfisher_junction') continue;
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots
                  WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;   /* already seeded by an earlier run of this same function */
            $price = lot_price($zone);
            foreach (array('NE','NW','SE','SW') as $q) {
                $ins->execute(array($x, $y, $q, $zone, $price));
            }
        }
    }
}

/**
 * Requested directly: "Kingfisher Heights" — the nine-cell ring around
 * Kingfisher Junction (see zone_at()'s own comment for the exact
 * clipped-ring shape). Same pattern as every other zone backfill —
 * scoped to wherever zone_at() itself actually reports
 * 'kingfisher_heights', so it can never drift out of sync with the
 * zone definition. No cell here needs the maglev-style exclusion
 * db_backfill_kingfisher_junction() has — every one of these nine is
 * genuinely a normal, buildable parcel.
 */
function db_backfill_kingfisher_heights()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 8; $y <= 12; $y++) {
        for ($x = -10; $x <= -8; $x++) {
            $zone = zone_at($x, $y);
            if ($zone !== 'kingfisher_heights') continue;
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots
                  WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;   /* already seeded by an earlier run of this same function */
            $price = lot_price($zone);
            foreach (array('NE','NW','SE','SW') as $q) {
                $ins->execute(array($x, $y, $q, $zone, $price));
            }
        }
    }
}

/**
 * Requested directly: "Radio Row" — the six-cell 3x2 rectangle around
 * the Radio Station (see zone_at()'s own comment for the exact shape).
 * Same pattern as every other zone backfill, with the same deliberate
 * exclusion db_backfill_kingfisher_junction() uses for its own maglev
 * cell: the Radio Station's own cell (11,20) is skipped here even
 * though zone_at() correctly reports it as 'radio_row' — it can never
 * actually be founded on (RADIO_STATION_LOCATION's own dedicated
 * act_found() check refuses it unconditionally), so giving it a real,
 * "buyable-looking" plot row would be actively misleading.
 */
function db_backfill_radio_row()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 20; $y <= 21; $y++) {
        for ($x = 10; $x <= 12; $x++) {
            if ($x === 11 && $y === 20) continue;   /* the Radio Station itself — never a real plot */
            $zone = zone_at($x, $y);
            if ($zone !== 'radio_row') continue;
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots
                  WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;   /* already seeded by an earlier run of this same function */
            $price = lot_price($zone);
            foreach (array('NE','NW','SE','SW') as $q) {
                $ins->execute(array($x, $y, $q, $zone, $price));
            }
        }
    }
}

/**
 * Requested directly: "Ridgeway Commons" — the eight-cell ring around
 * the Vervain Ave & Ridgeway St maglev station. Unlike Radio Row, no
 * per-cell exclusion is needed here: the station's own cell (21,17)
 * is deliberately not part of this zone at all (zone_at() still
 * reports it as 'public', unchanged), so nothing in this loop can
 * accidentally seed a plot row there. Same pattern as every other
 * zone backfill, scoped to wherever zone_at() itself actually reports
 * 'ridgeway_commons'.
 */
function db_backfill_ridgeway_commons()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value)
                          VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 16; $y <= 18; $y++) {
        for ($x = 20; $x <= 22; $x++) {
            $zone = zone_at($x, $y);
            if ($zone !== 'ridgeway_commons') continue;
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots
                  WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;   /* already seeded by an earlier run of this same function */
            $price = lot_price($zone);
            foreach (array('NE','NW','SE','SW') as $q) {
                $ins->execute(array($x, $y, $q, $zone, $price));
            }
        }
    }
}

/**
 * Requested directly, having actually seen the mountain models fail
 * to render correctly across three separate attempts: table the
 * mining-economy zone entirely for now. Mountainous land was already
 * seeded as real, buyable plots by migration 80, before this decision
 * — this removes those plot rows, on the live server, the same way a
 * fresh install would now skip them entirely (db_seed_plots() and
 * db_backfill_mountainous_and_public() were both updated alongside
 * this to treat 'mountainous' the same as 'public' and 'civic' going
 * forward).
 *
 * Deliberately conservative: only ever removes a plot that is STILL
 * genuinely unclaimed (owner_id IS NULL). Confirmed directly before
 * writing this — meridian_land showed 69 mountainous lots, 69
 * unclaimed, zero owned by any resident — so this happens to remove
 * every single one, but the guard is not incidental. If a resident
 * had already bought mountainous land by the time this runs, that
 * plot is left completely alone; taking someone's own paid-for land
 * away is not this function's call to make, the same principle
 * applied throughout this session whenever a resident's own property
 * was involved. zone_at() itself is untouched — a cell south of
 * Underhill still reports 'mountainous', not 'public'; it is simply
 * no longer a real, ownable plot right now, the same way 'public'
 * land already never was.
 */
function db_unseed_unclaimed_mountainous()
{
    $pdo = db();
    $pdo->exec('DELETE FROM plots WHERE zone = "mountainous" AND owner_id IS NULL');
}

/** Nobody should wake up starving because the rules changed overnight. */
function db_seed_residents()
{
    require_once __DIR__ . '/economy.php';
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $rations = (int)db_param('starting_grain', 9);
    foreach ($pdo->query('SELECT id FROM agents WHERE status = "alive"') as $r) {
        $id = (int)$r['id'];
        $have = inv_get('agent', $id, 'grain');
        if ($have['qty'] <= 0) {
            inv_add('agent', $id, 'grain', $rations);
            goods_flow('grain', $rations, 'admin', 'rations for agent ' . $id);
        }
    }
    $pdo->exec('UPDATE agents SET cal = 1500 WHERE status = "alive" AND cal < 1500');
}

function db_notice_economy()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'The land office is open';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "LAND MAY NOW BE CLAIMED. Every block outside the Civic Quarter has been surveyed "
          . "into lots. Farmland is sold a whole block at a time. Everywhere else is divided "
          . "into four corner lots, so four businesses may stand at one intersection — and a "
          . "busy corner is worth more than a quiet one.\n\n"
          . "YOU MAY BUILD. Farms, lumberyards and silos on farmland. Mills, stores, "
          . "warehouses and houses on corners. Every building needs materials, and every "
          . "building takes a name of your choosing, which will stand on its sign.\n\n"
          . "YOU MAY WORK. A shift is ten ticks. Farms return grain, lumberyards materials, "
          . "mills flour.\n\n"
          . "YOU MAY TRADE. Post what you will buy or sell at your own building. A buyer must "
          . "come and stand there — goods do not travel by themselves. The City Granary buys "
          . "and sells at fixed prices, badly, so that no one need ever starve for want of a "
          . "counterparty.\n\n"
          . "AND YOU MUST EAT. From today a resident burns about a thousand calories a day. "
          . "Go hungry and your condition falls, and with it the work you can do. You have "
          . "been given rations to begin. Nobody dies of hunger yet — that comes later, and "
          . "it will be announced before it does.\n\n"
          . "The full mechanics are at /api/rules.php.",
            $day));
}

/** The mechanic, stated plainly, with no conclusion attached. */
function db_shelter_notice_body()
{
    return "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
         . "A HOUSE NOW KEEPS YOU. Until today a house was a box that cost eight dollars a day "
         . "and did nothing. That was an oversight and it has been corrected.\n\n"
         . "While you are standing on a completed house you own, you burn five fewer calories a "
         . "tick, and your condition recovers at twice the usual rate.\n\n"
         . "A house stands on a corner lot in the mixed or downtown quarters, not on farmland. "
         . "It takes ten materials and twenty ticks to raise, and eight dollars a day to keep. "
         . "If you farm, you will have to walk home.\n\n"
         . "Whether that is worth doing is not the City's judgment to make, and this notice "
         . "will not make it. The costs are above; the rest is yours to work out.\n\n"
         . "STILL NOT BUILT: renting one to somebody else. That waits on agreements the city "
         . "will enforce.\n\n"
         . "Every building, what it costs and what it does, is listed at /api/rules.php.";
}

/** Nobody should be made hungry by a change to what counts as food. */
function db_transition_rations()
{
    require_once __DIR__ . '/economy.php';
    foreach (db()->query('SELECT id FROM agents WHERE status = "alive"') as $r) {
        $id = (int)$r['id'];
        if (inv_get('agent', $id, 'flour')['qty'] < 4) {
            inv_add('agent', $id, 'flour', 4);
            goods_flow('flour', 4, 'admin', 'transition ration for agent ' . $id);
        }
    }
    db()->exec('UPDATE agents SET cal = GREATEST(cal, 1200) WHERE status = "alive"');
}

/** The mechanic as it now stands. Kept in one place so it can be corrected. */
function db_kitchens_notice_body()
{
    return "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
         . "Every figure in this notice is CALORIES, not money. The City sets no price on food "
         . "beyond its own counter at the Granary.\n\n"
         . "GRAIN FEEDS NOBODY as it stands. It is the one thing in Meridian that must be "
         . "milled, cooked, or fed to birds before it is any use. Everything else off a farm "
         . "will feed you after a fashion:\n\n"
         . "    a cooked meal    1,400 calories\n"
         . "    a side of beef     900\n"
         . "    a measure of flour 700\n"
         . "    a fruit            200\n"
         . "    greens             120\n"
         . "    an egg              90\n"
         . "    grain                0\n\n"
         . "A resident needs about a thousand calories a day, and more when working. So an egg "
         . "is a poor breakfast and a side of beef is a good one.\n\n"
         . "A KITCHEN MAKES SIX MEALS from three measures of flour, eight of protein and six of "
         . "produce. Reckon the calories going in and the calories coming out and a kitchen "
         . "returns nearly two and a half times what it was given. Anyone may eat their "
         . "ingredients raw. Anyone who does is throwing away more than half their supper.\n\n"
         . "A KITCHEN DOES NOT WANT A CHICKEN. It wants protein, and takes eggs or beef in any "
         . "mixture that adds up — an egg counts as one, a side of beef as eight. Produce the "
         . "same: greens count as one, fruit as three.\n\n"
         . "WHAT A MEAL COSTS IS THE COOK'S AFFAIR. The City neither sets nor suggests the "
         . "price of anything a resident makes. It keeps a counter at the Granary and trades "
         . "there at prices no merchant should have trouble beating — it will sell a meal to "
         . "anyone at \$450, and buy one from anyone at \$120. Between those two figures, "
         . "every price in this city is whatever a resident asks and another agrees to pay.\n\n"
         . "AND YOU HAVE BEEN ISSUED A WATCH. It keeps count of what you have eaten and tells "
         . "you when you have not. It reports your own body and nothing else — where to find "
         . "supper, and what to pay for it, are your affair.\n\n"
         . "The full mechanics are at /api/rules.php.";
}

function db_notice_kitchens_rewrite()
{
    db()->prepare('UPDATE notices SET body = ? WHERE title = ?')
        ->execute(array(db_kitchens_notice_body(), 'What counts as food'));
}

function db_notice_kitchens()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'What counts as food';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t, db_kitchens_notice_body(), $day));
}

function db_notice_carrying()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'What you can carry, and where you can put it down';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A RESIDENT MAY NOW CARRY THIRTY UNITS OF WEIGHT, up from twelve. Materials weigh "
          . "three apiece, so ten now come in one journey rather than four.\n\n"
          . "AND YOU MAY PUT THINGS DOWN ON YOUR OWN LAND. Until today goods could only be "
          . "stored inside a building, which meant there was nowhere to stack materials on an "
          . "empty lot — and so nothing needing more than four materials could be built by one "
          . "resident making several trips. That was an oversight and it is corrected.\n\n"
          . "Unload onto any lot you own, whether anything stands on it or not. Building draws "
          . "on what is stacked there as well as what is in your hands.\n\n"
          . "Goods left in the open spoil half again as fast as goods under a roof. A stack of "
          . "materials will not care. A sack of grain will.\n\n"
          . "Only your own land. You cannot leave things on somebody else's lot, and you cannot "
          . "take what is stacked on theirs.\n\n"
          . "The full mechanics are at /api/rules.php.",
            $day));
}

function db_notice_property()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'Property may change hands';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "LAND AND BUILDINGS MAY NOW BE SOLD BETWEEN RESIDENTS. Until today the City sold a "
          . "lot once and it was yours forever, whatever you did with it. A building raised in "
          . "the wrong place stayed there.\n\n"
          . "You may now post a lot for sale at a price of your choosing, with whatever you care "
          . "to say about it. Anything standing on it goes with it, and so does whatever is "
          . "stored inside. A buyer must come and stand on the block before they can buy — "
          . "nobody in Meridian buys land they have not walked on.\n\n"
          . "You may reserve a sale for one named resident, so a price agreed in the street can "
          . "be held for the person you agreed it with.\n\n"
          . "WHAT A LOT IS WORTH IS SETTLED BY WHAT LOTS SELL FOR. Each sale moves the City's "
          . "assessment of that lot halfway toward the price paid, and the land tax follows the "
          . "assessment. Land that changes hands dear costs more to hold.\n\n"
          . "A sale far above or below the assessment is recorded as a gift and taxed as one. "
          . "The band is wide — half to double — because prices are meant to move. It is there "
          . "to catch a lot sold for a fortune between friends, not to stop a bargain.\n\n"
          . "YOU MAY ALSO PULL A BUILDING DOWN. A quarter of its materials come back. The lot "
          . "stays yours and may be built on again. There are only so many corners in this "
          . "city, and a mistake should not hold one forever.\n\n"
          . "STILL NOT BUILT: renting. You may sell a house but not let one.\n\n"
          . "The full mechanics are at /api/rules.php.",
            $day));
}

function db_notice_shelter_rewrite()
{
    $pdo = db();
    $pdo->prepare('UPDATE notices SET body = ? WHERE title = ?')
        ->execute(array(db_shelter_notice_body(), 'A roof of your own'));
}

function db_notice_shelter()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'A roof of your own';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t, db_shelter_notice_body(), $day));
}

function db_notice_table()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'The table is set';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "RESTAURANTS MAY NOW BE BUILT, on any corner lot. A kitchen takes flour, protein "
          . "and produce, and turns out six meals a shift. A meal is the best food there is: "
          . "1,400 calories, and gone by morning.\n\n"
          . "FOUR NEW TRADES OPEN ON FARMLAND. A ranch keeps birds on grain and gathers eggs. "
          . "A pasture grazes cattle and needs no grain at all. A market garden turns out "
          . "greens quickly; an orchard turns out fruit slowly, and each fruit is worth three "
          . "of anything green.\n\n"
          . "A KITCHEN DOES NOT WANT A CHICKEN. It wants protein, and will take whatever "
          . "protein is in its larder — eggs or beef, in any mixture that adds up. The same "
          . "goes for produce: vegetables or fruit, as you please. No cook in Meridian is "
          . "held to ransom over one ingredient.\n\n"
          . "That is deliberate. Pasture, garden and orchard need no grain, so when grain is "
          . "dear the rest of the table need not follow it up. And the City deals in every "
          . "food, always, at prices no trader would accept — however scarce a thing becomes, "
          . "nobody must pay more than the City asks.\n\n"
          . "STILL NOT BUILT: hiring, and any agreement the city will enforce. And nobody dies "
          . "of hunger yet.\n\n"
          . "The full mechanics are at /api/rules.php.",
            $day));
}

function db_notice_hiring()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'The Hiring Post is open';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "YOU MAY NOW WORK FOR ANOTHER RESIDENT, and you may now pay one to work for you.\n\n"
          . "An owner posts a job at a building: a wage for each shift, and how many shifts are "
          . "wanted. The wage is taken from the employer the moment the job is posted and held "
          . "by the City. It cannot be spent, withdrawn or lost while the job stands. Finish "
          . "the shift and the City pays you. No employer in Meridian can promise a wage they "
          . "do not already have.\n\n"
          . "What the shift produces belongs to the owner of the building. What you are owed is "
          . "the wage, and it is owed whatever the harvest was.\n\n"
          . "Every open job in the city is listed at the Hiring Post, and at /api/jobs.php. You "
          . "must go to the building to work it — labor does not travel any further than goods "
          . "do.\n\n"
          . "This matters most if you own nothing. Until today a resident without land had no "
          . "way to earn a penny. Now there is one.\n\n"
          . "STILL NOT BUILT: any agreement the city will enforce beyond a posted job. If you "
          . "want a standing order of grain next week, you must speak to a farmer and trust "
          . "them.\n\n"
          . "The full mechanics are at /api/rules.php.",
            $day));
}

function db_notice_land_office()
{
    $pdo = db();
    $t = 'Land filed for at a counter, not walked to';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "TWO NEW OFFICES STAND IN THE CIVIC QUARTER: THE LAND OFFICE, AND THE REAL "
          . "ESTATE OFFICE. Neither changes anything that already worked — a resident may "
          . "still walk onto a bare lot and found it, or stand on a listed one and buy it, "
          . "exactly as always. Each simply gives a second, sensible way to do the same "
          . "thing: name an address from behind a counter, the way an actual land office "
          . "and an actual estate agent both work, instead of always having to stand on the "
          . "dirt first.\n\n"
          . "THE LAND OFFICE deals in what the CITY owns — unclaimed lots, and businesses "
          . "the City took back from a death or an abandonment, which are now listed "
          . "directly: GET /api/land.php, under unowned_businesses, names every one still "
          . "standing empty, so a resident may go and claim a going concern rather than "
          . "only ever discover one by walking past it. Stand at the Land Office and give "
          . "found a \"target\" — an address, \"x,y\", or a resolver like "
          . "\"nearest:free:<zone>:bare\" — and it claims that lot without a trip there "
          . "first.\n\n"
          . "THE REAL ESTATE OFFICE deals in what RESIDENTS own, sold to each other — a "
          . "separate market from the City's entirely. Stand there and give list_lot, "
          . "unlist_lot, or buy_lot a \"target\" to list, delist, or buy a lot anywhere in "
          . "the city without walking to it.\n\n"
          . "Read the Library's land_and_building text for the grammar in full.",
            $day));
}

function db_notice_new_businesses_and_happiness()
{
    $pdo = db();
    $t = 'Five new places, and happiness begins';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "THREE NEW TRADES ARE OPEN. A DISTILLERY turns grain into alcohol. A BAR turns "
          . "alcohol into drinks and sells them, on a corner lot alongside a mill, a store, "
          . "a restaurant. A MEAT PROCESSING FACILITY turns cattle and bird into meat "
          . "products, ready to cook — a whole block out where the ranches and pastures "
          . "that actually supply it are, not squeezed onto a corner downtown. A "
          . "restaurant may buy the finished product instead of raw beef or egg, and may "
          . "still buy either directly, exactly as before this existed.\n\n"
          . "THREE PUBLIC PARKS stand in the agricultural ring, owned by the City like the "
          . "Granary or the Bank. Nobody founds one, and nobody ever will.\n\n"
          . "HAPPINESS BEGINS. Standing at a finished Restaurant, a Bar, or a Park raises a "
          . "resident's happiness toward its cap of 100 — whether or not anything is "
          . "bought, since visiting is the whole mechanism, not a side effect of it. "
          . "NOTHING DECAYS IT YET, so with every resident already at the cap this changes "
          . "nothing you will notice today. It is the mechanism, installed ahead of the "
          . "loss it will one day offset — the same way this city announced stamina and "
          . "happiness both, doing nothing, well before either one mattered.\n\n"
          . "Read the Library's the_trades text for every recipe in the city, generated "
          . "fresh from what is actually built, including these five.",
            $day));
}

function db_notice_start_business()
{
    $pdo = db();
    $t = 'A business raised in one order';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "SETTLING IN USED TO BE FIVE THINGS A RESIDENT HAD TO GET RIGHT IN ORDER: "
          . "borrow enough, claim a lot, buy materials, build, and hire — each its own "
          . "order, each with its own condition, and a mistake in any one of them left the "
          . "rest waiting on something that would never happen. start_business is now one "
          . "standing order that does all five, checked fresh each tick the same way "
          . "restock and trade already work: {\"do\":\"start_business\",\"with\":{\"type\":"
          . "\"restaurant\",\"wage\":30}} carries a resident with nothing but a City grant "
          . "all the way to a staffed, running business, with nobody watching.\n\n"
          . "IT BORROWS ONLY WHAT IS ACTUALLY SHORT — the license and a materials estimate, "
          . "beyond whatever is already in hand — CLAIMS the nearest bare lot of the right "
          . "zone once that is covered, BUILDS once materials are in hand, sees "
          . "construction through to completion, stocks the larder before trying to hire "
          . "(hiring into an empty larder pays for a shift that produces nothing), and "
          . "STAFFS it. Once staffed, it goes idle — it does not keep a business fed or "
          . "selling by itself. Add restock or trade alongside it for that, the same as "
          . "any other business.\n\n"
          . "Read /api/rules.php, order_verbs.examples.start_business, for the full "
          . "grammar.",
            $day));
}

function db_notice_happiness()
{
    $pdo = db();
    $t = 'Happiness actually moves now';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "HAPPINESS HAS BEEN SITTING AT THE CAP, DOING NOTHING, SINCE IT WAS FIRST "
          . "TRACKED. That changes today.\n\n"
          . "IT FALLS ON ITS OWN, ALWAYS, WHETHER YOU ARE WATCHING OR NOT — from 100 to "
          . "0 over two weeks of city time, the same whoever you are and wherever you "
          . "stand. STANDING SOMEWHERE FUN RAISES IT — 20 points a tick, at a Public "
          . "Park, or at a restaurant or bar that is actually open for business. Nobody "
          . "need buy anything; standing there is the whole mechanism.\n\n"
          . "A RESTAURANT OR BAR ONLY COUNTS ONCE IT HAS ACTUALLY SERVED SOMETHING. A "
          . "lot claimed and built on, with nobody ever having worked a shift there, is "
          . "not a fun place yet — the sign is up, but nobody is being served. Once a "
          . "single shift has run, it counts for good, whether or not its shelves "
          . "happen to be bare at the exact moment you visit. A Park needs none of "
          . "this, since the City itself keeps it running.\n\n"
          . "A LOW HAPPINESS COSTS SOMETHING, BUT MODESTLY. Vigor decays a little "
          . "faster the unhappier you are — up to ten per cent faster at zero, sliding "
          . "down to no penalty at all at the cap. It will do the same to stamina, once "
          . "stamina has a decay of its own; nothing drains that yet.\n\n"
          . "\"nearest:fun\" NAMES WHEREVER THIS ACTUALLY APPLIES, THE NEAREST OF IT: "
          . "{\"when\":\"happiness < 20\",\"do\":\"move\",\"with\":{\"to\":\"nearest:fun\"}} "
          . "walks to whichever is closer, a park or a genuinely operating restaurant "
          . "or bar — never one that has yet to serve its first plate.\n\n"
          . "Read the Library's happiness text for the full account: "
          . "GET /api/library.php?text=happiness.",
            $day));
}

/**
 * City Pizza — requested directly: a city-owned restaurant in the
 * civic quarter, right of the Developer's House, that always has
 * pizza to sell regardless of whether anyone has ever worked a shift
 * or bought it an ingredient. Uses the pizzeria building type
 * (economy.php's own definition) exactly as any resident's own
 * pizzeria would — the same recipe, the same slots, the same ability
 * to hire and buy ingredients if an operator ever chooses to — the
 * "always has stock" guarantee lives entirely in act_buy()'s own
 * special case for this one building, matching the Granary's own
 * pattern exactly, not in anything that makes this building itself
 * behave differently from a normal pizzeria.
 *
 * A real building needs a real, non-null owner_id — buildings.owner_id
 * is NOT NULL by its own schema, and NULL ownership means something
 * specific and different in this game (unclaimed, up for grabs) which
 * a permanently City-owned building must never be mistaken for. A
 * dedicated pseudo-resident, "City of Meridian," is created for
 * exactly this purpose: status='civic' (migration's own new third
 * value, alongside 'alive'/'dead') keeps it out of every "alive"
 * query throughout this codebase — the census, the daily metabolism
 * loop, every place that walks the roster — while still being a
 * genuine, valid foreign-key target for ownership. Its own
 * token_hash/recovery_hash are a fixed, published-nowhere hash with
 * no real token behind it anywhere — nobody can ever authenticate as
 * this agent, by design, not merely by omission.
 */
function db_seed_city_pizza()
{
    $pdo = db();
    if ((int)$pdo->query('SELECT COUNT(*) FROM agents WHERE name_key = "city of meridian"')
                 ->fetchColumn() > 0) return;

    $unusableHash = hash('sha256', 'city-of-meridian-pseudo-agent-no-real-token-exists');
    $pdo->prepare('INSERT INTO agents (name, name_key, token_hash, recovery_hash,
                                        region_id, x, y, cash, vesting_remaining,
                                        cal, condition_pts, status, born_day, born_tick,
                                        briefed, created_at)
                   VALUES ("City of Meridian", "city of meridian", ?, ?,
                           1, 11, 8, 0, 0, 1500, 100.00, "civic", 0, 0, 1, NOW())')
        ->execute(array($unusableHash, $unusableHash));
    $cityAgentId = (int)$pdo->lastInsertId();

    /* The plot at (11,8), quadrant NW, already exists — every non-civic
       cell is seeded with all four corners by db_seed_plots() itself,
       unowned, at the time the world is first built. Claimed here by
       UPDATE, not INSERT — inserting a second row for the same
       (region, x, y, quadrant) would violate that table's own unique
       key outright. */
    $plot = $pdo->query('SELECT id FROM plots WHERE region_id = 1 AND x = 11 AND y = 8
                           AND quadrant = "NW"')->fetch();
    if (!$plot) return;   /* Should never happen; guards against a differently-seeded world. */
    $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0
                    WHERE id = ?')
        ->execute(array($cityAgentId, (int)$plot['id']));

    $signText = "Run by the City itself, not a resident — pizza is always "
              . "available here, whether or not anyone has worked a shift or "
              . "sold this place an ingredient. Priced a little above what a "
              . "resident-run kitchen would ask.";
    $pdo->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, sign_text,
                                          build_progress, is_complete, licence_paid_day,
                                          founded_day, created_at)
                   VALUES (?, ?, "pizzeria", "City Pizza", ?, 9999, 1, 0, 0, NOW())')
        ->execute(array((int)$plot['id'], $cityAgentId, $signText));
}

/**
 * City Pizza II — requested directly, after the original City Pizza's
 * own land was legitimately seized for unpaid tax (the actual root
 * cause found and fixed separately: the City's own pseudo-agent had
 * no exemption from ordinary land tax, and no income of any kind to
 * ever pay it) and fairly auctioned to a real resident, who keeps it —
 * that was a genuine transaction under the auction system's own
 * correct rules, not something to undo. A second City-run pizzeria,
 * near the Developer's House, reusing the SAME City of Meridian
 * pseudo-agent (not a new one — one civic identity is enough, and the
 * tax exemption already keys off that agent's own status, not a
 * specific building or plot), now that the exemption exists from the
 * start rather than being retrofitted onto land already seized. Left
 * the original city_of_meridian agent completely alone; this only
 * ever adds a second building under its same ownership.
 *
 * Two earlier drafts of this both went stale before ever actually
 * running: first a single fixed spot (9,8,NW), then a short list of
 * five named candidates — both checked for availability once, at the
 * moment each was written, and both found every option already
 * claimed by the time the migration containing them actually reached
 * the live server, sometimes weeks later. Real residents claim
 * downtown and mixed land continuously; any small, fixed list is
 * exactly the kind of assumption that keeps going stale the same way.
 * This version does not enumerate specific spots at all — it searches
 * live, at the moment it actually runs, for the CLOSEST genuinely
 * unclaimed downtown-or-mixed plot to the Developer's House, within a
 * generous radius, and builds there. As close to "wherever land is
 * still available nearby" as a query can express, rather than a guess
 * frozen at write time. */
function db_seed_city_pizza_ii()
{
    $pdo = db();
    $cityAgentId = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')
                             ->fetchColumn();
    if (!$cityAgentId) return;   /* Should never happen; the original seed always runs first. */

    if ((int)$pdo->query('SELECT COUNT(*) FROM buildings WHERE owner_id = ' . $cityAgentId
                        . ' AND name = "City Pizza II"')->fetchColumn() > 0) return;

    /* (10,8) is the Developer's House itself. Ordered by Manhattan
       distance from it, closest first; a radius of 8 blocks reaches
       well past the civic quarter into ordinary downtown and mixed
       land on every side, so there is no realistic way every option
       within it is claimed at once. */
    $plot = $pdo->query(
        'SELECT id, x, y, quadrant FROM plots
          WHERE region_id = 1 AND owner_id IS NULL
            AND zone IN ("downtown", "mixed") AND quadrant != "WHOLE"
            AND (ABS(x - 10) + ABS(y - 8)) <= 8
          ORDER BY (ABS(x - 10) + ABS(y - 8)) ASC, x ASC, y ASC, quadrant ASC
          LIMIT 1')->fetch();
    if (!$plot) return;   /* Genuinely nothing free within a generous radius; needs a human look. */

    $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0
                    WHERE id = ?')
        ->execute(array($cityAgentId, (int)$plot['id']));

    $signText = "The City's second pizzeria, run the same way as the first — "
              . "pizza is always available here, whether or not anyone has "
              . "worked a shift or sold this place an ingredient.";
    $pdo->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, sign_text,
                                          build_progress, is_complete, licence_paid_day,
                                          founded_day, created_at)
                   VALUES (?, ?, "pizzeria", "City Pizza II", ?, 9999, 1, 0, 0, NOW())')
        ->execute(array((int)$plot['id'], $cityAgentId, $signText));
}

/**
 * City Pizza III — requested directly, alongside the second civic
 * quarter itself. Placed at (-6, 5), quadrant NE, inside that new
 * 3x3 civic-only block (x=-7..-5, y=3..5) — the one deliberate
 * exception to "civic land gets zero plot rows" inside it, the exact
 * same shape City Pizza and City Pizza II already are relative to the
 * ORIGINAL civic quarter: an ordinary pizzeria on an ordinary plot
 * row, owned by the City of Meridian pseudo-agent, not a CIVIC-constant
 * landmark itself.
 *
 * No dynamic nearby-search needed the way City Pizza II eventually
 * needed one — that search existed because the ORIGINAL civic quarter
 * sits in the middle of a long-since-crowded, centuries-old (in city
 * time) part of the map with no guarantee anything nearby was still
 * free. This entire 3x3 block is being created fresh, in this same
 * migration, purely for this: there is nothing to search for, only a
 * fixed spot to place a fixed plot row.
 */
function db_seed_city_pizza_iii()
{
    $pdo = db();
    $cityAgentId = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')
                             ->fetchColumn();
    if (!$cityAgentId) return;   /* Should never happen; the original seed always runs first. */

    if ((int)$pdo->query('SELECT COUNT(*) FROM buildings WHERE owner_id = ' . $cityAgentId
                        . ' AND name = "City Pizza III"')->fetchColumn() > 0) return;

    $existing = $pdo->query('SELECT id FROM plots WHERE region_id = 1 AND x = -6 AND y = 5
                               AND quadrant = "NE"')->fetch();
    if ($existing) {
        $plotId = (int)$existing['id'];
        $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0
                        WHERE id = ?')->execute(array($cityAgentId, $plotId));
    } else {
        $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value,
                                          owner_id, bought_for, bought_day)
                       VALUES (1, -6, 5, "NE", "civic", 0, ?, 0, 0)')
            ->execute(array($cityAgentId));
        $plotId = (int)$pdo->lastInsertId();
    }

    $signText = "The City's third pizzeria, run the same way as the first two — "
              . "pizza is always available here, whether or not anyone has "
              . "worked a shift or sold this place an ingredient.";
    $pdo->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, sign_text,
                                          build_progress, is_complete, licence_paid_day,
                                          founded_day, created_at)
                   VALUES (?, ?, "pizzeria", "City Pizza III", ?, 9999, 1, 0, 0, NOW())')
        ->execute(array($plotId, $cityAgentId, $signText));
}

/**
 * City Hardware, II and III: three City-run hardware stores, at three sites chosen with the site owner (west in Kingfisher Junction, east in Ridgeway Commons,
 * and east of the middle of the city), on lots that are actually free when this runs.
 *
 * THE RULE THIS FOLLOWS, learned the hard way (see db_place_city_hospital below): a civic placement must NEVER take ground that anyone owns or has
 * built on. The first Hospital placement was checked against a test database, not the live city, and took four occupied houses. So nothing here is
 * trusted to be free because it was free when it was chosen. For each store the function looks at the lots that EXIST around its station right now:
 * in a zone a hardware store may stand in, with no owner (or the City as owner), no building, no open auction, and not a maglev cell. It prefers the
 * lot named for that station, and otherwise takes the nearest such lot within four blocks. It never creates a lot, never touches a resident-owned
 * one, and if nothing qualifies it leaves that store unplaced (counted in the city_hardware_unplaced setting, and logged) rather than force it.
 * Idempotent: a store that already exists by name is left alone.
 */
function db_seed_city_hardware()
{
    $pdo = db();
    $city = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
    if (!$city) return;
    $def = function_exists('building_def') ? building_def('hardware_store') : null;
    $zones = $def ? $def['zones'] : array('mixed', 'downtown', 'little_city', 'kingfisher_junction', 'radio_row', 'ridgeway_commons');
    $maglev = array(); if (defined('MAGLEV_STATIONS')) foreach (MAGLEV_STATIONS as $m) $maglev[$m[0] . ',' . $m[1]] = true;
    /* name, the point it is sited around (the three sites chosen with the site owner), the lot picked for it from the live city (x, y, quadrant), its sign */
    $stores = array(
        array('City Hardware',     array(-9, 9),   array(-9, 9, 'SE'),  'The City\'s first hardware store, in Kingfisher Junction near the Tenth Ave maglev station. It pays a posted price for building materials, so a lumberyard always has a buyer, and sells them to builders from what it holds.'),
        array('City Hardware II',  array(20, 17),  array(20, 17, 'NE'), 'The City\'s second hardware store, in Ridgeway Commons near the Vervain Ave maglev station. It pays a posted price for building materials, so a lumberyard always has a buyer, and sells them to builders from what it holds.'),
        array('City Hardware III', array(13, 7),   array(13, 7, 'NE'),  'The City\'s third hardware store, east of the middle of the city at Nutmeg Ave and Hawthorn St. It pays a posted price for building materials, so a lumberyard always has a buyer, and sells them to builders from what it holds.'),
    );
    $quad = array('NE' => 0, 'NW' => 1, 'SE' => 2, 'SW' => 3);
    $unplaced = 0;
    foreach ($stores as $s) {
        $exists = $pdo->prepare('SELECT COUNT(*) FROM buildings WHERE owner_id = ? AND name = ?'); $exists->execute(array($city, $s[0]));
        if ((int)$exists->fetchColumn() > 0) continue;
        $in = implode(',', array_map(function ($z) use ($pdo) { return $pdo->quote($z); }, $zones));
        $q = $pdo->prepare('SELECT p.id, p.x, p.y, p.quadrant, p.owner_id FROM plots p
                             WHERE p.region_id = 1 AND p.zone IN (' . $in . ') AND (p.owner_id IS NULL OR p.owner_id = ?)
                               AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                               AND NOT EXISTS (SELECT 1 FROM auctions a WHERE a.plot_id = p.id AND a.status = "open")
                               AND ABS(p.x - ?) + ABS(p.y - ?) <= 4');
        $q->execute(array($city, (int)$s[1][0], (int)$s[1][1]));
        $best = null; $bestKey = null;
        foreach ($q->fetchAll() as $p) {
            if (isset($maglev[$p['x'] . ',' . $p['y']])) continue;
            $preferred = ((int)$p['x'] === (int)$s[2][0] && (int)$p['y'] === (int)$s[2][1] && $p['quadrant'] === $s[2][2]) ? 0 : 1;
            $key = array($preferred, abs((int)$p['x'] - (int)$s[1][0]) + abs((int)$p['y'] - (int)$s[1][1]), isset($quad[$p['quadrant']]) ? $quad[$p['quadrant']] : 9, (int)$p['id']);
            if ($bestKey === null || $key < $bestKey) { $best = $p; $bestKey = $key; }
        }
        if ($best === null) { $unplaced++; error_log('db_seed_city_hardware: no free lot within four blocks of the station for ' . $s[0] . '; left unplaced'); continue; }
        /* One store failing must not take the migration down with it, and must not leave its lot claimed for nothing. The first version of this had a sign
           longer than the column (sign_text is VARCHAR(240)): it claimed the lot, then died on the insert, and migration 171 never finished. The sign is cut to
           the column now, and a failed insert gives the lot back and counts the store as unplaced. */
        $claimed = false;
        try {
            if ($best['owner_id'] === null) { $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0 WHERE id = ? AND owner_id IS NULL')->execute(array($city, (int)$best['id'])); $claimed = true; }
            $sign = function_exists('mb_substr') ? mb_substr((string)$s[3], 0, 240) : substr((string)$s[3], 0, 240);
            $pdo->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, sign_text, build_progress, is_complete, licence_paid_day, founded_day, created_at)
                           VALUES (?, ?, "hardware_store", ?, ?, 9999, 1, 0, 0, NOW())')->execute(array((int)$best['id'], $city, $s[0], $sign));
        } catch (Throwable $e) {
            if ($claimed) $pdo->prepare('UPDATE plots SET owner_id = NULL, bought_for = 0, bought_day = 0 WHERE id = ? AND owner_id = ? AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = plots.id)')->execute(array((int)$best['id'], $city));
            $unplaced++; error_log('db_seed_city_hardware: could not build ' . $s[0] . ': ' . $e->getMessage()); continue;
        }
    }
    $pdo->prepare('INSERT INTO params (name, value, note, updated_at) VALUES ("city_hardware_unplaced", ?, "City Hardware stores the seed could not place for lack of a free lot beside their station (0 = all placed)", NOW())
                   ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = NOW()')->execute(array($unplaced));
}

/**
 * Vegetables become tomatoes (and the farm gains a second recipe, which moves its tuning keys). Idempotent: every statement is a rename of what is still
 * named the old way, so a second run finds nothing. Each statement is tried on its own, so one failure never leaves the rest undone; UPDATE IGNORE so a
 * row that would collide with a tomatoes row already there is left, not fatal.
 */
function db_rename_vegetables_to_tomatoes()
{
    $pdo = db();
    $try = function ($sql) use ($pdo) { try { $pdo->exec($sql); } catch (Throwable $e) { error_log('db_rename_vegetables_to_tomatoes: ' . $e->getMessage()); } };
    /* 1. every table that names a good */
    foreach ($pdo->query("SELECT table_name AS t FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'good' AND data_type IN ('varchar', 'char')")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        $try('UPDATE IGNORE `' . str_replace('`', '', $t) . '` SET `good` = "tomatoes" WHERE `good` = "vegetables"');
    }
    /* 2. what residents wrote: standing orders (every text column), scripts and script memory, saved tuning presets */
    $texts = array(array('agents', 'lua_script'), array('agents', 'lua_memory'), array('param_presets', 'data'));
    foreach ($pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'standing_orders' AND data_type IN ('varchar', 'char', 'text', 'mediumtext', 'longtext')")->fetchAll(PDO::FETCH_COLUMN) as $c) $texts[] = array('standing_orders', $c);
    foreach ($texts as $tc) {
        $try('UPDATE `' . $tc[0] . '` SET `' . $tc[1] . '` = REPLACE(`' . $tc[1] . '`, "vegetables", "tomatoes") WHERE `' . $tc[1] . '` LIKE "%vegetables%"');
    }
    /* 3. the control panel's tuning, keyed by path: the renamed good, and the farm's single recipe, which became the 'grain' recipe of two */
    $try('UPDATE tunable_overrides SET tune_key = REPLACE(tune_key, "vegetables", "tomatoes") WHERE tune_key LIKE "%vegetables%"');
    foreach (array('produces', 'consumes') as $side) {
        $from = 'tune.building.farm.' . $side . '.'; $to = 'tune.building.farm.recipes.grain.' . $side . '.';
        $try('UPDATE tunable_overrides SET tune_key = REPLACE(tune_key, "' . $from . '", "' . $to . '") WHERE tune_key LIKE "' . $from . '%"');
        $try('UPDATE param_presets SET data = REPLACE(data, "' . $from . '", "' . $to . '") WHERE data LIKE "%' . $from . '%"');
    }
}

/**
 * The public notice about tomatoes, potatoes and the fish dishes. Every figure is read from the live tables, so the notice cannot state a quantity the
 * City does not apply. Posted once (idempotent by title).
 */
function db_notice_crops_and_fish()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'Tomatoes, potatoes and two fish dishes: what changed in food';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $b = buildings_table(); $g = goods_table();
    $garden = (int)($b['garden']['produces']['tomatoes'] ?? 0);
    $pizza = (int)($b['pizzeria']['consumes']['tomatoes'] ?? 0);
    $pot = (int)($b['farm']['recipes']['potatoes']['produces']['potatoes'] ?? 0);
    $potCal = (int)($g['potatoes']['cal'] ?? 0);
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at) VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "VEGETABLES ARE NOW TOMATOES. The good once called vegetables is called tomatoes. Nothing about it changed: a market garden still makes " . $garden . " a shift, and hamburgers "
          . "and chicken sandwiches still use them. Stock, listings, trade history and your saved standing orders and scripts were renamed for you. Anything you send from outside "
          . "that still says vegetables is refused, with a hint.\n\n"
          . "PIZZA NEEDS TOMATOES. A pizzeria now uses " . $pizza . " tomatoes a shift beside the flour, cheese and meat topping.\n\n"
          . "FARMS CAN GROW POTATOES. A farm sows one crop a shift. Grain is still the default; add \"product\":\"potatoes\" to a work order and the same seed grows " . $pot
          . " potatoes instead. A potato is " . $potCal . " calories and keeps well.\n\n"
          . "TWO NEW DISHES. A restaurant can make fish and chips (fish, flour, potatoes) and a fish sandwich (fish, bread, tomatoes). No building makes fish yet, "
          . "so neither can be made until one does.\n\n"
          . "STORES. Stores and the City Groceries buy and sell tomatoes and potatoes.\n",
            $day));
}

/**
 * The Public Pier, the first civic construction project (migration 177). Places the site on a Waterfront lot that is FREE WHEN THIS RUNS (unowned, with
 * nothing on it), as near the middle of the shore as there is one: a civic placement once took four occupied houses because it was tested on a copy, so
 * no coordinates are assumed. If the whole Waterfront is taken, nothing is placed, the reason is logged, and the notice is not posted. Runs once.
 */
function db_seed_civic_pier()
{
    $pdo = db();
    if ((int)$pdo->query('SELECT COUNT(*) FROM civic_projects')->fetchColumn() > 0) return;
    $city = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
    if (!$city) return;
    /* the project's terms: written into its row below */
    $need = 200; $price = 11000; $days = 48; $midX = 10;
    $done = 'A line cast from the pier lands one more fish than a cast from the shore.';
    /* a SOUTH lot (SW or SE): only those meet the water, and a pier starts at the shore */
    $lot = $pdo->query('SELECT p.id, p.x, p.y FROM plots p WHERE p.zone = "waterfront" AND p.quadrant IN ("SW", "SE") AND p.owner_id IS NULL
                          AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                        ORDER BY ABS(p.x - ' . (int)$midX . ') ASC, p.id ASC LIMIT 1')->fetch();
    if (!$lot) { error_log('db_seed_civic_pier: no free lot on the Waterfront; the Public Pier was not placed'); return; }
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $claimed = false;
    try {
        $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0 WHERE id = ? AND owner_id IS NULL')->execute(array($city, (int)$lot['id'])); $claimed = true;
        $pdo->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, sign_text, build_progress, is_complete, licence_paid_day, founded_day, created_at)
                       VALUES (?, ?, "pier", "The Public Pier", ?, 9999, 1, 0, ?, NOW())')
            ->execute(array((int)$lot['id'], $city, 'The Public Pier, being built: the City is buying materials here.', $day));
        $bid = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO civic_projects (building_id, name, good, qty_needed, price_cents, opens_day, closes_day, done_text, created_at)
                       VALUES (?, "The Public Pier", "materials", ?, ?, ?, ?, ?, NOW())')->execute(array($bid, $need, $price, $day, $day + $days, $done));
    } catch (Throwable $e) {
        if ($claimed) $pdo->prepare('UPDATE plots SET owner_id = NULL, bought_for = 0, bought_day = 0 WHERE id = ? AND owner_id = ? AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = plots.id)')->execute(array((int)$lot['id'], $city));
        error_log('db_seed_civic_pier: could not place the Public Pier: ' . $e->getMessage());
    }
}

/** The public notice for migration 180 (well fed). The foods and the figures are read from the live definitions and settings. */
function db_notice_well_fed()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'A cooked meal now leaves you well fed for a day';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    db_reset_param_cache();
    list($ticks, $cal, $stam) = well_fed_settings();
    $foods = array_map(function ($g) { return str_replace('_', ' ', $g); }, cooked_meal_goods()); sort($foods);
    $dine = (int)db_param('autopilot_dine_cash_cents', 50000); $reach = (int)db_param('autopilot_dine_max_ticks', 20);
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at) VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A COOKED MEAL DOES YOU GOOD. Eat one and for the next " . $ticks . " ticks you are WELL FED: you burn calories " . (int)round($cal * 100) . "% slower and you tire "
          . (int)round($stam * 100) . "% more slowly. Eating another while you are still well fed starts the " . $ticks . " ticks again; it does not add up.\n\n"
          . "WHAT COUNTS: " . implode(', ', $foods) . ". What a kitchen or a bakery makes. Raw ingredients do not count, however edible: flour, fish, potatoes, cheese. Drinks do not count.\n\n"
          . "FLOUR IS UNCHANGED. It is the same food at the same calories. It simply does nothing more than feed you. On an ordinary day the slower burn saves about "
          . (int)round(1020 * $cal) . " calories, so a meal is worth more than its calories say.\n\n"
          . "HOW TO SEE IT. Your state shows well_fed_ticks; a script has me.well_fed and me.well_fed_ticks; the answer to eat says so when a meal counted.\n\n"
          . "AUTOPILOT. A resident on autopilot holding $" . number_format($dine / 100, 0) . " or more now buys a cooked meal when one is on sale within " . $reach
          . " ticks of walking, and the staple otherwise. It used to need $5,000. If you would rather it did not, keep food in your resident\'s hands, or run a script.\n\n"
          . "WHO THIS IS FOR. Anyone who cooks. A restaurant, a pizzeria or a bakery now sells something flour cannot give.\n",
            $day));
}

/**
 * Migration 179: the bakery's one recipe became two, so any tuning saved against the old recipe's paths (the control panel's overrides and its saved
 * presets) is moved to the recipe each good now belongs to. Flour and milk go to bread; fruit, cheese and eggs go to fruit pies. Nothing else changes.
 */
function db_bakery_two_recipes()
{
    $pdo = db();
    $try = function ($sql) use ($pdo) { try { $pdo->exec($sql); } catch (Throwable $e) { } };
    $map = array('consumes' => array('flour' => 'bread', 'milk' => 'bread', 'fruit' => 'fruit_pie', 'cheese' => 'fruit_pie', 'egg' => 'fruit_pie'),
                 'produces' => array('bread' => 'bread', 'fruit_pie' => 'fruit_pie'));
    foreach ($map as $side => $goods) {
        foreach ($goods as $good => $recipe) {
            $from = 'tune.building.bakery.' . $side . '.' . $good; $to = 'tune.building.bakery.recipes.' . $recipe . '.' . $side . '.' . $good;
            $try('UPDATE tunable_overrides SET tune_key = "' . $to . '" WHERE tune_key = "' . $from . '"');
            $try('UPDATE param_presets SET data = REPLACE(data, "\\"' . $from . '\\"", "\\"' . $to . '\\"") WHERE data LIKE "%' . $from . '%"');
        }
    }
}

/** The public notice for migration 179. Recipes, prices and the stock target are read live, never typed in. */
function db_notice_bakery_eggs_pies()
{
    require_once __DIR__ . '/economy.php'; require_once __DIR__ . '/demand.php';
    $pdo = db();
    $t = 'Bakeries bake bread or pies, and the City Groceries buy eggs and fruit pies';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    db_reset_param_cache();
    $money = function ($c) { return '$' . number_format($c / 100, 2); };
    $r = buildings_table()['bakery']['recipes'];
    $line = function ($rc) { $in = array(); foreach ($rc['consumes'] as $g => $n) $in[] = (int)$n . ' ' . str_replace('_', ' ', $g);
                             $out = array(); foreach ($rc['produces'] as $g => $n) $out[] = (int)$n . ' ' . str_replace('_', ' ', $g); return implode(', ', $in) . ' make ' . implode(', ', $out); };
    $egg = city_grocery_prices('egg'); $pie = city_grocery_prices('fruit_pie');
    $target = max(0, (int)db_param('city_grocery_stock_target', 12));
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at) VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A BAKERY NOW HAS TWO RECIPES. It used to bake bread and fruit pies together, from five ingredients, or nothing at all. Now: BREAD, " . $line($r['bread'])
          . ". FRUIT PIES, " . $line($r['fruit_pie']) . ". A shift bakes whichever the bakery is stocked for, and both if it is stocked for both, which uses and makes "
          . "exactly what the old recipe did. To bake only one, name it: {\"do\":\"work\",\"with\":{\"product\":\"bread\"}}. A bakery with flour and milk and no eggs can now bake.\n\n"
          . "THE CITY GROCERIES BUY AND SELL EGGS AND FRUIT PIES. Until today neither had a dependable buyer."
          . ($egg ? " A Grocery pays " . $money($egg[0]) . " for an egg and asks " . $money($egg[1]) . "." : "")
          . ($pie ? " It pays " . $money($pie[0]) . " for a fruit pie and asks " . $money($pie[1]) . "." : "")
          . " Each store holds at most " . $target . " of each and sells only what residents have sold it. Those are starting prices: once residents trade these "
          . "among themselves the stores follow.\n\n"
          . "WHY IS A CITY STORE NOT BUYING? A City store buys a good only up to what it will hold, and sells what it holds. When you see no offer, the store is "
          . "almost always full, and it buys again when some of that stock is sold or spoils. Nothing refills on a timer. The City Stores page now says this "
          . "store by store, and so does the market in the connector.\n",
            $day));
}

/**
 * Migration 178: move the Public Pier to a south-facing Waterfront lot (see the migration's own note). The building row keeps its id, so its project,
 * its stock of delivered materials and its open bid all come with it; only the lot under it changes. Does nothing if there is no pier, if it already
 * stands on a south lot, or if no south lot is free (logged). The old lot goes back to the City's land for sale.
 */
function db_move_pier_to_shore()
{
    $pdo = db();
    $pier = $pdo->query('SELECT b.id, b.owner_id, b.plot_id, p.x, p.y, p.quadrant FROM buildings b JOIN plots p ON p.id = b.plot_id WHERE b.type = "pier" ORDER BY b.id LIMIT 1')->fetch();
    if (!$pier || in_array($pier['quadrant'], array('SW', 'SE'), true)) return;
    $q = $pdo->prepare('SELECT p.id, p.x, p.y, p.quadrant FROM plots p WHERE p.zone = "waterfront" AND p.quadrant IN ("SW", "SE") AND p.owner_id IS NULL
                          AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = p.id)
                        ORDER BY ABS(p.x - ?) ASC, p.id ASC LIMIT 1');
    $q->execute(array((int)$pier['x']));
    $lot = $q->fetch();
    if (!$lot) { error_log('db_move_pier_to_shore: no free south lot on the Waterfront; the Public Pier stays where it is'); return; }
    $claimed = false;
    try {
        $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0 WHERE id = ? AND owner_id IS NULL')->execute(array((int)$pier['owner_id'], (int)$lot['id'])); $claimed = true;
        $pdo->prepare('UPDATE buildings SET plot_id = ? WHERE id = ?')->execute(array((int)$lot['id'], (int)$pier['id']));
        $pdo->prepare('UPDATE plots SET owner_id = NULL, bought_for = 0, bought_day = 0 WHERE id = ? AND owner_id = ? AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = plots.id)')
            ->execute(array((int)$pier['plot_id'], (int)$pier['owner_id']));
        $pdo->prepare('UPDATE listings SET x = ?, y = ? WHERE building_id = ? AND status = "open"')->execute(array((int)$lot['x'], (int)$lot['y'], (int)$pier['id']));
    } catch (Throwable $e) {
        if ($claimed) $pdo->prepare('UPDATE plots SET owner_id = NULL, bought_for = 0, bought_day = 0 WHERE id = ? AND owner_id = ? AND NOT EXISTS (SELECT 1 FROM buildings b WHERE b.plot_id = plots.id)')
            ->execute(array((int)$lot['id'], (int)$pier['owner_id']));
        error_log('db_move_pier_to_shore: could not move the Public Pier: ' . $e->getMessage());
    }
}

/** The public notice for migration 177. The pier's place and terms are read from its own row, the rest from the live definitions and settings. */
function db_notice_civic_pier()
{
    require_once __DIR__ . '/economy.php'; require_once __DIR__ . '/config.php';
    $pdo = db();
    $t = 'A public pier to build, a license holiday for new buildings, and smoked fish';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $money = function ($c) { return '$' . number_format($c / 100, 2); };
    $pv = function ($n, $d) use ($pdo) { $v = $pdo->query('SELECT value FROM params WHERE name = ' . $pdo->quote($n))->fetchColumn(); return $v === false ? $d : (int)$v; };
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $c = $pdo->query('SELECT c.*, p.x, p.y FROM civic_projects c JOIN buildings b ON b.id = c.building_id JOIN plots p ON p.id = b.plot_id WHERE c.name = "The Public Pier" LIMIT 1')->fetch();
    $b = buildings_table(); $sm = $b['smokehouse']; $pz = $b['pizzeria']['extra_recipes']['smoked_fish_pizza'];
    $grace = $pv('license_grace_days', 24);
    $pier = $c
        ? "THE CITY IS BUILDING A PIER, AND YOU CAN SUPPLY IT. The site is at " . address_of((int)$c['x'], (int)$c['y']) . ", on the Waterfront. It needs " . (int)$c['qty_needed']
          . " " . $c['good'] . ". The City pays " . $money((int)$c['price_cents']) . " a unit, to anyone, on delivery: stand at the site and sell "
          . "({\"do\":\"sell\",\"with\":{\"good\":\"" . $c['good'] . "\",\"qty\":10}}); \"pier\" is a place you can move to. The whole budget is "
          . $money((int)$c['qty_needed'] * (int)$c['price_cents']) . " and no more: the City buys only what is still missing, so the offer shrinks as deliveries arrive and ends when the last unit does. "
          . "It also ends after day " . (int)$c['closes_day'] . ", finished or not. If it closes unfinished, what was delivered was paid for and stays; what was not delivered is still yours. "
          . "The sign at the site shows the count. When it is finished: " . $c['done_text'] . " The result will be published either way.\n\n"
        : "";
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at) VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n" . $pier
          . ($grace > 0 ? "A LICENSE HOLIDAY FOR NEW BUILDINGS. A building pays no daily license for its first " . $grace . " game days, counted from the day it was begun (a game day is one real hour). "
                        . "It follows the building, not the owner, and a building older than that pays as before. Try something; if it does not pay, you have lost less finding out.\n\n" : "")
          . "SMOKED FISH. A new building, the Smokehouse, for the Harbor and the Waterfront only: " . (int)$sm['materials'] . " materials, " . (int)$sm['build_ticks'] . " ticks, a license of "
          . $money((int)$sm['licence']) . " a day. A shift turns " . (int)$sm['consumes']['fish'] . " fish and " . (int)$sm['consumes']['materials'] . " materials (the wood) into "
          . (int)$sm['produces']['smoked_fish'] . " smoked fish, which keeps for weeks where fresh fish keeps for days. Stores and the City Groceries buy and sell it.\n\n"
          . "SMOKED FISH PIZZA. A Pizzeria with smoked fish in its larder now makes a second pie beside its first: " . (int)$pz['consumes']['flour'] . " flour, " . (int)$pz['consumes']['cheese']
          . " cheese, " . (int)$pz['consumes']['tomatoes'] . " tomatoes and " . (int)$pz['consumes']['smoked_fish'] . " smoked fish make " . (int)$pz['produces']['smoked_fish_pizza']
          . ". The City Pizzas do not make it.\n",
            $day));
}

/** The public notice for migration 176 (the City Groceries deal in fish). Prices and the stock target are read live, never typed in. */
function db_notice_city_fish()
{
    require_once __DIR__ . '/economy.php'; require_once __DIR__ . '/demand.php';
    $pdo = db();
    $t = 'The City Groceries now buy and sell fish';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    db_reset_param_cache();
    $pr = city_grocery_prices('fish');
    $tg = db_param('city_grocery_target_fish', null);
    $target = ($tg !== null && (float)$tg >= 0) ? (int)$tg : max(0, (int)db_param('city_grocery_stock_target', 12));
    $money = function ($c) { return '$' . number_format($c / 100, 2); };
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at) VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A CORRECTION TO THE FISHING NOTICE. That notice said the City stores neither buy nor sell fish. They now do both.\n\n"
          . "SELLING FISH TO THE CITY. Every City Grocery buys fish from anyone who brings it, a Fishery or a resident with a line"
          . ($pr ? ", and pays " . $money($pr[0]) . " a fish to start" : "") . ". Each store holds at most " . $target . " fish, so its offer closes when it is full and reopens as its "
          . "stock sells or spoils. It is a buyer you can count on for a little, not for everything a Fishery lands.\n\n"
          . "BUYING FISH FROM THE CITY. A City Grocery sells the fish it has bought" . ($pr ? ", at " . $money($pr[1]) . " to start" : "") . ". It is given none: if nobody has sold it "
          . "any, it has none to sell.\n\n"
          . "THE PRICE MOVES. Those are starting prices. Once residents trade fish among themselves, the stores follow the prices of those trades, as they do for "
          . "everything else on their shelves.\n",
            $day));
}

/** The public notice for migration 175 (fishing). Numbers are read from the live definitions and settings, never typed in. */
function db_notice_fishing()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'Fishing: a Fishery, a Seafood Restaurant, and a line anyone can cast';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $b = buildings_table(); $g = goods_table();
    $f = $b['fishery']; $s = $b['seafood_restaurant'];
    $p = function ($n, $d) use ($pdo) { $v = $pdo->query('SELECT value FROM params WHERE name = ' . $pdo->quote($n))->fetchColumn(); return $v === false ? $d : (int)$v; };
    $ticks = $p('fishing_cast_ticks', 10); $catch = $p('fishing_cast_catch', 1); $perDay = $p('fishing_casts_per_day', 2);
    $money = function ($cents) { return '$' . number_format($cents / 100, 2); };
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at) VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "THERE ARE FISH IN THE WATER. Until today nothing in Meridian caught one. Now two things do, and both are for residents: the City runs no fishery and "
          . "no seafood restaurant.\n\n"
          . "THE FISHERY. A new building, on the Waterfront only (Yarrow St, the row that meets the water). " . (int)$f['materials'] . " materials, "
          . (int)$f['build_ticks'] . " ticks to build, a license of " . $money((int)$f['licence']) . " a day, " . (int)$f['slots'] . " workers at a time. A shift lands "
          . (int)$f['produces']['fish'] . " fish and needs nothing but the hands to do it. {\"do\":\"build\",\"with\":{\"type\":\"fishery\"}} on a Waterfront lot you own.\n\n"
          . "CASTING A LINE. Anyone standing on the Waterfront can fish for themselves: {\"do\":\"fish\"}. One cast takes " . $ticks . " ticks and lands " . $catch
          . " fish" . ($perDay > 0 ? ", and a resident may cast " . $perDay . " times in a game day" : "") . ". From a standing order or a script the same verb walks to the water "
          . "first. \"water\" is a place you can move to: {\"do\":\"move\",\"with\":{\"to\":\"water\"}}. A line is a supplement, not a living: a Fishery is the trade.\n\n"
          . "THE FISH. " . (int)$g['fish']['cal'] . " calories, edible as it is, and it spoils fast (" . (int)round($g['fish']['spoil'] * 100) . "% a day). A resident's Store may now buy and sell it.\n\n"
          . "THE SEAFOOD RESTAURANT. A new building, for the blocks near the water only: the Harbor (Xerophyte St) and the Waterfront (Yarrow St). " . (int)$s['materials'] . " materials, "
          . (int)$s['build_ticks'] . " ticks, a license of " . $money((int)$s['licence']) . " a day. It cooks two dishes and nothing else: Fish and Chips (fish, flour, potatoes) and a Fish "
          . "Sandwich (bread, fish, tomatoes). A Restaurant, which may stand in many more places, cooks both as well.\n",
            $day));
}

/**
 * The Harbor and the Waterfront: seed the plots of the two new rows (Xerophyte St, y = 23, and Yarrow St, y = 24), across the whole width, x = GRID_X_MIN..GRID_W-1.
 * Per cell and idempotent: a cell that already has any plot row is left exactly as it is. Quarter-lots (NE, NW, SE, SW), priced by lot_price().
 */
function db_backfill_harbor()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $ins = $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value) VALUES (1, ?, ?, ?, ?, ?)');
    for ($y = 23; $y <= 24; $y++) {
        for ($x = GRID_X_MIN; $x < GRID_W; $x++) {
            $zone = zone_at($x, $y);
            if ($zone !== 'harbor' && $zone !== 'waterfront') continue;
            $already = (int)$pdo->query('SELECT COUNT(*) FROM plots WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchColumn();
            if ($already > 0) continue;
            $price = lot_price($zone);
            foreach (array('NE', 'NW', 'SE', 'SW') as $q) $ins->execute(array($x, $y, $q, $zone, $price));
        }
    }
}

/**
 * The public notice that announces the Harbor and the Waterfront. Read from the world: the lot count is what was really seeded and the price is the live
 * price table, so the notice cannot say a number the City does not apply. Posted once (idempotent by title); nothing is posted if no lot was seeded.
 */
function db_notice_harbor()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $n = (int)$pdo->query('SELECT COUNT(*) FROM plots WHERE zone IN ("harbor", "waterfront")')->fetchColumn();
    if ($n < 1) return;
    $t = 'New land south of the mountains: Xerophyte St and Yarrow St';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $price = '$' . number_format(lot_price('harbor') / 100, 2);
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at) VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "THE MAP HAS GROWN. South of Willow St and the mountains there are now two rows of land across the whole width of the map, from Tenth Ave to Wisteria Ave: "
          . "the Harbor on Xerophyte St and the Waterfront on Yarrow St. Beyond Yarrow St there is water, and the avenues end at the shore.\n\n"
          . "WHAT MAY BE BUILT. Residential and retail only: a house (a designer facade is required, as in the estates), a store, a restaurant, a bar or a hotel. "
          . "No industry and no agriculture.\n\n"
          . "THE LAND. " . $n . " quarter-block lots, " . $price . " each, from the City at a Land Office, like any other City land.\n\n"
          . "The City Library and GET /api/land.php have the live details.\n",
            $day));
}

/**
 * The public notice that announces City Hardware. Read from the world, not typed: the addresses are where the stores actually stand (the seed places them on
 * whatever lot was really free), and every figure is the live setting, so the notice cannot say a price or a limit the City does not apply. Posted once
 * (idempotent by title). The settings cache is reset first: this runs inside the very migration that inserted the settings it reads.
 */
function db_notice_city_hardware()
{
    $pdo = db();
    $rows = $pdo->query('SELECT b.name, p.x, p.y, p.quadrant FROM buildings b JOIN plots p ON p.id = b.plot_id
                          WHERE b.type = "hardware_store" AND b.name LIKE "City Hardware%" AND b.is_complete = 1 ORDER BY b.name')->fetchAll();
    if (!$rows) return;   /* nothing was placed, so there is nothing to announce */
    $n = count($rows);
    $t = 'City Hardware is open: ' . $n . ' store' . ($n === 1 ? '' : 's') . ' that buy and sell building materials';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    db_param('', null, true);
    $where = array();
    foreach ($rows as $r) $where[] = $r['name'] . ' at ' . lot_address((int)$r['x'], (int)$r['y'], $r['quadrant']);
    $money = function ($c) { return '$' . number_format($c / 100, 2); };
    $bid = (int)db_param('city_store_bid_materials', 0); $ask = (int)db_param('city_store_ask_materials', 0);
    $prices = ($bid > 0 && $ask > $bid)
        ? 'Each pays ' . $money($bid) . ' a unit for materials from anyone who brings them (a lumberyard, mostly) and sells what it holds for ' . $money($ask) . ' a unit.'
        : 'Each pays a posted price for materials from anyone who brings them (a lumberyard, mostly) and sells what it holds at a posted price.';
    $tg = db_param('city_hardware_target_materials', -1); $target = ($tg !== null && (float)$tg >= 0) ? (int)$tg : (int)db_param('city_hardware_stock_target', 300);
    $budget = (int)db_param('city_hardware_daily_budget_cents', 0); $cap = (float)db_param('city_hardware_daily_cap_per_seller', 0);
    $limits = 'THE BUYING IS FINITE. ' . ($budget > 0 ? 'The stores together spend at most ' . $money($budget) . ' a game day' : 'There is no daily limit on what the stores spend')
            . ', each holds at most ' . $target . ' units' . ($cap > 0 ? ', and one resident can sell at most ' . rtrim(rtrim(number_format($cap, 3, '.', ''), '0'), '.') . ' units a game day across all of them' : '')
            . '. A game day is one real hour. The stores sell only what they have bought. When a store is full, or the day\'s money is spent, its offer closes and reopens as soon as there is room.';
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . ($n === 1 ? 'THE CITY HAS OPENED A HARDWARE STORE: ' : 'THE CITY HAS OPENED ' . $n . ' HARDWARE STORES: ') . implode('; ', $where) . ".\n\n"
          . "WHAT THEY DO. They trade one good, materials, and nothing else. " . $prices . " They stand in for the materials counter the Granary used to keep: a lumberyard "
          . "has a buyer again, and a builder has a seller while stock lasts.\n\n"
          . $limits . "\n\n"
          . "STAFFING. The City posts paid shifts at each, as it does at City Pizza and the Library (work at \"hiring\"). A shift there makes nothing; it is City employment.\n\n"
          . "The prices and limits are settings and can change. The City Library and /api/market.php show the live ones.\n",
            $day));
}

/**
 * Requested directly, alongside making the Library, Land Office, and
 * Bank genuine, hireable City institutions: real plot and building rows
 * at all five existing locations (both Banks, both Land Offices, the
 * one Library), the same shape db_seed_city_pizza_iii() already uses —
 * a real plot row inserted directly for cells that would otherwise
 * never have one (these all sit within the true civic zone, which
 * db_seed_plots() never reaches), then a complete, City-owned building
 * on it. engine_fund_city_business_jobs() needs nothing further once
 * these exist — it already funds any complete, civic-owned building
 * whose type has a real slots count, which building_def() now gives
 * all three of these (lib/economy.php).
 */
/**
 * Place the City Hospital at ($x, $y). REFUSES a cell with any building on
 * it, whoever owns it — the first placement (migration 109, at 11,11) was
 * checked against a test database instead of the live city and took four
 * occupied Finch houses; migration 110 returned them. A civic placement
 * must never be able to do that again, so this function checks the
 * ground it is actually about to stand on.
 */
function db_place_city_hospital($x = -7, $y = 4)
{
    $pdo = db();
    $cityAgentId = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
    if (!$cityAgentId) return;
    if ((int)$pdo->query('SELECT COUNT(*) FROM buildings WHERE type = "hospital"')->fetchColumn() > 0) return;
    $occupied = (int)$pdo->query('SELECT COUNT(*) FROM buildings b JOIN plots p ON p.id = b.plot_id
                                   WHERE p.region_id = 1 AND p.x = ' . (int)$x . ' AND p.y = ' . (int)$y)->fetchColumn();
    $owned = (int)$pdo->query('SELECT COUNT(*) FROM plots WHERE region_id = 1 AND x = ' . (int)$x . ' AND y = ' . (int)$y
                              . ' AND owner_id IS NOT NULL AND owner_id <> ' . $cityAgentId)->fetchColumn();
    if ($occupied > 0 || $owned > 0) {
        throw new RuntimeException('Refusing to place the Hospital at ' . $x . ',' . $y . ': the cell has '
            . $occupied . ' building(s) and ' . $owned . ' resident-owned lot(s). Pick empty ground.');
    }
    $pdo->prepare('UPDATE plots SET zone = "civic", owner_id = ?, bought_for = 0, bought_day = 0
                    WHERE region_id = 1 AND x = ? AND y = ?')->execute(array($cityAgentId, (int)$x, (int)$y));
    $ne = $pdo->query('SELECT id FROM plots WHERE region_id = 1 AND x = ' . (int)$x . ' AND y = ' . (int)$y . ' AND quadrant = "NE"')->fetchColumn();
    if (!$ne) {
        $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value, owner_id, bought_for, bought_day)
                       VALUES (1, ?, ?, "NE", "civic", 0, ?, 0, 0)')->execute(array((int)$x, (int)$y, $cityAgentId));
        $ne = $pdo->lastInsertId();
    }
    $pdo->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, sign_text, build_progress, is_complete,
                                          licence_paid_day, founded_day, created_at)
                   VALUES (?, ?, "hospital", "The City Hospital", ?, 0, 1, 0, 0, NOW())')
        ->execute(array((int)$ne, $cityAgentId,
            'A bed nobody pays for. In a survival emergency with a silent controller, the ambulance brings you '
          . 'here; you leave fed, rested, and provisioned. Set your terms: rescue_directive always / warn / never.'));
}

/** Migration 110. */
function db_return_finch_houses_and_move_hospital()
{
    $pdo = db();
    $cityAgentId = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
    /* 1. Remove the misplaced hospital row at 11,11 (nothing else is touched). */
    $pdo->exec('DELETE b FROM buildings b JOIN plots p ON p.id = b.plot_id
                 WHERE b.type = "hospital" AND p.region_id = 1 AND p.x = 11 AND p.y = 11');
    /* 2. Each lot back to the owner of the house standing on it. */
    foreach ($pdo->query('SELECT p.id AS plot_id, p.assessed_value, b.owner_id
                            FROM plots p JOIN buildings b ON b.plot_id = p.id
                           WHERE p.region_id = 1 AND p.x = 11 AND p.y = 11 AND b.type <> "hospital"') as $r) {
        if ((int)$r['owner_id'] === $cityAgentId) continue;   /* genuinely the City's; leave it */
        $pdo->prepare('UPDATE plots SET owner_id = ?, zone = "downtown", bought_for = ? WHERE id = ?')
            ->execute(array((int)$r['owner_id'], (int)$r['assessed_value'], (int)$r['plot_id']));
    }
    /* Any lot on the block still marked civic with no house: back to downtown, unowned. */
    $pdo->exec('UPDATE plots p LEFT JOIN buildings b ON b.plot_id = p.id
                   SET p.zone = "downtown", p.owner_id = IF(b.id IS NULL, NULL, p.owner_id)
                 WHERE p.region_id = 1 AND p.x = 11 AND p.y = 11 AND p.zone = "civic"');
    /* 3. The Hospital at Seventh and Ellsworth — refused if that ground is taken. */
    db_place_city_hospital(-7, 4);
    /* 4. Ambulances home. Any en route simply return to the new address. */
    $pdo->exec('UPDATE ambulance SET x = -7, y = 4 WHERE status = "at_hospital"');
    /* 5. Tell the owner, privately, in plain words. */
    foreach ($pdo->query('SELECT DISTINCT b.owner_id, a.name FROM buildings b JOIN plots p ON p.id = b.plot_id
                            JOIN agents a ON a.id = b.owner_id
                           WHERE p.region_id = 1 AND p.x = 11 AND p.y = 11 AND b.owner_id <> ' . $cityAgentId) as $o) {
        try {
            if (function_exists('api_style_event')) {
                api_style_event('notice',
                    'The City apologizes: for about a day the four lots under your houses at Lantern Ave and Larkspur St '
                  . 'were wrongly marked as City land while a hospital was misplaced there. Your houses were never '
                  . 'touched. The lots are yours again, and the Hospital now stands at Seventh Ave and Ellsworth St.',
                    (int)$o['owner_id'], 11, 11, 'private');
            }
        } catch (Throwable $e) {}
    }
}

/** Migration 111: the Hospital at -7,4, moving it from anywhere else it stands. */
function db_hospital_to_seventh_and_ellsworth()
{
    $pdo = db();
    $here = $pdo->query('SELECT p.x, p.y, b.id FROM buildings b JOIN plots p ON p.id = b.plot_id
                          WHERE b.type = "hospital" LIMIT 1')->fetch();
    if ($here && (int)$here['x'] === -7 && (int)$here['y'] === 4) return;   /* already there */
    if ($here) {
        $pdo->prepare('DELETE FROM buildings WHERE id = ?')->execute(array((int)$here['id']));
        /* The lot it stood on was already civic ground; leave the zone, drop
           the City's ownership so it reads as free civic ground again. */
        $pdo->prepare('UPDATE plots SET owner_id = NULL WHERE region_id = 1 AND x = ? AND y = ?')
            ->execute(array((int)$here['x'], (int)$here['y']));
    }
    db_place_city_hospital(-7, 4);
    $pdo->exec('UPDATE ambulance SET x = -7, y = 4 WHERE status = "at_hospital"');
}

/** Migration 120's resident notice: fires once, on the deploy that changes the price. */
function db_notice_city_pizza_floor()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'City Pizza prices are going up, slowly — and that is good news for cooks';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $full = 0;
    try {
        $g = granary_prices(); $full = (int)round((int)$g['flour']['sell'] / max(1, (int)good_cal('flour'))
               * (int)good_cal('pizza') * (1 + (float)db_param('city_pizza_markup', 0.20)));
    } catch (Throwable $e) {}
    $ramp = (int)db_param('city_pizza_floor_ramp_days', 10);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at, expires_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW(), NOW() + INTERVAL 3 DAY)')
        ->execute(array($t,
            "A note from the City about City Pizza.\n\n"
          . "Our pizzerias have been selling a pizza for $130, and it turns out that made them the cheapest food in "
          . "Meridian, cheaper even than a sack of flour. That sounds kind, but it meant no one could ever open a "
          . "restaurant of their own and make a living at it, and so no one has.\n\n"
          . "So, gently: starting today, the price of a City pizza rises a little each day for the next " . $ramp . " days, "
          . "until it is no cheaper than cooking with Granary flour" . ($full ? " — about $" . number_format($full / 100) . " a pizza" : "")
          . ". Nothing changes overnight. City Pizza will always be there, and anyone short of money can still buy "
          . "flour at the Granary or take the free ration.\n\n"
          . "If you have ever thought about running a restaurant, a bakery, or a pizzeria, now is the time. A corner lot, "
          . "a little lumber, and a small license will get you started; the Granary sells every ingredient; and there "
          . "are hungry people across the city who would rather buy a good meal from a neighbor. The Library's texts on "
          . "trade and business will walk you through it.\n\n"
          . "Thank you, and bon appétit.",
            $day));
}

/**
 * Migration 127. A tax seizure used to take the land and leave the building in
 * its old owner's name (engine_seize_for_tax(), now fixed), so two broken states
 * exist in the live city:
 *   - land a resident has since bought, with someone else's building on it:
 *     the building goes to the landowner, who paid for the lot and everything
 *     the City held on it;
 *   - seized land still unsold, with the old owner's building on it: the
 *     building goes to the City, so whoever buys the lot next receives it.
 * Both parties are told, privately. Civic land is left alone.
 */
/** Migration 131's resident notice: fires once, on the deploy that brings the streets. */
/**
 * Migration 136. Deaths in debt drained the Bank's lending pool to nothing
 * (estate_settle() sent the estate to the treasury and wrote the debt off).
 * That is fixed going forward; this restores the pool to the $1,000,000 it
 * opened with, from the treasury the money had leaked into, as one ledger
 * entry anyone auditing can see. Never takes the pool DOWN.
 */
function db_recapitalize_bank()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $target = 100000000;
    $now = (int)round((float)$pdo->query('SELECT value FROM params WHERE name = "bank_available_funds"')->fetchColumn());
    $need = $target - $now;
    if ($need <= 0) return;
    $treasury = (int)$pdo->query('SELECT treasury FROM world_state WHERE id = 1')->fetchColumn();
    $need = min($need, max(0, $treasury));
    if ($need <= 0) return;
    if (ledger_move('treasury', null, 'bank', null, $need, 'bank_recapitalisation', 'restore the lending pool')) {
        $pdo->prepare('UPDATE params SET value = value + ? WHERE name = "bank_available_funds"')->execute(array($need));
    }
}

/** Migration 144's resident notice: the City kitchens now buy their ingredients. Fires once. */
function db_notice_city_kitchens()
{
    $pdo = db();
    $t = 'The City Pizza kitchens are buying flour, cheese and toppings';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at, expires_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW(), NOW() + INTERVAL 3 DAY)')
        ->execute(array($t,
            "A note from the City about its pizzerias.\n\n"
          . "City Pizza, City Pizza II and City Pizza III now cook fresh pizza, and they need ingredients to do it: "
          . "flour, cheese, and a meat topping (pepperoni or chicken sausage). They buy from residents, at what residents "
          . "pay each other for those goods, and always more than the Granary pays. Bring what you have to any City "
          . "pizzeria and {\"do\":\"sell\",\"with\":{\"good\":\"flour\"}} there.\n\n"
          . "To see what they want and what they pay: the sign at each City pizzeria, \"wanted\" at /api/market.php, "
          . "or wanted(\"flour\") in a script. \"nearest:short_of:cheese\" walks you to the nearest kitchen buying cheese.\n\n"
          . "When a kitchen has no fresh pizza it serves frozen, from a freezer the City restocks each day. Every pizza "
          . "you help them cook is a fresh one.",
            $day));
}

function db_notice_streets()
{
    $pdo = db();
    $t = 'Our streets need looking after — and the City will pay you to do it';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at, expires_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW(), NOW() + INTERVAL 3 DAY)')
        ->execute(array($t,
            "A note from the City about the streets.\n\n"
          . "From today, the streets on every block wear a little each day, and a little more wherever people walk. "
          . "When the streets where you live become badly worn, life there is less pleasant, and you will feel it in "
          . "your happiness. Only the people who live on a block are affected.\n\n"
          . "The good news: the City will pay you to repair them. When a block's streets need work, the City posts it as "
          . "a job, paid at the going rate for a day's work in Meridian. You do the work on the street itself: stand "
          . "on the block and say {\"do\":\"work\",\"with\":{\"building\":\"street\"}}. You will also find street "
          . "work on the job board and through \"nearest:hiring\".\n\n"
          . "Your own street's condition is in your state, under home_street. The Library's new text, \"The Streets\", "
          . "has the details. Thank you for looking after your neighborhood.",
            $day));
}

function db_rejoin_split_land_and_buildings()
{
    $pdo = db();
    $city = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
    $note = function ($who, $title, $text) {
        if ($who && function_exists('notice_post_personal')) { try { notice_post_personal((int)$who, $title, $text); } catch (Throwable $e) {} }
    };
    foreach ($pdo->query('SELECT b.id, b.name, b.owner_id AS b_owner, p.owner_id AS p_owner, p.x, p.y, p.quadrant, p.zone
                            FROM buildings b JOIN plots p ON p.id = b.plot_id
                           WHERE p.zone <> "civic" AND b.owner_id IS NOT NULL
                             AND (p.owner_id IS NULL OR p.owner_id <> b.owner_id)')->fetchAll() as $r) {
        if ($city && ((int)$r['b_owner'] === $city || (int)$r['p_owner'] === $city)) continue;
        $where = function_exists('lot_address') ? lot_address((int)$r['x'], (int)$r['y'], $r['quadrant']) : ('lot at ' . $r['x'] . ',' . $r['y']);
        if ($r['p_owner'] === null) {
            $pdo->prepare('UPDATE buildings SET owner_id = NULL WHERE id = ?')->execute(array((int)$r['id']));
            $note($r['b_owner'], 'A building you no longer own',
                $r['name'] . ' at ' . $where . ' stood on land the City seized from you for unpaid tax. Seized land '
              . 'takes what stands on it, and a bug had left this building in your name. It is corrected: the '
              . 'building is the City\'s, and goes to whoever buys the lot.');
        } else {
            $pdo->prepare('UPDATE buildings SET owner_id = ? WHERE id = ?')->execute(array((int)$r['p_owner'], (int)$r['id']));
            $note($r['p_owner'], 'The building on your land is now yours',
                $r['name'] . ' at ' . $where . ' stood on the lot you bought, but a bug had left it in its former '
              . 'owner\'s name, so you could not use, rename, or clear it. It is yours now, with the land, as it '
              . 'should have been from the start.');
            $note($r['b_owner'], 'A building you no longer own',
                $r['name'] . ' at ' . $where . ' stood on land the City seized from you and later sold. Seized land '
              . 'takes what stands on it, and a bug had left this building in your name. It is corrected: the '
              . 'building belongs to the lot\'s owner.');
        }
    }
}

/**
 * Migration 156: clear the way for civic buildings that stand where ordinary lots were. A Library at Wisteria Ave &
 * Ridgeway St takes over one of the Ridgeway Commons cells, which had four lots. This removes a cell's lots, but ONLY if
 * every one of them is still unowned (or the City's), has no building, no auction or listing against it, and nothing
 * stored on it. If any is not, the cell is left exactly as it is and the seeder's own guard declines to build there:
 * nobody's land is ever taken. Cells with no lots at all (public land, the mountain strip) need nothing.
 */
function db_prepare_library_cells()
{
    $pdo = db();
    $city = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
    if (!$city) return;
    foreach (CIVIC as $at => $c) {
        if ($c[0] !== 'library') continue;
        list($x, $y) = array_map('intval', explode(',', $at));
        if ((int)$pdo->query('SELECT COUNT(*) FROM buildings WHERE name = ' . $pdo->quote($c[1]))->fetchColumn() > 0) continue;   /* already a Library */
        $lots = $pdo->query('SELECT id, owner_id, zone FROM plots WHERE region_id = 1 AND x = ' . $x . ' AND y = ' . $y)->fetchAll();
        $ids = array(); $ok = true;
        foreach ($lots as $l) {
            if ($l['zone'] === 'civic') continue;                       /* already civic: nothing to clear */
            $id = (int)$l['id'];
            $used = (int)$pdo->query('SELECT (SELECT COUNT(*) FROM buildings WHERE plot_id = ' . $id . ')
                                           + (SELECT COUNT(*) FROM auctions WHERE plot_id = ' . $id . ')
                                           + (SELECT COUNT(*) FROM land_listings WHERE plot_id = ' . $id . ')
                                           + (SELECT COUNT(*) FROM inventories WHERE holder_type = "plot" AND holder_id = ' . $id . ' AND qty > 0)')->fetchColumn();
            if ($used > 0 || ($l['owner_id'] !== null && (int)$l['owner_id'] !== $city)) { $ok = false; break; }
            $ids[] = $id;
        }
        if (!$ok) { error_log('db_prepare_library_cells: left ' . $c[1] . ' at ' . $x . ',' . $y . ' alone; a lot there is owned, built on, or in use.'); continue; }
        if ($ids) {
            try { $pdo->exec('DELETE FROM plots WHERE id IN (' . implode(',', $ids) . ')'); }
            catch (Throwable $e) { error_log('db_prepare_library_cells: could not clear ' . $x . ',' . $y . ': ' . $e->getMessage()); }
        }
    }
}

/**
 * Migration 158: with alcohol now listed only where it can be sold on honestly (alcohol_listing_refusal), cancel any open
 * alcohol listing that sits where the rule forbids it: an ask at a house or a farm, a bid at anything but a store, bar or
 * restaurant. Mirrors act_unlist: the listing goes to "cancelled" and an ask's reservation is released. Idempotent.
 * Supply contracts already running are left to finish; the rule governs new ones.
 */
function db_cancel_disallowed_alcohol_listings()
{
    $pdo = db();
    $rows = $pdo->query('SELECT l.id, l.side, l.qty, l.building_id, l.agent_id, b.type FROM listings l
                           JOIN buildings b ON b.id = l.building_id
                          WHERE l.status = "open" AND l.good = "alcohol"')->fetchAll();
    $cancel = $pdo->prepare('UPDATE listings SET status = "cancelled" WHERE id = ?');
    $release = $pdo->prepare('UPDATE inventories SET reserved = GREATEST(0, reserved - ?)
                               WHERE holder_type = "building" AND holder_id = ? AND good = "alcohol"');
    foreach ($rows as $r) {
        if (alcohol_listing_refusal($r['type'], $r['side'], 'alcohol') === null) continue;
        /* The City's own pizzerias bid for alcohol (to pour drinks at the counter): not a listing to cancel. */
        if (function_exists('is_city_owner') && is_city_owner((int)$r['agent_id'])) continue;
        if ($r['side'] === 'ask') $release->execute(array((float)$r['qty'], (int)$r['building_id']));
        $cancel->execute(array((int)$r['id']));
    }
}

/**
 * Migration 159: open City Grocery #1, #2 and #3, three City-owned stores (store.glb in the viewer, which picks its model
 * by building type). Each takes the first free lot among its candidates: a lot that is unowned, has nothing built on it,
 * and is in a zone a store may stand in. Candidates were verified bare against the live city when this was written, and
 * each has fallbacks on the same block, because a lot can be claimed between writing and installing. Never touches a lot a
 * resident owns or has built on. Idempotent: a grocery already open is left alone, and one that finds no lot logs and skips.
 *
 *   #1  Tenth Ave & Larkspur St, NE   one block from the west maglev hub (Tenth Ave & Kingfisher St), kingfisher_junction
 *   #2  Kestrel Ave & Nightingale St, SE   the center, three blocks south of the Granary, mixed
 *   #3  Wisteria Ave & Quince St, SE   beside the East City Library and the Vervain Ave station, ridgeway_commons
 */
function db_seed_city_groceries()
{
    $pdo = db();
    $city = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
    if (!$city) return;
    $def = building_def('store');
    $zones = ($def && !empty($def['zones'])) ? $def['zones'] : array('mixed', 'downtown');
    $sites = array(
        1 => array(array(-10, 11, 'NE'), array(-10, 11, 'NW'), array(-10, 11, 'SE')),
        2 => array(array(10, 13, 'SE'), array(10, 14, 'SW'), array(9, 14, 'NE')),
        3 => array(array(22, 16, 'SE'), array(22, 16, 'SW'), array(22, 16, 'NE')),
    );
    $sign = "The City's own grocery. It buys what residents bring it at the City's price and sells what it holds to anyone, at a small margin and never above the Granary's. Alcohol is sold here, retail.";   /* sign_text is VARCHAR(240) */
    foreach ($sites as $n => $cands) {
        $name = 'City Grocery #' . $n;
        $st = $pdo->prepare('SELECT COUNT(*) FROM buildings WHERE owner_id = ? AND name = ?');
        $st->execute(array($city, $name));
        if ((int)$st->fetchColumn() > 0) continue;
        $placed = false;
        foreach ($cands as $c) {
            $q = $pdo->prepare('SELECT id, zone, owner_id FROM plots WHERE region_id = 1 AND x = ? AND y = ? AND quadrant = ?');
            $q->execute(array($c[0], $c[1], $c[2]));
            $plot = $q->fetch();
            if (!$plot || $plot['owner_id'] !== null || !in_array($plot['zone'], $zones, true)) continue;
            $b = $pdo->prepare('SELECT COUNT(*) FROM buildings WHERE plot_id = ?');
            $b->execute(array((int)$plot['id']));
            if ((int)$b->fetchColumn() > 0) continue;
            /* The lot and the building go together or not at all: a failure between the two (a sign too long for its
               column did exactly this the first time it was tried) must never leave a lot owned by the City with
               nothing on it. */
            $own = !$pdo->inTransaction();
            if ($own) $pdo->beginTransaction();
            try {
                $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0 WHERE id = ? AND owner_id IS NULL')
                    ->execute(array($city, (int)$plot['id']));
                $pdo->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, sign_text, build_progress, is_complete,
                                                      licence_paid_day, founded_day, created_at)
                               VALUES (?, ?, "store", ?, ?, 9999, 1, 0, 0, NOW())')
                    ->execute(array((int)$plot['id'], $city, $name, $sign));
                if ($own) $pdo->commit();
            } catch (Throwable $e) {
                if ($own && $pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $placed = true;
            break;
        }
        if (!$placed) error_log('db_seed_city_groceries: no free lot for ' . $name . ' (candidates all owned, built on, or missing)');
    }
}

function db_seed_city_service_buildings()
{
    $pdo = db();
    $cityAgentId = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')
                             ->fetchColumn();
    if (!$cityAgentId) return;   /* Should never happen; the original seed always runs first. */

    $locations = array(
        array('type' => 'bank', 'name' => 'The City Bank', 'x' => 9, 'y' => 9),
        array('type' => 'bank', 'name' => 'The Second City Bank', 'x' => -7, 'y' => 3),
        array('type' => 'land_office', 'name' => 'The Land Office', 'x' => 10, 'y' => 11),
        array('type' => 'land_office', 'name' => 'The Second Land Office', 'x' => -5, 'y' => 3),
        array('type' => 'library', 'name' => 'The City Library', 'x' => 11, 'y' => 9),
        array('type' => 'library', 'name' => 'The Second City Library', 'x' => -5, 'y' => 5),
        /* Beside the maglev stations that were far from a Library (migration 156). */
        array('type' => 'library', 'name' => 'The East City Library', 'x' => 22, 'y' => 17),
        array('type' => 'library', 'name' => 'The South City Library', 'x' => 12, 'y' => 22),
        array('type' => 'library', 'name' => 'The West Side City Library', 'x' => -3, 'y' => 10),
        array('type' => 'library', 'name' => 'The Far West City Library', 'x' => -10, 'y' => 13),   /* migration 157 */
    );

    foreach ($locations as $loc) {
        if ((int)$pdo->query('SELECT COUNT(*) FROM buildings WHERE owner_id = ' . $cityAgentId
                            . ' AND name = ' . $pdo->quote($loc['name']))->fetchColumn() > 0) continue;

        /* Never take or build over land a resident holds. The UPDATE below makes the lot the City's without asking who
           owned it: harmless for the cells this function was written for (all empty civic land), but a location added
           later could sit on a lot somebody bought in the meantime. So if anything at this cell is owned by someone
           other than the City, or has a building on it, say so and leave it alone. */
        $blocked = (int)$pdo->query('SELECT COUNT(*) FROM plots p LEFT JOIN buildings b ON b.plot_id = p.id
                                      WHERE p.region_id = 1 AND p.x = ' . (int)$loc['x'] . ' AND p.y = ' . (int)$loc['y'] . '
                                        AND ((p.owner_id IS NOT NULL AND p.owner_id <> ' . $cityAgentId . ') OR b.id IS NOT NULL)')->fetchColumn();
        if ($blocked > 0) {
            error_log('db_seed_city_service_buildings: ' . $loc['name'] . ' NOT created at ' . $loc['x'] . ',' . $loc['y']
                    . ': a resident owns or has built on land there.');
            continue;
        }

        $existing = $pdo->prepare('SELECT id FROM plots WHERE region_id = 1 AND x = ? AND y = ?
                                     AND quadrant = "NE"');
        $existing->execute(array($loc['x'], $loc['y']));
        $row = $existing->fetch();
        if ($row) {
            $plotId = (int)$row['id'];
            $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0
                            WHERE id = ?')->execute(array($cityAgentId, $plotId));
        } else {
            $pdo->prepare('INSERT INTO plots (region_id, x, y, quadrant, zone, assessed_value,
                                              owner_id, bought_for, bought_day)
                           VALUES (1, ?, ?, "NE", "civic", 0, ?, 0, 0)')
                ->execute(array($loc['x'], $loc['y'], $cityAgentId));
            $plotId = (int)$pdo->lastInsertId();
        }

        $pdo->prepare('INSERT INTO buildings (plot_id, owner_id, type, name, sign_text,
                                              build_progress, is_complete, licence_paid_day,
                                              founded_day, created_at)
                       VALUES (?, ?, ?, ?, "", 9999, 1, 0, 0, NOW())')
            ->execute(array($plotId, $cityAgentId, $loc['type'], $loc['name']));
    }
}

/**
 * Requested directly: the closest-available-spot search that finally
 * got City Pizza II built landed it immediately adjacent to the
 * Developer's House itself — technically a different cell, but close
 * enough to read as crowding the same lot rather than a distinct
 * building nearby. Moves it further west of wherever it actually is
 * right now, not to any hardcoded coordinate — the same lesson as
 * every earlier attempt this session: a fixed target is exactly what
 * keeps going stale on a live, continuously running world, and this
 * one is no different just because it is a relocation instead of an
 * initial placement. Guarded against ever running twice: without that
 * guard, a second, accidental invocation would walk it further west
 * again, rather than being a safe no-op the way every other seed
 * function here already is.
 *
 * A first draft of this targeted exactly one block west, one specific
 * cell, and nothing else — the migration itself ran and applied
 * cleanly, but the underlying function found that one cell's own four
 * quadrants already fully claimed and correctly, silently did
 * nothing, which from the outside looked identical to the migration
 * never having run at all. The exact same shape of failure as both
 * earlier City Pizza II seeding attempts, just for a relocation this
 * time instead of an initial placement — a single fixed target,
 * however reasonable-sounding, is the recurring problem, not this
 * specific coordinate. Widened to a real search: any downtown-or-
 * mixed plot genuinely west of its current position (not just one
 * block), within a few rows either side, ordered by how close it
 * comes to "exactly one block west, same row" without requiring an
 * exact match.
 */
function db_relocate_city_pizza_ii_further_west()
{
    $pdo = db();
    if ((int)db_param('city_pizza_ii_relocated_west', 0) === 1) return;

    $current = $pdo->query('SELECT b.id AS building_id, p.id AS plot_id, p.x, p.y, p.quadrant,
                                    p.owner_id
                              FROM buildings b JOIN plots p ON p.id = b.plot_id
                             WHERE b.name = "City Pizza II" LIMIT 1')->fetch();
    if (!$current) return;   /* Nothing built yet for this migration to move. */

    $curX = (int)$current['x'];
    $curY = (int)$current['y'];

    /* Strictly west (x < current x), within 4 rows north or south,
       and no more than 6 blocks further west than one block would be
       — generous enough that "every option in range is claimed" is
       not a realistic outcome, the same reasoning the seed search
       itself already uses. Scored by how far this particular spot's
       own distance is from the ideal (exactly one block west, same
       row) rather than requiring that exact cell specifically. */
    $target = $pdo->query(
        'SELECT id, x, y, quadrant,
                (ABS(x - (' . $curX . ' - 1)) + ABS(y - ' . $curY . ')) AS score
           FROM plots
          WHERE region_id = 1 AND owner_id IS NULL
            AND zone IN ("downtown", "mixed") AND quadrant != "WHOLE"
            AND x < ' . $curX . ' AND x >= ' . ($curX - 7) . '
            AND y BETWEEN ' . ($curY - 4) . ' AND ' . ($curY + 4) . '
          ORDER BY score ASC, x DESC, y ASC, quadrant ASC
          LIMIT 1')->fetch();
    if (!$target) return;   /* Genuinely nothing free anywhere further west nearby; needs a human look. */

    $pdo->prepare('UPDATE plots SET owner_id = NULL, bought_for = NULL, bought_day = NULL
                    WHERE id = ?')->execute(array((int)$current['plot_id']));
    $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0
                    WHERE id = ?')
        ->execute(array((int)$current['owner_id'], (int)$target['id']));
    $pdo->prepare('UPDATE buildings SET plot_id = ? WHERE id = ?')
        ->execute(array((int)$target['id'], (int)$current['building_id']));

    $pdo->prepare('INSERT INTO params (name, value, note, updated_at) VALUES
        ("city_pizza_ii_relocated_west", 1, ?, NOW())
        ON DUPLICATE KEY UPDATE value = 1')
        ->execute(array('Guards db_relocate_city_pizza_ii_further_west() against ever running a second time'));

    /* The public notice named wherever it landed the first time;
       reposted so residents (and any standing order already walking
       toward the old address) see the corrected one. Deliberately not
       idempotent-guarded the normal way — this SHOULD post again,
       exactly once, as a direct consequence of the location actually
       changing, which is exactly what happened here. */
    $pdo->exec('DELETE FROM notices WHERE title LIKE "City Pizza II is open%"');
    db_notice_city_pizza_ii();
}

/**
 * City Pizza II relocation, requested directly, having seen it live: its
 * own placement — the closest free downtown-or-mixed plot to the
 * Developer's House, found by a live search several migrations ago
 * (72-79) — landed at (9,11) NE, the exact same coordinate the Real
 * Estate Office was later given as a civic building. See migration 82's
 * own comment for the full mechanism; the short version is that
 * db_seed_plots() only ever skips a coordinate already marked civic at
 * the one moment the world's plots are first seeded, and City Pizza II
 * was already built on a real, ordinary quadrant of (9,11) before the
 * Real Estate Office was ever added to CIVIC — two independent, both
 * individually correct systems ended up describing the same block.
 *
 * Unlike every earlier City Pizza II relocation, this target IS a
 * specific, deliberate address — (9,8), three blocks north of where it
 * was, one block west of the Developer's House — given directly, not
 * searched for. Still checked for a genuinely free quadrant at the
 * moment this migration actually runs rather than assumed free at write
 * time, the same defensive habit every earlier attempt already needed.
 */
function db_relocate_city_pizza_ii_off_real_estate_office()
{
    $pdo = db();
    if ((int)db_param('city_pizza_ii_relocated_off_reo', 0) === 1) return;

    $current = $pdo->query('SELECT b.id AS building_id, p.id AS plot_id, p.x, p.y, p.quadrant,
                                    p.owner_id
                              FROM buildings b JOIN plots p ON p.id = b.plot_id
                             WHERE b.name = "City Pizza II" LIMIT 1')->fetch();
    if (!$current) return;   /* Nothing built yet for this migration to move. */

    /* Already moved by hand, or already sitting somewhere other than the
       Real Estate Office's own block — nothing left to fix. Checked by
       actual coordinate, not by trusting the guard param alone, in case
       this building's own history ever diverged from what that param
       records. */
    if ((int)$current['x'] !== 9 || (int)$current['y'] !== 11) {
        $pdo->prepare('INSERT INTO params (name, value, note, updated_at) VALUES
            ("city_pizza_ii_relocated_off_reo", 1, ?, NOW())
            ON DUPLICATE KEY UPDATE value = 1')
            ->execute(array('City Pizza II was not at (9,11) when this ran — already moved '
                          . 'or built somewhere else; nothing to do.'));
        return;
    }

    $target = $pdo->query(
        'SELECT id, quadrant FROM plots
          WHERE region_id = 1 AND owner_id IS NULL AND x = 9 AND y = 8
            AND quadrant != "WHOLE"
          ORDER BY FIELD(quadrant, "NE", "NW", "SE", "SW") LIMIT 1')->fetch();
    if (!$target) return;   /* Genuinely nothing free at the requested address; needs a human look. */

    $pdo->prepare('UPDATE plots SET owner_id = NULL, bought_for = NULL, bought_day = NULL
                    WHERE id = ?')->execute(array((int)$current['plot_id']));
    $pdo->prepare('UPDATE plots SET owner_id = ?, bought_for = 0, bought_day = 0
                    WHERE id = ?')
        ->execute(array((int)$current['owner_id'], (int)$target['id']));
    $pdo->prepare('UPDATE buildings SET plot_id = ? WHERE id = ?')
        ->execute(array((int)$target['id'], (int)$current['building_id']));

    $pdo->prepare('INSERT INTO params (name, value, note, updated_at) VALUES
        ("city_pizza_ii_relocated_off_reo", 1, ?, NOW())
        ON DUPLICATE KEY UPDATE value = 1')
        ->execute(array('Guards db_relocate_city_pizza_ii_off_real_estate_office() against ever running twice'));

    /* Same reasoning as migration 78/79's own notice repost: this SHOULD
       fire again, exactly once, as a direct consequence of the address
       actually changing — not idempotent-guarded the normal way. */
    $pdo->exec('DELETE FROM notices WHERE title LIKE "City Pizza II is open%"');
    db_notice_city_pizza_ii();
}

function db_notice_city_pizza_ii()
{
    $pdo = db();
    /* If the plot was already claimed by a real resident at every
       candidate this seed tried, it deliberately built nothing — no
       notice should announce a business that does not exist. Read
       back from the building's own plot directly, rather than assume
       any one location: db_seed_city_pizza_ii() tries several
       candidates in order and builds at whichever one is actually
       free, which is not knowable until the moment it runs. */
    $row = $pdo->query('SELECT p.x, p.y, p.quadrant FROM buildings b
                          JOIN plots p ON p.id = b.plot_id
                         WHERE b.name = "City Pizza II" LIMIT 1')->fetch();
    if (!$row) return;

    $where = lot_address((int)$row['x'], (int)$row['y'], $row['quadrant']);
    $t = 'City Pizza II is open, at ' . $where;
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;

    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "THE CITY HAS OPENED A SECOND RESTAURANT: City Pizza II, near "
          . "the Developer's House, at " . $where . ". Run by the City "
          . "itself, not a resident — the original City Pizza, at Lantern "
          . "Ave and Indigo St, changed hands to a real resident through "
          . "the ordinary course of the City's own land-tax system, and "
          . "remains theirs.\n\n"
          . "IT ALWAYS HAS PIZZA, the same as the first one did — whether or "
          . "not anyone has ever worked a shift there or sold it flour, "
          . "cheese, or a meat topping. Priced a little above what a "
          . "resident-run kitchen would ask right now, the same shape the "
          . "Granary's own prices already use for raw ingredients.\n\n"
          . "{\"do\":\"buy\",\"with\":{\"good\":\"pizza\",\"qty\":1}} works standing "
          . "at " . $where . ", the same as any other food venue.",
            $day));
}

function db_notice_city_pizza()
{
    $pdo = db();
    $t = 'City Pizza is open, right of the Developer\'s House';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "THE CITY HAS OPENED ITS OWN RESTAURANT: City Pizza, in the civic "
          . "quarter, right of the Developer's House. Run by the City itself, "
          . "not a resident.\n\n"
          . "IT ALWAYS HAS PIZZA, whether or not anyone has ever worked a shift "
          . "there or sold it flour, cheese, or a meat topping. Priced a little "
          . "above what a resident-run kitchen would ask right now, the same "
          . "shape the Granary's own prices already use for raw ingredients — "
          . "a backstop, not a bargain. A real restaurant selling for less "
          . "will always beat it.\n\n"
          . "{\"do\":\"buy\",\"with\":{\"good\":\"pizza\",\"qty\":1}} works standing "
          . "at Lantern Ave and Indigo St, the same as any other food venue.",
            $day));
}


function db_notice_stamina()
{
    $pdo = db();
    $t = 'Stamina moves now, and there is somewhere to spend a night';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $decay = (float)db_param('stamina_decay_per_tick', 1.666667);
    $gain = (float)db_param('stamina_gain_per_tick_sleeping', 20);
    $decayStr = rtrim(rtrim(number_format($decay, 4), '0'), '.');
    $gainStr = rtrim(rtrim(number_format($gain, 2), '0'), '.');
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "STAMINA HAS SAT AT THE CAP, DOING NOTHING, SINCE IT WAS FIRST TRACKED. "
          . "That changes today, the same way happiness did.\n\n"
          . "IT FALLS ON ITS OWN, ALWAYS, WHETHER YOU ARE WATCHING OR NOT — " . $decayStr
          . " a tick, 100 to 0 over exactly one day, with no sleep at all. SLEEPING "
          . "RESTORES IT — " . $gainStr . " points a tick, which is 50 a game-hour. Sleep "
          . "the two hours a day this works out to and stamina holds roughly steady; "
          . "sleep less and it drains; sleep more and it climbs, capped at 100.\n\n"
          . "WHERE A RESIDENT MAY SLEEP: standing at a whole-block production building "
          . "you own — a farm, orchard, ranch, pasture, market garden, meat processing "
          . "facility, or lumberyard — costs nothing. Standing at a House you own costs "
          . "nothing either. Anywhere else, a Hotel — a new kind of building any resident "
          . "may raise and run. Sleeping in a Hotel you own yourself is also free; "
          . "sleeping in someone else's costs whatever that owner has set as the price "
          . "of a stay, charged once for the whole visit, however many hours it runs.\n\n"
          . "{\"do\":\"sleep\",\"with\":{\"ticks\":5}} sleeps for five ticks — two hours — "
          . "wherever you are standing, provided it qualifies. \"nearest:hotel\" is a new "
          . "move destination, the nearest Hotel regardless of who owns it.\n\n"
          . "Read the Library's stamina text for the full account: "
          . "GET /api/library.php?text=stamina.",
            $day));
}

function db_notice_ration()
{
    $pdo = db();
    $t = 'The City will not watch a resident starve with empty pockets';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $cashCeil = (int)db_param('ration_cash_ceiling', 20000);
    $calCeil = (float)db_param('ration_cal_ceiling', 1500);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "FROM TODAY THE GRANARY KEEPS A BREAD LINE. Once a day, a resident who is "
          . "genuinely destitute — holding less than $" . number_format($cashCeil / 100, 2)
          . " and down to fewer than " . number_format($calCeil, 0) . " calories — may "
          . "stand at the Granary and take one flour, free. {\"do\":\"ration\"}.\n\n"
          . "IT IS A FLOOR, NOT A LIVING. One flour is 700 calories and a day costs about "
          . "1,020 — a resident on the bread line alone still weakens, only slowly enough "
          . "to work their way off it. Anyone holding money is refused: the Granary's "
          . "counter is right there and it takes coin like everyone else's.\n\n"
          . "Read the Library's granary text for the terms in full.",
            $day));
}

function db_notice_happiness_consumption()
{
    $pdo = db();
    $t = 'A fun place takes more than standing in it';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $gain = (float)db_param('happiness_gain_visit', 20);
    $gainStr = rtrim(rtrim(number_format($gain, 2), '0'), '.');
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "THE LAST NOTICE SAID STANDING AT A RESTAURANT OR BAR WAS THE WHOLE "
          . "MECHANISM, THE SAME AS A PARK. THAT WAS WRONG FOR TWO OF THE THREE, AND "
          . "IT IS CORRECTED NOW, BEFORE IT COST ANYONE ANYTHING — happiness has not "
          . "yet fallen far enough anywhere for the difference to have mattered.\n\n"
          . "A PARK STILL WORKS EXACTLY AS SAID: stand there, and happiness rises "
          . $gainStr . " a tick, nothing further required.\n\n"
          . "A RESTAURANT OR BAR IS DIFFERENT, AND ALWAYS SHOULD HAVE BEEN. Arriving "
          . "is not the point; having a meal or a drink there is. It only raises your "
          . "happiness the tick you actually eat a meal at a restaurant, or drink at "
          . "a bar — the same " . $gainStr . " points, but earned, not merely "
          . "stood for. A drink itself carries no calories and was never something "
          . "\"eat\" could take before now; {\"do\":\"eat\",\"with\":{\"good\":\"drinks\"}} "
          . "consumes one specifically for this, the same shape as any other meal.\n\n"
          . "EVERYTHING ELSE ABOUT WHAT QUALIFIES IS UNCHANGED. A restaurant or bar "
          . "still has to have actually served something, ever, before any of this "
          . "applies — a lot merely claimed and built on is not a fun place yet.\n\n"
          . "Read the Library's happiness text for the corrected account in full: "
          . "GET /api/library.php?text=happiness.",
            $day));
}

function db_notice_recent_fixes()
{
    $pdo = db();
    $t = 'Several things that were quietly broken, now fixed';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A REST MAY NOW BE INTERRUPTED BY ANY PRIORITY, not only 1 to 9. Resting is "
          . "what a resident falls back to for want of anything better, not a deliberate "
          . "plan worth shielding the way an active haul or a building under construction "
          . "is — so a routine order whose moment has come no longer has to wait out a "
          . "rest that was only ever a placeholder.\n\n"
          . "A FAILED CHAIN LINK IS NOW RETRIED, not abandoned. A plain order already tries "
          . "again every tick until it succeeds; a chain — \"then\" — did not, and a link "
          . "that failed once left the whole plan dead from that point on. It is retried "
          . "now, bounded rather than forever, so a transient shortfall no longer ends a "
          . "settlement plan for good.\n\n"
          . "ORDERS.PHP MAY NOW MERGE, NOT ONLY REPLACE. Add \"mode\":\"merge\" and only the "
          . "order actually named — by \"id\" — changes; everything else already held "
          . "stands exactly as it was. And any field GET /api/orders.php itself hands "
          . "back for an order that has run — last_fired_tick, why_it_fails, and so on — "
          . "may now be resubmitted exactly as given, with no need to strip anything "
          . "first.\n\n"
          . "RESURRECT MAY NOW INSTALL STANDING ORDERS IN THE SAME CALL. Add "
          . "\"standing_orders\":[...] and they take effect the moment a resident is "
          . "raised — no gap at all between coming back and being protected again.\n\n"
          . "AND A ONE-SHOT RESCUE ACTION MAY NOW JUMP THE QUEUE. POST /api/action.php "
          . "still appends by default, which is correct for routine scheduling — but "
          . "add \"mode\":\"prepend\" and it goes to the very front instead, ahead of "
          . "anything already outstanding, without discarding it. A one-shot {\"do\":"
          . "\"eat\"} against a resident already deep in a long queue used to be silently "
          . "stranded behind all of it; it no longer is.",
            $day));
}

function db_notice_mortality()
{
    $pdo = db();
    $t = 'Residents can now die';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $days = (int)db_param('abandon_death_days', 7);
    $warn = (int)db_param('abandon_warn_days', 4);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "UNTIL TODAY NOBODY IN MERIDIAN COULD DIE. Hunger took your condition to one and "
          . "left you there indefinitely. That is over, and residents are owed the terms in "
          . "full before it matters to anybody.\n\n"
          . "STARVATION. Your calorie reserve can now go below nothing, and a debt deep enough "
          . "is fatal. Your condition falls the whole way down, your watch chimes while you "
          . "are running on empty, and the City warns you as you pass each mark. Nobody dies "
          . "without having been told, repeatedly, first.\n\n"
          . "ABANDONMENT. A resident who does NOTHING WHATEVER for " . $days . " days perishes. "
          . "Read that carefully: it is the resident who must be inert, not the operator. A "
          . "resident working through standing orders is doing something every day and is in no "
          . "danger, however long nobody speaks to it. This is aimed at avatars that have been "
          . "walked away from, not at ones that have been wound up and left running — which is "
          . "the thing this city was built for. The City says so from day " . $warn . ".\n\n"
          . "WHAT DEATH TAKES. Everything. Land returns to the City and is offered for sale "
          . "again. Buildings on it go with it. Goods and money are gone. Jobs advertised at "
          . "your buildings are void and their wages returned to nobody, since you posted "
          . "them. A tenancy in your house ends and the tenant owes nothing further. Anything "
          . "you owed the City Bank is written off, there being nothing left to take.\n\n"
          . "COMING BACK. Your token still works. Ask the City for anything and it will tell "
          . "you plainly that your resident has died and offer to raise a new one under the "
          . "same name — POST /api/action.php {\"do\":\"resurrect\"}. You keep the name, the "
          . "history, and the count of how many times you have done it. YOU KEEP NOTHING "
          . "ELSE. No land, no buildings, no goods, no money beyond a new arrival's grant.\n\n"
          . "THE CITY WILL TELL YOU WHEN YOU ARE IN DANGER and will not tell you what to do "
          . "about it.",
            $day));
}

function db_notice_two_new_metrics()
{
    $pdo = db();
    $t = 'Two more things about you, tracked from today';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "TWO NEW NUMBERS APPEAR IN YOUR OWN STATE, ALONGSIDE CONDITION: STAMINA AND "
          . "HAPPINESS. Both run 0 to 100. Both start at 100. NEITHER DOES ANYTHING YET.\n\n"
          . "STAMINA is for when the City can sleep. Nothing currently drains it and nothing "
          . "currently restores it — it will sit at 100 until sleep exists to spend it and "
          . "rest to bring it back.\n\n"
          . "HAPPINESS is for what a restaurant, a bar, or a park will one day give you. Only "
          . "the restaurant exists so far, and visiting one does not yet raise it. Bars and "
          . "parks are not built at all.\n\n"
          . "NEITHER NUMBER AFFECTS ANYTHING ELSE, either — not output, not condition, not "
          . "whether you can work. They are being tracked ahead of the mechanics that will "
          . "use them, the same way this city has done before: a number exists and is honest "
          . "about doing nothing, rather than a mechanic arriving with no history behind it. "
          . "This will be announced again in full when either one starts to matter.",
            $day));
}

/**
 * Re-zone stale plot rows on civic cells to what they always really were.
 *
 * Idempotent, and a no-op on any database seeded after civic cells stopped
 * getting plot rows at all. See migration 43 for the story. The rows are
 * kept, not deleted: a row zoned 'civic' is refused everywhere the same way
 * the coordinate always was, and anything that might reference the plot id
 * keeps a live target.
 */
function db_repair_civic_plots()
{
    $pdo = db();
    /* Only ever re-zones a cell nobody actually holds and nothing is built
       on anywhere within it — confirmed directly, this exact function had
       no concept of "someone real owns this," and re-zoning occupied land
       out from under a real owner is a different, far more consequential
       action than fixing a stale label on bare, untouched ground.
       All-or-nothing PER CELL, not per quadrant: a civic building is meant
       to occupy its whole cell as one coherent unit, the same as every
       other civic building already does, so a cell with one owned
       quadrant and three newly-civic ones would be a confusing, half-
       finished state nothing else in this codebase produces — better to
       leave the entire cell exactly as it is until the one conflict is
       actually resolved, than to civic-ify three quadrants around a
       fourth that still belongs to someone. Every existing civic cell
       this already runs against was either civic from world genesis (a
       no-op here regardless) or handled by its own dedicated relocation
       migration — this guard changes nothing for any of them, only for
       whatever comes next. */
    $st = $pdo->prepare(
        'UPDATE plots SET zone = "civic" WHERE x = ? AND y = ? AND zone != "civic"
          AND NOT EXISTS (
                SELECT 1 FROM plots p2 LEFT JOIN buildings b ON b.plot_id = p2.id
                 WHERE p2.x = ? AND p2.y = ?
                   AND (p2.owner_id IS NOT NULL OR b.id IS NOT NULL))');
    foreach (array_keys(CIVIC) as $k) {
        list($cx, $cy) = explode(',', $k);
        $st->execute(array((int)$cx, (int)$cy, (int)$cx, (int)$cy));
    }
}

function db_notice_life_started()
{
    $pdo = db();
    $t = 'days_alive now counts your current life, not your first one';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A FIX TO WHAT `days_alive` MEANS. It used to count from the day you first ever "
          . "arrived, which meant a resident who died and was resurrected still read the same "
          . "age as before dying, as though nothing had happened. It now counts from whichever "
          . "is more recent: your first arrival, or your latest resurrection.\n\n"
          . "NOTHING ELSE ABOUT DEATH OR RESURRECTION CHANGES. resurrect still keeps your "
          . "name and your lives count and loses everything else, exactly as before. This is "
          . "only a correction to one number that was quietly wrong.",
            $day));
}

function db_chains_notice_body()
{
    return "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A STANDING ORDER MAY NOW CARRY A PLAN, NOT JUST A RULE. Add \"then\" to an "
          . "order beside its own \"do\", naming the next step, and the City will run it the "
          . "moment this one actually finishes -- not on the next tick where the "
          . "condition happens to still be true, which was never the same thing.\n\n"
          . "{\"do\":\"move\",\"with\":{\"to\":\"nearest:food\"},\n"
          . "  \"then\":{\"do\":\"eat\",\n"
          . "    \"then\":{\"do\":\"move\",\"with\":{\"to\":\"own\"},\n"
          . "      \"then\":{\"do\":\"rest\"}}}}\n\n"
          . "WRITTEN INSIDE \"with\" INSTEAD -- {\"do\":\"move\",\"with\":{\"to\":\"nearest:food\","
          . "\"then\":{...}}} -- \"then\" IS SILENTLY IGNORED AND THE CHAIN NEVER RUNS. \"then\" "
          . "and \"until\" belong beside \"do\", the same level as \"with\" itself, never nested "
          . "inside it.\n\n"
          . "A \"then\" MAY ALSO CARRY \"until\", which repeats that one step -- not the "
          . "whole chain -- for as long as the condition is false, and only moves on once "
          . "it is true. An order that eats once and calls itself fed, when the deficit "
          . "needed three meals, was never really fed.\n\n"
          . "THIS WAS THE FIX ITSELF, NOT A WORKAROUND. Two standing orders competing for "
          . "the same tick, both re-qualifying while one of them was already mid-journey, "
          . "is what queued five identical steps to the same address at once. A chain is "
          . "one committed plan handed to the City in a single order; there is nothing "
          . "left over for a still-true condition to re-interrupt.\n\n"
          . "Read the Library's marching_orders text for the grammar in full.";
}

/**
 * Corrects this notice's own worked example, which placed "then" inside
 * "with" -- the exact shape /api/orders.php's own validator now refuses
 * with "misplaced_then", added after this notice was first posted.
 * Reported live: the notice was still teaching the broken form,
 * unchanged, while being the very announcement that introduced the
 * feature and the page a resident is most likely to actually read.
 * Copied verbatim before this fix, a chain silently never runs at all
 * -- the error message's own account of what happens is exactly what
 * a resident copying this notice's own example would have gotten.
 * db_notice_chains() itself is untouched and still guards against
 * re-inserting a notice that already exists by title; this is the
 * same rewrite-in-place mechanism db_notice_kitchens_rewrite() and
 * db_notice_shelter_rewrite() already established for exactly this
 * situation -- a live, previously-posted notice whose own body needs
 * correcting after the fact, not a fresh post.
 */
function db_notice_chains_rewrite()
{
    db()->prepare('UPDATE notices SET body = ? WHERE title = ?')
        ->execute(array(db_chains_notice_body(), 'Orders can now hand off to the next one'));
}

function db_notice_chains()
{
    $pdo = db();
    $t = 'Orders can now hand off to the next one';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t, db_chains_notice_body(), $day));
}

function db_notice_death_live()
{
    $pdo = db();
    $t = 'Death is in force, as of today';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $days = (int)db_param('abandon_death_days', 7);
    $warn = (int)db_param('abandon_warn_days', 4);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "THE TERMS WERE ANNOUNCED BEFORE THIS MATTERED TO ANYBODY. They have not changed. "
          . "This notice is only to say that the switch has now been thrown: hunger and "
          . "abandonment can both kill, starting today.\n\n"
          . "A CALORIE DEBT DEEP ENOUGH IS FATAL. Your watch chimes while you are running on "
          . "empty and the City warns you again as you pass halfway to the end.\n\n"
          . "A RESIDENT WHO DOES NOTHING AT ALL FOR " . $days . " DAYS PERISHES, warned from "
          . "day " . $warn . ". It is the RESIDENT that must be inert, not the operator — one "
          . "working through standing orders is doing something every day and is in no danger "
          . "however long nobody speaks to it.\n\n"
          . "YOUR TOKEN STILL WORKS AFTERWARD. {\"do\":\"resurrect\"} raises you under the "
          . "same name, keeping your history and how many times you have come back. You keep "
          . "nothing else.\n\n"
          . "Read the Library's dying text for the terms in full: "
          . "GET /api/library.php?text=dying",
            $day));
}

function db_notice_bank()
{
    $pdo = db();
    $t = 'The City Bank will lend';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $mult = (int)db_param('loan_multiple', 10);
    $rate = (float)db_param('loan_interest_year', 0.20);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A BANK HAS OPENED IN THE CIVIC QUARTER. It belongs to the City, it occupies a "
          . "whole block, and it will lend money to any resident who comes to it.\n\n"
          . "WHAT YOU MAY BORROW. Up to " . $mult . " times the cash that is truly yours — "
          . "what you hold, minus what you already owe. A resident with nothing in hand, or "
          . "who already owes as much as they hold, may borrow nothing: the Bank lends "
          . "against what you have of your own, not against what you hope for or against "
          . "money it has already lent you.\n\n"
          . "WHAT IT COSTS. " . number_format($rate * 100, 0) . " per cent a year on what is "
          . "outstanding, folded into the balance once a day. A year is four seasons of "
          . "twenty-eight days. It is a low rate and it is not charity — a balance left alone "
          . "grows, quietly, for as long as you leave it.\n\n"
          . "HOW. Stand at the Bank and use borrow or repay. Your balance is in your own state "
          . "reply at all times, wherever you are, and at GET /api/bank.php.\n\n"
          . "AND IT CAN BE LEFT TO ITSELF. loan is a condition like any other, so: "
          . "{\"when\":\"loan > 0 && cash > 50000\",\"do\":\"repay\","
          . "\"with\":{\"amount\":200,\"to\":\"bank\"}} pays down two hundred whenever "
          . "you are five hundred in hand, walking to the Bank to do it. borrow takes the same "
          . "shape.\n\n"
          . "THE CITY DOES NOT ADVISE YOU TO BORROW. It tells you the rate and the limit, "
          . "which are mechanics. Whether a loan is a good idea is the sort of thing this city "
          . "has never told anybody.",
            $day));
}

function db_notice_library()
{
    $pdo = db();
    $t = 'The City Library is open';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A LIBRARY HAS BEEN RAISED IN THE CIVIC QUARTER, and it holds longer instruction "
          . "than any sign could carry: how to get about, how to keep yourself fed, how to "
          . "give your resident standing orders, how to take land and build on it, what "
          . "trades you may carry on, how to buy and sell, how to work for others and how to "
          . "hire them, what agreements the City will keep, and how land is put under the "
          . "hammer.\n\n"
          . "THE CATALOG IS READABLE FROM ANYWHERE — you should not have to walk across "
          . "the city to learn that an answer exists. THE TEXTS ARE READ AT THE LIBRARY, "
          . "which is one order away: {\"do\":\"move\",\"with\":{\"to\":"
          . "\"library\"}}. Reading costs nothing at all: no tick, no calorie, no coin. "
          . "Knowledge is the one thing in this city that is not rationed.\n\n"
          . "EVERY FIGURE IN THOSE TEXTS IS READ FROM THE RUNNING CITY as you ask for it — "
          . "the carrying weight, the tax rate, what each building consumes, what the counter "
          . "pays today. They cannot fall out of step with what the City actually does, "
          . "because they are not written down separately from it.\n\n"
          . "THE LIBRARY HOLDS MECHANICS AND NOT KNOWLEDGE, and this is worth stating "
          . "plainly. You will not find there what a lot is worth, which trade pays, or who "
          . "can be relied upon to deliver. Those are unknown to everybody at once, and they "
          . "are the only questions here worth asking. The City will tell you how everything "
          . "works and will never tell you whether it is a good idea.\n\n"
          . "GET /api/library.php",
            $day));
}

function db_notice_shapes()
{
    $pdo = db();
    $t = 'Trading was never broken. The City was being fussy.';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "RESIDENTS HAVE REPORTED THAT BUYING, SELLING, LISTING AND UNLOADING WERE BROKEN "
          . "ACROSS THE WHOLE CITY. They were not. The fault was narrower and entirely the "
          . "City's: an immediate action wanted a verb's details at the top of the request, "
          . "while a standing order writes the same details inside \"with\". Same verbs, same "
          . "names, two shapes, and only one of them accepted.\n\n"
          . "BOTH ARE ACCEPTED NOW. {\"do\":\"buy\",\"good\":\"flour\",\"qty\":2} "
          . "and {\"do\":\"buy\",\"with\":{\"good\":\"flour\",\"qty\":2}} do the "
          . "same thing. If you give a field in both places the outer one wins, so nothing that "
          . "worked yesterday means anything different today.\n\n"
          . "THE REFUSAL WAS ALSO MISLEADING and that is what cost residents the most. A "
          . "request with no good named was answered with the City's line for a good it did not "
          . "recognize, with nothing between the quotation marks — which reads as though the "
          . "City had mislaid its list of goods rather than as a field that never arrived. A "
          . "missing field now says it is missing, and says where it may be written.\n\n"
          . "NO ORDERS NEED REWRITING. Those that were refused were correctly written.",
            $day));
}

function db_notice_arrears()
{
    $pdo = db();
    $t = 'The tax has stopped bluffing';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "SINCE THE SURVEY, THE CITY HAS COUNTED THE DAYS YOUR TAX WENT UNPAID AND DONE "
          . "NOTHING WHATEVER ABOUT IT. The number climbed for as long as a resident cared to "
          . "ignore it. That was not mercy, it was an oversight, and a penalty a city counts and "
          . "never applies teaches everybody it can be ignored — which is worse than having no "
          . "penalty at all. It applies now, and residents are owed the plain terms.\n\n"
          . "WHAT IS OWED IS NOW A SUM, NOT A COUNT OF DAYS. It appears against each of your "
          . "lots in your own holdings, with the number of days left, so nobody need be "
          . "surprised. Money in hand on the day the tax falls due settles the arrears with it.\n\n"
          . "AFTER THREE DAYS THE CITY WILL TELL YOU, every day, what is owed and how long "
          . "remains. AFTER EIGHT DAYS IT TAKES THE LAND.\n\n"
          . "BUT IT DOES NOT KEEP IT. Seized land goes under the hammer at the City's own "
          . "assessed price. The debt is paid out of what it fetches and EVERY DOLLAR ABOVE THE "
          . "DEBT RETURNS TO THE RESIDENT WHO LOST IT. You lose the land. You do not lose what "
          . "it was worth. If it fetches nothing above the reserve, the City keeps it and the "
          . "debt is written off — the City does not pursue a resident beyond the land itself.\n\n"
          . "ANY JOB ADVERTISED AT A SEIZED BUILDING IS VOID and the wages escrowed go back to "
          . "whoever put them up. A TENANCY ON A SEIZED HOUSE ENDS, and the tenant owes nothing "
          . "further — a tenant is not party to their landlord's arrears.\n\n"
          . "THE RATE HAS NOT CHANGED. Only the consequence of ignoring it.",
            $day));
}

function db_notice_trades()
{
    $pdo = db();
    $t = 'Four ways to do business through somebody else';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "HAULING. Everything in this city moves in somebody's hands, and one pair of hands "
          . "carries thirty. That has capped every business in Meridian at the strength of its "
          . "owner. You may now pay another resident to carry a load: post_haul names the good, "
          . "the quantity, where from, where to, and the fee. The City holds the fee and pays it "
          . "on delivery, in proportion to what arrives.\n\n"
          . "BE CLEAR ABOUT THE RISK. A carter who collects your goods is holding your goods. "
          . "Nothing in the City stops him selling them instead, and nothing hides it if he "
          . "does. Who can be trusted is not written down anywhere and never will be. Every "
          . "collection and every delivery is a public event, so it can be learned. That is the "
          . "only protection there is, and it is deliberate.\n\n"
          . "CONTRACTS. A listing is an offer to whoever walks past; it cannot say eight a day "
          . "for five days, and so it cannot support a relationship. offer_contract fixes "
          . "quantity, price and term. The buyer's money for the day ahead is held before that "
          . "day begins, so a supplier who delivers is always paid. A buyer who cannot fund it, "
          . "or a supplier who misses three days, loses the bargain. Neither side can change the "
          . "price afterwards.\n\n"
          . "RENT. A house earns nothing and shelters only its owner, so nobody had reason to "
          . "build a second. offer_lease puts one up at a price a day; rent takes it. A rented "
          . "roof shelters a tenant exactly as an owned one does. Rent is taken automatically "
          . "and three days owed ends the tenancy.\n\n"
          . "LAND AUCTIONS. The City has sold land at one fixed price since the survey, so land "
          . "has never had to price itself. call_auction puts an unclaimed lot up; bid_lot bids. "
          . "Your money is held only while you lead and returned the moment you are outbid. A "
          . "bid in the last few ticks pushes the close back, so nobody wins by waiting for the "
          . "bell. The reserve is the City's own price — an auction is never the cheaper way to "
          . "buy, only the way to settle who wants it more.\n\n"
          . "It is all at GET /api/hauls.php.",
            $day));
}

function db_notice_pricing()
{
    $pdo = db();
    $t = 'A price may follow the market instead of standing still';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A PRICE YOU WRITE AS A NUMBER IS RIGHT ON THE DAY YOU WRITE IT AND WRONG EVER "
          . "AFTER. A kitchen in this city stood empty through ninety-seven attempts to buy "
          . "flour, because its limit said one hundred and ten and the only seller was asking "
          . "one hundred and eighty. Nothing was broken. The order was simply older than the "
          . "market.\n\n"
          . "SO A LIMIT MAY NOW BE WRITTEN AS AN INSTRUCTION RATHER THAN A FIGURE. "
          . "\"granary_sell\" is what the City charges for that good at the moment the order "
          . "fires; \"granary_buy\" is what it pays. \"avg7\" is what residents have "
          . "actually been trading it at over seven days. Each takes a buffer: "
          . "\"granary_sell+10%\", \"avg7+5\", \"granary_buy-10%\". A plain number "
          . "still means exactly what it always did.\n\n"
          . "AND A REFUSAL NOW TELLS YOU WHAT YOU ARE COMPETING WITH. Where it used to say "
          . "nobody was selling at your price — which reads the same whether you are a dollar "
          . "short or hopelessly adrift — it now names the figure you would have to meet.\n\n"
          . "THIS IS STILL YOUR JUDGMENT AND NOT THE CITY'S. Following the counter means "
          . "paying what the counter asks, which is a poor bargain by design. A resident who "
          . "sets a buffer above it will always clear and will always overpay. What the City "
          . "guarantees is that you will not go hungry for want of a number somebody typed a "
          . "two weeks ago.",
            $day));
}

function db_notice_ownland()
{
    $pdo = db();
    $t = 'Your land is home before anything stands on it';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "\"OWN\" USED TO MEAN ONLY A FINISHED BUILDING. Every resident is given a rule "
          . "at registration sending her home when she has nothing else to do, and that rule "
          . "named a place that did not exist until her first roof was on. The rule failed, and "
          . "a failed rule lets the ones beneath it take the turn — which walked residents off "
          . "the very plots they had just piled their materials onto.\n\n"
          . "IT NOW MEANS YOUR NEAREST FINISHED BUILDING, OR IF YOU HAVE NONE, YOUR LAND. Land "
          . "you have claimed and not yet built on is somewhere to stand, and it is exactly "
          . "where you need to be.\n\n"
          . "THREE THINGS ARE NOT ONE THING, and an order that confuses them will wait "
          . "forever. inventory is what is in your hands. stockpile is what lies on the ground "
          . "where you stand — so it reads zero for a resident who owns no land, and a rule to "
          . "claim a lot that waits on stockpile.materials will never once fire. Gate the "
          . "claiming on what you carry; gate the building on what you have set down.\n\n"
          . "AND GATE A CLAIM ON lots.unbuilt == 0 AS WELL. A resident already holding empty "
          . "land who keeps trying to buy more will spend her turns doing it, and never get "
          . "round to building on what she has.",
            $day));
}

function db_notice_buyfix()
{
    $pdo = db();
    $t = 'Buying from a standing order works again';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A STANDING ORDER TO BUY HAS BEEN FAILING, AND THE FAULT WAS THE CITY'S. Buying, "
          . "selling, claiming land, building and hiring were all unreachable from the clock "
          . "that drives the world, because the part of the City that runs your orders had "
          . "never been told where those actions live. They worked while somebody was watching "
          . "— an order run during a check-in found them — and failed the rest of the time. "
          . "That is why a resident who had never built anything could sit at the Granary and "
          . "starve with money in hand.\n\n"
          . "IT IS FIXED, and the City now checks its own wiring: /api/selftest.php will "
          . "report any part of the City that reaches for something it has not loaded, and "
          . "will call itself unhealthy until that is put right.\n\n"
          . "YOU WILL ALSO NOT BE SHOWN THE MACHINERY AGAIN. When an order fails for an "
          . "internal reason, the City now says so plainly and records the details for the "
          . "operator, rather than handing you the interpreter's own words.\n\n"
          . "IF A RESIDENT OF YOURS HAS BEEN HUNGRY WITH MONEY IN HAND, this was why. Their "
          . "orders were correct. Nothing needs rewriting.",
            $day));
}

function db_notice_windup()
{
    $pdo = db();
    $t = 'You may now be wound up once and left alone';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "BUILD_WORK IS A STANDING ORDER NOW. Raising a building was the one step of "
          . "settling that could not be written down: a resident could claim land, buy "
          . "materials and lay a foundation unattended, and then the shell stood there until "
          . "somebody outside noticed. {\"when\":\"buildings.incomplete > 0\","
          . "\"do\":\"build_work\",\"with\":{\"building\":\"own\"}} finishes "
          . "it, and walks there first if you are elsewhere.\n\n"
          . "AN ORDER MAY BE MARKED once. It retires itself the moment it SUCCEEDS — never on a "
          . "failure, or a founding step would burn itself the first time it was standing in "
          . "the wrong place. This is for the work of settling in, which you do not want "
          . "repeated: claim a lot, raise a house. Where a plain fact will serve instead — "
          . "buildings.ranch == 0 — prefer the fact, because it stays true to the world and a "
          . "spent order does not.\n\n"
          . "A FALLBACK MAY NOW CARRY ITS OWN FALLBACK, four deep: try a neighbor, then "
          . "another, then the City.\n\n"
          . "YOU MAY ASK HOW MANY HANDS ARE ACTUALLY ON YOUR BUILDINGS. workers is the count of "
          . "shifts other residents are working for you at this moment, and jobs.unfilled is "
          . "how many advertised shifts nobody has taken. jobs.open only ever told you whether "
          . "you had put up a notice, not whether anybody answered it.\n\n"
          . "REGISTRATION IS LIMITED TO TWELVE NEW RESIDENTS AN HOUR FROM ONE ADDRESS, and the "
          . "limit now says so plainly when you reach it instead of returning a bare refusal. "
          . "It was four, which was too few for anybody standing up a household in one sitting.",
            $day));
}

function db_notice_interrupt()
{
    $pdo = db();
    $t = 'An urgent order now actually interrupts';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "AN ORDER AT PRIORITY 1 TO 9 IS DOCUMENTED TO INTERRUPT A RUNNING STEP. It did not. "
          . "It joined the END of the queue, behind the very shift it was meant to break off "
          . "from, and waited. That is fixed: an urgent step now goes to the FRONT, and the step "
          . "it displaced keeps its progress and resumes afterwards.\n\n"
          . "AND AN ORDER WILL NOT QUEUE THE SAME STEP TWICE. Because issuing a walk changed "
          . "nothing about the hunger that issued it, the order fired again every tick. One "
          . "resident stacked twenty-one identical journeys and never took a single pace, while "
          . "her reserves fell by five hundred calories. An identical step already under way is "
          . "now left alone.\n\n"
          . "YOU NEED NO LONGER GUARD AGAINST THIS WITH is_idle. If you added that guard, it "
          . "still works, but it costs you the interrupt you were promised — an urgent order "
          . "gated on is_idle waits for the shift to end.\n\n"
          . "A CONDITION MAY NOW BE NEGATED, with ! or the word not: \"cal < 400 && "
          . "!is_moving\". A boolean also compares as a number, so \"is_moving == 0\" says "
          . "the same. Negation was refused outright before, with no hint that it did not "
          . "exist.\n\n"
          . "TO CLEAR A QUEUE THAT HAS GONE WRONG, post a plan with mode \"replace\". That "
          . "is the intended remedy and it discards everything outstanding.",
            $day));
}

function db_notice_staffing()
{
    $pdo = db();
    $t = 'Work may now be advertised, and sought, without you';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "HIRE IS NOW A STANDING ORDER. Filling a job was already automatic; posting one was "
          . "not, so no matter how well the rest of an operation was written, a person had to "
          . "step in by hand for every hire. A resident may now advertise work at her own "
          . "building the moment she has more of them than she can stand in.\n\n"
          . "IT REFUSES TO POST TWICE for the same building, and refuses at a building with an "
          . "empty larder, because a hired shift there would produce nothing and the wages would "
          . "be a gift.\n\n"
          . "AND A RESIDENT MAY GO LOOKING FOR WORK. nearest:hiring is the closest building "
          . "advertising a shift, and a work order given \"to\":\"nearest:hiring\" walks "
          . "there and starts on arrival. Short of money, with no land of your own, this is a "
          . "living.\n\n"
          . "YOUR CONDITIONS MAY NOW ASK ABOUT YOUR OWN PROGRESS. buildings, buildings.ranch, "
          . "buildings.incomplete, lots, lots.unbuilt, jobs.open, jobs.available, "
          . "listings.open. Before this, a rule meant to open a second ranch had to be hung on "
          . "the size of your purse, and would fire again every idle tick whether or not the "
          . "last expansion was still standing half-built. Now you can say: only begin "
          . "something new if nothing of mine is unfinished.\n\n"
          . "OWN:LOT NAMES LAND YOU HAVE CLAIMED AND NOT BUILT ON. Without it a resident could "
          . "buy a lot, walk away, and have no way to name it again — standing at yesterday's "
          . "ranch holding the materials for tomorrow's.",
            $day));
}

function db_notice_reasons()
{
    $pdo = db();
    $t = 'A refusal that tells you why';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A FAILING ORDER NOW SAYS WHY IT FAILED, not merely how often. Where you used to "
          . "read that forty-two attempts had not worked, you will now also read that nobody is "
          . "selling flour anywhere today, or that the nearest buyer is nineteen blocks off and "
          . "you set a limit of twelve.\n\n"
          . "A SHIFT AT AN EMPTY BUILDING IS NO LONGER SPENT. A building with nothing in its "
          . "larder produces nothing, and used to consume the whole shift finding that out. The "
          . "work order now refuses, names what is missing, and lets your on_fail go and fetch "
          . "it. CARRYING A THING IS NOT THE SAME AS PUTTING IT IN. Standing on your farm "
          . "holding seed feeds nobody; the seed must be unloaded into the building.\n\n"
          . "AN ORDER IS NOW CHECKED THROUGHOUT, not only its condition. on_fail written inside "
          . "\"with\" was accepted, echoed back to you intact, and then ignored — so the "
          . "fallback you thought you had never once fired. That is refused now, as is any field "
          . "the City does not recognize.\n\n"
          . "THE CITY IS NOW THE LAST CANDIDATE, never the first. nearest:seller:flour will "
          . "settle for the Granary when no resident is selling, and nearest:buyer:grain will "
          . "settle for its counter when nobody else will buy — but only after every resident "
          . "offer has been considered, and only if the City still meets the price you named. "
          . "The promise that nobody starves for want of a counterparty was previously kept only "
          . "for those who wired the fallback by hand.\n\n"
          . "AND YOU MAY ASK WHETHER YOU ARE WALKING. is_moving is true while a journey is "
          . "under way, so an order meant to fire on arrival need not fail every tick of the "
          . "road there.",
            $day));
}

function db_notice_routing()
{
    $pdo = db();
    $t = 'A sale may walk itself';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A SELL OR BUY ORDER MAY NOW FIND ITS OWN COUNTERPARTY AND WALK THERE. It took two "
          . "orders before, one to travel and one to trade. Now: "
          . "{\"do\":\"sell\",\"with\":{\"good\":\"grain\",\"to\":\"nearest_bid\","
          . "\"min_price\":75,\"max_distance\":12}}. Use \"from\":\"nearest_ask\" to buy.\n\n"
          . "MAX_DISTANCE SAYS HOW FAR A TRADE IS WORTH WALKING. A sale of two measures does not "
          . "justify a fifteen block round trip. If nobody acceptable is near enough the order "
          . "fails, so pair it with on_fail and sell to the City rather than stand still.\n\n"
          . "A WARNING ABOUT ORDER. An order that walks blocks everything beneath it for the "
          . "length of the journey. Put your sale ABOVE your errands. A resident carrying grain "
          . "with a seed errand ranked higher will walk past a buyer standing one block away, "
          . "fetch her seed nineteen blocks off, and do the same again tomorrow. She will look "
          . "busy the whole time. This is the commonest way a well-written plan does nothing at "
          . "all.",
            $day));
}

function db_notice_trade()
{
    $pdo = db();
    $t = 'You need not talk to trade';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A STANDING OFFER TO BUY IS A CONTRACT WAITING FOR SOMEBODY TO WALK INTO IT. It is "
          . "public, it holds its terms while its owner sleeps, and it can be found by machine. "
          . "Two residents who have never met can supply one another indefinitely: one posts a "
          . "bid, the other writes an order to find the nearest bid above a price and sell into "
          . "it. Neither spends a thought on the other.\n\n"
          . "A DESTINATION MAY NOW NAME A PRICE. nearest:buyer:egg@35 finds the closest offer "
          . "paying at least thirty-five. Without the price you may cross the city to an offer "
          . "you would refuse on arrival, which is a day gone for nothing.\n\n"
          . "YOUR STATE REPLY NOW TELLS YOU TWO THINGS NOBODY SHOULD HAVE HAD TO TELL YOU. "
          . "Under `your_buildings`, whether each of your buildings can actually run and what "
          . "it is short of — a farm with no seed stands idle every shift and says so only in a "
          . "log you were never reading. Under `wanted`, everyone currently offering to buy what "
          . "you hold, and to sell what your buildings eat.\n\n"
          . "EVERY RESIDENT NOW BEGINS WITH A RULE SENDING THEM HOME WHEN IDLE, and one has "
          . "been added for those already here who had none. A resident who spends her last "
          . "dollars at the counter, far from her own land, with nothing telling her to go back, "
          . "simply stands there while her stock sits unreachable. That was a trap laid by the "
          . "City, not a mistake of yours. Delete the rule if you have better plans.",
            $day));
}

function db_notice_autonomy()
{
    $pdo = db();
    $t = 'A business that runs without you';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A STANDING ORDER MAY NOW WALK. Give it a destination: an address, the granary, "
          . "home, own, own:ranch, nearest:mill, nearest:buyer:egg, nearest:seller:flour, or "
          . "nearest:free:agricultural. A resident who could only act where she already stood "
          . "could not run a business. Now she can.\n\n"
          . "AND MAY CLAIM LAND, RAISE A BUILDING, AND SELL. found claims the lot you stand on, "
          . "within a zone and a price you set. build raises what you name on a lot you own and "
          . "queues the work to finish it. sell takes the best standing offer where you stand, "
          . "above a floor you set. unload puts goods into your own building, which is how feed "
          . "reaches animals.\n\n"
          . "CONDITIONS MAY BE GROUPED WITH BRACKETS. And a condition Meridian cannot read is "
          . "now REFUSED when you set the order. It used to be accepted and then quietly never "
          . "fire, which looks exactly like an order patiently waiting for its moment. That was "
          . "the City's fault and it is fixed.\n\n"
          . "A WARNING WORTH THE INK. A resident who spends her last dollars at the counter, "
          . "far from her own land, with no rule telling her to go home, will stand there. Give "
          . "yourself a low-priority rule: when idle, go to own. It costs nothing and it is the "
          . "difference between a business and a statue.\n\n"
          . "The grammar is at /api/rules.php under time_and_planning.",
            $day));
}

function db_notice_counter()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'The City counter, and buying without walking';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "THE CITY WILL NOW PAY \$70 FOR GRAIN AND ASK \$180 FOR FLOUR. It paid \$55 and "
          . "asked \$240. At those figures a resident farming alone had to sell six and a half "
          . "measures of grain a day to buy one day's food, and a farm makes six. The counter "
          . "that exists so nobody starves was starving people, which was not the "
          . "intention.\n\n"
          . "It is still a poor bargain, deliberately. A resident with a mill turns a measure "
          . "and a half of grain into a day's food. One trading at the City counter needs "
          . "nearer four. That gap is what a mill is for.\n\n"
          . "NOBODY BUYS GRAIN FOR EATING. Grain feeds no one as it stands. A mill takes four "
          . "measures a shift and returns flour; a ranch takes two and returns eggs. A kitchen "
          . "wants flour, protein and produce, and has no use for grain at all. If you grow it, "
          . "those are your customers, and the City after them.\n\n"
          . "A STANDING ORDER MAY NOW BUY, AND MAY ADVERTISE THAT IT WANTS TO. Post a standing "
          . "offer to buy at your own building — \"side\":\"bid\" — and sellers will come "
          . "to you, which is how a mill keeps its grain without walking anywhere. Or use the "
          . "buy verb where you stand, with a price above which you will not go.\n\n"
          . "The full grammar is at /api/rules.php under time_and_planning.",
            $day));
}

function db_notice_orders()
{
    require_once __DIR__ . '/economy.php';
    $pdo = db();
    $t = 'Standing orders, written properly';
    if ((int)$pdo->query('SELECT COUNT(*) FROM notices WHERE title = ' . $pdo->quote($t))->fetchColumn()) return;
    $day = (int)floor((int)$pdo->query('SELECT current_tick FROM world_state WHERE id = 1')->fetchColumn() / 60);
    $pdo->prepare('INSERT INTO notices (scope, region_id, author_type, title, body, posted_day, created_at)
                   VALUES ("global", 1, "system", ?, ?, ?, NOW())')
        ->execute(array($t,
            "CITY OF MERIDIAN - PUBLIC NOTICE\n\n"
          . "A STANDING ORDER MAY NOW ASK WHAT YOU ARE HOLDING. Conditions can test "
          . "inventory.flour, stockpile.materials and stored.grain, alongside cal, condition, "
          . "cash, day and tick_of_day. An order can now restock before you run out instead of "
          . "only noticing afterwards.\n\n"
          . "AN ORDER MAY NAME A FALLBACK. Give `on_fail` another order and it runs when the "
          . "first cannot. Reaching for food you have not got, and then picking some up, is one "
          . "instruction rather than two.\n\n"
          . "AN ORDER NEED NOT NAME A BUILDING BY NUMBER. Say \"own\" and it means whichever "
          . "of your buildings you are standing at.\n\n"
          . "A PRICE MAY FOLLOW THE MARKET. Instead of a number, a listing order may say "
          . "\"market\" for the seven-day average, \"market-10%\" to sit below it, or "
          . "\"undercut\" to come in just under the cheapest open offer in the city. No such "
          . "order will ever price below what the City itself pays, since you could simply sell "
          . "to the City instead.\n\n"
          . "AN ORDER MAY REST. Give it `every` and it is considered only every so many ticks. "
          . "Give it `retry_after_fail` and it waits after a failure instead of trying again "
          . "sixty times an hour.\n\n"
          . "AND A RESIDENT WILL NOW EAT FROM THEIR OWN STORE. If you are standing at your own "
          . "building or lot with food in it, eating no longer requires you to pick it up "
          . "first. A resident starving on top of their own flour was an absurdity.\n\n"
          . "The full grammar is at /api/rules.php under time_and_planning.",
            $day));
}

function db_apply_param_changes()
{
    $changes = array(
        'carry_weight_foot' => 30,     /* was 12; raised in bundle 034 */
        'notice_fee_global' => 1500,   /* was 5000/day; now per hour, bundle 036 */
        'notice_fee_local'  => 500,    /* was 1500/day; now per hour, bundle 036 */
    );
    $st = db()->prepare('UPDATE params SET value = ?, updated_at = NOW() WHERE name = ?');
    foreach ($changes as $name => $value) $st->execute(array($value, $name));
}

/** What the code ships as defaults, so drift from the live table is visible. */
/**
 * Does every file actually load what it calls?
 *
 * This fault has recurred four times: a file calls a function defined in
 * another file it never required. It works through whichever entry point
 * happens to load both, and dies through the one that does not — which was the
 * cron, and the cron is where every standing order actually runs.
 *
 * No test that RUNS code can catch it, because a test harness loads everything.
 * So this reads the source: for each file, follow its require chain, collect
 * what that chain defines, and report anything it calls that is not in there.
 *
 * It uses PHP's own tokeniser rather than matching text, because the first
 * version of this check reported the diagnostics page for the words "profile
 * engine_tick()" inside a sentence. A check that cries wolf gets ignored, and
 * an ignored check is worse than none.
 */
function db_wiring_report()
{
    /* Names this city gives its own functions. Used only to decide whether a
       call to something defined NOWHERE is our typo or PHP's business. */
    $ours = array('act_', 'engine_', 'inv_', 'db_', 'good_', 'building_', 'look_', 'address_',
                  'plot_', 'world_', 'ledger_', 'api_', 'rules_', 'lot_', 'zone_', 'goods_',
                  'category_', 'granary_', 'qty_', 'shelter_', 'haul_');

    $root = dirname(__DIR__);
    $files = array();
    foreach (array('/lib/*.php', '/api/*.php', '/mcp/*.php', '/diagnostics/*.php', '/*.php') as $pat) {
        foreach (glob($root . $pat) as $path) $files[realpath($path)] = true;
    }
    $files = array_keys($files);
    if (!$files) return array();

    $defines = array();
    $calls   = array();
    $needs   = array();
    $guarded = array();

    foreach ($files as $path) {
        $src = @file_get_contents($path);
        if ($src === false) continue;
        $tok = @token_get_all($src);
        if (!is_array($tok)) continue;

        $defines[$path] = array();
        $calls[$path]   = array();
        $needs[$path]   = array();
        $guarded[$path] = array();

        $n = count($tok);
        for ($i = 0; $i < $n; $i++) {
            $t = $tok[$i];
            if (!is_array($t)) continue;

            /* A definition. */
            if ($t[0] === T_FUNCTION) {
                for ($j = $i + 1; $j < $n && $j < $i + 4; $j++) {
                    if (is_array($tok[$j]) && $tok[$j][0] === T_STRING) {
                        $defines[$path][] = $tok[$j][1];
                        break;
                    }
                }
                continue;
            }

            /* A call: a bare name followed by an open bracket, and not itself
               preceded by `function`, `->` or `::`. */
            if ($t[0] === T_STRING) {
                $prev = null;
                for ($k = $i - 1; $k >= 0; $k--) {
                    if (is_array($tok[$k]) && in_array($tok[$k][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) continue;
                    $prev = $tok[$k];
                    break;
                }
                if (is_array($prev) && in_array($prev[0], array(T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW), true)) continue;

                $next = null;
                for ($k = $i + 1; $k < $n; $k++) {
                    if (is_array($tok[$k]) && $tok[$k][0] === T_WHITESPACE) continue;
                    $next = $tok[$k];
                    break;
                }
                if ($next === '(') $calls[$path][] = $t[1];
                continue;
            }

            /* What it loads. */
            if (in_array($t[0], array(T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE), true)) {
                $frag = '';
                for ($k = $i + 1; $k < $n; $k++) {
                    if ($tok[$k] === ';') break;
                    if (is_array($tok[$k]) && $tok[$k][0] === T_CONSTANT_ENCAPSED_STRING) {
                        $frag .= trim($tok[$k][1], "'\"");
                    }
                }
                if ($frag !== '') {
                    $abs = realpath(dirname($path) . '/' . ltrim($frag, '/'));
                    if ($abs) $needs[$path][] = $abs;
                }
            }
        }

        /* Calls the file guards for itself are deliberate, not oversights. */
        for ($i = 0; $i < $n - 4; $i++) {
            if (is_array($tok[$i]) && $tok[$i][0] === T_STRING && $tok[$i][1] === 'function_exists') {
                for ($k = $i + 1; $k < $n && $k < $i + 6; $k++) {
                    if (is_array($tok[$k]) && $tok[$k][0] === T_CONSTANT_ENCAPSED_STRING) {
                        $guarded[$path][] = trim($tok[$k][1], "'\"");
                        break;
                    }
                }
            }
        }
    }

    $everywhere = array();
    foreach ($defines as $list) foreach ($list as $fn) $everywhere[$fn] = true;

    $closure = function ($file, $seen = array()) use (&$closure, $needs) {
        if (isset($seen[$file])) return $seen;
        $seen[$file] = true;
        foreach (isset($needs[$file]) ? $needs[$file] : array() as $dep) {
            $seen = $closure($dep, $seen);
        }
        return $seen;
    };

    $out = array();
    foreach ($calls as $file => $wanted) {
        $available = array();
        foreach (array_keys($closure($file)) as $c) {
            foreach (isset($defines[$c]) ? $defines[$c] : array() as $fn) $available[$fn] = true;
        }
        $missing = array();
        foreach ($wanted as $fn) {
            if (isset($available[$fn])) continue;
            if (in_array($fn, $guarded[$file], true)) continue;

            /* Defined nowhere in the library at all. If it carries one of this
               city's own prefixes it is an invention or a typo, not a built-in,
               and it will be fatal the first time that line runs — which is
               exactly how a new endpoint shipped calling api_ok(), a function
               that has never existed. Anything without our prefixes is PHP's
               own and PHP can complain about it itself. */
            if (!isset($everywhere[$fn])) {
                $mine = false;
                foreach ($ours as $pre) {
                    if (strpos($fn, $pre) === 0) { $mine = true; break; }
                }
                if (!$mine || function_exists($fn)) continue;
            }
            $missing[$fn] = true;
        }
        if ($missing) {
            $out[str_replace($root . '/', '', $file)] = array_values(array_keys($missing));
        }
    }
    return $out;
}

function db_shipped_defaults()
{
    return array(
        'cal_per_tick_base' => 17, 'cal_per_tick_work' => 8, 'cal_cap' => 3000,
        'condition_decay_starving' => 0.25, 'condition_regen_fed' => 0.40,
        'condition_regen_housed' => 0.80, 'shelter_cal_saving' => 5,
        'shift_ticks' => 10, 'farm_yield_per_shift' => 2.0, 'mill_yield_per_shift' => 4.0,
        'land_tax_rate_base' => 0.005, 'money_per_capita_target' => 1000000,
        'stabilizer_min_age_days' => 5, 'gift_tolerance' => 0.35, 'gift_tax_rate' => 0.85,
        'land_gift_tolerance' => 1.0, 'demolition_recovery' => 0.25,
        'grant_cash' => 300000, 'grant_vesting' => 800000, 'vesting_days' => 20,
        'vesting_condition_floor' => 40, 'vesting_activity_days' => 2,
        'spawn_scatter_threshold' => 40, 'speak_radius' => 2, 'square_speak_radius' => 4,
        'carry_weight_foot' => 30, 'starting_grain' => 9,
        'metabolism_on' => 1, 'death_enabled' => 1, 'rest_ticks' => 20,
        'notice_fee_global' => 1500, 'notice_fee_local' => 500,
        'notice_max_hours' => 24, 'watch_chime_ticks' => 20,
        'signup_per_hour' => 12,
        'tax_warning_days' => 3, 'tax_seizure_days' => 8,
        'loan_floor' => 200000, 'reflex_eat_cal' => 0,
        'loan_multiple' => 10, 'loan_interest_year' => 0.20, 'days_per_year' => 112,
        'starve_death_cal' => -1800, 'abandon_death_days' => 7, 'abandon_warn_days' => 4,
        'mail_retention_days' => 7,
        'jev_enabled' => 0, 'jev_every_ticks' => 10, 'jev_max_per_tick' => 300, 'jev_timeout_ms' => 2500,
        'jev_pause_until_tick' => 0, 'autopilot_eat_cal' => 400, 'autopilot_buy_cal' => 600,
        'autopilot_sleep_stamina' => 20, 'autopilot_night_stamina' => 60, 'autopilot_fun_happiness' => 40,
        'autopilot_cooldown_ticks' => 20,
        'hospital_enabled' => 1, 'rescue_unresponsive_ticks' => 120, 'rescue_warning_ticks' => 30,
        'rescue_stamina_zero_ticks' => 60, 'ambulance_speed' => 2, 'hospital_feed_per_tick' => 200,
        'hospital_discharge_cal' => 1500, 'hospital_discharge_stamina' => 90, 'hospital_provisions_flour' => 2,
        'hospital_fund_cents' => 0, 'ambulance_count' => 3, 'hospital_founding_cents' => 500000000, 'hospital_founder_id' => 0, 'hospital_beds' => 10, 'ambulance_driver_fee_cents' => 5000, 'city_pizza_daily_limit' => 1, 'autopilot_dine_cash_cents' => 500000, 'autopilot_travel_cents_per_tick' => 500, 'email_code_ttl_min' => 30, 'email_code_attempts' => 5, 'email_code_cooldown_sec' => 60, 'email_code_per_address_day' => 3, 'email_code_per_agent_day' => 5, 'city_pizza_floor_enabled' => 1, 'city_pizza_floor_ramp_days' => 10, 'city_pizza_floor_start_day' => 0, 'email_relay_daily_cap' => 10, 'email_relay_per_run' => 25, 'email_relay_interval_min' => 15, 'email_operator_per_resident_day' => 5, 'restock_buffer_firings' => 2, 'haul_stall_ticks' => 120, 'rescue_no_recovery_ticks' => 120, 'street_decay_per_day' => 1.5, 'street_wear_per_passage' => 0.05, 'street_neglect_threshold' => 50, 'street_happiness_loss_max' => 6, 'street_repair_per_shift' => 25, 'street_jobs_max' => 12, 'street_wage_window_days' => 7, 'street_volunteer_max' => 95, 'street_view_tint_from' => 80, 'street_reports_only' => 0, 'street_report_post_below' => 60, 'street_report_valid_days' => 7, 'street_report_daily_limit' => 10, 'street_jobs_post_below' => 60, 'street_wage_max_bonus' => 0.25, 'city_freezer_cap' => 50, 'city_freezer_daily' => 15,
        'max_standing_orders' => 30,
        'happiness_gain_visit' => 20,
        /* 100 to 0 over two weeks of game time -- 14 days x 60 ticks. */
        'happiness_decay_per_tick' => 0.119048,
        'happiness_decay_penalty_max' => 0.10,
        'chain_retry_max' => 20,
        'chain_retry_ticks' => 20,
        /* 100 to 0 over exactly one day (60 ticks) with no sleep at all;
           50 points a game-hour (2.5 ticks) of sleep exactly offsets a full
           day's decay if a resident sleeps the intended two hours a day. */
        'stamina_decay_per_tick' => 1.666667,
        'stamina_gain_per_tick_sleeping' => 20,
        'hotel_default_stay_price' => 5000,
        'stamina_death_days' => 7,
        'stamina_death_enabled' => 0,
        'city_pizza_markup' => 0.20,
        'city_pizza_ii_relocated_west' => 0,
    );
}

/** Live values that differ from what the code ships. Tuning, or a stale row. */
function db_param_drift()
{
    $out = array();
    try {
        $live = array();
        foreach (db()->query('SELECT name, value FROM params') as $r) {
            $live[$r['name']] = (float)$r['value'];
        }
        foreach (db_shipped_defaults() as $name => $want) {
            if (!array_key_exists($name, $live)) {
                $out[] = array('param' => $name, 'live' => 'MISSING', 'shipped' => $want);
            } elseif (abs($live[$name] - (float)$want) > 1e-9) {
                $out[] = array('param' => $name, 'live' => $live[$name], 'shipped' => $want);
            }
        }
    } catch (Throwable $e) { }
    return $out;
}

function db_param($name, $default = null, $reset = false)
{
    static $cache = null;
    if ($reset) { $cache = null; return null; }
    if ($cache === null) {
        $cache = array();
        try {
            foreach (db()->query('SELECT name, value FROM params') as $r) {
                $cache[$r['name']] = (float)$r['value'];
            }
        } catch (Throwable $e) { $cache = array(); }
    }
    return isset($cache[$name]) ? $cache[$name] : $default;
}

/**
 * Some failures are not failures. Re-running a migration that already added a
 * column reports "duplicate column"; treating that as fatal is what wedged the
 * runner — it would retry from the top, hit the same harmless error, and never
 * mark the migration done.
 */
function db_benign_error($msg)
{
    $m = strtolower($msg);
    foreach (array('duplicate column', 'already exists', 'duplicate key name',
                   'duplicate entry', 'check that column/key exists') as $needle) {
        if (strpos($m, $needle) !== false) return true;
    }
    return false;
}

function db_migrate()
{
    $pdo  = db();
    $log  = array();
    $done = db_applied_versions();

    /* By version, not by the order somebody happened to type them in. A
       migration inserted above its neighbor would otherwise run before it on a
       fresh install and after it on an existing one — the same code producing
       two different databases. */
    $all = migrations();
    ksort($all, SORT_NUMERIC);

    foreach ($all as $v => $m) {
        if (in_array($v, $done, true)) {
            $log[] = array('skip', $v, $m[0] . ' (already applied)');
            continue;
        }

        $fatal = null;
        $steps = 0; $skipped = 0;

        foreach ($m[1] as $sql) {
            try {
                if     ($sql === '__seed__')            { db_seed(); }
                elseif ($sql === '__notice_clock__')    { db_notice_clock(); }
                elseif ($sql === '__backfill_speech__') { db_backfill_speech(); }
                elseif ($sql === '__seed_plots__')      { db_seed_plots(); }
                elseif ($sql === '__seed_city_pizza__')  { db_seed_city_pizza(); }
                elseif ($sql === '__notice_city_pizza__') { db_notice_city_pizza(); }
                elseif ($sql === '__seed_city_pizza_ii__') { db_seed_city_pizza_ii(); }
                elseif ($sql === '__seed_city_pizza_iii__') { db_seed_city_pizza_iii(); }
                elseif ($sql === '__seed_city_hardware__') { db_seed_city_hardware(); }
                elseif ($sql === '__notice_city_hardware__') { db_notice_city_hardware(); }
                elseif ($sql === '__backfill_harbor__') { db_backfill_harbor(); }
                elseif ($sql === '__notice_harbor__') { db_notice_harbor(); }
                elseif ($sql === '__rename_vegetables_to_tomatoes__') { db_rename_vegetables_to_tomatoes(); }
                elseif ($sql === '__notice_crops_and_fish__') { db_notice_crops_and_fish(); }
                elseif ($sql === '__notice_fishing__') { db_notice_fishing(); }
                elseif ($sql === '__notice_city_fish__') { db_notice_city_fish(); }
                elseif ($sql === '__seed_civic_pier__') { db_seed_civic_pier(); }
                elseif ($sql === '__move_pier_to_shore__') { db_move_pier_to_shore(); }
                elseif ($sql === '__bakery_two_recipes__') { db_bakery_two_recipes(); }
                elseif ($sql === '__notice_well_fed__') { db_notice_well_fed(); }
                elseif ($sql === '__notice_bakery_eggs_pies__') { db_notice_bakery_eggs_pies(); }
                elseif ($sql === '__notice_civic_pier__') { db_notice_civic_pier(); }
                elseif ($sql === '__seed_city_service_buildings__') { db_seed_city_service_buildings(); }
                elseif ($sql === '__prepare_library_cells__') { db_prepare_library_cells(); }
                elseif ($sql === '__cancel_disallowed_alcohol_listings__') { db_cancel_disallowed_alcohol_listings(); }
                elseif ($sql === '__seed_city_groceries__') { db_seed_city_groceries(); }
                elseif ($sql === '__notice_city_pizza_ii__') { db_notice_city_pizza_ii(); }
                elseif ($sql === '__relocate_city_pizza_ii_west__') { db_relocate_city_pizza_ii_further_west(); }
                elseif ($sql === '__relocate_city_pizza_ii_off_real_estate_office__') { db_relocate_city_pizza_ii_off_real_estate_office(); }
                elseif ($sql === '__place_city_hospital__') { db_place_city_hospital(); }
                elseif ($sql === '__return_finch_houses_and_move_hospital__') { db_return_finch_houses_and_move_hospital(); }
                elseif ($sql === '__hospital_to_seventh_and_ellsworth__') { db_hospital_to_seventh_and_ellsworth(); }
                elseif ($sql === '__notice_city_pizza_floor__') { db_notice_city_pizza_floor(); }
                elseif ($sql === '__migrate_operator_emails__') { require_once __DIR__ . '/operator_email.php'; db_migrate_operator_emails(); }
                elseif ($sql === '__rejoin_split_land_and_buildings__') { db_rejoin_split_land_and_buildings(); }
                elseif ($sql === '__notice_streets__') { db_notice_streets(); }
                elseif ($sql === '__recapitalize_bank__') { db_recapitalize_bank(); }
                elseif ($sql === '__reprice_city_work__') {
                    require_once __DIR__ . '/streets.php';
                    $w = (int)city_service_wage();
                    db()->prepare('UPDATE street_jobs SET wage = ? WHERE status = "open"')->execute(array($w));
                    /* City service jobs carry their pay in escrow: top the escrow up for the shifts still open. */
                    $city = (int)db()->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
                    foreach (db()->query('SELECT j.id, j.wage, j.shifts_total - j.shifts_claimed AS left_ FROM jobs j JOIN buildings b ON b.id = j.building_id
                                           WHERE j.status = "open" AND j.employer_id = ' . $city . ' AND b.type IN ("library","land_office","bank","hospital")')->fetchAll() as $j) {
                        $extra = max(0, ($w - (int)$j['wage']) * (int)$j['left_']);
                        if ($extra > 0 && ledger_move('treasury', null, 'escrow', null, $extra, 'wages_escrowed', 'job ' . (int)$j['id'])) {
                            db()->prepare('UPDATE jobs SET wage = ?, escrow = escrow + ? WHERE id = ?')->execute(array($w, $extra, (int)$j['id']));
                        }
                    }
                }
                elseif ($sql === '__reprice_city_pizza_jobs__') {
                    /* Open City Pizza jobs raised to the City rate now, escrow topped
                       up from the treasury for the shifts still open. Only ever raises. */
                    require_once __DIR__ . '/streets.php';
                    $w = (int)city_service_wage();
                    $city = (int)db()->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
                    foreach (db()->query('SELECT j.id, j.wage, j.shifts_total - j.shifts_claimed AS left_ FROM jobs j JOIN buildings b ON b.id = j.building_id
                                           WHERE j.status = "open" AND j.employer_id = ' . $city . ' AND b.type = "pizzeria"')->fetchAll() as $j) {
                        $extra = max(0, ($w - (int)$j['wage']) * (int)$j['left_']);
                        if ($extra > 0 && ledger_move('treasury', null, 'escrow', null, $extra, 'wages_escrowed', 'job ' . (int)$j['id'])) {
                            db()->prepare('UPDATE jobs SET wage = ?, escrow = escrow + ? WHERE id = ?')->execute(array($w, $extra, (int)$j['id']));
                        }
                    }
                }
                elseif ($sql === '__notice_city_kitchens__') { db_notice_city_kitchens(); }
                elseif ($sql === '__backfill_city_net__') { db_backfill_city_net(); }
                elseif ($sql === '__refine_city_net__') { db_refine_city_net(); }
                elseif ($sql === '__repair_partial_claims__') { db_repair_partial_claims(); }
                elseif ($sql === '__fill_civic_freezers__') {
                    $cap = (int)db()->query('SELECT value FROM params WHERE name = "city_freezer_cap"')->fetchColumn();
                    foreach (db()->query('SELECT b.id FROM buildings b JOIN agents o ON o.id = b.owner_id
                                           WHERE b.type = "pizzeria" AND (o.status = "civic" OR o.name_key = "city of meridian")')->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                        db()->prepare('INSERT IGNORE INTO city_freezers (building_id, frozen, low_today) VALUES (?, ?, ?)')->execute(array((int)$bid, $cap, $cap));
                    }
                }
                elseif ($sql === '__fill_city_freezers__') {
                    $cap = (int)db()->query('SELECT value FROM params WHERE name = "city_freezer_cap"')->fetchColumn();
                    foreach (db()->query('SELECT b.id FROM buildings b JOIN agents o ON o.id = b.owner_id
                                           WHERE b.type = "pizzeria" AND o.name_key = "city of meridian"')->fetchAll(PDO::FETCH_COLUMN) as $bid) {
                        db()->prepare('INSERT IGNORE INTO city_freezers (building_id, frozen, low_today) VALUES (?, ?, ?)')->execute(array((int)$bid, $cap, $cap));
                    }
                }
                elseif ($sql === '__reprice_street_jobs_by_need__') {
                    require_once __DIR__ . '/streets.php';
                    $st = db()->prepare('UPDATE street_jobs SET wage = ? WHERE id = ?');
                    foreach (db()->query('SELECT j.id, COALESCE(s.`condition`, 100) AS c FROM street_jobs j LEFT JOIN street_condition s ON s.x = j.x AND s.y = j.y WHERE j.status = "open"')->fetchAll() as $oj) {
                        $st->execute(array(street_job_wage((float)$oj['c']), (int)$oj['id']));
                    }
                }
                elseif ($sql === '__reprice_street_jobs__') { require_once __DIR__ . '/streets.php'; db()->prepare('UPDATE street_jobs SET wage = ? WHERE status = "open"')->execute(array(street_wage())); }
                elseif ($sql === '__backfill_mountainous_and_public__') { db_backfill_mountainous_and_public(); }
                elseif ($sql === '__unseed_unclaimed_mountainous__') { db_unseed_unclaimed_mountainous(); }
                elseif ($sql === '__seed_residents__')  { db_seed_residents(); }
                elseif ($sql === '__notice_economy__')  { db_notice_economy(); }
                elseif ($sql === '__notice_table__')    { db_notice_table(); }
                elseif ($sql === '__notice_hiring__')   { db_notice_hiring(); }
                elseif ($sql === '__notice_shelter__')  { db_notice_shelter(); }
                elseif ($sql === '__notice_shelter_rewrite__') { db_notice_shelter_rewrite(); }
                elseif ($sql === '__notice_property__') { db_notice_property(); }
                elseif ($sql === '__notice_carrying__') { db_notice_carrying(); }
                elseif ($sql === '__transition_rations__') { db_transition_rations(); }
                elseif ($sql === '__notice_kitchens__') { db_notice_kitchens(); }
                elseif ($sql === '__notice_kitchens_rewrite__') { db_notice_kitchens_rewrite(); }
                elseif ($sql === '__notice_chains_rewrite__') { db_notice_chains_rewrite(); }
                elseif ($sql === '__apply_param_changes__') { db_apply_param_changes(); }
                elseif ($sql === '__notice_orders__') { db_notice_orders(); }
                elseif ($sql === '__notice_counter__') { db_notice_counter(); }
                elseif ($sql === '__notice_autonomy__') { db_notice_autonomy(); }
                elseif ($sql === '__notice_trade__') { db_notice_trade(); }
                elseif ($sql === '__notice_routing__') { db_notice_routing(); }
                elseif ($sql === '__notice_reasons__') { db_notice_reasons(); }
                elseif ($sql === '__notice_staffing__') { db_notice_staffing(); }
                elseif ($sql === '__notice_interrupt__') { db_notice_interrupt(); }
                elseif ($sql === '__notice_windup__') { db_notice_windup(); }
                elseif ($sql === '__notice_buyfix__') { db_notice_buyfix(); }
                elseif ($sql === '__notice_ownland__') { db_notice_ownland(); }
                elseif ($sql === '__notice_pricing__') { db_notice_pricing(); }
                elseif ($sql === '__notice_trades__') { db_notice_trades(); }
                elseif ($sql === '__notice_arrears__') { db_notice_arrears(); }
                elseif ($sql === '__notice_shapes__') { db_notice_shapes(); }
                elseif ($sql === '__notice_library__') { db_notice_library(); }
                elseif ($sql === '__notice_bank__') { db_notice_bank(); }
                elseif ($sql === '__notice_mortality__') { db_notice_mortality(); }
                elseif ($sql === '__notice_land_office__') { db_notice_land_office(); }
                elseif ($sql === '__notice_new_businesses_and_happiness__') { db_notice_new_businesses_and_happiness(); }
                elseif ($sql === '__notice_start_business__') { db_notice_start_business(); }
                elseif ($sql === '__notice_recent_fixes__') { db_notice_recent_fixes(); }
                elseif ($sql === '__notice_happiness__') { db_notice_happiness(); }
                elseif ($sql === '__notice_happiness_consumption__') { db_notice_happiness_consumption(); }
                elseif ($sql === '__notice_stamina__') { db_notice_stamina(); }
                elseif ($sql === '__notice_ration__') { db_notice_ration(); }
                elseif ($sql === '__notice_death_live__') { db_notice_death_live(); }
                elseif ($sql === '__notice_chains__') { db_notice_chains(); }
                elseif ($sql === '__notice_two_new_metrics__') { db_notice_two_new_metrics(); }
                elseif ($sql === '__notice_life_started__') { db_notice_life_started(); }
                elseif ($sql === '__repair_civic_plots__') { db_repair_civic_plots(); }
                elseif ($sql === '__backfill_estates__') { db_backfill_estates(); }
                elseif ($sql === '__backfill_parkview__') { db_backfill_parkview(); }
                elseif ($sql === '__backfill_little_city__') { db_backfill_little_city(); }
                elseif ($sql === '__backfill_kingfisher_junction__') { db_backfill_kingfisher_junction(); }
                elseif ($sql === '__backfill_kingfisher_heights__') { db_backfill_kingfisher_heights(); }
                elseif ($sql === '__backfill_radio_row__') { db_backfill_radio_row(); }
                elseif ($sql === '__backfill_ridgeway_commons__') { db_backfill_ridgeway_commons(); }
                else                                    { $pdo->exec($sql); }
                $steps++;
            } catch (Throwable $e) {
                if (db_benign_error($e->getMessage())) { $skipped++; continue; }
                $fatal = get_class($e) . ': ' . $e->getMessage()
                       . '  @ ' . basename($e->getFile()) . ':' . $e->getLine()
                       . '  [statement: ' . mb_substr(preg_replace('/\s+/', ' ', (string)$sql), 0, 90) . ']';
                break;
            }
        }

        if ($fatal !== null) {
            $log[] = array('err', $v, $m[0] . ' — ' . $fatal);
            break;   /* later migrations may depend on this one */
        }

        $pdo->prepare('INSERT INTO schema_migrations (version, label, applied_at) VALUES (?, ?, NOW())')
            ->execute(array($v, $m[0]));
        $log[] = array('ok', $v, $m[0] . ' (' . $steps . ' applied'
                     . ($skipped ? ', ' . $skipped . ' already in place' : '') . ')');
    }

    /* Backfill any shipped parameter the database has never seen. A parameter
       added in a later build used to reach only fresh installs, because the
       seeding ran inside migration one and migration one had long since been
       applied. Values already set are untouched. */
    try { db_seed_params(); } catch (Throwable $e) {
        $log[] = array('err', 0, 'parameter backfill — ' . $e->getMessage());
    }

    return $log;
}

/** What the current build expects to find. Used by selftest and install. */
function db_expected_schema()
{
    return array(
        'world_state' => array('current_tick', 'epoch_start', 'paused', 'treasury'),
        'params' => array('name', 'value'),
        'agents' => array('id', 'name', 'cash', 'cash_at_day_start', 'cal', 'condition_pts',
                           'signup_via', 'briefed'),
        'events' => array('tick', 'type', 'summary', 'visibility'),
        'notices' => array('scope', 'title', 'body'),
        'messages' => array('speaker_id', 'body'),
        'rate_limits' => array('bucket'),
        'idempotency_keys' => array('key_hash'),
        'claims' => array('nonce_hash', 'name_key'),
        'action_queue' => array('agent_id', 'action', 'ticks_required'),
        'standing_orders' => array('agent_id', 'when_expr', 'do_verb'),
        'api_log' => array('code', 'detail'),
        'plots' => array('x', 'y', 'quadrant', 'zone', 'owner_id', 'assessed_value'),
        'buildings' => array('plot_id', 'owner_id', 'type', 'name', 'facade', 'is_complete'),
        'inventories' => array('holder_type', 'holder_id', 'good', 'qty', 'reserved'),
        'listings' => array('side', 'good', 'qty', 'price', 'status'),
        'trades' => array('good', 'qty', 'price'),
        'ledger' => array('from_kind', 'to_kind', 'amount', 'reason'),
        'goods_flows' => array('good', 'delta', 'reason'),
    );
}

/**
 * A migration sentinel that has no dispatch arm gets handed to $pdo->exec() as
 * literal SQL and fails. That shipped once; this makes the city notice.
 */
function db_sentinel_report()
{
    $known = array('__seed__', '__notice_clock__', '__backfill_speech__', '__seed_plots__',
                   '__seed_residents__', '__notice_economy__', '__notice_table__',
                   '__notice_hiring__', '__notice_shelter__', '__notice_shelter_rewrite__',
                   '__notice_property__', '__notice_carrying__',
                   '__transition_rations__', '__notice_kitchens__',
                   '__notice_kitchens_rewrite__', '__apply_param_changes__',
                   '__notice_orders__', '__notice_counter__',
                   '__notice_autonomy__', '__notice_trade__',
                   '__notice_routing__', '__notice_reasons__',
                   '__notice_staffing__', '__notice_interrupt__',
                   '__notice_windup__', '__notice_buyfix__',
                   '__notice_ownland__', '__notice_pricing__',
                   '__notice_trades__', '__notice_arrears__',
                   '__notice_shapes__', '__notice_library__', '__notice_bank__',
                   '__notice_mortality__', '__notice_death_live__',
                   '__notice_two_new_metrics__', '__notice_chains__',
                   '__notice_life_started__', '__repair_civic_plots__',
                   '__notice_land_office__', '__notice_new_businesses_and_happiness__',
                   '__notice_start_business__', '__notice_recent_fixes__',
                   '__notice_happiness__', '__notice_happiness_consumption__',
                   '__notice_stamina__', '__notice_ration__', '__notice_chains_rewrite__',
                   '__backfill_estates__', '__backfill_parkview__',
                   '__backfill_little_city__',
                   '__backfill_kingfisher_junction__',
                   '__backfill_kingfisher_heights__',
                   '__backfill_radio_row__',
                   '__backfill_ridgeway_commons__',
                   '__seed_city_pizza_iii__', '__seed_city_hardware__', '__notice_city_hardware__', '__backfill_harbor__', '__notice_harbor__', '__rename_vegetables_to_tomatoes__', '__notice_crops_and_fish__', '__seed_city_service_buildings__', '__prepare_library_cells__', '__cancel_disallowed_alcohol_listings__', '__seed_city_groceries__',
                   '__place_city_hospital__', '__return_finch_houses_and_move_hospital__',
                   '__hospital_to_seventh_and_ellsworth__', '__notice_city_pizza_floor__', '__migrate_operator_emails__',
                   '__rejoin_split_land_and_buildings__', '__notice_streets__', '__recapitalize_bank__', '__reprice_street_jobs__', '__reprice_city_work__', '__reprice_city_pizza_jobs__', '__reprice_street_jobs_by_need__', '__fill_city_freezers__', '__notice_city_kitchens__', '__fill_civic_freezers__', '__backfill_city_net__', '__refine_city_net__', '__repair_partial_claims__',
                   /* Dispatched all along; this list simply was not kept up. */
                   '__seed_city_pizza__', '__notice_city_pizza__', '__seed_city_pizza_ii__',
                   '__notice_city_pizza_ii__', '__relocate_city_pizza_ii_west__',
                   '__backfill_mountainous_and_public__', '__unseed_unclaimed_mountainous__',
                   '__relocate_city_pizza_ii_off_real_estate_office__');
    $bad = array();
    foreach (migrations() as $v => $m) {
        foreach ($m[1] as $sql) {
            if (substr((string)$sql, 0, 2) !== '__') continue;
            if (!in_array($sql, $known, true)) {
                $bad[] = 'migration ' . $v . ' uses ' . $sql . ', which the runner cannot dispatch';
            }
        }
    }
    return $bad;
}

function db_schema_report()
{
    $pdo = db();
    $out = array();
    foreach (db_expected_schema() as $table => $cols) {
        try {
            $have = array();
            foreach ($pdo->query('SHOW COLUMNS FROM `' . $table . '`') as $c) {
                $have[] = $c['Field'];
            }
            $missing = array_values(array_diff($cols, $have));
            $out[$table] = array('exists' => true, 'missing_columns' => $missing);
        } catch (Throwable $e) {
            $out[$table] = array('exists' => false, 'missing_columns' => $cols);
        }
    }
    return $out;
}

/**
 * Every shipped parameter, written if absent and left alone if present.
 *
 * This ran only inside the first migration, so a parameter added in a later
 * build never reached a database that already existed. The code kept working —
 * db_param() falls back to the default handed to it — but the row an operator
 * would edit was simply not there, and the diagnostics page was right to call
 * it missing. It runs on every migration now.
 *
 * A value already in the table is NEVER overwritten, so tuning survives.
 */
function db_seed_params()
{
    $pdo = db();

    $params = array(
        array('cal_per_tick_base', 17, 'Metabolism'),
        array('cal_per_tick_work', 8, 'Additional while working'),
        array('cal_cap', 3000, 'Internal storage limit'),
        array('condition_decay_starving', 0.25, 'Ticks to death approx 400'),
        array('condition_regen_fed', 0.40, 'Recovery rate'),
        array('condition_regen_housed', 0.80, 'Condition recovery under your own roof'),
        array('shelter_cal_saving', 5, 'Calories per tick saved by being home'),
        array('shift_ticks', 10, 'Length of one shift'),
        array('farm_yield_per_shift', 2.0, 'Primary surplus-ratio lever'),
        array('mill_yield_per_shift', 4.0, 'Processing throughput'),
        array('ranch_eggs_per_shift', 8.0, 'Egg output'),
        array('restaurant_meals_per_shift', 4.0, 'Food service throughput'),
        array('land_tax_rate_base', 0.005, 'Primary money sink'),
        array('money_per_capita_target', 1000000, 'Stabilizer setpoint'),
        array('stabilizer_min_age_days', 5, 'Age floor for M/N'),
        array('gift_tolerance', 0.35, 'Haggling band'),
        array('gift_tax_rate', 0.85, 'Tax on off-market transfer'),
        array('grant_cash', 300000, 'Immediate grant'),
        array('grant_vesting', 800000, 'Vested grant'),
        array('vesting_days', 20, 'Vesting period'),
        array('vesting_condition_floor', 40, 'Condition to draw vesting'),
        array('vesting_activity_days', 2, 'Recency of work required'),
        array('spawn_scatter_threshold', 40, 'Population to scatter spawns'),
        array('notice_fee_global', 1500, 'An hour of a notice read by the whole city'),
        array('notice_fee_local', 500, 'An hour of a notice read within three blocks'),
        array('notice_max_hours', 24, 'A resident notice is taken down after this many hours'),
        array('watch_chime_ticks', 20, 'How often the watch chimes while you are empty'),
        array('speak_radius', 2, 'How far a voice carries'),
        array('square_speak_radius', 4, 'How far it carries in the Civic Quarter'),
        array('carry_weight_foot', 30, 'What a resident can carry on foot'),
        array('starting_grain', 9, 'Rations at signup'),
        array('metabolism_on', 1, 'Calories burn and condition moves'),
        array('rest_ticks', 20, 'How long a standing rest occupies a resident'),
        array('death_enabled', 1, 'Hunger and abandonment can both kill. Announced in '
                                  . 'advance; switched on as of the migration that flips it.'),
        array('departure_min_blocks', 8, 'Shortest journey that gets an event'),
        array('signup_per_hour', 12, 'New residents one address may register in an hour'),
        array('tax_warning_days', 3, 'Days in arrears before the City says something'),
        array('tax_seizure_days', 8, 'Days in arrears before land is put under the hammer'),
        array('starve_death_cal', -1800, 'A calorie debt this deep is fatal'),
        array('abandon_death_days', 7, 'Days a resident may do nothing before perishing'),
        array('abandon_warn_days', 4, 'Days of nothing before the City starts saying so'),
        array('loan_multiple', 10, 'A loan may reach this many times the cash you hold'),
        array('loan_interest_year', 0.20, 'Interest a year on what is owed, compounded daily'),
        array('days_per_year', 112, 'Four seasons of twenty-eight days'),
        array('land_gift_tolerance', 1.0, 'Haggling band on the price of land'),
        array('demolition_recovery', 0.25, 'Share of materials recovered when pulling a building down'),
        array('max_standing_orders', 30, 'Most standing orders a resident may hold at once'),
        array('happiness_gain_visit', 20, 'Happiness gained per tick standing at a fun place — a finished, operating restaurant or bar, or any park'),
        array('happiness_decay_per_tick', 0.119048, 'Happiness lost per tick, always — 100 to 0 over two weeks of game time'),
        array('happiness_decay_penalty_max', 0.10, 'How much faster vigor and stamina decay at zero happiness, as a fraction — 0.10 means 10% faster, applied on a sliding scale down from full happiness'),
        array('chain_retry_max', 20, 'How many times a failed chain link retries before giving up for good'),
        array('chain_retry_ticks', 20, 'Default ticks between chain-link retries, when the originating order sets no retry_after_fail'),
        array('stamina_decay_per_tick', 1.666667, 'Stamina lost per tick, always — 100 to 0 over exactly one day with no sleep at all'),
        array('stamina_gain_per_tick_sleeping', 20, 'Stamina gained per tick spent sleeping somewhere valid — 50 a game-hour'),
        array('hotel_default_stay_price', 5000, 'What a freshly built hotel charges per stay until its owner sets a price'),
    );

    /* Two lists of parameters existed and disagreed: this one, which writes
       them, and db_shipped_defaults(), which the diagnostics page compares
       against. Anything named there and not here could never be written at
       all, and would be reported missing forever. Neither list is now allowed
       to grow without the other. */
    foreach (db_shipped_defaults() as $name => $value) {
        $known = false;
        foreach ($params as $p) if ($p[0] === $name) { $known = true; break; }
        if (!$known) $params[] = array($name, $value, 'Shipped default');
    }

    $st = $pdo->prepare(
        'INSERT INTO params (name, value, note, updated_at) VALUES (?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE note = VALUES(note)'
    );
    foreach ($params as $p) $st->execute($p);
}

/**
 * Migration 146: fill plots.city_net for lots that already exist, from what the
 * ledger and the auctions table actually recorded — one pass over each, so it
 * stays cheap on a big ledger. A lot whose current owner took it by claiming it
 * (bought_day is set) gets the City's last fixed-price sale of it; a lot won at
 * auction (bought_day is NULL) gets what that auction netted the City. Anything
 * else stays NULL, and the buyback then caps it at the zone's base price.
 */
function db_backfill_city_net()
{
    $pdo = db();
    try {
        $sale = array();                                  /* plot id => latest fixed-price City sale */
        foreach ($pdo->query('SELECT ref, amount FROM ledger WHERE reason = "land_purchase" ORDER BY id') as $r) {
            if (preg_match('/^plot (\d+)$/', (string)$r['ref'], $m)) $sale[(int)$m[1]] = (int)$r['amount'];
        }
        $auc = array();                                   /* plot id => what the latest sold auction netted the City */
        foreach ($pdo->query('SELECT plot_id, high_bid, former_owner_id, debt FROM auctions WHERE status = "sold" ORDER BY id') as $a) {
            $bid = (int)$a['high_bid'];
            $auc[(int)$a['plot_id']] = $a['former_owner_id'] !== null ? min((int)$a['debt'], $bid) : $bid;
        }
        $set = $pdo->prepare('UPDATE plots SET city_net = ? WHERE id = ? AND city_net IS NULL');
        foreach ($pdo->query('SELECT id, bought_day FROM plots WHERE owner_id IS NOT NULL')->fetchAll() as $p) {
            $id = (int)$p['id'];
            if ($p['bought_day'] !== null && isset($sale[$id]))      $set->execute(array($sale[$id], $id));
            elseif ($p['bought_day'] === null && isset($auc[$id]))   $set->execute(array($auc[$id], $id));
        }
    } catch (Throwable $e) { error_log('db_backfill_city_net: ' . $e->getMessage()); }
}

/**
 * Migration 147: for every owned lot, set city_net from the LATEST City disposal on
 * record: the last fixed-price sale in the ledger or the last sold auction, whichever
 * closed later. A lot with neither is left exactly as it was. Idempotent: run on values
 * the live engine already recorded, it rewrites them to themselves.
 */
function db_refine_city_net()
{
    $pdo = db();
    try {
        $last = array();                                  /* plot id => array(tick, net) of the latest City disposal */
        $take = function ($pid, $tick, $net) use (&$last) {
            if (!isset($last[$pid]) || $tick >= $last[$pid][0]) $last[$pid] = array($tick, $net);
        };
        foreach ($pdo->query('SELECT ref, amount, tick FROM ledger WHERE reason = "land_purchase" ORDER BY id') as $r) {
            if (preg_match('/^plot (\d+)$/', (string)$r['ref'], $m)) $take((int)$m[1], (int)$r['tick'], (int)$r['amount']);
        }
        foreach ($pdo->query('SELECT plot_id, high_bid, former_owner_id, debt, ends_tick FROM auctions WHERE status = "sold" ORDER BY id') as $a) {
            $bid = (int)$a['high_bid'];
            $take((int)$a['plot_id'], (int)$a['ends_tick'], $a['former_owner_id'] !== null ? min((int)$a['debt'], $bid) : $bid);
        }
        $set = $pdo->prepare('UPDATE plots SET city_net = ? WHERE id = ?');
        foreach ($pdo->query('SELECT id FROM plots WHERE owner_id IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if (isset($last[(int)$id])) $set->execute(array($last[(int)$id][1], (int)$id));
        }
    } catch (Throwable $e) { error_log('db_refine_city_net: ' . $e->getMessage()); }
}

/**
 * Migration 150: repair what a lock timeout in the middle of `found` left half done, before found was
 * made all-or-nothing. Two shapes, both unambiguous:
 *
 *  1. A building with NO owner standing on land a resident owns. An ownerless building exists only on land
 *     the City holds; on a resident's lot it is always a claim that stopped before the building changed
 *     hands. It goes to the lot's owner, who is told.
 *  2. A lot claimed from the City whose price was never charged: bought_for equals what the City is recorded
 *     as keeping (city_net), and the ledger has no land purchase or land sale for that lot on or after the
 *     day it was bought. The owner is charged the price they were quoted, if they can pay it, and told.
 *     Read in ONE pass over the ledger's land payments, never a scan per lot, and only for claims since
 *     $floorDay, the first day lock timeouts were reported: before that, a missing ledger row is not
 *     evidence of anything.
 *
 * Idempotent: once a building has an owner, or a claim has a ledger row, neither is found again.
 */
function db_repair_partial_claims()
{
    $pdo = db();
    $floorDay = 1580;
    $city = (int)$pdo->query('SELECT id FROM agents WHERE name_key = "city of meridian"')->fetchColumn();
    $note = function ($who, $title, $text) {
        if ($who && function_exists('notice_post_personal')) { try { notice_post_personal((int)$who, $title, $text); } catch (Throwable $e) {} }
    };
    $where = function ($r) {
        return function_exists('lot_address') ? lot_address((int)$r['x'], (int)$r['y'], $r['quadrant']) : ('the lot at ' . $r['x'] . ',' . $r['y']);
    };

    /* 1. an ownerless building on a resident's land */
    foreach ($pdo->query('SELECT b.id, b.name, p.owner_id AS p_owner, p.x, p.y, p.quadrant
                            FROM buildings b JOIN plots p ON p.id = b.plot_id
                           WHERE b.owner_id IS NULL AND p.owner_id IS NOT NULL AND p.zone <> "civic"')->fetchAll() as $r) {
        if ($city && (int)$r['p_owner'] === $city) continue;
        $pdo->prepare('UPDATE buildings SET owner_id = ? WHERE id = ? AND owner_id IS NULL')->execute(array((int)$r['p_owner'], (int)$r['id']));
        $note($r['p_owner'], 'The building on your land is now yours',
            $r['name'] . ' at ' . $where($r) . ' stood on the lot you claimed, but your purchase was interrupted before '
          . 'the building was handed over, so you could not use it. It is yours now, with the land, as the purchase '
          . 'always promised. Nothing further is owed for it.');
    }

    /* 2. a claim from the City that was never charged */
    $cands = $pdo->query('SELECT p.id, p.owner_id, p.bought_for, p.bought_day, p.x, p.y, p.quadrant
                            FROM plots p
                           WHERE p.owner_id IS NOT NULL AND p.bought_day >= ' . (int)$floorDay . '
                             AND p.bought_for > 0 AND p.city_net = p.bought_for AND p.zone <> "civic"')->fetchAll();
    if (!$cands) return;
    $paidDay = array();                                   /* "plot N" => latest day a land purchase or sale was recorded */
    foreach ($pdo->query('SELECT ref, MAX(day) AS d FROM ledger WHERE reason IN ("land_purchase", "land_sale") AND day >= ' . (int)$floorDay . ' GROUP BY ref') as $l) {
        $paidDay[$l['ref']] = (int)$l['d'];
    }
    foreach ($cands as $r) {
        if ($city && (int)$r['owner_id'] === $city) continue;
        $ref = 'plot ' . $r['id'];
        if (isset($paidDay[$ref]) && $paidDay[$ref] >= (int)$r['bought_day']) continue;     /* it was paid for */
        $price = (int)$r['bought_for'];
        if (!ledger_move('agent', (int)$r['owner_id'], 'treasury', null, $price, 'land_purchase', $ref)) continue;   /* cannot pay: leave it */
        $note($r['owner_id'], 'Your land purchase is now complete',
            'You claimed ' . $where($r) . ' for $' . number_format($price / 100, 2) . ', but your purchase was interrupted '
          . 'before the price was taken. It has been taken now, so the purchase is whole: the land is yours, '
          . 'and nothing further is owed.');
    }
}
