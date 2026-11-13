<?php

namespace App\Http\Requests\Api\V1;

use App\Permissions\V1\Abilities;
use App\Services\Gad\ProposalSubmission;

/**
 * Validates PUT /api/v1/proposals/{proposal}: a replacement sends the whole resource, so every field and the
 * document are required (a missing field is a 422, not "left unchanged" as with PATCH). PHP only reads uploaded
 * files from POST bodies, so clients send POST with the field _method=PUT.
 */
class ReplaceProposalRequest extends BaseProposalRequest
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
            'data.relationships.proponent.data.id' => $this->proponentTransferRules(Abilities::ReplaceProposal),
            'file' => ['required', ...ProposalSubmission::fileRules()],
        ];
    }
}
