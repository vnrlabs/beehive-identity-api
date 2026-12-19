<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use Laravel\Sanctum\PersonalAccessToken;
use VnrLabs\Beehive\IdentityApi\Http\ApiPrincipal;
use VnrLabs\Beehive\IdentityApi\Http\ApiRoutes;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\ProblemMappingRegistry;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

require_once __DIR__.'/ApiHostTestCase.php';
require_once __DIR__.'/Fixtures/TokenHost.php';
require_once __DIR__.'/Fixtures/ApiHooksFixture.php';

final class ApiLoginTest extends ApiHostTestCase
{
    public function test_login_creates_a_native_host_controlled_bearer_and_emits_identity_hooks_once(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $router = $app['router'];
            ApiRoutes::group($router, static function () use ($router): void {
                $router->get('fixture-private', static fn (PrincipalContext $context) => response()->json(['subject' => $context->principal()->subject]))
                    ->middleware(ApiPrincipal::class);
            });

            $response = TokenHost::request($app, 'POST', '/api/v1/identity/login', data: $this->credentials() + [
                'abilities' => ['*'], 'expires_at' => '2099-01-01', 'owner_id' => 22,
            ]);
            self::assertSame(200, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['access_token', 'token_type'], array_keys($body));
            self::assertSame('Bearer', $body['token_type']);
            $token = PersonalAccessToken::findToken($body['access_token']);
            self::assertSame(['read'], $token->abilities);
            self::assertNull($token->expires_at);
            self::assertSame(21, $token->tokenable_id);
            self::assertSame(1, PersonalAccessToken::query()->count());
            self::assertSame('{"subject":"21"}', TokenHost::request($app, 'GET', '/api/v1/identity/fixture-private', $body['access_token'])->getContent());
            self::assertSame([
                'identity.login.before', 'identity.token.issue.before', 'identity.token.issue.after', 'identity.login.after',
            ], array_column($hooks->actions, 0));
            self::assertStringNotContainsString($body['access_token'], serialize($hooks->actions));
            self::assertStringNotContainsString(TokenHost::CREDENTIALS['password'], serialize($hooks->actions));
        }, TokenHost::enable(...));
    }

    public function test_login_failures_validation_limiting_and_native_write_error_return_safe_problems(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $app['config']->set('identity-api.rate_limits.login', 3);
            $app['translator']->addLines(['errors.authentication_rejected' => 'Connexion refusée.'], 'fr', 'identity');
            $app->setLocale('fr');
            $path = '/api/v1/identity/login';
            $queryOnly = TokenHost::request($app, 'POST', $path.'?email=member%40example.test&token_name=fixture');
            self::assertSame(422, $queryOnly->getStatusCode());

            $invalid = TokenHost::request($app, 'POST', $path, data: array_replace($this->credentials(), ['password' => 'wrong']));
            $app->make(Gate::class)->define('identity-api.login', static fn (ApiAccount $owner): Response => Response::deny());
            $denied = TokenHost::request($app, 'POST', $path, data: $this->credentials());
            foreach ([$invalid, $denied] as $response) {
                self::assertSame(401, $response->getStatusCode());
                $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('identity.authentication_rejected', $body['code']);
                self::assertSame('Connexion refusée.', $body['title']);
                self::assertArrayNotHasKey('access_token', $body);
            }

            $app->make(Gate::class)->define('identity-api.login', static fn (ApiAccount $owner): Response => Response::allow());
            $app['events']->listen('eloquent.created: '.PersonalAccessToken::class, static fn () => throw new RuntimeException('private write detail'));
            $failed = TokenHost::request($app, 'POST', $path, data: $this->credentials());
            self::assertSame(500, $failed->getStatusCode());
            self::assertStringNotContainsString('private write detail', $failed->getContent());
            self::assertSame(429, TokenHost::request($app, 'POST', $path, data: $this->credentials())->getStatusCode());
            self::assertSame(0, PersonalAccessToken::query()->count());
            self::assertNull($app->make(PrincipalContext::class)->principal());
        }, TokenHost::enable(...));
    }

    public function test_verified_login_preserves_only_registered_restrictions(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $app->make(ProblemMappingRegistry::class)->registerRestriction('fixture.account.held', 'fixture::errors.held');
            $app['translator']->addLines(['errors.held' => 'Account access is on hold.'], 'en', 'fixture');
            $gate = $app->make(Gate::class);
            $gate->define('identity-api.login', static fn (ApiAccount $owner): Response => Response::deny('Private policy detail', 'fixture.account.held'));
            $path = '/api/v1/identity/login';

            $held = TokenHost::request($app, 'POST', $path, data: $this->credentials());
            self::assertSame(403, $held->getStatusCode());
            $problem = json_decode($held->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('fixture.account.held', $problem['code']);
            self::assertSame('Account access is on hold.', $problem['title']);
            self::assertNotEmpty($problem['request_id']);
            self::assertNotEmpty($problem['correlation_id']);
            self::assertArrayNotHasKey('access_token', $problem);
            self::assertStringNotContainsString('Private policy detail', $held->getContent());

            $invalid = TokenHost::request($app, 'POST', $path, data: array_replace($this->credentials(), ['password' => 'wrong']));
            $missing = TokenHost::request($app, 'POST', $path, data: array_replace($this->credentials(), ['email' => 'missing@example.test']));
            $gate->define('identity-api.login', static fn (ApiAccount $owner): Response => Response::deny('Private policy detail', 'fixture.private.reason'));
            $unregistered = TokenHost::request($app, 'POST', $path, data: $this->credentials());
            foreach ([$invalid, $missing, $unregistered] as $response) {
                self::assertSame(401, $response->getStatusCode());
                $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('identity.authentication_rejected', $problem['code']);
                self::assertArrayNotHasKey('access_token', $problem);
                self::assertStringNotContainsString('Private policy detail', $response->getContent());
            }
            self::assertSame(0, PersonalAccessToken::query()->count());
        }, TokenHost::enable(...));
    }

    private function credentials(): array
    {
        return TokenHost::CREDENTIALS + ['token_name' => 'mobile'];
    }
}
