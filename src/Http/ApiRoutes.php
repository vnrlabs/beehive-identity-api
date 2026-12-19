<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;
use VnrLabs\Beehive\PlatformFoundation\Exceptions\FoundationProblemRendering;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\CorrelateRequest;
use VnrLabs\Beehive\PlatformFoundation\Http\Middleware\ScopePrincipal;
use VnrLabs\Beehive\PlatformFoundation\Logging\CorrelationLogContext;

/** @internal */
final class ApiRoutes
{
    public static function prefix(): string
    {
        $prefix = config('identity-api.prefix');
        if (! is_string($prefix) || ! preg_match('/\A[a-zA-Z0-9_-]+(?:\/[a-zA-Z0-9_-]+)*\z/', $prefix)) {
            throw new LogicException('identity-api::errors.invalid_configuration');
        }

        return $prefix;
    }

    public static function group(Router $router, Closure $routes): void
    {
        $router->prefix(self::prefix())
            ->name('identity-api.v1.')
            ->middleware([CorrelateRequest::class, ScopePrincipal::class])
            ->group($routes);
    }

    public static function renderProblems(Application $app): void
    {
        $prefix = self::prefix();
        $handler = $app->make(ExceptionHandler::class);
        if ($handler instanceof Handler) {
            $isApi = static fn (Request $request): bool => $request->is($prefix, $prefix.'/*');
            FoundationProblemRendering::register(new Exceptions($handler), $isApi);
            $handler->reportable(static function (Throwable $failure) use ($app, $isApi): ?bool {
                if (! $app->bound('request') || ! $isApi($app['request'])) {
                    return null;
                }

                try {
                    $app->make(LoggerInterface::class)->error('identity-api::errors.request_failed', [
                        'exception_type' => $failure::class,
                    ] + $app->make(CorrelationLogContext::class)->identifiers($failure));
                } catch (Throwable) {
                    // Preserve the shared response if reporting fails.
                }

                return false;
            });
        }
    }
}
