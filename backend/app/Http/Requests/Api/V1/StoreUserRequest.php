<?php

namespace App\Http\Requests\Api\V1;

/**
 * Validates POST /api/v1/users: every field is required, and the e-mail must not be registered yet.
 */
class StoreUserRequest extends BaseUserRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->attributeRules('required');
    }
}
