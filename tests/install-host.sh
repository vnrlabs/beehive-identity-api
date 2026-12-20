#!/bin/sh
set -eu
package_dir=$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)
host_dir=$(mktemp -d)
trap 'rm -rf -- "$host_dir"' EXIT
cd "$host_dir"
php -r '
$root = $argv[1];
$manifest = json_decode(file_get_contents($root."/composer.json"), true, flags: JSON_THROW_ON_ERROR);
$coreOnly = getenv("IDENTITY_API_TEST_CORE_ONLY") === "1";
echo json_encode([
    "name" => "example/identity-api-host",
    "repositories" => $coreOnly ? [] : [[
        "type" => "path",
        "url" => $root,
        "options" => ["versions" => ["vnrlabs/identity-api" => "1.x-dev"]],
    ]],
    "require" => ["laravel/framework" => "^13.0"] + ($coreOnly
        ? ["vnrlabs/identity" => "^1.0"]
        : ["vnrlabs/identity-api" => "1.x-dev"]),
    "require-dev" => $manifest["require-dev"],
    "autoload" => ["psr-4" => ["App\\" => "app/"]],
], JSON_THROW_ON_ERROR);
' "$package_dir" > composer.json
composer install --no-interaction --no-progress
mkdir -p app bootstrap/cache config storage/framework/views
if [ "${IDENTITY_API_TEST_CORE_ONLY:-0}" = 1 ]; then
    set -- "$package_dir/tests/CoreOnlyTest.php"
else
    set -- --exclude-group core-only "$package_dir/tests"
fi
vendor/bin/phpunit --fail-on-risky --bootstrap vendor/autoload.php "$@"
