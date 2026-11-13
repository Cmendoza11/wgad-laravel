<?php

namespace Tests\Feature\Api\V1;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SortTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    /**
     * @return list<string>
     */
    private function titles(string $query): array
    {
        return collect($this->actingAs($this->admin, 'api')->getJson('/api/v1/proposals?'.$query)->assertOk()->json('data'))
            ->pluck('attributes.title')->all();
    }

    public function test_sort_ascending_descending_and_by_several_columns()
    {
        $scorer = User::factory()->scorer()->create();
        Proposal::factory()->create(['title' => 'Beta', 'budget' => 300, 'submitted_at' => '2026-01-01']);
        Proposal::factory()->create(['title' => 'Alpha', 'budget' => 100, 'submitted_at' => '2026-03-01']);
        Proposal::factory()->grading($scorer)->create(['title' => 'Gamma', 'budget' => 200, 'submitted_at' => '2026-02-01']);

        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $this->titles('sort=title'));
        $this->assertSame(['Alpha', 'Gamma', 'Beta'], $this->titles('sort=-submittedAt'));
        $this->assertSame(['Beta', 'Gamma', 'Alpha'], $this->titles('sort=-budget'));
        $this->assertSame(['Gamma', 'Alpha', 'Beta'], $this->titles('sort=status,title'));
        $this->assertSame(['Alpha', 'Beta'], $this->titles('status=pending&sort=title'));
    }

    public function test_columns_off_the_whitelist_are_ignored()
    {
        Proposal::factory()->create(['title' => 'Beta']);
        Proposal::factory()->create(['title' => 'Alpha']);

        // Newest first is the default order; file_path, a raw SQL fragment and an index are not sortable names.
        $this->assertSame(['Alpha', 'Beta'], $this->titles('sort=file_path,(select 1),0'));
    }

    public function test_proponents_can_be_filtered_and_sorted()
    {
        foreach (['Cruz, Ana', 'Bautista, Lea', 'Cruz, Ben'] as $name) {
            Proposal::factory()->create(['sender_id' => User::factory()->sender()->create(['name' => $name])->id]);
        }

        $names = collect($this->actingAs($this->admin, 'api')->getJson('/api/v1/proponents?name=*cruz*&sort=-name')->assertOk()->json('data'))
            ->pluck('attributes.name')->all();

        $this->assertSame(['Cruz, Ben', 'Cruz, Ana'], $names);
    }
}
