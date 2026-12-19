<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Authorization;

use VnrLabs\Beehive\PlatformContracts\PermissionContributor;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;

final readonly class TokenPermissionContributor implements PermissionContributor
{
    public function __construct(private PermissionDefinitionFactory $factory) {}

    public function permissions(): iterable
    {
        $group = 'identity-api::permissions.group';

        yield $this->factory->fromAbilityKey(TokenPermissions::ISSUE, 'identity-api::permissions.issue', $group);
        yield $this->factory->fromAbilityKey(TokenPermissions::LIST, 'identity-api::permissions.list', $group);
        yield $this->factory->fromAbilityKey(TokenPermissions::REVOKE, 'identity-api::permissions.revoke', $group);
        yield $this->factory->fromAbilityKey(TokenPermissions::REVOKE_ALL, 'identity-api::permissions.revoke_all', $group);
    }
}
