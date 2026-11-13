<?php

namespace App\Http\Requests\Api\V1;

/**
 * Validates PUT /api/v1/users/{user}: every field is required again. The e-mail must be unique except for the
 * account being replaced, so keeping the same address is allowed.
 */
class ReplaceUserRequest extends BaseUserRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->attributeRules('required');
    }
}
