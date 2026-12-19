<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use Laravel\Sanctum\PersonalAccessToken;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\ProblemMappingRegistry;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

require_once __DIR__.'/ApiHostTestCase.php';
require_once __DIR__.'/Fixtures/TokenHost.php';
require_once __DIR__.'/Fixtures/ApiHooksFixture.php';

final class ApiOwnedTokensTest extends ApiHostTestCase
{
    public function test_ownership_metadata_host_abilities_and_revocation_through_the_complete_rest_routes(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $owner = ApiAccount::query()->findOrFail(21);
            $current = $owner->createToken('current', ['read']);
            $other = ApiAccount::query()->findOrFail(22)->createToken('foreign', ['read']);
            $bearer = $current->plainTextToken;
            $url = '/api/v1/identity/tokens';

            $issued = TokenHost::request($app, 'POST', $url, $bearer, ['token_name' => 'extra', 'abilities' => ['*'], 'expires_at' => '2099-01-01']);
            self::assertSame(201, $issued->getStatusCode());
            self::assertTrue($issued->headers->hasCacheControlDirective('no-store'));
            $body = json_decode($issued->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['access_token', 'token_type'], array_keys($body));
            self::assertSame('Bearer', $body['token_type']);
            $extra = PersonalAccessToken::findToken($body['access_token']);
            self::assertSame(['read'], $extra->abilities);
            self::assertNull($extra->expires_at);
            self::assertSame(21, $extra->tokenable_id);

            $response = TokenHost::request($app, 'GET', $url, $bearer);
            self::assertSame(200, $response->getStatusCode());
            $list = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['current', 'extra'], array_column($list, 'name'));
            self::assertSame(['id', 'name', 'abilities', 'created_at', 'last_used_at', 'expires_at'], array_keys($list[0]));
            self::assertStringNotContainsString($extra->token, $response->getContent());
            self::assertStringNotContainsString($body['access_token'], $response->getContent());
            self::assertSame(403, TokenHost::request($app, 'DELETE', $url.'/'.$other->accessToken->getKey(), $bearer)->getStatusCode());
            self::assertSame(204, TokenHost::request($app, 'DELETE', $url.'/'.$extra->getKey(), $bearer)->getStatusCode());
            self::assertNull(PersonalAccessToken::findToken($body['access_token']));
            self::assertSame(204, TokenHost::request($app, 'DELETE', $url, $bearer)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'GET', $url, $bearer)->getStatusCode());
            self::assertSame(200, TokenHost::request($app, 'GET', $url, $other->plainTextToken)->getStatusCode());

            self::assertSame([
                'identity.token.issue.before', 'identity.token.issue.after', 'identity.token.revoke.before',
                'identity.token.revoke.after', 'identity.token.revoke.before', 'identity.token.revoke.after',
            ], array_column($hooks->actions, 0));
            self::assertSame(['specific', 'all'], [$hooks->actions[3][1]['scope'], $hooks->actions[5][1]['scope']]);
            self::assertSame(1, $hooks->actions[5][1]['revokedCount']);
        }, TokenHost::enable(...));
    }

    public function test_denied_management_and_ability_escalation_leave_storage_untouched(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $token = ApiAccount::query()->findOrFail(21)->createToken('limited', ['read']);
            $url = '/api/v1/identity/tokens';
            $app['config']->set('identity-api.token_abilities', ['write']);
            self::assertSame(403, TokenHost::request($app, 'POST', $url, $token->plainTextToken, ['token_name' => 'escalated'])->getStatusCode());

            $app->make(ProblemMappingRegistry::class)->registerRestriction('fixture.token.held', 'fixture::errors.held');
            $app['translator']->addLines(['errors.held' => 'Token operations are on hold.'], 'en', 'fixture');
            foreach (['issue', 'list', 'revoke', 'revoke-all'] as $ability) {
                $app->make(Gate::class)->define('identity-api.tokens.'.$ability, static fn (ApiAccount $owner): Response => Response::deny('Private policy detail', 'fixture.token.held'));
            }
            $app['config']->set('identity-api.token_abilities', ['read']);
            foreach ([
                ['POST', $url, ['token_name' => 'denied']], ['GET', $url, []],
                ['DELETE', $url.'/'.$token->accessToken->getKey(), []], ['DELETE', $url, []],
            ] as [$method, $path, $payload]) {
                $response = TokenHost::request($app, $method, $path, $token->plainTextToken, $payload);
                self::assertSame(403, $response->getStatusCode());
                $problem = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame('fixture.token.held', $problem['code']);
                self::assertSame('Token operations are on hold.', $problem['title']);
                self::assertNotEmpty($problem['request_id']);
                self::assertNotEmpty($problem['correlation_id']);
                self::assertArrayNotHasKey('access_token', $problem);
                self::assertStringNotContainsString('Private policy detail', $response->getContent());
                self::assertStringNotContainsString($token->plainTextToken, $response->getContent());
            }
            self::assertNotNull(PersonalAccessToken::findToken($token->plainTextToken));
            self::assertSame(1, PersonalAccessToken::query()->count());
            self::assertSame([], $hooks->actions);
        }, TokenHost::enable(...));
    }
}
