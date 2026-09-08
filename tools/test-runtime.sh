#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"
bash tools/build-release.sh
mkdir -p build/test-results
rm -f build/test-results/pickup.json build/test-results/menu.txt build/test-results/lifecycle.json
npx --yes @wp-playground/cli@3.1.45 run-blueprint --wp=7.1 \
  --mount=./build/lineweb-restaurant-orders:/wordpress/wp-content/plugins/lineweb-restaurant-orders \
  --mount=./tests:/snaporder-tests \
  --mount=./build/test-results:/snaporder-test-results \
  --blueprint=tests/pickup-blueprint.json
php -r '
foreach (["pickup.json", "menu.txt", "lifecycle.json"] as $file) {
    $path = "build/test-results/" . $file;
    if (!is_file($path) || filesize($path) === 0) { fwrite(STDERR, "Missing result: " . $file . PHP_EOL); exit(1); }
    echo file_get_contents($path), PHP_EOL;
}
if (json_decode(file_get_contents("build/test-results/pickup.json"), true)["assertions"] < 24
    || json_decode(file_get_contents("build/test-results/lifecycle.json"), true)["assertions"] < 11) { exit(1); }
'
