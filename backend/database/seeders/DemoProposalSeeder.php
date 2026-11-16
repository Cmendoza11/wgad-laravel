<?php

namespace Database\Seeders;

use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Sample data for trying the API in Postman: 10 proponents spread over the colleges and 100 proposals shared among
 * them (recycle() reuses those 10 users instead of creating a new one per proposal), in every workflow stage.
 * Never part of the normal `db:seed`; run it on a development database only:
 *
 *     php artisan db:seed --class=DemoProposalSeeder
 */
class DemoProposalSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(OfficeSeeder::class);
        $offices = Office::where('is_active', true)->get();

        $senders = User::factory(10)
            ->sender()
            ->sequence(fn ($sequence) => ['office_id' => $offices[$sequence->index % $offices->count()]->id])
            ->create();
        $scorer = User::where('email', 'scorer@wgad.gov.ph')->first() ?? User::factory()->scorer()->create();

        $proposal = fn () => Proposal::factory()
            ->recycle($senders)
            ->afterMaking(fn (Proposal $p) => $p->office_id = $senders->firstWhere('id', $p->sender_id)->office_id);

        $proposal()->count(35)->create();
        $proposal()->count(5)->rejected($scorer)->create();
        $proposal()->count(30)->grading($scorer)->create();
        $proposal()->count(30)->finished($scorer)->create();
    }
}
