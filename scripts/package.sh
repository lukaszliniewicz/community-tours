#!/usr/bin/env bash
# Builds the installable plugin: dist/community-tour-<version>.zip.
# --skip-build uses the front end that was built last.
set -euo pipefail
cd "$(dirname "$0")/.."

plugin=wp/community-tour
version=$(sed -n 's/^ \* Version: *//p' "$plugin/community-tour.php")
constant=$(sed -n "s/.*define( 'COMMUNITY_TOUR_VERSION', '\(.*\)' );/\1/p" "$plugin/community-tour.php")
if [ -z "$version" ] || [ "$version" != "$constant" ]; then
	echo "The plugin header says version '$version' and COMMUNITY_TOUR_VERSION '$constant'." >&2
	exit 1
fi

if [ "${1:-}" != --skip-build ]; then
	npm --prefix frontend ci --no-audit --no-fund
	npm --prefix frontend run build
fi
test -f "$plugin/assets/.vite/manifest.json"

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
stage=$work/community-tour
mkdir -p "$stage/mcp" dist
cp -R "$plugin"/{assets,includes,templates,community-tour.php,composer.json,composer.lock} LICENSE "$stage"
cp "$plugin"/mcp/composer.{json,lock} "$stage/mcp"
for folder in "$stage" "$stage/mcp"; do
	composer --working-dir="$folder" install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader
	rm -rf "$folder/vendor/bin"
done

zip=$PWD/dist/community-tour-$version.zip
rm -f "$zip"
(cd "$work" && zip -qrX "$zip" community-tour)
echo "dist/community-tour-$version.zip"
