<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use VnrLabs\Beehive\Identity\Http\Middleware\PublishPrincipal;

/** Verified bearer, then Identity's trusted principal, before policies and handlers. */
final readonly class ApiPrincipal
{
    public function __construct(private RequireBearer $bearer, private PublishPrincipal $principal) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->bearer->handle($request, fn (Request $request): Response => $this->principal->handle(
            $request, $next, RequireBearer::guardName(),
        ));
    }
}
