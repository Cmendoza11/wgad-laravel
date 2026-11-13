<?php

namespace App\Http\Resources\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The JSON:API style shape of a user. Account details (dates) are only added on the proponents and users endpoints,
 * not when a user appears inside another resource.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => 'user',
            'id' => $this->id,
            'attributes' => [
                'name' => $this->name,
                'email' => $this->email,
                'role' => $this->role,
                'officeId' => $this->office_id,
                $this->mergeWhen($request->routeIs(['api.v1.proponents.*', 'api.v1.users.*']), [
                    'emailVerifiedAt' => $this->email_verified_at,
                    'createdAt' => $this->created_at,
                    'updatedAt' => $this->updated_at,
                ]),
            ],
            // Only when requested with ?include=proposals
            'includes' => ProposalResource::collection($this->whenLoaded('submittedProposals')),
            'links' => [
                'self' => route('api.v1.proponents.show', ['proponent' => $this->id]),
            ],
        ];
    }
}
