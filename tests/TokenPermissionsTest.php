<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use Laravel\Sanctum\PersonalAccessToken;
use VnrLabs\Beehive\IdentityApi\Authorization\TokenPermissions;
use VnrLabs\Beehive\IdentityApi\Authorization\TokenPolicies;
use VnrLabs\Beehive\PlatformContracts\PermissionCatalog;
use VnrLabs\Beehive\PlatformContracts\PermissionContributor;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\ProblemMappingRegistry;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

require_once __DIR__.'/ApiHostTestCase.php';
require_once __DIR__.'/Fixtures/TokenHost.php';
require_once __DIR__.'/Fixtures/ApiHooksFixture.php';

final class TokenPermissionsTest extends ApiHostTestCase
{
    public function test_token_grants_are_discoverable_and_translate_without_a_role_package(): void
    {
        $this->inHost(function (Application $app): void {
            $contributors = iterator_to_array($app->tagged('beehive.permissions'), false);
            self::assertCount(1, $contributors);
            self::assertInstanceOf(PermissionContributor::class, $contributors[0]);
            $catalogue = $app->make(PermissionCatalog::class);
            $definitions = array_values($catalogue->discover());
            self::assertEquals([...$contributors[0]->permissions()], $definitions);
            self::assertSame([], $catalogue->auditReadPermissions());
            self::assertSame([
                'identity-api.token.issue',
                'identity-api.token.list',
                'identity-api.token.revoke',
                'identity-api.token.revoke-all',
            ], array_column($definitions, 'abilityKey'));
            self::assertSame([
                'Issue personal access tokens',
                'List owned personal access tokens',
                'Revoke an owned personal access token',
                'Revoke all owned personal access tokens',
            ], array_map(static fn ($definition) => $app['translator']->get($definition->translationKey), $definitions));
            foreach ($definitions as $definition) {
                self::assertSame('Personal access tokens', $app['translator']->get($definition->groupKey));
                self::assertSame('vnrlabs/identity-api', $definition->packageName);
                self::assertFalse($definition->isAuditRead);
            }
            self::assertFalse(InstalledVersions::isInstalled('spatie/laravel-permission'));
            self::assertFalse(InstalledVersions::isInstalled('vnrlabs/access-control'));
            self::assertFalse(InstalledVersions::isInstalled('vnrlabs/platform-audit-database'));
        });
    }

    public function test_role_grants_do_not_replace_host_policy_ownership_or_bearer_restrictions(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $owner = ApiAccount::query()->findOrFail(21);
            $foreign = ApiAccount::query()->findOrFail(22)->createToken('foreign', ['read']);
            $current = $owner->createToken('current', ['read']);
            $gate = $app->make(Gate::class);
            $grants = [TokenPermissions::ISSUE, TokenPermissions::LIST, TokenPermissions::REVOKE, TokenPermissions::REVOKE_ALL];
            $gate->before(static fn (ApiAccount $actor, string $ability): ?bool => $actor->getKey() === 21 && in_array($ability, $grants, true) ? true : null);

            $app->make(ProblemMappingRegistry::class)->registerRestriction('fixture.token.name_blocked', 'fixture::errors.name_blocked');
            $app['translator']->addLines(['errors.name_blocked' => 'Choose a different token name.'], 'en', 'fixture');
            $gate->define(TokenPolicies::ISSUE, static function (ApiAccount $actor, string $name) use ($gate): Response {
                $grant = $gate->forUser($actor)->inspect(TokenPermissions::ISSUE);

                return $grant->allowed() && $name !== 'allowed'
                    ? Response::deny(null, 'fixture.token.name_blocked')
                    : $grant;
            });
            $gate->define(TokenPolicies::LIST, static fn (ApiAccount $actor): Response => $gate->forUser($actor)->inspect(TokenPermissions::LIST));
            $gate->define(TokenPolicies::REVOKE, static fn (ApiAccount $actor, int|string $id): Response => $gate->forUser($actor)->inspect(TokenPermissions::REVOKE));
            $gate->define(TokenPolicies::REVOKE_ALL, static fn (ApiAccount $actor): Response => $actor->email === 'team-admin@example.test'
                ? $gate->forUser($actor)->inspect(TokenPermissions::REVOKE_ALL)
                : Response::deny());
            $gate->define(TokenPolicies::LOGIN, static fn (ApiAccount $actor, string $name, array $abilities): Response => Response::deny());

            $path = '/api/v1/identity/tokens';
            $blocked = TokenHost::request($app, 'POST', $path, $current->plainTextToken, ['token_name' => 'blocked']);
            self::assertSame(403, $blocked->getStatusCode());
            self::assertSame('fixture.token.name_blocked', json_decode($blocked->getContent(), true, flags: JSON_THROW_ON_ERROR)['code']);
            self::assertSame(403, TokenHost::request($app, 'GET', $path, $foreign->plainTextToken)->getStatusCode());
            self::assertSame(403, TokenHost::request($app, 'DELETE', $path, $current->plainTextToken)->getStatusCode());
            self::assertSame(401, TokenHost::request($app, 'POST', '/api/v1/identity/login', data: TokenHost::CREDENTIALS + ['token_name' => 'allowed'])->getStatusCode());
            self::assertSame(1, $owner->tokens()->count());
            self::assertSame(['identity.login.before', 'identity.login.failed'], array_column($hooks->actions, 0));

            $app['config']->set('identity-api.token_abilities', ['write']);
            self::assertSame(403, TokenHost::request($app, 'POST', $path, $current->plainTextToken, ['token_name' => 'allowed'])->getStatusCode());
            $app['config']->set('identity-api.token_abilities', ['read']);
            $response = TokenHost::request($app, 'POST', $path, $current->plainTextToken, ['token_name' => 'allowed']);
            self::assertSame(201, $response->getStatusCode());
            $issued = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['access_token'];
            $list = TokenHost::request($app, 'GET', $path, $current->plainTextToken);
            self::assertSame(200, $list->getStatusCode());
            self::assertSame(['current', 'allowed'], array_column(json_decode($list->getContent(), true, flags: JSON_THROW_ON_ERROR), 'name'));
            self::assertStringNotContainsString($issued, $list->getContent());

            self::assertSame(403, TokenHost::request($app, 'DELETE', $path.'/'.$foreign->accessToken->getKey(), $current->plainTextToken)->getStatusCode());
            self::assertNotNull(PersonalAccessToken::findToken($foreign->plainTextToken));
            self::assertSame(200, TokenHost::request($app, 'GET', '/api/v1/identity/me', $current->plainTextToken)->getStatusCode());
            self::assertSame(204, TokenHost::request($app, 'POST', '/api/v1/identity/logout', $current->plainTextToken)->getStatusCode());
            self::assertNull(PersonalAccessToken::findToken($current->plainTextToken));
            self::assertNotNull(PersonalAccessToken::findToken($issued));
            self::assertSame([
                'identity.login.before', 'identity.login.failed',
                'identity.token.issue.before', 'identity.token.issue.after',
                'identity.logout.before', 'identity.token.revoke.before', 'identity.token.revoke.after', 'identity.logout.after',
            ], array_column($hooks->actions, 0));
            self::assertStringNotContainsString($issued, serialize($hooks->actions));
        }, TokenHost::enable(...));
    }
}
