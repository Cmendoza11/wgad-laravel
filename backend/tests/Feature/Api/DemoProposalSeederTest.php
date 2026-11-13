<?php

namespace Tests\Feature\Api;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use Database\Seeders\DemoProposalSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoProposalSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_100_proposals_shared_by_10_proponents_in_every_stage()
    {
        $this->seed(DemoProposalSeeder::class);

        $this->assertSame(100, Proposal::count());
        $this->assertSame(10, Proposal::distinct()->count('sender_id'));
        $this->assertSame(0, Proposal::whereNull('office_id')->count());
        $this->assertEqualsCanonicalizing(
            array_column(ProposalStatus::cases(), 'value'),
            Proposal::distinct()->pluck('status')->map->value->all(),
        );
        $this->assertSame(0, Proposal::where('status', ProposalStatus::Finished)->whereNull('rating')->count());
    }
}
