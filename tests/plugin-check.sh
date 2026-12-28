#!/usr/bin/env bash
#
# Runs WordPress.org's official Plugin Check against the RELEASE ZIP.
#
# The zip matters, not the working tree: .gitattributes keeps bin/ and tests/
# out of what gets submitted, and a reviewer once rejected this plugin for
# shipping a folder that only belonged in the repo. Checking the tree would
# miss that class of problem entirely — and would flag this very script.
#
# Uses the Code Capsules runtime image. A stock `wordpress:php8.3-apache` was
# tried and rejected: on it, Plugin Check never resolved the plugin argument
# and silently fell back to scanning the WordPress root instead — ~40,000
# findings from wp-includes and not one from the plugin. That failure mode is
# indistinguishable from "clean" unless you look at the file paths, which is
# why the guard below exists.
#
# Expect this to take a while (the bundled minified Chart.js is most of it).
#
# Usage:
#   tests/plugin-check.sh                 # builds the zip from HEAD first
#   tests/plugin-check.sh <image-ref>
#
# Requires a clean git tree (bin/prepare-publish.sh archives HEAD, not the
# working tree, so uncommitted changes would be checked silently as absent).

set -uo pipefail

cd "$(dirname "$0")/.."
REPO_ROOT="$(pwd)"
SLUG="code-capsules-performance-monitor"

IMG="${1:-europe-west4-docker.pkg.dev/appstrax/main/wordpress-runtime:php8.4}"
N="ccwp-pc-$$-$RANDOM"

cleanup() {
    docker rm -f "$N-wp" "$N-db" >/dev/null 2>&1
    docker network rm "$N" >/dev/null 2>&1
}
trap cleanup EXIT

wp_cli() { docker exec "$N-wp" wp --allow-root --path=/var/www/html "$@"; }

# Plugin Check needs far more memory than PHP's default: it holds the whole
# PHPCS tokenizer state for every file at once and dies at 256M partway
# through, which looks exactly like "no findings" if you only check the exit
# status. Invoke the phar through php directly so -d actually applies.
wp_cli_big() {
    docker exec "$N-wp" php -d memory_limit=2G -d error_reporting=E_ALL \
        /usr/local/bin/wp --allow-root --path=/var/www/html "$@"
}

echo "==> building the release zip from HEAD"
./bin/prepare-publish.sh || exit 1

VERSION="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' "$SLUG.php" | head -n1 | tr -d '\r')"
ZIP="$REPO_ROOT/build/$SLUG-$VERSION.zip"
[ -f "$ZIP" ] || { echo "error: $ZIP not found" >&2; exit 1; }

echo "==> starting WordPress"
docker network create "$N" >/dev/null
docker run -d --platform linux/amd64 --name "$N-db" --network "$N" \
    -e MYSQL_ROOT_PASSWORD=pw -e MYSQL_DATABASE=wp mysql:8 >/dev/null

# An actual query, not `mysqladmin ping`: ping answers during the server's own
# initialisation, before it will accept a real connection.
for _ in $(seq 1 90); do
    docker exec "$N-db" mysql -uroot -ppw -e 'SELECT 1' wp >/dev/null 2>&1 && break
    sleep 2
done

docker run -d --platform linux/amd64 --name "$N-wp" --network "$N" -p 0:80 \
    -e WORDPRESS_DB_HOST="$N-db" -e WORDPRESS_DB_USER=root \
    -e WORDPRESS_DB_PASSWORD=pw -e WORDPRESS_DB_NAME=wp \
    "$IMG" >/dev/null



PORT="$(docker port "$N-wp" 80 | head -1 | cut -d: -f2)"
for _ in $(seq 1 90); do
    code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/")"
    case "$code" in 200|301|302) break ;; esac
    sleep 2
done

wp_cli core install --url="http://127.0.0.1:$PORT" --title="Plugin Check" \
    --admin_user=admin --admin_password=pw --admin_email=pc@example.com \
    --skip-email >/dev/null 2>&1
wp_cli core is-installed >/dev/null 2>&1 || { echo "error: WordPress install failed" >&2; exit 1; }

echo "==> installing the zip under test"
# Remove any copy the image shipped, then install exactly what we would submit.
wp_cli plugin delete "$SLUG" >/dev/null 2>&1
docker cp "$ZIP" "$N-wp:/tmp/plugin.zip"
wp_cli plugin install /tmp/plugin.zip >/dev/null 2>&1 \
    || { echo "error: the release zip did not install" >&2; wp_cli plugin install /tmp/plugin.zip 2>&1 | tail -5; exit 1; }

