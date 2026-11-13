<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Services\Gad\ProposalSubmission;

/**
 * Validates PATCH /api/v1/proposals/{proposal}: only the fields that are sent change, so every rule is "sometimes"
 * (validated only when present). A new document is optional; sending one needs POST with _method=PATCH.
 */
class UpdateProposalRequest extends BaseProposalRequest
{
    /**
     * Only while the proposal waits for a scorer: its owner, or an administrator.
     */
    public function authorize(): bool
    {
        /** @var Proposal $proposal */
        $proposal = $this->route('proposal');

        return $proposal->status === ProposalStatus::Pending
            && ($this->user()->isAdmin() || $proposal->sender_id === $this->user()->id);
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
