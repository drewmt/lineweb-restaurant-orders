#!/usr/bin/env bash

set -euo pipefail

plugin_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
build_root="${plugin_root}/build"
stage_root="${build_root}/lineweb-restaurant-orders"
version="$(sed -n 's/^ \* Version:[[:space:]]*//p' "${plugin_root}/snaporder.php" | head -n 1)"
stable_tag="$(sed -n 's/^Stable tag:[[:space:]]*//p' "${plugin_root}/readme.txt" | head -n 1)"
if [[ "$version" != "$stable_tag" ]]; then
	echo 'Plugin version and readme Stable tag differ.' >&2
	exit 1
fi
archive="${build_root}/lineweb-restaurant-orders-${version}.zip"

rm -rf "${stage_root}" "${archive}"
mkdir -p "${stage_root}"

rsync -a --delete --exclude-from="${plugin_root}/.distignore" "${plugin_root}/" "${stage_root}/"
find "${stage_root}" -name '.DS_Store' -delete

for forbidden_path in output .playwright-cli build node_modules vendor tests .git .github .wp-env; do
	if [[ -e "${stage_root}/${forbidden_path}" ]]; then
		echo "Release staging contains forbidden path: ${forbidden_path}" >&2
		exit 1
	fi
done

while IFS= read -r -d '' file; do
	relative="${file#"${stage_root}/"}"
	case "$relative" in
		snaporder.php|uninstall.php|LICENSE|LICENSE.md|readme.txt|CHANGELOG.md|package.json|package-lock.json|tailwind.input.css|tools/copy-vendor-assets.mjs|templates/app-view.php|includes/class-snaporder*.php|includes/snaporder-orders-page.php|assets/css/*.css|assets/js/*.js|assets/images/food-placeholder.svg|assets/vendor/*/LICENSE|assets/vendor/lucide/lucide.min.js|assets/vendor/qrcodejs/qrcode.min.js) ;;
		*) echo "Unexpected release file: $relative" >&2; exit 1 ;;
	esac
done < <(find "$stage_root" -type f -print0)

(
	cd "${build_root}"
	zip -q -r "${archive}" lineweb-restaurant-orders
)

echo "Built ${archive}"
