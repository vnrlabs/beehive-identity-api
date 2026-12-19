<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Http\JsonResponse;
use LogicException;
use SensitiveParameter;
use VnrLabs\Beehive\PlatformContracts\PrincipalUser;

/** @internal */
final class ApiResponses
{
    public static function credential(#[SensitiveParameter] string $token, int $status): JsonResponse
    {
        return new JsonResponse(['access_token' => $token, 'token_type' => 'Bearer'], $status, ['Cache-Control' => 'no-store']);
    }

    public static function principal(PrincipalUser $principal, array $extensions = []): JsonResponse
    {
        $allow = config('identity-api.public_claims', []);
        if (! is_array($allow) || ! array_is_list($allow)) {
            throw new LogicException('identity-api::errors.invalid_configuration');
        }

        $claims = [];
        $seen = [];
        foreach ($allow as $name) {
            if (! is_string($name) || $name === '') {
                throw new LogicException('identity-api::errors.invalid_configuration');
            }
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            foreach ($principal->claims($name) as $claim) {
                $claims[] = ['name' => $claim->name, 'value' => $claim->value, 'source' => $claim->source];
            }
        }

        return new JsonResponse([
            'actor' => ['type' => $principal->actor->type, 'id' => $principal->actor->id],
            'scheme' => $principal->scheme,
            'issuer' => $principal->issuer,
            'subject' => $principal->subject,
            'claims' => $claims,
            'extensions' => (object) $extensions,
        ]);
    }

    public static function tokens(array $tokens): JsonResponse
    {
        return new JsonResponse(array_map(static fn (array $token): array => [
            'id' => $token['id'],
            'name' => $token['name'],
            'abilities' => $token['abilities'],
            'created_at' => $token['createdAt'],
            'last_used_at' => $token['lastUsedAt'],
            'expires_at' => $token['expiresAt'],
        ], $tokens));
    }
}
