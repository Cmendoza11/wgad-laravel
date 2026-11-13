<?php

namespace Tests\Feature\Api\V1;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FilterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    /**
     * @return list<int>
     */
    private function ids(string $query): array
    {
        return collect($this->actingAs($this->admin, 'api')->getJson('/api/v1/proposals?'.$query)->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();
    }

    public function test_filter_by_status_list()
    {
        $scorer = User::factory()->scorer()->create();
        $pending = Proposal::factory()->create();
        $grading = Proposal::factory()->grading($scorer)->create();
        $finished = Proposal::factory()->finished($scorer)->create();

        $this->assertSame([$pending->id], $this->ids('status=pending'));
        $this->assertSame([$grading->id, $finished->id], $this->ids('status=now_grading,finished'));
        $this->assertSame([], $this->ids('status=bogus'));
    }

    public function test_filter_by_title_wildcard_and_budget()
    {
        $women = Proposal::factory()->create(['title' => 'Women in Agriculture', 'budget' => 20000]);
        Proposal::factory()->create(['title' => 'Road Repair', 'budget' => 90000]);

        $this->assertSame([$women->id], $this->ids('title=*agri*'));
        $this->assertSame([$women->id], $this->ids('budget=10000,50000'));
    }

    public function test_filter_by_date_range_and_combined_filters()
    {
        $old = Proposal::factory()->create(['submitted_at' => '2026-01-15 10:00']);
        $new = Proposal::factory()->create(['submitted_at' => '2026-08-31 23:00']);

        $this->assertSame([$new->id], $this->ids('submittedAt=2026-08-01,2026-08-31'));
        $this->assertSame([$old->id], $this->ids('submittedAt=2026-01-15'));
        $this->assertSame([$old->id, $new->id], $this->ids('submittedAt=not-a-date'));
        $this->assertSame([$new->id], $this->ids('submittedAt=2026-08-01,2026-08-31&status=pending'));
    }

    public function test_filters_never_widen_what_a_user_may_see()
    {
        $sender = User::factory()->sender()->create();
        $own = Proposal::factory()->create(['sender_id' => $sender->id, 'title' => 'Mine']);
        Proposal::factory()->create(['title' => 'Mine too?']);

        $ids = collect($this->actingAs($sender, 'api')->getJson('/api/v1/proposals?title=*Mine*')->json('data'))->pluck('id')->all();

        $this->assertSame([$own->id], $ids);
    }

    public function test_unknown_internal_and_array_parameters_are_ignored()
    {
        $proposal = Proposal::factory()->create();

        $this->assertSame([$proposal->id], $this->ids('apply=1&list=x&whereLike=x&__construct=1&nothing=1&status[]=pending'));
    }
}
