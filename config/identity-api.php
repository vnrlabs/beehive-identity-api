<?php

declare(strict_types=1);

return [
    'enabled' => false,
    'prefix' => 'api/v1/identity',
    'public_claims' => [],
    'credential_guard' => 'web',
    'token_abilities' => [],
    'login_field' => 'email',
    'login_normalizer' => null,
    'rate_limits' => [
        'login' => 5,
        'login_per_ip' => 30,
        'token_issue' => 10,
        'authenticated' => 60,
    ],
];
