#!/bin/sh
set -eu
package_dir=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
host_dir=$(mktemp -d)
trap 'rm -rf -- "$host_dir"' EXIT
cd "$host_dir"
php -r '
$root = $argv[1];
$manifest = json_decode(file_get_contents($root."/composer.json"), true, flags: JSON_THROW_ON_ERROR);
$repositories = [];
foreach (["identity-api", "identity", "platform-foundation", "platform-hook-contracts", "platform-contracts"] as $name) {
    $repositories[] = [
        "type" => "path",
        "url" => $name === "identity-api" ? $root : $argv[2]."/".$name,
        "options" => ["versions" => ["vnrlabs/".$name => "1.x-dev"]],
    ];
}
$dependency = getenv("IDENTITY_API_TEST_CORE_ONLY") === "1" ? "identity" : "identity-api";
echo json_encode([
    "name" => "example/identity-api-host",
    "repositories" => $repositories,
    "require" => ["laravel/framework" => "^13.0", "vnrlabs/".$dependency => "^1.0"],
    "require-dev" => $manifest["require-dev"],
    "autoload" => ["psr-4" => ["App\\" => "app/"]],
    "minimum-stability" => "dev",
    "prefer-stable" => true,
], JSON_THROW_ON_ERROR);
' "$package_dir" "${BEEHIVE_TEST_DEPENDENCIES:?Run composer --working-dir=tests/ci test or point BEEHIVE_TEST_DEPENDENCIES to staged checkouts}" > composer.json
composer install --no-interaction --no-progress
mkdir -p app bootstrap/cache config storage/framework/views
if [ "${IDENTITY_API_TEST_CORE_ONLY:-0}" = 1 ]; then
    set -- "$package_dir/tests/CoreOnlyTest.php"
else
    set -- --exclude-group core-only "$package_dir/tests"
fi
vendor/bin/phpunit --fail-on-risky --bootstrap vendor/autoload.php "$@"
