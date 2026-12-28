#!/usr/bin/env bash
#
# Runs WordPress.org's official Plugin Check against the RELEASE ZIP.
#
# The zip matters, not the working tree: .gitattributes keeps bin/ and tests/
# out of what gets submitted, and a reviewer once rejected this plugin for
# shipping a folder that only belonged in the repo. Checking the tree would
# miss that class of problem entirely — and would flag this very script.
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

echo "==> building the release zip from HEAD"
./bin/prepare-publish.sh || exit 1

VERSION="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' "$SLUG.php" | head -n1 | tr -d '\r')"
ZIP="$REPO_ROOT/build/$SLUG-$VERSION.zip"
[ -f "$ZIP" ] || { echo "error: $ZIP not found" >&2; exit 1; }

echo "==> starting WordPress"
docker network create "$N" >/dev/null
docker run -d --platform linux/amd64 --name "$N-db" --network "$N" \
    -e MYSQL_ROOT_PASSWORD=pw -e MYSQL_DATABASE=wp mysql:8 >/dev/null

for _ in $(seq 1 90); do
    docker exec "$N-db" mysqladmin ping -h127.0.0.1 -uroot -ppw --silent >/dev/null 2>&1 && break
    sleep 2
done

docker run -d --platform linux/amd64 --name "$N-wp" --network "$N" -p 0:80 \
    -e WORDPRESS_DB_HOST="$N-db" -e WORDPRESS_DB_USER=root \
    -e WORDPRESS_DB_PASSWORD=pw -e WORDPRESS_DB_NAME=wp \
    -e SESSION_COOKIE_SECURE=0 "$IMG" >/dev/null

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

# Plugin Check exits non-zero when it finds errors. Capture rather than pipe,
# so the exit status is the checker's and not tee's.
OUT="$(wp_cli plugin check "$SLUG" --format=csv 2>&1)"
STATUS=$?

echo "$OUT"
echo

ERRORS="$(echo "$OUT" | grep -ci ',error,' )"
WARNINGS="$(echo "$OUT" | grep -ci ',warning,' )"

echo "==> $ERRORS error(s), $WARNINGS warning(s) (checker exit $STATUS)"

# Errors block a WordPress.org submission; warnings are worth reading but do
# not, on their own, mean rejection.
[ "$ERRORS" -eq 0 ]
