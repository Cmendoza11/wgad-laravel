<?php

namespace Tests\Feature\Api\V1;

use App\Models\Proposal;
use App\Models\User;
use App\Permissions\V1\Abilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenAbilitiesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The abilities claim of a token, read the way jwt.io shows it (the payload is only Base64, not encrypted).
     *
     * @return list<string>
     */
    private function abilitiesInToken(User $user): array
    {
        $token = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])->json('data.access_token');
        $payload = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);

        return $payload['abilities'];
    }

    public function test_the_login_token_carries_the_abilities_of_the_role()
    {
        $this->assertSame([
            Abilities::CreateProposal, Abilities::UpdateProposal, Abilities::ReplaceProposal, Abilities::DeleteProposal, Abilities::ViewUsers,
            Abilities::CreateUser, Abilities::UpdateUser, Abilities::ReplaceUser, Abilities::DeleteUser,
        ], $this->abilitiesInToken(User::factory()->admin()->create()));

        $this->assertSame([
            Abilities::CreateOwnProposal, Abilities::UpdateOwnProposal, Abilities::ReplaceOwnProposal, Abilities::DeleteOwnProposal,
        ], $this->abilitiesInToken(User::factory()->sender()->create()));

        $this->assertSame([], $this->abilitiesInToken(User::factory()->scorer()->create()));
    }

    public function test_broad_abilities_reach_any_proposal_and_own_abilities_only_your_own()
    {
        $sender = User::factory()->sender()->create();
        $own = Proposal::factory()->create(['sender_id' => $sender->id]);
        $other = Proposal::factory()->create();
        $patch = ['data' => ['attributes' => ['title' => 'Renamed']]];

        $this->actingAsApi($sender)->patchJson("/api/v1/proposals/{$own->id}", $patch)->assertOk();
        $this->actingAsApi($sender)->patchJson("/api/v1/proposals/{$other->id}", $patch)->assertForbidden();
        $this->actingAsApi(User::factory()->admin()->create())->patchJson("/api/v1/proposals/{$other->id}", $patch)->assertOk();
        $this->actingAsApi(User::factory()->scorer()->create())->patchJson("/api/v1/proposals/{$other->id}", $patch)->assertForbidden();
    }

    public function test_a_token_never_grants_more_than_the_account_currently_holds()
    {
        $admin = User::factory()->admin()->create();
        $proposal = Proposal::factory()->create();
        $this->actingAsApi($admin);

        // Demoted while the token (issued with administrator abilities) is still valid
        $admin->forceFill(['role' => 'scorer'])->save();
        $this->app['auth']->forgetGuards();

        $this->patchJson("/api/v1/proposals/{$proposal->id}", ['data' => ['attributes' => ['title' => 'Still admin?']]])->assertForbidden();
        $this->getJson('/api/v1/users')->assertForbidden();
    }

    public function test_without_a_token_there_are_no_abilities()
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin); // a web session, not a JWT

        $this->assertFalse($admin->tokenCan(Abilities::UpdateProposal));
    }
}
