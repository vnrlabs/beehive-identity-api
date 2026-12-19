<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use VnrLabs\Beehive\IdentityApi\Http\ApiResponses;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\PrincipalClaim;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;

require_once __DIR__.'/ApiHostTestCase.php';

final class ApiResponsesTest extends ApiHostTestCase
{
    public function test_exact_explicit_projections_exclude_unapproved_claims_and_token_fields(): void
    {
        $this->inHost(function (Application $app): void {
            $principal = new PrincipalUser(new ActorReference('user', '42'), 'sanctum', 'fixture', '42', [
                new PrincipalClaim('fixture.color', 'teal', 'fixture'),
                new PrincipalClaim('fixture.color', true, 'other'),
                new PrincipalClaim('private.token', 'fixture-secret', 'fixture'),
            ]);
            $base = ['actor' => ['type' => 'user', 'id' => '42'], 'scheme' => 'sanctum', 'issuer' => 'fixture', 'subject' => '42', 'claims' => [], 'extensions' => []];
            $response = ApiResponses::principal($principal);
            self::assertSame($base, $response->getData(true));
            self::assertStringContainsString('"extensions":{}', $response->getContent());

            $app['config']->set('identity-api.public_claims', ['fixture.color', 'fixture.color']);
            $base['claims'] = [
                ['name' => 'fixture.color', 'value' => 'teal', 'source' => 'fixture'],
                ['name' => 'fixture.color', 'value' => true, 'source' => 'other'],
            ];
            self::assertSame($base, ApiResponses::principal($principal)->getData(true));

            $metadata = ApiResponses::tokens([[
                'id' => 3, 'name' => 'client', 'abilities' => ['read'], 'createdAt' => '2026-12-10T00:00:00.000000Z',
                'lastUsedAt' => null, 'expiresAt' => null, 'token' => 'fixture-secret', 'remember_token' => 'never',
            ]]);
            self::assertSame([[
                'id' => 3, 'name' => 'client', 'abilities' => ['read'], 'created_at' => '2026-12-10T00:00:00.000000Z',
                'last_used_at' => null, 'expires_at' => null,
            ]], $metadata->getData(true));
        });
    }

    public function test_credential_responses_are_no_store_and_do_not_include_secrets_in_headers(): void
    {
        foreach ([200, 201] as $status) {
            $response = ApiResponses::credential('synthetic-new-token', $status);
            self::assertSame($status, $response->getStatusCode());
            self::assertSame(['access_token' => 'synthetic-new-token', 'token_type' => 'Bearer'], $response->getData(true));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertStringNotContainsString('synthetic-new-token', (string) $response->headers);
        }
    }
}
