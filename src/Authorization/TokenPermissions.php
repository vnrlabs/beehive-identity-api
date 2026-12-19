<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Authorization;

final class TokenPermissions
{
    public const string ISSUE = 'identity-api.token.issue';

    public const string LIST = 'identity-api.token.list';

    public const string REVOKE = 'identity-api.token.revoke';

    public const string REVOKE_ALL = 'identity-api.token.revoke-all';
}
