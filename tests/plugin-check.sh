#!/usr/bin/env bash
#
# Runs WordPress.org's official Plugin Check against the RELEASE ZIP.
#
# The zip matters, not the working tree: .gitattributes keeps bin/ and tests/
# out of what gets submitted, and a reviewer once rejected this plugin for
# shipping a folder that only belonged in the repo. Checking the tree would
# miss that class of problem entirely — and would flag this very script.
#
# Runs on a stock, native-architecture WordPress rather than the Code Capsules
# runtime image. Plugin Check is pure static analysis — it needs a WordPress,
# not THIS WordPress — and the runtime image is linux/amd64 only, so on an
# Apple-silicon machine every check ran under qemu and took 20+ minutes
# instead of two. A vanilla install is also closer to what a WordPress.org
# reviewer runs. (tests/e2e.sh is the opposite case: it must use the real
# runtime image, because the whole point is the runtime's own endpoints.)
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

IMG="${1:-wordpress:php8.3-apache}"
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
docker run -d --name "$N-db" --network "$N" \
    -e MYSQL_ROOT_PASSWORD=pw -e MYSQL_DATABASE=wp mysql:8 >/dev/null

for _ in $(seq 1 90); do
    docker exec "$N-db" mysqladmin ping -h127.0.0.1 -uroot -ppw --silent >/dev/null 2>&1 && break
    sleep 2
done

docker run -d --name "$N-wp" --network "$N" -p 0:80 \
    -e WORDPRESS_DB_HOST="$N-db" -e WORDPRESS_DB_USER=root \
    -e WORDPRESS_DB_PASSWORD=pw -e WORDPRESS_DB_NAME=wp \
    "$IMG" >/dev/null

# The stock image ships no WP-CLI; fetch the phar once into the container.
docker exec "$N-wp" bash -c '
    set -e
    command -v wp >/dev/null && exit 0
    curl -sSLo /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
    chmod +x /usr/local/bin/wp
' >/dev/null 2>&1 || { echo "error: could not install WP-CLI in the container" >&2; exit 1; }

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
wp_cli_big plugin check "/var/www/html/wp-content/plugins/$SLUG" --format=csv \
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
