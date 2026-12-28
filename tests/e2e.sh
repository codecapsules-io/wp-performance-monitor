#!/usr/bin/env bash
#
# End-to-end test: runs this plugin inside a real Code Capsules WordPress
# runtime container and asserts it reads live data correctly.
#
# This is the only way to test the parts that matter. Everything interesting
# in this plugin depends on things that exist only inside that container:
# PHP-FPM's status page, nginx's stub_status, the CC_SIZING_* environment,
# and the runtime's page-cache state file. A mock would just assert that our
# own fixtures parse.
#
# Usage:
#   tests/e2e.sh                      # uses the default image below
#   tests/e2e.sh <image-ref>          # or point it at another runtime image
#
# Build an image first if you don't have one:
#   (cd ../wordpress_docker && ./build.sh 8.4)
#
# Exits 0 only if every check passes. Cleans up its containers either way.

set -uo pipefail
# NOTE: with pipefail, never `docker logs | grep -q` — grep closing the pipe
# early fails the whole pipeline. Capture to a variable first.

cd "$(dirname "$0")/.."
PLUGIN_DIR="$(pwd)"
SLUG="code-capsules-performance-monitor"

IMG="${1:-europe-west4-docker.pkg.dev/appstrax/main/wordpress-runtime:php8.4}"
N="ccwp-e2e-$$-$RANDOM"

# Deliberately small, to exercise the sizing path that the capacity card
# reports on: 512M / 0.5 CPU lands well inside the memory- and CPU-bound
# branches rather than the 64-worker clamp.
MEM_LIMIT="512m"
CPU_LIMIT="0.5"

PASSED=0
FAILED=0

pass() { echo "PASS $1"; PASSED=$((PASSED + 1)); }
fail() { echo "FAIL $1${2:+: $2}"; FAILED=$((FAILED + 1)); }

cleanup() {
    docker rm -f "$N-wp" "$N-db" >/dev/null 2>&1
    docker network rm "$N" >/dev/null 2>&1
}
trap cleanup EXIT

wp_cli() { docker exec "$N-wp" wp --allow-root --path=/var/www/html "$@"; }

# Runs PHP inside the container with WordPress loaded, as the www-data user
# the FPM workers run as — so getenv() of CC_SIZING_* and the readability of
# /var/run/wp-runtime behave exactly as they do for a real request.
wp_eval() { docker exec -u www-data "$N-wp" wp --path=/var/www/html eval "$1"; }

port_of() { docker port "$1" 80 | head -1 | cut -d: -f2; }

echo "==> image: $IMG"
docker image inspect "$IMG" >/dev/null 2>&1 || {
    echo "error: image not found locally. Build it with: (cd ../wordpress_docker && ./build.sh 8.4)" >&2
    exit 1
}

echo "==> starting MySQL"
docker network create "$N" >/dev/null
docker run -d --platform linux/amd64 --name "$N-db" --network "$N" \
    -e MYSQL_ROOT_PASSWORD=pw -e MYSQL_DATABASE=wp mysql:8 >/dev/null

# WordPress must not start before the database can actually accept a
# connection. Starting both at once races: the runtime comes up fine, serves
# "Error establishing a database connection", and every later check then fails
# for a reason that has nothing to do with the plugin.
# `mysqladmin ping` answers while the server is still running its own
# initialisation and will refuse real connections, so WordPress then starts
# against a database that is up but not usable. Wait for an actual query
# against the actual database instead.
db_ready=0
for _ in $(seq 1 90); do
    if docker exec "$N-db" mysql -uroot -ppw -e 'SELECT 1' wp >/dev/null 2>&1; then
        db_ready=1
        break
    fi
    sleep 2
done
[ "$db_ready" = 1 ] || { echo "error: MySQL never became ready" >&2; docker logs "$N-db" 2>&1 | tail -20; exit 1; }

