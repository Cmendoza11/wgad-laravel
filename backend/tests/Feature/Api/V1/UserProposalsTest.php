<?php

namespace Tests\Feature\Api\V1;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesDocxFiles;
use Tests\TestCase;

class UserProposalsTest extends TestCase
{
    use CreatesDocxFiles, RefreshDatabase;

    public function test_lists_one_users_proposals_with_filters()
    {
        $admin = User::factory()->admin()->create();
        $scorer = User::factory()->scorer()->create();
        $sender = User::factory()->sender()->create();
        $pending = Proposal::factory()->create(['sender_id' => $sender->id]);
        $finished = Proposal::factory()->finished($scorer)->create(['sender_id' => $sender->id]);
        Proposal::factory()->create();

        $ids = fn (string $query = '') => collect($this->actingAsApi($admin)->getJson("/api/v1/users/{$sender->id}/proposals{$query}")->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();

        $this->assertSame([$pending->id, $finished->id], $ids());
        $this->assertSame([$finished->id], $ids('?status=finished'));
    }

    public function test_only_visible_proposals_of_a_visible_proponent()
    {
        $scorer = User::factory()->scorer()->create();
        $sender = User::factory()->sender()->create();
        $assigned = Proposal::factory()->grading($scorer)->create(['sender_id' => $sender->id]);
        Proposal::factory()->create(['sender_id' => $sender->id]);
        $stranger = Proposal::factory()->create()->sender_id;

        $this->actingAsApi($scorer)->getJson("/api/v1/users/{$sender->id}/proposals")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $assigned->id);
        $this->actingAsApi($scorer)->getJson("/api/v1/users/{$stranger}/proposals")->assertNotFound();
    }

    public function test_writes_under_the_users_url_follow_the_same_rules()
    {
        Storage::fake('local');
        Notification::fake();
        $office = Office::factory()->create();
        $sender = User::factory()->sender()->create();
        $other = User::factory()->sender()->create();
        $body = fn (array $attributes = []) => ['data' => [
            'attributes' => $attributes + ['title' => 'Nested', 'budget' => 1000],
            'relationships' => ['office' => ['data' => ['id' => $office->id]]],
        ]];

        // POST: the proponent is the user in the URL; a proponent may only use their own URL
        $id = $this->actingAsApi($sender)
            ->post("/api/v1/users/{$sender->id}/proposals", $body() + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.relationships.proponent.data.id', $sender->id)
            ->json('data.id');
        $this->actingAsApi($sender)
            ->post("/api/v1/users/{$other->id}/proposals", $body() + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->actingAsApi(User::factory()->admin()->create())
            ->post("/api/v1/users/{$other->id}/proposals", $body() + ['file' => $this->docxUpload()], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.relationships.proponent.data.id', $other->id);

        // PATCH and DELETE: the proposal must belong to the user in the URL
        $this->actingAsApi($sender)->patchJson("/api/v1/users/{$other->id}/proposals/{$id}", $body(['title' => 'Moved?']))->assertNotFound();
        $this->actingAsApi($sender)->patchJson("/api/v1/users/{$sender->id}/proposals/{$id}", ['data' => ['attributes' => ['title' => 'Renamed']]])
            ->assertOk()
            ->assertJsonPath('data.attributes.title', 'Renamed');
        $this->actingAsApi($sender)->deleteJson("/api/v1/users/{$sender->id}/proposals/{$id}")->assertOk();
    }
}
