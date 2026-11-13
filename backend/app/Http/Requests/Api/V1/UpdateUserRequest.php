<?php

namespace App\Http\Requests\Api\V1;

/**
 * Validates PATCH /api/v1/users/{user}: every rule is "sometimes", so only the fields sent are checked.
 */
class UpdateUserRequest extends BaseUserRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->attributeRules('sometimes');
    }
}
