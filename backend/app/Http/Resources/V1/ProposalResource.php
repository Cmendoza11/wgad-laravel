<?php

namespace App\Http\Resources\V1;

use App\Models\Proposal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The JSON:API style shape of a proposal: its type and id, its attributes (camelCase names, so renaming a database
 * column never changes the API), its relationships, and links. Storage paths never leave the server.
 *
 * @mixin Proposal
 */
class ProposalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => 'proposal',
            'id' => $this->id,
            'attributes' => [
                'title' => $this->title,
                'status' => $this->status,
                'revision' => $this->revision,
                'budget' => $this->budget,
                'totalScore' => $this->total_score,
                'rating' => $this->rating,
                'gadAttributionPercent' => $this->gad_attribution_percent,
                'gadBudget' => $this->gad_budget,
                // Long text: on the detail endpoint only, not on lists
                'scoringNotes' => $this->when(! $request->routeIs('api.v1.*.index'), $this->scoring_notes),
                'originalFilename' => $this->original_filename,
                'fileSize' => $this->file_size,
                'submittedAt' => $this->submitted_at,
                'assignedAt' => $this->assigned_at,
                'returnedAt' => $this->returned_at,
                'createdAt' => $this->created_at,
                'updatedAt' => $this->updated_at,
            ],
            'relationships' => [
                'proponent' => [
                    'data' => ['type' => 'user', 'id' => $this->sender_id],
                    'links' => ['self' => route('api.v1.proponents.show', ['proponent' => $this->sender_id])],
                ],
                'office' => [
                    'data' => $this->office_id ? ['type' => 'office', 'id' => $this->office_id] : null,
                ],
                'scorer' => [
                    'data' => $this->assigned_scorer_id ? ['type' => 'user', 'id' => $this->assigned_scorer_id] : null,
                ],
            ],
            // Only the relationships requested with ?include=proponent,office,scorer
            'includes' => $this->when($this->hasIncludes(), fn () => array_filter([
                'proponent' => $this->relationLoaded('sender') ? new UserResource($this->sender) : null,
                'office' => $this->relationLoaded('office') && $this->office
                    ? ['type' => 'office', 'id' => $this->office->id, 'attributes' => ['code' => $this->office->code, 'name' => $this->office->name]]
                    : null,
                'scorer' => $this->relationLoaded('scorer') && $this->scorer ? new UserResource($this->scorer) : null,
            ])),
            'links' => [
                'self' => route('api.v1.proposals.show', ['proposal' => $this->id]),
                'file' => route('proposals.file', ['proposal' => $this->id]),
            ],
        ];
    }

    private function hasIncludes(): bool
    {
        return $this->relationLoaded('sender') || $this->relationLoaded('office') || $this->relationLoaded('scorer');
    }
}
