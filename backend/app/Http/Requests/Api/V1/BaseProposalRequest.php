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
            'data.relationships.proponent.data.id' => 'sender_id',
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
     * Ownership is not transferable by the proponent: only a user holding the broad $anyAbility may move a proposal
     * to another proponent; for "own" ability holders the field is prohibited outright.
     *
     * @return list<mixed>
     */
    protected function proponentTransferRules(string $anyAbility): array
    {
        // Null-safe (Scribe reads the rules with nobody signed in), and closed when in doubt
        return $this->user()?->tokenCan($anyAbility)
            ? ['sometimes', 'integer', $this->activeProponent()]
            : ['prohibited'];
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
     * Descriptions and examples for the API documentation (Scribe).
     *
     * @return array<string, array{description: string, example?: mixed}>
     */
    public function bodyParameters(): array
    {
        return [
            'data.attributes.title' => ['description' => 'The title of the GAD proposal.', 'example' => 'Women in Agriculture Livelihood Training'],
            'data.attributes.budget' => ['description' => 'The total project budget in pesos.', 'example' => 150000],
            'data.relationships.office.data.id' => ['description' => 'The id of the active college or office the proposal is filed under.', 'example' => 4],
            'data.relationships.proponent.data.id' => ['description' => 'The proponent who owns the proposal. Only an administrator (proposal:create, proposal:update) may name someone else.', 'example' => 3],
            'file' => ['description' => 'The proposal document: a Word .docx file.'],
        ];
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
            'data.relationships.proponent.data.id.prohibited' => 'Only an administrator can move a proposal to another proponent.',
        ];
    }
}
