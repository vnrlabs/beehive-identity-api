<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\RequestGuard;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/** @internal */
final readonly class RequireBearer
{
    public function __construct(private AuthManager $auth) {}

    public static function guardName(): string
    {
        $guard = config('identity.sanctum_guard');
        if (! is_string($guard) || $guard === '' || $guard === '0' || config("auth.guards.{$guard}.driver") !== 'sanctum') {
            throw new LogicException('identity-api::errors.invalid_configuration');
        }

        return $guard;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $name = self::guardName();
        $guard = $this->auth->guard($name);
        if (! $guard instanceof RequestGuard) {
            throw new LogicException('identity-api::errors.invalid_configuration');
        }
        $guard->forgetUser();
        if (! $request->bearerToken()) {
            throw new UnauthorizedHttpException('Bearer');
        }

        // Sanctum can still use its native session-first guard on other routes.
        // Here its session lookup always returns a guest, so it verifies the bearer.
        $noSessions = new class(new RequestGuard(static fn () => null, $request)) implements Factory
        {
            public function __construct(private readonly RequestGuard $guest) {}

            public function guard($name = null): RequestGuard
            {
                return $this->guest;
            }

            public function shouldUse($name): void {}
        };
        $verify = new BearerSanctumGuard(
            $noSessions, config('sanctum.expiration'), config("auth.guards.{$name}.provider"),
            config('sanctum.last_used_at', true),
        );
        $identity = $verify($request);
        if ($identity === null || ! $identity->currentAccessToken() instanceof PersonalAccessToken) {
            throw new UnauthorizedHttpException('Bearer');
        }

        $previous = $this->auth->getDefaultDriver();
        $resolver = $this->auth->userResolver();
        $guard->setUser($identity);
        $this->auth->shouldUse($name);
        $this->auth->resolveUsersUsing(static function ($selected = null) use ($name, $guard, $resolver) {
            if ($selected === null || $selected === $name) {
                return $guard->hasUser() ? $guard->user() : null;
            }

            return $resolver($selected);
        });
        try {
            return $next($request);
        } finally {
            $guard->forgetUser();
            $this->auth->shouldUse($previous);
            $this->auth->resolveUsersUsing($resolver);
        }
    }
}