echo "==> starting WordPress ($MEM_LIMIT, $CPU_LIMIT CPU)"
docker run -d --platform linux/amd64 --name "$N-wp" --network "$N" -p 0:80 \
    --memory "$MEM_LIMIT" --cpus "$CPU_LIMIT" \
    -e WORDPRESS_DB_HOST="$N-db" -e WORDPRESS_DB_USER=root \
    -e WORDPRESS_DB_PASSWORD=pw -e WORDPRESS_DB_NAME=wp \
    -e SESSION_COOKIE_SECURE=0 \
    -v "$PLUGIN_DIR:/var/www/html/wp-content/plugins/$SLUG:ro" \
    "$IMG" >/dev/null

PORT="$(port_of "$N-wp")"
echo "==> waiting for WordPress on 127.0.0.1:$PORT"
# A fresh install redirects to wp-admin/install.php, so 301/302 counts as up;
# 503 is the runtime's own "starting up" page while php-fpm boots.
code=000
for _ in $(seq 1 90); do
    code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/")"
    case "$code" in 200|301|302) break ;; esac
    sleep 2
done
case "$code" in
    200|301|302) ;;
    *) echo "error: container never answered usefully (last=$code)" >&2; docker logs "$N-wp" 2>&1 | tail -30; exit 1 ;;
esac

echo "==> installing WordPress"
install_out="$(wp_cli core install --url="http://127.0.0.1:$PORT" --title="E2E" \
    --admin_user=admin --admin_password=pw --admin_email=e2e@example.com \
    --skip-email 2>&1)"
if ! wp_cli core is-installed >/dev/null 2>&1; then
    echo "error: WordPress install failed" >&2
    echo "$install_out" | tail -10 >&2
    exit 1
fi

wp_cli plugin activate "$SLUG" >/dev/null 2>&1 \
    && pass "plugin activates" \
    || fail "plugin activates" "$(wp_cli plugin activate "$SLUG" 2>&1 | tail -3)"

# ---------------------------------------------------------------------------
# The runtime surface the plugin depends on
# ---------------------------------------------------------------------------

echo "==> checking the runtime surface"

for path in /nginx_status /fpm-status /wp-metrics; do
    status="$(docker exec "$N-wp" curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080$path")"
    [ "$status" = 200 ] && pass "loopback $path reachable" || fail "loopback $path reachable" "HTTP $status"
done

# The whole per-worker table depends on php-fpm honouring ?full&json through
# nginx. class-fpm-status-parser.php has carried a "not yet empirically
# confirmed" note since 0.1.0 — this is that confirmation.
fpm_json="$(docker exec "$N-wp" curl -s 'http://127.0.0.1:8080/fpm-status?full&json')"
if echo "$fpm_json" | grep -q '"processes"'; then
    pass "fpm-status?full&json returns per-worker detail"
else
    fail "fpm-status?full&json returns per-worker detail" "$(echo "$fpm_json" | head -c 200)"
fi

# ---------------------------------------------------------------------------
# The probe
#
# Plugin code MUST be exercised through PHP-FPM, not through `docker exec wp`.
# The CC_SIZING_* variables the 0.2.0 capacity work depends on reach PHP via
# the FPM master's environment (clear_env = no), so a separately-started
# process — which is what `docker exec` gives you — does not see them at all.
# An earlier version of this test ran everything through WP-CLI and reported
# the plugin as broken when it was the harness that was wrong.
#
# So: drop a probe script into the web root, call it over HTTP the same way a
# real admin request arrives, and remove it afterwards. The token keeps it
# from answering anyone who finds the mapped port while the test runs.
# ---------------------------------------------------------------------------

PROBE_TOKEN="$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
PROBE_FILE="/var/www/html/ccwp-e2e-probe.php"

printf '%s' "$PROBE_TOKEN" | docker exec -i "$N-wp" tee /tmp/ccwp-e2e-token >/dev/null
docker exec "$N-wp" chmod 0400 /tmp/ccwp-e2e-token
docker exec "$N-wp" chown www-data:www-data /tmp/ccwp-e2e-token

docker exec -i "$N-wp" tee "$PROBE_FILE" >/dev/null <<'PROBE'
<?php
// Test-only probe, written and removed by tests/e2e.sh. Never ships.
require __DIR__ . '/wp-load.php';

