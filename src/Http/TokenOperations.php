<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use SensitiveParameter;
use VnrLabs\Beehive\Identity\TokenAuthenticationService;
use VnrLabs\Beehive\IdentityApi\Authorization\TokenPolicies;

/** @internal */
final readonly class TokenOperations
{
    public function __construct(private TokenAuthenticationService $tokens, private Gate $gate) {}

    public function login(#[SensitiveParameter] array $credentials, string $name): string
    {
        return $this->tokens->login(config('identity-api.credential_guard'), $credentials, $name, $this->abilities(),
            fn (Authenticatable $owner, string $name, array $abilities): Response => $this->gate->forUser($owner)->inspect(TokenPolicies::LOGIN, [$name, $abilities]),
        );
    }

    public function logout(): void
    {
        $this->tokens->logout();
    }

    public function issue(string $name): string
    {
        return $this->tokens->issue($name, $this->abilities(), fn (Authenticatable $owner, string $name, array $abilities): Response => array_any(
            $abilities, static fn (string $ability): bool => ! $owner->tokenCan($ability),
        ) ? Response::deny() : $this->gate->forUser($owner)->inspect(TokenPolicies::ISSUE, [$name, $abilities]));
    }

    public function listTokens(): array
    {
        return $this->tokens->listTokens(fn (Authenticatable $owner): Response => $this->gate->forUser($owner)->inspect(TokenPolicies::LIST));
    }

    public function revoke(string $id): void
    {
        $this->tokens->revoke($id, fn (Authenticatable $owner, int|string $id): Response => $this->gate->forUser($owner)->inspect(TokenPolicies::REVOKE, [$id]));
    }

    public function revokeAll(): void
    {
        $this->tokens->revokeAll(fn (Authenticatable $owner): Response => $this->gate->forUser($owner)->inspect(TokenPolicies::REVOKE_ALL));
    }

    /** @return list<string> */
    private function abilities(): array
    {
        $abilities = config('identity-api.token_abilities');
        if (! is_array($abilities) || ! array_is_list($abilities)
            || array_any($abilities, static fn ($ability): bool => ! is_string($ability) || trim($ability) === '')) {
            throw new LogicException('identity-api::errors.invalid_configuration');
        }

        return $abilities;
    }
}
