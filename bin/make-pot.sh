#!/usr/bin/env bash
#
# Regenerates languages/code-capsules-performance-monitor.pot.
#
# Run this whenever a translatable string is added, changed or removed.
#
# Two things here are not obvious and cost an afternoon to work out:
#
#  1. It must NOT run in the Code Capsules runtime image. wp-cli's make-pot
#     detects the WordPress install that image carries and folds core's
#     strings into the output. Use the plain `wordpress:cli` image, which has
#     wp-cli and no WordPress.
#
#  2. --skip-block-json and --skip-theme-json are required even so. Without
#     them wp-cli emits ~150 msgids attributed to wp-includes/theme.json and
#     the bundled themes — core strings that have no business in a plugin's
#     POT. --skip-js avoids a 128M OOM parsing the minified Chart.js, which
#     has no translatable strings anyway.
#
# Usage: bin/make-pot.sh

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

docker run --rm --platform linux/amd64 -w /plugin \
    -v "$(pwd):/plugin" \
    wordpress:cli \
    i18n make-pot . languages/code-capsules-performance-monitor.pot \
    --slug=code-capsules-performance-monitor \
    --skip-js --skip-block-json --skip-theme-json

echo "Wrote languages/code-capsules-performance-monitor.pot ($(grep -c '^msgid "' languages/code-capsules-performance-monitor.pot) strings)"