// The expected token is read from a file outside the web root, written by
// the test before the first call. It cannot come from the environment: this
// script runs inside a PHP-FPM worker, which does not see variables set on a
// separately-started process (the same trap this whole test exists to avoid).
$expected = @file_get_contents( '/tmp/ccwp-e2e-token' );
if ( ! is_string( $expected ) || '' === trim( $expected )
    || ! hash_equals( trim( $expected ), (string) ( $_GET['token'] ?? '' ) ) ) {
    http_response_code( 403 );
    exit;
}

global $wpdb;

$sizing      = new CCWP_Capsule_Sizing();
$history     = new CCWP_History_Db();
$site_health = new CCWP_Site_Health_Probe();
$snapshot    = new CCWP_Metrics_Snapshot( new CCWP_Metrics_Fetcher(), $sizing, $history, $site_health );

$mode = (string) ( $_GET['mode'] ?? 'all' );
$out  = array();

if ( 'sample' === $mode || 'rates' === $mode ) {
    $live = $snapshot->get_live_snapshot();
    if ( ! is_wp_error( $live ) ) {
        $history->insert_raw_sample( $live['stats'] );
    }
    $out['rates'] = $history->get_recent_rates();
    header( 'Content-Type: application/json' );
    echo wp_json_encode( $out );
    exit;
}

$live = $snapshot->get_live_snapshot();

$out['sizing'] = array(
    'available'   => $sizing->is_available(),
    'max_workers' => $sizing->max_workers(),
    'max_inflight' => $sizing->max_inflight(),
    'constraint'  => $sizing->binding_constraint(),
    'page_cache'  => $sizing->page_cache(),
    'cron'        => $sizing->cron_trigger(),
    'keys'        => array_keys( $sizing->page_cache() ),
);
$out['snapshot'] = is_wp_error( $live )
    ? array( 'error' => $live->get_error_message() )
    : $live;
$out['schema'] = $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}ccwp_history" );
$out['db_version'] = get_option( 'ccwp_db_version' );

header( 'Content-Type: application/json' );
echo wp_json_encode( $out );
PROBE

docker exec "$N-wp" chown www-data:www-data "$PROBE_FILE"

# Calls the probe through nginx -> php-fpm, which is the execution context the
# plugin actually runs in. The cache-buster query param keeps the runtime's
# page cache from answering a later call with an earlier body.
probe() {
    docker exec "$N-wp" \
        curl -s "http://127.0.0.1/ccwp-e2e-probe.php?token=$PROBE_TOKEN&mode=${1:-all}&cb=$RANDOM$RANDOM"
}

probe_status() {
    docker exec "$N-wp" \
        curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1/ccwp-e2e-probe.php?token=$PROBE_TOKEN&mode=all&cb=$RANDOM$RANDOM"
}

# Reads a dotted path out of a JSON blob on stdin, using the container's PHP.
json_get() {
    docker exec -i "$N-wp" php -r '
        $d = json_decode( stream_get_contents( STDIN ), true );
        foreach ( explode( ".", $argv[1] ) as $p ) {
            if ( ! is_array( $d ) || ! array_key_exists( $p, $d ) ) { echo "MISSING"; exit; }
            $d = $d[ $p ];
        }
        if ( is_bool( $d ) ) { echo $d ? "true" : "false"; }
        elseif ( null === $d ) { echo "null"; }
        elseif ( is_scalar( $d ) ) { echo $d; }
        else { echo json_encode( $d ); }
    ' -- "$1"
}

cleanup_probe() { docker exec "$N-wp" rm -f "$PROBE_FILE" /tmp/ccwp-e2e-token >/dev/null 2>&1; }

PROBE_JSON="$(probe all)"
if ! echo "$PROBE_JSON" | head -c 1 | grep -q '{'; then
    echo "error: probe did not return JSON (HTTP $(probe_status)). Body was:" >&2
    echo "$PROBE_JSON" | head -c 500 >&2
    echo >&2
    docker logs "$N-wp" 2>&1 | tail -20 >&2
    cleanup_probe
    exit 1
