<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Http\Response;
use VnrLabs\Beehive\PlatformFoundation\Http\Controllers\Controller;

final class LogoutController extends Controller
{
    public function __invoke(EmptyBodyRequest $request, TokenOperations $tokens): Response
    {
        $tokens->logout();

        return response()->noContent();
    }
}
