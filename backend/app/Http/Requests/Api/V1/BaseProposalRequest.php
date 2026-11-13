<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Role;
use App\Models\User;
use App\Services\Gad\ProposalSubmission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Shared by every proposal write request (store, replace, update). Request bodies use the same JSON:API shape as
 * the responses (data.attributes..., data.relationships...); a document upload is sent as multipart form data,
 * e.g. the field "data[attributes][title]" plus a "file" field.
 */
abstract class BaseProposalRequest extends FormRequest
{
    /**
     * The JSON paths of the request body => the proposals table columns. Only fields that were sent are returned,
     * which is what makes PATCH (partial update) work.
     *
     * @return array<string, mixed>
     */
    public function mappedAttributes(): array
    {
        $attributeMap = [
            'data.attributes.title' => 'title',
            'data.attributes.budget' => 'budget',
            'data.relationships.office.data.id' => 'office_id',
        ];

        $attributes = [];
        foreach ($attributeMap as $key => $column) {
            if ($this->has($key)) {
                $attributes[$column] = $this->input($key);
            }
        }

        if (isset($attributes['budget'])) {
            $attributes['budget'] = round((float) $attributes['budget'], 2);
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    protected function attributeRules(string $presence): array
    {
        return [
            'data' => ['required', 'array'],
            'data.attributes' => [$presence, 'array'],
            'data.attributes.title' => [$presence, 'string', 'max:255'],
            'data.attributes.budget' => [$presence, 'numeric', 'min:0', 'max:'.ProposalSubmission::MAX_BUDGET],
            'data.relationships.office.data.id' => [$presence, 'integer', Rule::exists('offices', 'id')->where('is_active', true)],
        ];
    }

    /**
     * Only an approved proponent (sender) account can own a proposal.
     */
    protected function activeProponent(): Exists
    {
        return Rule::exists('users', 'id')->where('role', Role::Sender->value)->where('is_active', true);
    }

    /**
     * The proponent named in the body, or the signed-in user when none is named.
     */
    public function proponent(): User
    {
        $id = $this->input('data.relationships.proponent.data.id');

        return $id !== null ? User::findOrFail($id) : $this->user();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.mimes' => ProposalSubmission::fileTypeMessage(),
            'data.relationships.office.data.id.exists' => 'The data.relationships.office.data.id must be an active college or office.',
            'data.relationships.proponent.data.id.exists' => 'The data.relationships.proponent.data.id must be an approved proponent account.',
        ];
    }
}
