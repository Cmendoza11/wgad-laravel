<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Role;
use App\Services\Gad\ProposalSubmission;

/**
 * Validates POST /api/v1/proposals (multipart: the document in "file", the rest under data[...]).
 */
class StoreProposalRequest extends BaseProposalRequest
{
    /**
     * Proponents submit their own proposals; only an administrator may submit on behalf of another proponent.
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $proponentId = $this->input('data.relationships.proponent.data.id');

        if ($user->isAdmin()) {
            return true;
        }

        return $user->hasRole(Role::Sender) && ($proponentId === null || (int) $proponentId === $user->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->attributeRules('required'),
            // Optional for a proponent (defaults to themselves), required when an administrator submits
            'data.relationships.proponent.data.id' => [$this->user()->isAdmin() ? 'required' : 'sometimes', 'integer', $this->activeProponent()],
            'file' => ['required', ...ProposalSubmission::fileRules()],
        ];
    }
}
