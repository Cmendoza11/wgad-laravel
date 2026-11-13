<?php

namespace App\Http\Resources\V1;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The JSON:API style shape of a user. Account details (dates) are only added on the proponents and users endpoints,
 * and account status only on the administrators' users endpoints, not when a user appears inside another resource.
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
        $onUsersEndpoint = $request->routeIs('api.v1.users.index', 'api.v1.users.store', 'api.v1.users.show', 'api.v1.users.update', 'api.v1.users.replace');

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
                $this->mergeWhen($onUsersEndpoint, [
                    'isActive' => $this->is_active,
                    'lastLoginAt' => $this->last_login_at,
                ]),
            ],
            // Only when requested with ?include=proposals
            'includes' => ProposalResource::collection($this->whenLoaded('submittedProposals')),
            'links' => [
                'self' => $this->selfLink($onUsersEndpoint),
            ],
        ];
    }

    private function selfLink(bool $onUsersEndpoint): ?string
    {
        if ($onUsersEndpoint) {
            return route('api.v1.users.show', ['user' => $this->id]);
        }

        return $this->role === Role::Sender ? route('api.v1.proponents.show', ['proponent' => $this->id]) : null;
    }
}
