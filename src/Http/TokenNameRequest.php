<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Foundation\Http\FormRequest;

class TokenNameRequest extends FormRequest
{
    public function validationData(): array
    {
        return LoginIdentifier::payload($this);
    }

    public function rules(): array
    {
        return ['token_name' => ['required', 'string', 'max:128']];
    }
}
