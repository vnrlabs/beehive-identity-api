<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Authorization;

/** Host-defined Gate callbacks. Grant catalogues must reserve these names. */
final class TokenPolicies
{
    public const string LOGIN = 'identity-api.login';

    public const string ISSUE = 'identity-api.tokens.issue';

    public const string LIST = 'identity-api.tokens.list';

    public const string REVOKE = 'identity-api.tokens.revoke';

    public const string REVOKE_ALL = 'identity-api.tokens.revoke-all';
}
