<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;

/** @internal */
final class ApiRateLimits
{
    public static function register(): void
    {
        RateLimiter::for('identity-api.login', static function (Request $request): array {
            $identifier = LoginIdentifier::payload($request)[LoginIdentifier::field()] ?? null;
            $normalized = is_string($identifier) && strlen($identifier) <= 1024 ? LoginIdentifier::normalize($identifier) : '';
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(self::threshold('login_per_ip'))->by('ip:'.$ip),
                Limit::perMinute(self::threshold('login'))->by('credential:'.hash('sha256', serialize([$normalized, $ip]))),
            ];
        });
        RateLimiter::for('identity-api.token_issue', static fn (): Limit => self::authenticated('token_issue'));
        RateLimiter::for('identity-api.authenticated', static fn (): Limit => self::authenticated('authenticated'));
    }

    private static function threshold(string $name): int
    {
        $limit = config('identity-api.rate_limits.'.$name);
        if (! is_int($limit) || $limit <= 0) {
            throw new LogicException('identity-api::errors.invalid_configuration');
        }

        return $limit;
    }

    private static function authenticated(string $name): Limit
    {
        $principal = app(PrincipalContext::class)->principal() ?? throw new UnauthorizedHttpException('Bearer');
        $actorKey = hash('sha256', serialize([$principal->actor->type, $principal->actor->id]));

        return Limit::perMinute(self::threshold($name))->by($actorKey);
    }
}
