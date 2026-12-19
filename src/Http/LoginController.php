<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Http\JsonResponse;
use VnrLabs\Beehive\PlatformFoundation\Http\Controllers\Controller;

final class LoginController extends Controller
{
    public function __invoke(LoginRequest $request, TokenOperations $tokens): JsonResponse
    {
        $token = $tokens->login($request->safe()->only([LoginIdentifier::field(), 'password']), $request->validated('token_name'));

        return ApiResponses::credential($token, 200);
    }
}
