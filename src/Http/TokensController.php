<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use VnrLabs\Beehive\PlatformFoundation\Http\Controllers\Controller;

final class TokensController extends Controller
{
    public function store(TokenNameRequest $request, TokenOperations $tokens): JsonResponse
    {
        return ApiResponses::credential($tokens->issue($request->validated('token_name')), 201);
    }

    public function index(TokenOperations $tokens): JsonResponse
    {
        return ApiResponses::tokens($tokens->listTokens());
    }

    public function destroy(EmptyBodyRequest $request, TokenOperations $tokens, string $id): Response
    {
        $tokens->revoke($id);

        return response()->noContent();
    }

    public function destroyAll(EmptyBodyRequest $request, TokenOperations $tokens): Response
    {
        $tokens->revokeAll();

        return response()->noContent();
    }
}
