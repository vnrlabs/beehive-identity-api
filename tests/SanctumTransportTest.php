<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Response as PolicyResponse;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Laravel\Sanctum\PersonalAccessToken;
use VnrLabs\Beehive\IdentityApi\Http\ApiResponses;
use VnrLabs\Beehive\IdentityApi\Http\ApiRoutes;
use VnrLabs\Beehive\IdentityApi\Http\RequireBearer;
use VnrLabs\Beehive\IdentityApi\Http\TokenOperations;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

require_once __DIR__.'/ApiHostTestCase.php';
require_once __DIR__.'/Fixtures/TokenHost.php';
require_once __DIR__.'/Fixtures/ApiHooksFixture.php';

final class SanctumTransportTest extends ApiHostTestCase
{
    public function test_native_transport_issues_an_approved_token_and_authenticates_only_the_actual_bearer(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $tokens = $app->make(TokenOperations::class);
            $router = $app['router'];
            ApiRoutes::group($router, static function () use ($router, $tokens): void {
                $router->get('fixture', static fn (Request $request) => response()->json(['actor' => $request->user()->getAuthIdentifier()]))->middleware(RequireBearer::class);
                $router->post('fixture-logout', static function () use ($tokens) {
                    $tokens->logout();

                    return response()->noContent();
                })->middleware(RequireBearer::class);
            });
            $issued = $tokens->login(TokenHost::CREDENTIALS, 'mobile');
            $stored = PersonalAccessToken::findToken($issued);
            self::assertSame(['read'], $stored->abilities);
            self::assertNotSame($stored->token, $issued);
            $alternate = ApiAccount::query()->findOrFail(21)->createToken('backup', ['read'])->plainTextToken;
            $expired = ApiAccount::query()->findOrFail(21)->createToken('expired', ['read'], Date::now()->subDay())->plainTextToken;
            $app['auth']->guard('web')->setUser(ApiAccount::query()->findOrFail(22));

            foreach ([null, 'invalid', $expired] as $bad) {
                self::assertSame(401, TokenHost::request($app, 'GET', '/api/v1/identity/fixture', $bad)->getStatusCode());
            }
            self::assertSame('{"actor":21}', TokenHost::request($app, 'GET', '/api/v1/identity/fixture', $issued)->getContent());
            self::assertSame(22, $app['auth']->user()->getAuthIdentifier());
            self::assertSame(204, TokenHost::request($app, 'POST', '/api/v1/identity/fixture-logout', $issued)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'GET', '/api/v1/identity/fixture', $issued)->getStatusCode());
            self::assertSame(200, TokenHost::request($app, 'GET', '/api/v1/identity/fixture', $alternate)->getStatusCode());
        }, TokenHost::configure(...));
    }

    public function test_host_denial_issues_nothing_and_limited_bearers_cannot_escalate(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $tokens = $app->make(TokenOperations::class);
            $router = $app['router'];
            ApiRoutes::group($router, static function () use ($router, $tokens): void {
                $router->post('fixture-login', static fn () => ApiResponses::credential($tokens->login(TokenHost::CREDENTIALS, 'mobile'), 200));
                $router->post('fixture-issue', static fn () => ApiResponses::credential($tokens->issue('extra'), 201))->middleware(RequireBearer::class);
            });
            $app->make(Gate::class)->define('identity-api.login', static fn (ApiAccount $owner): PolicyResponse => PolicyResponse::deny());
            self::assertSame(401, TokenHost::request($app, 'POST', '/api/v1/identity/fixture-login')->getStatusCode());
            self::assertSame(0, PersonalAccessToken::query()->count());

            $limited = ApiAccount::query()->findOrFail(21)->createToken('limited', ['read'])->plainTextToken;
            $app['config']->set('identity-api.token_abilities', ['write']);
            self::assertSame(403, TokenHost::request($app, 'POST', '/api/v1/identity/fixture-issue', $limited)->getStatusCode());
            self::assertSame(1, PersonalAccessToken::query()->count());
        }, TokenHost::configure(...));
    }

    public function test_native_write_failure_rolls_back_and_after_observer_failure_does_not(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $tokens = $app->make(TokenOperations::class);
            $failure = new RuntimeException('private fixture exception');
            $app['events']->listen('eloquent.created: '.PersonalAccessToken::class, static fn () => throw $failure);

            try {
                $tokens->login(TokenHost::CREDENTIALS, 'mobile');
                self::fail('Expected the storage observer to throw.');
            } catch (RuntimeException $caught) {
                self::assertSame($failure, $caught);
            }
            self::assertSame(0, PersonalAccessToken::query()->count());
            self::assertSame(['identity.login.before', 'identity.token.issue.before'], array_column($hooks->actions, 0));

            $app['events']->forget('eloquent.created: '.PersonalAccessToken::class);
            $hooks->actions = [];
            $hooks->observe = static function (string $action) use ($failure): void {
                if ($action === 'identity.token.issue.after') {
                    throw $failure;
                }
            };
            try {
                $tokens->login(TokenHost::CREDENTIALS, 'mobile');
                self::fail('Expected the post-issuance observer to throw.');
            } catch (RuntimeException $caught) {
                self::assertSame($failure, $caught);
            }
            self::assertSame(1, PersonalAccessToken::query()->count());
            self::assertNull($app->make(PrincipalContext::class)->principal());
            self::assertSame(['identity.login.before', 'identity.token.issue.before', 'identity.token.issue.after'], array_column($hooks->actions, 0));
        }, TokenHost::configure(...));
    }
}
