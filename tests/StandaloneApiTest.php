<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Foundation\Application;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

require_once __DIR__.'/ApiHostTestCase.php';
require_once __DIR__.'/Fixtures/TokenHost.php';
require_once __DIR__.'/Fixtures/ApiHooksFixture.php';

final class StandaloneApiTest extends ApiHostTestCase
{
    public function test_clean_hybrid_host_runs_all_seven_endpoints_without_using_the_browser_session_as_bearer(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            self::assertTrue(InstalledVersions::isInstalled('laravel/sanctum'));
            self::assertFalse(InstalledVersions::isInstalled('vnrlabs/ui-shell'));
            $router = $app['router'];
            $routes = array_values(array_filter($router->getRoutes()->getRoutes(), static fn ($route): bool => str_starts_with($route->uri(), 'api/v1/identity/')));
            self::assertSame([
                ['POST', 'login'], ['GET', 'me'], ['POST', 'logout'], ['POST', 'tokens'],
                ['GET', 'tokens'], ['DELETE', 'tokens/{id}'], ['DELETE', 'tokens'],
            ], array_map(static fn ($route): array => [$route->methods()[0], substr($route->uri(), strlen('api/v1/identity/'))], $routes));

            $router->get('/fixture/browser-session', static function () use ($app) {
                $app['auth']->guard('web')->login(ApiAccount::query()->findOrFail(22));

                return response()->noContent();
            })->middleware('web');
            $router->get('/fixture/browser-identity', static fn () => response()->json(['id' => auth('web')->id()]))->middleware('web');
            $web = TokenHost::request($app, 'GET', '/fixture/browser-session');
            $cookie = [];
            foreach ($web->headers->getCookies() as $item) {
                $cookie[$item->getName()] = $item->getValue();
            }
            $app['auth']->forgetGuards();
            self::assertSame('{"id":22}', TokenHost::request($app, 'GET', '/fixture/browser-identity', cookies: $cookie)->getContent());

            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $hooks->filters['identity-api.me.response'] = [static fn () => ['fixture.ready' => true]];
            $root = '/api/v1/identity';
            self::assertSame(401, TokenHost::request($app, 'GET', $root.'/me', cookies: $cookie)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'GET', $root.'/me', 'invalid', cookies: $cookie)->getStatusCode());
            $login = TokenHost::request($app, 'POST', $root.'/login', data: TokenHost::CREDENTIALS + ['token_name' => 'primary'], cookies: $cookie);
            self::assertSame(200, $login->getStatusCode());
            $token = json_decode($login->getContent(), true, flags: JSON_THROW_ON_ERROR)['access_token'];
            $principal = TokenHost::request($app, 'GET', $root.'/me', $token, cookies: $cookie);
            $profile = json_decode($principal->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('21', $profile['subject']);
            self::assertSame(['fixture.ready' => true], $profile['extensions']);

            $issued = TokenHost::request($app, 'POST', $root.'/tokens', $token, ['token_name' => 'secondary']);
            self::assertSame(201, $issued->getStatusCode());
            $secondary = json_decode($issued->getContent(), true, flags: JSON_THROW_ON_ERROR)['access_token'];
            $listing = TokenHost::request($app, 'GET', $root.'/tokens', $token);
            self::assertSame(200, $listing->getStatusCode());
            [$current, $extra] = json_decode($listing->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('primary', $current['name']);
            self::assertSame(204, TokenHost::request($app, 'DELETE', $root.'/tokens/'.$extra['id'], $token)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'GET', $root.'/me', $secondary)->getStatusCode());
            self::assertSame(204, TokenHost::request($app, 'POST', $root.'/logout', $token)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'GET', $root.'/me', $token)->getStatusCode());

            $final = TokenHost::request($app, 'POST', $root.'/login', data: TokenHost::CREDENTIALS + ['token_name' => 'final']);
            $last = json_decode($final->getContent(), true, flags: JSON_THROW_ON_ERROR)['access_token'];
            self::assertSame(204, TokenHost::request($app, 'DELETE', $root.'/tokens', $last)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'GET', $root.'/me', $last)->getStatusCode());
            self::assertSame(0, ApiAccount::query()->findOrFail(21)->tokens()->count());
            self::assertNull($app->make(PrincipalContext::class)->principal());
            self::assertSame(2, count(array_filter($hooks->actions, static fn (array $event): bool => $event[0] === 'identity.login.after')));
            self::assertSame(3, count(array_filter($hooks->actions, static fn (array $event): bool => $event[0] === 'identity.token.issue.after')));
            self::assertSame('{"id":22}', TokenHost::request($app, 'GET', '/fixture/browser-identity', cookies: $cookie)->getContent());
        }, TokenHost::enable(...));
    }

    public function test_api_failure_reporting_keeps_only_exception_type_and_shared_correlation_ids(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $logger = new SafeApiLogFixture;
            $app->instance(LoggerInterface::class, $logger);
            $token = ApiAccount::query()->findOrFail(21)->createToken('private')->plainTextToken;
            $hooks = new ApiHooksFixture;
            $hooks->filters['identity-api.me.response'][] = static fn () => throw new RuntimeException('private exception with '.$token.' and '.TokenHost::CREDENTIALS['password']);
            $app->instance(HookDispatcher::class, $hooks);

            $response = TokenHost::request($app, 'GET', '/api/v1/identity/me', $token);
            self::assertSame(500, $response->getStatusCode());
            self::assertSame([['identity-api::errors.request_failed', [
                'exception_type' => RuntimeException::class,
                'request_id' => $response->headers->get('X-Request-ID'),
                'correlation_id' => $response->headers->get('X-Correlation-ID'),
            ]]], $logger->entries);
            self::assertStringNotContainsString($token, $response->getContent());
        }, TokenHost::enable(...));
    }
}

final class SafeApiLogFixture extends AbstractLogger
{
    public array $entries = [];

    public function log($level, Stringable|string $message, array $context = []): void
    {
        $this->entries[] = [$message, $context];
    }
}
