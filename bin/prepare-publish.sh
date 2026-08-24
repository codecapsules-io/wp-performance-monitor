#!/usr/bin/env bash
#
# Builds a clean, WordPress.org-submission-ready zip of this plugin.
#
# Uses `git archive` on HEAD, so only committed files are included and
# anything marked `export-ignore` in .gitattributes (.git*, .wordpress-org,
# bin/) is left out automatically. Run from a clean working tree so the
# zip reflects what's actually committed.

set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$repo_root"

if [[ -n "$(git status --porcelain)" ]]; then
	echo "error: working tree has uncommitted changes; commit or stash first." >&2
	exit 1
fi

slug="code-capsules-performance-monitor"
main_file="$slug.php"
version="$(sed -n 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*//p' "$main_file" | head -n1 | tr -d '\r')"

if [[ -z "$version" ]]; then
	echo "error: could not read Version from $main_file header." >&2
	exit 1
fi

build_dir="$repo_root/build"
stage_dir="$build_dir/$slug"
zip_path="$build_dir/$slug-$version.zip"

rm -rf "$stage_dir" "$zip_path"
mkdir -p "$stage_dir"

git archive HEAD | tar -x -C "$stage_dir"

(cd "$build_dir" && zip -rq "$zip_path" "$slug")
rm -rf "$stage_dir"

echo "Built $zip_path"
