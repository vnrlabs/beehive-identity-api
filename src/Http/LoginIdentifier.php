<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Http\Request;
use LogicException;
use SensitiveParameter;

/** @internal */
final class LoginIdentifier
{
    public static function field(): string
    {
        $field = config('identity-api.login_field');
        if (! is_string($field) || ! preg_match('/\A[a-zA-Z][a-zA-Z0-9_]*\z/', $field)
            || str_contains(strtolower($field), 'password') || $field === 'token_name') {
            throw new LogicException('identity-api::errors.invalid_configuration');
        }

        return $field;
    }

    public static function payload(Request $request): array
    {
        return $request->isJson() ? $request->json()->all() : $request->request->all();
    }

    public static function normalize(#[SensitiveParameter] string $identifier): string
    {
        $class = config('identity-api.login_normalizer');
        if ($class !== null) {
            $normalizer = is_string($class) ? app($class) : null;
            if (! is_callable($normalizer) || ! is_string($value = $normalizer($identifier))) {
                throw new LogicException('identity-api::errors.invalid_configuration');
            }

            return $value;
        }

        $value = trim($identifier);

        return self::field() === 'email' ? mb_strtolower($value) : $value;
    }
}
