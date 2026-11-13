<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Proposal;
use App\Services\Gad\ProposalSubmission;

/**
 * Validates PATCH /api/v1/proposals/{proposal}: only the fields that are sent change, so every rule is "sometimes"
 * (validated only when present). A new document is optional; sending one needs POST with _method=PATCH.
 */
class UpdateProposalRequest extends BaseProposalRequest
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
            ...$this->attributeRules('sometimes'),
            'file' => ['sometimes', ...ProposalSubmission::fileRules()],
        ];
    }
}
