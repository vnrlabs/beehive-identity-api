<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Http\Request;
use Laravel\Sanctum\Guard;

/** @internal */
final class BearerSanctumGuard extends Guard
{
    protected function getTokenFromRequest(Request $request): ?string
    {
        $token = parent::getTokenFromRequest($request);

        return $token === $request->bearerToken() ? $token : null;
    }
}
