<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi;

use Illuminate\Support\ServiceProvider;
use VnrLabs\Beehive\IdentityApi\Authorization\TokenPermissionContributor;
use VnrLabs\Beehive\IdentityApi\Http\ApiRateLimits;
use VnrLabs\Beehive\IdentityApi\Http\ApiRoutes;
use VnrLabs\Beehive\PlatformContracts\PackageIdentityResolver;
use VnrLabs\Beehive\PlatformFoundation\PackageBindings;

final class IdentityApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $identity = PackageIdentityResolver::fromManifest(__DIR__.'/../composer.json');
        PackageBindings::register($this->app, $identity, TokenPermissionContributor::class);
        $this->app->tag(TokenPermissionContributor::class, 'beehive.permissions');
        $this->replaceConfigRecursivelyFrom(__DIR__.'/../config/identity-api.php', 'identity-api');
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'identity-api');
        if ($this->app['config']->get('identity-api.enabled') === true) {
            ApiRoutes::renderProblems($this->app);
            ApiRateLimits::register();
            $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
        }
    }
}
