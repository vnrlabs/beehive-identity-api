<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Date;
use Laravel\Sanctum\PersonalAccessToken;
use VnrLabs\Beehive\PlatformContracts\PrincipalClaim;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

require_once __DIR__.'/ApiHostTestCase.php';
require_once __DIR__.'/Fixtures/TokenHost.php';
require_once __DIR__.'/Fixtures/ApiHooksFixture.php';

final class MeEndpointTest extends ApiHostTestCase
{
    public function test_me_projects_only_the_actual_principal_and_authorized_extensions(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            $app['auth']->guard('web')->setUser(ApiAccount::query()->findOrFail(22));
            $bearer = ApiAccount::query()->findOrFail(21)->createToken('fixture')->plainTextToken;

            $response = TokenHost::request($app, 'GET', '/api/v1/identity/me?owner_id=22&claim=secret', $bearer);
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('"extensions":{}', $response->getContent());
            $base = [
                'actor' => ['type' => 'user', 'id' => '21'], 'scheme' => 'sanctum', 'issuer' => 'http://localhost',
                'subject' => '21', 'claims' => [], 'extensions' => [],
            ];
            self::assertSame($base, json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));

            $hooks->filters['identity.principal.enrich'][] = static fn (PrincipalUser $principal): PrincipalUser => $principal->withEnrichment('fixture', [
                new PrincipalClaim('fixture.region', 'north', 'fixture'),
                new PrincipalClaim('fixture.region', 'south', 'fixture'),
                new PrincipalClaim('fixture.hidden', 'private attribute', 'fixture'),
            ]);
            $hooks->filters['identity-api.me.response'] = [
                static function (array $extensions, HookArguments $arguments): array {
                    self::assertSame(['principal'], array_keys($arguments->all()));

                    return ['fixture.badge' => ['id' => $arguments->get('principal')->subject]];
                },
                static fn (array $extensions): array => $extensions + ['fixture.active' => true],
            ];
            $app['config']->set('identity-api.public_claims', ['fixture.region']);
            $app->forgetScopedInstances();
            $resolved = TokenHost::request($app, 'GET', '/api/v1/identity/me?public_claims=fixture.hidden', $bearer);
            $base['claims'] = [
                ['name' => 'fixture.region', 'value' => 'north', 'source' => 'fixture'],
                ['name' => 'fixture.region', 'value' => 'south', 'source' => 'fixture'],
            ];
            $base['extensions'] = ['fixture.badge' => ['id' => '21'], 'fixture.active' => true];
            self::assertSame($base, json_decode($resolved->getContent(), true, flags: JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('private attribute', $resolved->getContent());
        }, TokenHost::enable(...));
    }

    public function test_invalid_extensions_are_safe_failures_and_invalid_tokens_never_return_identity(): void
    {
        $this->inHost(function (Application $app): void {
            TokenHost::install($app);
            $owner = ApiAccount::query()->findOrFail(21);
            $bearer = $owner->createToken('fixture')->plainTextToken;
            $expired = $owner->createToken('expired', ['read'], Date::now()->subDay())->plainTextToken;
            $hooks = new ApiHooksFixture;
            $app->instance(HookDispatcher::class, $hooks);
            foreach ([null, ['actor' => ['id' => '22']], ['fixture.model' => $owner], ['fixture.number' => INF]] as $invalid) {
                $hooks->filters['identity-api.me.response'] = [static fn () => $invalid];
                $result = TokenHost::request($app, 'GET', '/api/v1/identity/me', $bearer);
                self::assertSame(500, $result->getStatusCode());
                self::assertStringContainsString('server.error', $result->getContent());
                self::assertStringNotContainsString('"actor"', $result->getContent());
            }
            $hooks->filters['identity-api.me.response'] = [static fn () => throw new RuntimeException('private filter detail')];
            self::assertStringNotContainsString('private filter detail', TokenHost::request($app, 'GET', '/api/v1/identity/me', $bearer)->getContent());
            PersonalAccessToken::findToken($bearer)->delete();
            foreach ([null, $expired, $bearer] as $invalid) {
                $result = TokenHost::request($app, 'GET', '/api/v1/identity/me', $invalid);
                self::assertSame(401, $result->getStatusCode());
                self::assertNotNull($result->headers->get('X-Request-ID'));
                self::assertStringNotContainsString('"subject"', $result->getContent());
            }
        }, TokenHost::enable(...));
    }
}
