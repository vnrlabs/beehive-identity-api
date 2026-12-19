<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\IdentityApi\Http;

use Illuminate\Foundation\Http\FormRequest;

final class EmptyBodyRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->getContent() === '' ? [] : ['_request' => true];
    }

    public function rules(): array
    {
        return ['_request' => ['missing']];
    }
}
