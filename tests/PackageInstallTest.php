<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Foundation\Application;
use VnrLabs\Beehive\IdentityApi\IdentityApiServiceProvider;

require_once __DIR__.'/ApiHostTestCase.php';

final class PackageInstallTest extends ApiHostTestCase
{
    public function test_a_clean_host_installs_only_the_declared_beehive_dependencies(): void
    {
        $this->inHost(function (Application $app): void {
            $names = array_values(array_filter(InstalledVersions::getInstalledPackages(), static fn (string $name): bool => str_starts_with($name, 'vnrlabs/')));
            sort($names);
            self::assertSame(['vnrlabs/identity', 'vnrlabs/identity-api', 'vnrlabs/platform-contracts', 'vnrlabs/platform-foundation', 'vnrlabs/platform-hook-contracts'], $names);
            self::assertCount(1, $app->getProviders(IdentityApiServiceProvider::class));
            self::assertFalse($app['config']->get('identity-api.enabled'));
            self::assertSame('web', $app['config']->get('auth.defaults.guard'));
            self::assertSame([], $app['migrator']->paths());
            self::assertNull($app['router']->getRoutes()->getByName('identity-api.v1.login'));
            self::assertSame('Review the Identity API configuration.', $app['translator']->get('identity-api::errors.invalid_configuration'));
        });
    }
}
