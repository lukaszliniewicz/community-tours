#!/usr/bin/env bash
# Builds the installable plugin: dist/community-tour-<version>.zip, and dist/update.json, from
# which websites learn about a new version.
# --skip-build uses the front end that was built last. Needs npm, Composer and WP-CLI.
set -euo pipefail
cd "$(dirname "$0")/.."

plugin=wp/community-tour
header() { sed -n "s/^ \\* $1: *//p" "$plugin/community-tour.php"; }
version=$(header Version)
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
cp -R "$plugin"/{assets,includes,templates,community-tour.php,uninstall.php,composer.json,composer.lock} LICENSE "$stage"
cp "$plugin"/mcp/composer.{json,lock} "$stage/mcp"
for folder in "$stage" "$stage/mcp"; do
	composer --working-dir="$folder" install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader
	rm -rf "$folder/vendor/bin"
done

# The template for translators, with the texts of PHP and of the app, and the translations there are.
mkdir "$stage/languages"
wp i18n make-pot . "$stage/languages/community-tour.pot" --slug=community-tour --ignore-domain --skip-audit \
	--package-name="Community Tours $version" --include="frontend/src,$plugin/*.php,$plugin/includes,$plugin/templates"
if compgen -G "$plugin/languages/*.po" > /dev/null; then
	cp "$plugin"/languages/*.po "$stage/languages"
	wp i18n make-mo "$stage/languages"
	wp i18n make-php "$stage/languages"
fi

zip=$PWD/dist/community-tour-$version.zip
rm -f "$zip"
(cd "$work" && zip -qrX "$zip" community-tour)
printf '{"version":"%s","requires":"%s","requires_php":"%s","tested":"%s"}\n' \
	"$version" "$(header 'Requires at least')" "$(header 'Requires PHP')" "$(header 'Tested up to')" > dist/update.json
echo "dist/community-tour-$version.zip"