fi
get() { echo "$PROBE_JSON" | json_get "$1"; }

# ---------------------------------------------------------------------------
# CCWP_Capsule_Sizing — the 0.2.0 fix depends entirely on this working
# ---------------------------------------------------------------------------

echo "==> checking capsule sizing (through php-fpm)"

[ "$(get sizing.available)" = "true" ] && pass "sizing: capsule detected" || fail "sizing: capsule detected"

max_children="$(get sizing.max_workers)"
if [[ "$max_children" =~ ^[0-9]+$ ]] && [ "$max_children" -ge 3 ]; then
    pass "sizing: worker ceiling readable ($max_children)"
else
    fail "sizing: worker ceiling readable" "got '$max_children'"
fi

# The pm.max_children php-fpm actually runs with must equal what the plugin
# reports, or the headline number is wrong in a new way.
fpm_conf_children="$(docker exec "$N-wp" sh -c "grep -h '^pm.max_children' /usr/local/etc/php-fpm.d/*.conf | tail -1 | tr -d ' ' | cut -d= -f2")"
[ "$max_children" = "$fpm_conf_children" ] \
    && pass "sizing: ceiling matches php-fpm's pm.max_children ($fpm_conf_children)" \
    || fail "sizing: ceiling matches php-fpm's pm.max_children" "plugin=$max_children fpm=$fpm_conf_children"

# And it must match what the runtime publishes on its own metrics endpoint.
metrics_children="$(docker exec "$N-wp" curl -s http://127.0.0.1:8080/wp-metrics | awk '/^cc_runtime_fpm_max_children /{print $2}')"
[ "$max_children" = "$metrics_children" ] \
    && pass "sizing: ceiling matches the runtime's own /wp-metrics" \
    || fail "sizing: ceiling matches the runtime's own /wp-metrics" "plugin=$max_children metrics=$metrics_children"

inflight="$(get sizing.max_inflight)"
if [[ "$inflight" =~ ^[0-9]+$ ]] && [ "$inflight" -ge 8 ]; then
    pass "sizing: admission limit readable ($inflight)"
else
    fail "sizing: admission limit readable" "got '$inflight'"
fi

constraint="$(get sizing.constraint)"
case "$constraint" in
    cpu|memory|both|floor) pass "sizing: names a binding constraint ($constraint)" ;;
    *) fail "sizing: names a binding constraint" "got '$constraint'" ;;
esac

cache_available="$(get sizing.page_cache.available)"
cache_enabled="$(get sizing.page_cache.enabled)"
[ "$cache_available" = "true" ] \
    && pass "sizing: page cache state readable (enabled=$cache_enabled)" \
    || fail "sizing: page cache state readable" "available=$cache_available"

# The purge token lives in the same state file and must never leave this class.
if echo "$PROBE_JSON" | json_get sizing.keys | grep -q token; then
    fail "sizing: page-cache purge token is not exposed"
else
    pass "sizing: page-cache purge token is not exposed"
fi

# ---------------------------------------------------------------------------
# The live snapshot
# ---------------------------------------------------------------------------

echo "==> checking the live snapshot"

[ "$(get snapshot.error)" = "MISSING" ] && pass "live snapshot succeeds" || fail "live snapshot succeeds" "$(get snapshot.error)"
[ "$(get snapshot.fpm_ok)" = "true" ] && pass "snapshot: PHP-FPM data present" || fail "snapshot: PHP-FPM data present"
[ "$(get snapshot.nginx_ok)" = "true" ] && pass "snapshot: nginx data present" || fail "snapshot: nginx data present"

snap_max="$(get snapshot.stats.workers_max)"
[ "$snap_max" = "$max_children" ] && pass "snapshot: workers_max is the real ceiling ($snap_max)" \
    || fail "snapshot: workers_max is the real ceiling" "got '$snap_max', expected '$max_children'"

snap_spawned="$(get snapshot.stats.workers_spawned)"
snap_busy="$(get snapshot.stats.workers_busy)"
if [[ "$snap_spawned" =~ ^[0-9]+$ ]] && [ "$snap_spawned" -le "$max_children" ]; then
    pass "snapshot: spawned workers ($snap_spawned) within the ceiling ($max_children)"
else
    fail "snapshot: spawned workers within the ceiling" "spawned='$snap_spawned' ceiling='$max_children'"
fi

# THE regression this release exists to fix. php-fpm runs pm=dynamic, so an
# idle capsule has only pm.start_servers workers alive. 0.1.x divided busy by
# THAT, so a single in-flight request (this very probe) read as 100% busy and
# the banner said "At capacity". With the real ceiling it must read healthy.
health="$(get snapshot.health.status)"
if [ "$health" = "healthy" ]; then
    pass "snapshot: idle capsule reports healthy (busy=$snap_busy spawned=$snap_spawned ceiling=$snap_max)"
else
    fail "snapshot: idle capsule reports healthy" "status='$health' busy=$snap_busy spawned=$snap_spawned ceiling=$snap_max"
fi

# Prove the old arithmetic would have failed here, so this test keeps its
# meaning: the probe occupies a worker, so busy == spawned on an idle pool.
if [ "$snap_busy" = "$snap_spawned" ] && [ "$snap_spawned" -lt "$max_children" ]; then
    pass "snapshot: 0.1.x would have reported saturation here ($snap_busy/$snap_spawned spawned, ceiling $max_children)"
else
    echo "NOTE  pool state ($snap_busy busy / $snap_spawned spawned / $max_children ceiling) did not reproduce the old false positive"
fi

[ "$(get snapshot.stats.max_inflight)" = "$inflight" ] && pass "snapshot: admission limit present ($inflight)" \
    || fail "snapshot: admission limit present" "got '$(get snapshot.stats.max_inflight)'"

snap_inflight="$(get snapshot.stats.inflight)"
if [[ "$snap_inflight" =~ ^[0-9]+$ ]] && [ "$snap_inflight" -ge 1 ]; then
    pass "snapshot: in-flight requests counted ($snap_inflight)"
else
    fail "snapshot: in-flight requests counted" "got '$snap_inflight'"
fi

[ "$(get snapshot.capacity.constraint)" = "$constraint" ] && pass "snapshot: capacity card populated" \
    || fail "snapshot: capacity card populated" "got '$(get snapshot.capacity.constraint)'"

cap_mem="$(get snapshot.capacity.memory_mb)"
[ "$cap_mem" = "512" ] && pass "snapshot: capacity reports the container's real memory limit (512M)" \
    || fail "snapshot: capacity reports the container's real memory limit" "got '$cap_mem', expected 512"

autoload_rows="$(get snapshot.autoload.rows)"
if [[ "$autoload_rows" =~ ^[0-9]+$ ]] && [ "$autoload_rows" -gt 0 ]; then
    pass "snapshot: autoloaded options counted ($autoload_rows rows)"
else
    fail "snapshot: autoloaded options counted" "got '$autoload_rows'"
fi

# Per-worker request URIs must never carry a query string: they can contain
# password-reset tokens and nonces from whatever was recently served. The
# probe is itself called with a query string, so this is a live test.
if echo "$PROBE_JSON" | docker exec -i "$N-wp" php -r '
$d = json_decode( stream_get_contents( STDIN ), true );
$w = $d["snapshot"]["workers"] ?? [];
if ( ! $w ) { echo "EMPTY"; exit; }
foreach ( $w as $p ) { if ( strpos( (string) ( $p["request_uri"] ?? "" ), "?" ) !== false ) { echo "LEAKED"; exit; } }
echo "clean";' | grep -q clean; then
    pass "snapshot: worker request URIs carry no query strings"
else
    fail "snapshot: worker request URIs carry no query strings"
fi

# ---------------------------------------------------------------------------
# History schema + the derived rates
# ---------------------------------------------------------------------------

echo "==> checking history and derived rates"

[ "$(get db_version)" = "2" ] && pass "history: schema version is 2" || fail "history: schema version is 2" "got '$(get db_version)'"

schema="$(get schema)"
missing=""
for col in workers_max inflight nginx_requests fpm_requests; do
    echo "$schema" | grep -q "\"$col\"" || missing="$missing $col"
done
[ -z "$missing" ] && pass "history: 0.2.0 columns present" || fail "history: 0.2.0 columns present" "missing:$missing — schema was $schema"

# Two samples with real traffic in between must yield a rate and a sane
# offload ratio. The second sample is taken after 20 anonymous page views,
# most of which the page cache should answer without touching PHP.
probe sample >/dev/null
for _ in $(seq 1 20); do curl -s -o /dev/null "http://127.0.0.1:$PORT/"; done
sleep 2
RATES_JSON="$(probe rates)"

rps="$(echo "$RATES_JSON" | json_get rates.requests_per_second)"
if [[ "$rps" =~ ^[0-9.]+$ ]]; then
    pass "history: traffic rate derived from two samples ($rps req/s)"
else
    fail "history: traffic rate derived from two samples" "got '$rps' from $RATES_JSON"
fi

offload="$(echo "$RATES_JSON" | json_get rates.offload_ratio)"
if [ "$offload" = "null" ] || [ "$offload" = "MISSING" ]; then
    fail "history: offload ratio derived" "got '$offload'"
elif awk "BEGIN{exit !($offload >= 0 && $offload <= 1)}"; then
    pass "history: offload ratio within 0..1 ($offload)"
else
    fail "history: offload ratio within 0..1" "got '$offload'"
fi

# ---------------------------------------------------------------------------
# Graceful degradation
#
# A WP-CLI process is a genuine, unfaked example of a context with no
# CC_SIZING_* in its environment — exactly what every non-Code-Capsules host
# looks like. The plugin must report "unknown", never a wrong number.
# ---------------------------------------------------------------------------

echo "==> checking graceful degradation without CC_SIZING_*"

degraded="$(docker exec -u www-data "$N-wp" wp --path=/var/www/html eval '
$z = new CCWP_Capsule_Sizing();
echo ( $z->is_available() ? "available" : "unavailable" ) . ":" . ( null === $z->max_workers() ? "null" : "set" ) . ":" . ( null === $z->binding_constraint() ? "null" : "set" );
' 2>/dev/null | tr -d "[:space:]")"
[ "$degraded" = "unavailable:null:null" ] \
    && pass "sizing reports unknown rather than guessing when CC_SIZING_* is absent" \
    || fail "sizing reports unknown rather than guessing when CC_SIZING_* is absent" "got '$degraded'"

degraded_snapshot="$(docker exec -u www-data "$N-wp" wp --path=/var/www/html eval '
$s = new CCWP_Metrics_Snapshot( new CCWP_Metrics_Fetcher(), new CCWP_Capsule_Sizing(), new CCWP_History_Db(), new CCWP_Site_Health_Probe() );
$live = $s->get_live_snapshot();
echo is_wp_error( $live ) ? "error" : ( null === $live["capacity"] ? "capacity-hidden" : "capacity-shown" );
' 2>/dev/null | tr -d "[:space:]")"
[ "$degraded_snapshot" = "capacity-hidden" ] \
    && pass "capacity card hides itself when sizing is unknown" \
    || fail "capacity card hides itself when sizing is unknown" "got '$degraded_snapshot'"

# ---------------------------------------------------------------------------
# No PHP notices/warnings from our code anywhere in the above
# ---------------------------------------------------------------------------

cleanup_probe

logs="$(docker logs "$N-wp" 2>&1)"
plugin_errors="$(echo "$logs" | grep -E 'PHP (Warning|Notice|Fatal|Deprecated)' | grep -i 'ccwp\|code-capsules-performance-monitor' | head -5)"
if [ -n "$plugin_errors" ]; then
    fail "no PHP warnings from this plugin"
    echo "$plugin_errors"
else
    pass "no PHP warnings from this plugin"
fi

echo
echo "==> $PASSED passed, $FAILED failed"
[ "$FAILED" -eq 0 ]
