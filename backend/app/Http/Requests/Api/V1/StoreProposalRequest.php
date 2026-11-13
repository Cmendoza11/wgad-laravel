<?php

namespace App\Http\Requests\Api\V1;

use App\Services\Gad\ProposalSubmission;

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
