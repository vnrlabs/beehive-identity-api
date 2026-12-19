<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Laravel\Sanctum\PersonalAccessToken;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

require_once __DIR__.'/ApiHostTestCase.php';
require_once __DIR__.'/Fixtures/TokenHost.php';
require_once __DIR__.'/Fixtures/ApiHooksFixture.php';

final class ApiLogoutTest extends ApiHostTestCase
{
    public function test_logout_rejects_a_body_and_revokes_only_the_presented_bearer(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $owner = ApiAccount::query()->findOrFail(21);
            $current = $owner->createToken('current');
            $other = $owner->createToken('backup');
            $app['auth']->guard('web')->setUser(ApiAccount::query()->findOrFail(22));
            $path = '/api/v1/identity/logout';

            $bad = TokenHost::request($app, 'POST', $path, $current->plainTextToken, ['token_id' => $other->accessToken->getKey()]);
            self::assertSame(422, $bad->getStatusCode());
            self::assertSame(2, $owner->tokens()->count());
            self::assertSame([], $hooks->actions);

            $response = TokenHost::request($app, 'POST', $path.'?token_id='.$other->accessToken->getKey(), $current->plainTextToken);
            self::assertSame(204, $response->getStatusCode());
            self::assertSame('', $response->getContent());
            self::assertNull($app->make(PrincipalContext::class)->principal());
            self::assertSame([
                'identity.logout.before', 'identity.token.revoke.before', 'identity.token.revoke.after', 'identity.logout.after',
            ], array_column($hooks->actions, 0));
            self::assertSame('current', $hooks->actions[1][1]['scope']);
            self::assertSame(1, $hooks->actions[2][1]['revokedCount']);

            self::assertSame(401, TokenHost::request($app, 'POST', $path, $current->plainTextToken)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'POST', $path)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'GET', '/api/v1/identity/me', $current->plainTextToken)->getStatusCode());
            self::assertSame(200, TokenHost::request($app, 'GET', '/api/v1/identity/me', $other->plainTextToken)->getStatusCode());
            self::assertSame(22, $app['auth']->guard('web')->user()->getAuthIdentifier());
        }, TokenHost::enable(...));
    }

    public function test_failed_revocation_returns_a_safe_error_and_clears_principal_without_success(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $token = ApiAccount::query()->findOrFail(21)->createToken('current')->plainTextToken;
            $app['db']->connection()->beforeExecuting(static function (string $sql): void {
                if (str_starts_with(strtolower($sql), 'delete')) {
                    throw new RuntimeException('private delete detail');
                }
            });
            $response = TokenHost::request($app, 'POST', '/api/v1/identity/logout', $token);
            self::assertSame(500, $response->getStatusCode());
            self::assertStringNotContainsString('private delete detail', $response->getContent());
            self::assertNotNull(PersonalAccessToken::findToken($token));
            self::assertNull($app->make(PrincipalContext::class)->principal());
            self::assertSame(['identity.logout.before', 'identity.token.revoke.before'], array_column($hooks->actions, 0));
        }, TokenHost::enable(...));
    }
}
