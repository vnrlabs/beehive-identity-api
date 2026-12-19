<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use LogicException;

final class LoginRequest extends TokenNameRequest
{
    public function validationData(): array
    {
        $data = parent::validationData();
        $field = LoginIdentifier::field();
        if (is_string($data[$field] ?? null) && strlen($data[$field]) <= 1024) {
            $data[$field] = LoginIdentifier::normalize($data[$field]);
        }

        return $data;
    }

    public function rules(): array
    {
        $field = LoginIdentifier::field();
        $extras = config('identity-api.login_identifier_rules') ?? ($field === 'email' ? ['email'] : []);
        if (! is_array($extras) || ! array_is_list($extras)) {
            throw new LogicException('identity-api::errors.invalid_configuration');
        }

        return parent::rules() + [
            $field => ['required', 'string', 'max:255', ...$extras],
            'password' => ['required', 'string', 'max:4096'],
        ];
    }
}
