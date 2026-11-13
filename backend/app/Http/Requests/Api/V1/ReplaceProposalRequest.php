<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Services\Gad\ProposalSubmission;

/**
 * Validates PUT /api/v1/proposals/{proposal}: a replacement sends the whole resource, so every field and the
 * document are required (a missing field is a 422, not "left unchanged" as with PATCH). PHP only reads uploaded
 * files from POST bodies, so clients send POST with the field _method=PUT.
 */
class ReplaceProposalRequest extends BaseProposalRequest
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
            ...$this->attributeRules('required'),
            'file' => ['required', ...ProposalSubmission::fileRules()],
        ];
    }
}
