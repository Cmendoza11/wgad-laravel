<?php

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use App\Permissions\V1\Abilities;
use App\Services\Gad\ProposalSubmission;
use Illuminate\Validation\Rule;

/**
 * Validates POST /api/v1/proposals (multipart: the document in "file", the rest under data[...]).
 */
class StoreProposalRequest extends BaseProposalRequest
{
    /**
     * Who may send it is decided by V1\ProposalPolicy in the controller (isAble()).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * On POST /users/{user}/proposals the proponent comes from the URL: copy it into the body, so the same rules
     * (and the same "only yourself" restriction) apply to both URLs.
     */
    protected function prepareForValidation(): void
    {
        $user = $this->route('user');

        if ($this->routeIs('api.v1.users.proposals.store') && $user instanceof User) {
            $this->merge(['data' => array_replace_recursive((array) $this->input('data', []), [
                'relationships' => ['proponent' => ['data' => ['id' => $user->id]]],
            ])]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->user();
        $proponentRules = ['integer', $this->activeProponent()];

        if ($user?->tokenCan(Abilities::CreateProposal)) {
            // Submitting on someone's behalf: say for whom
            array_unshift($proponentRules, 'required');
        } else {
            // Deny by default: the proponent, when named, must be the signed-in user (null-safe for Scribe)
            array_unshift($proponentRules, 'sometimes');
            $proponentRules[] = Rule::in([$user?->id]);
        }

        return [
            ...$this->attributeRules('required'),
            'data.relationships.proponent.data.id' => $proponentRules,
            'file' => ['required', ...ProposalSubmission::fileRules()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'data.relationships.proponent.data.id.in' => 'You can only submit proposals for yourself.',
        ];
    }
}