echo "==> installing Plugin Check"
wp_cli plugin install plugin-check --activate >/dev/null 2>&1 \
    || { echo "error: could not install plugin-check (needs network)" >&2; exit 1; }

echo "==> plugin-check version: $(wp_cli plugin get plugin-check --field=version 2>/dev/null)"
echo "==> WordPress version:    $(wp_cli core version 2>/dev/null)"
echo "==> checking $SLUG $VERSION"
echo

# Target the plugin by absolute path, not by slug. Given a slug, Plugin Check
# has been observed walking the whole WordPress install instead — which buries
# the plugin's own handful of findings under ~25,000 from wp-includes and
# turns a 2-minute run into a 15-minute one.
#
# Write the report inside the container and copy it out, so a large report is
# never truncated by whatever is capturing this script's stdout.
REPORT="$REPO_ROOT/build/plugin-check-$VERSION.csv"
mkdir -p "$REPO_ROOT/build"

# wp_cli is a `docker exec`, so its stdout arrives here — redirect straight to
# the host file rather than writing inside the container and copying back.
# The plugin NAME, not a path: `wp plugin check` documents <plugin> as
# "Plugin name", and given a path it falls back to scanning the whole install.
wp_cli_big plugin check "$SLUG" --format=csv \
    > "$REPORT" 2>&1
STATUS=$?

# A checker that died partway through writes an empty or error-only report,
# which must never be read as "nothing found". Both are hard failures.
if [ ! -s "$REPORT" ]; then
    echo "error: Plugin Check produced no report (exit $STATUS)" >&2
    exit 1
fi
if grep -qi '^Error:\|memory size of\|Fatal error' "$REPORT"; then
    echo "error: Plugin Check did not complete — the report is not a result:" >&2
    head -5 "$REPORT" >&2
    exit 1
fi
if ! grep -q '^line,column,type,code,message,docs$' "$REPORT" && ! grep -q '^FILE: ' "$REPORT"; then
    echo "error: Plugin Check output is not in the expected CSV form:" >&2
    head -5 "$REPORT" >&2
    exit 1
fi

# Guard against the failure that cost the most time to spot: when Plugin Check
# cannot resolve the plugin it scans the WordPress root instead and reports
# tens of thousands of findings about core — none about the plugin. Filtered
# down, that reads as a clean pass. If core files appear, the run is void.
if grep -qE '^FILE: (wp-includes/|wp-admin/|wp-[a-z-]+\.php)' "$REPORT"; then
    echo "error: Plugin Check scanned WordPress core, not the plugin — the run is void." >&2
    echo "       It does this when it cannot resolve the plugin name. Do not read this as a pass." >&2
    grep -E '^FILE: ' "$REPORT" | head -3 >&2
    exit 1
fi

# Keep only findings under this plugin's own files. Plugin Check prints
# "FILE: <path>" section headers followed by CSV rows, so track the current
# section and drop anything that is not ours.
FILTERED="$(awk '
    /^FILE: / { ours = ($0 ~ /wp-content\/plugins\/'"$SLUG"'/ || $0 !~ /wp-(includes|admin)\//); print_header = $0; next }
    /^line,column,type,code,message,docs$/ { next }
    /^[0-9]+,/ {
        if (ours) {
            if (print_header != "") { print ""; print print_header; print_header = "" }
            print
        }
    }
' "$REPORT")"

if [ -n "$FILTERED" ]; then
    echo "$FILTERED"
    echo
else
    echo "(no findings in this plugin's own files)"
    echo
fi

ERRORS="$(printf '%s' "$FILTERED" | grep -ci ',ERROR,')"
WARNINGS="$(printf '%s' "$FILTERED" | grep -ci ',WARNING,')"
TOTAL_ROWS="$(grep -c '^[0-9]\+,' "$REPORT")"

echo "==> $ERRORS error(s), $WARNINGS warning(s) in $SLUG"
echo "    (full report: build/plugin-check-$VERSION.csv, $TOTAL_ROWS rows incl. anything outside the plugin; checker exit $STATUS)"

# Errors block a WordPress.org submission; warnings are worth reading but do
# not, on their own, mean rejection.
[ "$ERRORS" -eq 0 ]
