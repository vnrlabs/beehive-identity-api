<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use LogicException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use VnrLabs\Beehive\PlatformContracts\PrincipalContext;
use VnrLabs\Beehive\PlatformFoundation\Http\Controllers\Controller;
use VnrLabs\Beehive\PlatformHookContracts\HookArguments;
use VnrLabs\Beehive\PlatformHookContracts\HookDispatcher;

final class MeController extends Controller
{
    public function __invoke(PrincipalContext $context, Container $container): JsonResponse
    {
        $principal = $context->principal() ?? throw new UnauthorizedHttpException('Bearer');
        $extensions = $container->bound(HookDispatcher::class) ? $container->make(HookDispatcher::class)->applyFilters(
            'identity-api.me.response', [], new HookArguments(['principal' => $principal]),
        ) : [];
        if (! is_array($extensions)) {
            throw new LogicException('identity-api::errors.invalid_extensions');
        }
        foreach ($extensions as $key => $value) {
            if (! is_string($key) || ! preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*(?:\.[a-zA-Z0-9_-]+)+\z/', $key) || ! $this->isJsonValue($value)) {
                throw new LogicException('identity-api::errors.invalid_extensions');
            }
        }

        return ApiResponses::principal($principal, $extensions);
    }

    private function isJsonValue(mixed $value, int $depth = 0): bool
    {
        if ($depth > 32) {
            return false;
        }
        if (is_array($value) || (is_object($value) && $value::class === stdClass::class)) {
            foreach ($value as $child) {
                if (! $this->isJsonValue($child, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        return $value === null || is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value));
    }
}
