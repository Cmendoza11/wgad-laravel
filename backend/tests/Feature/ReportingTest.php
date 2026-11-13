<?php

namespace Tests\Feature;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Models\Office;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_dashboard_reports_budget_totals_and_figures_per_office()
    {
        $cbm = Office::factory()->create(['name' => 'College of Business and Management', 'code' => 'CBM']);
        $cte = Office::factory()->create(['name' => 'College of Teacher Education', 'code' => 'CTE']);
        $scorer = User::factory()->scorer()->create();

        $this->returned($cbm, budget: 100000, total: 16, percent: 75);
        $this->returned($cbm, budget: 50000, total: 9, percent: 50);
        $this->returned($cte, budget: 40000, total: 2, percent: 0);
        Proposal::factory()->create(['office_id' => $cte->id, 'budget' => 999999]); // pending: no budget figures yet
        Proposal::factory()->grading($scorer)->create(['office_id' => null]);

        $this->actingAs($this->admin)->getJson(route('admin.dashboard'))
            ->assertOk()
            ->assertJsonPath('kpis.proposals', 5)
            ->assertJsonPath('kpis.finished', 3)
            ->assertJsonPath('kpis.totalBudget', 190000)
            ->assertJsonPath('kpis.gadBudget', 100000)
            ->assertJsonPath('offices.0.code', 'CBM')
            ->assertJsonPath('offices.0.total', 2)
            ->assertJsonPath('offices.0.finished', 2)
            ->assertJsonPath('offices.0.average_score', 12.5)
            ->assertJsonPath('offices.0.budget', 150000)
            ->assertJsonPath('offices.0.gad_budget', 100000)
            ->assertJsonPath('offices.1.code', 'CTE')
            ->assertJsonPath('offices.1.total', 2)
            ->assertJsonPath('offices.1.gad_budget', 0)
            ->assertJsonPath('offices.2.name', 'No office')
            ->assertJsonPath('workload.0.in_progress', 1);
    }

    public function test_the_average_score_is_empty_until_a_proposal_has_been_scored()
    {
        Proposal::factory()->create();

        $this->actingAs($this->admin)->getJson(route('admin.dashboard'))
            ->assertOk()
            ->assertJsonPath('kpis.averageScore', null)
            ->assertJsonPath('kpis.averageTurnaroundDays', null);
    }

    public function test_the_report_can_be_limited_to_a_submission_period_and_an_office()
    {
        $cbm = Office::factory()->create(['code' => 'CBM']);
        $cte = Office::factory()->create(['code' => 'CTE']);
        $inPeriod = $this->returned($cbm, budget: 10000, total: 20, percent: 100, submittedAt: '2026-03-31 18:00:00');
        $this->returned($cbm, budget: 20000, total: 20, percent: 100, submittedAt: '2025-12-31 23:00:00');
        $this->returned($cte, budget: 30000, total: 20, percent: 100, submittedAt: '2026-03-20 10:00:00');

        $this->actingAs($this->admin)
            ->getJson(route('admin.report', ['from' => '2026-01-01', 'to' => '2026-03-31', 'office_id' => $cbm->id]))
            ->assertOk()
            ->assertJsonPath('kpis.proposals', 1)
            ->assertJsonPath('kpis.gadBudget', 10000)
            ->assertJsonCount(1, 'proposals')
            ->assertJsonPath('proposals.0.id', $inPeriod->id)
            ->assertJsonPath('officeName', $cbm->name)
            ->assertJsonPath('institution.name', 'Mindoro State University')
            ->assertJsonPath('institution.campus', 'Bongabong Campus');
    }

    public function test_admin_proposal_list_can_be_filtered_by_office()
    {
        $cbm = Office::factory()->create();
        $mine = Proposal::factory()->create(['office_id' => $cbm->id]);
        Proposal::factory()->create(['office_id' => Office::factory()->create()->id]);

        $this->actingAs($this->admin)->getJson(route('admin.proposals.index', ['office_id' => $cbm->id]))
            ->assertOk()
            ->assertJsonCount(1, 'proposals.data')
            ->assertJsonPath('proposals.data.0.id', $mine->id)
            ->assertJsonPath('proposals.data.0.office.code', $cbm->code);
    }

    public function test_proposals_export_to_csv_with_formula_cells_neutralised()
    {
        $office = Office::factory()->create(['name' => 'College of Computer Studies']);
        $this->returned($office, budget: 50000, total: 9, percent: 50, title: '=HYPERLINK("http://evil.example","Click")');

        $response = $this->actingAs($this->admin)->get(route('admin.proposals.export'));

        $response->assertOk()->assertDownload();
        $this->assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($csv, 3))));
        $this->assertSame('Title', $rows[0][1]);
        $this->assertSame('\'=HYPERLINK("http://evil.example","Click")', $rows[1][1]);
        $this->assertSame('College of Computer Studies', $rows[1][4]);
        $this->assertSame('50000.00', $rows[1][5]);
        $this->assertSame('Finished', $rows[1][6]);
        $this->assertSame('50', $rows[1][11]);
        $this->assertSame('25000.00', $rows[1][12]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'proposals_exported']);
    }

    public function test_only_admins_can_see_reports_or_export()
    {
        $scorer = User::factory()->scorer()->create();

        $this->actingAs($scorer)->get(route('admin.proposals.export'))->assertForbidden();
        $this->actingAs($scorer)->getJson(route('admin.report'))->assertForbidden();
        $this->actingAs($scorer)->getJson(route('admin.dashboard'))->assertForbidden();
    }

    private function returned(Office $office, float $budget, float $total, int $percent, ?string $submittedAt = null, ?string $title = null): Proposal
    {
        return Proposal::factory()->create([
            'title' => $title ?? fake()->sentence(4),
            'office_id' => $office->id,
            'status' => ProposalStatus::Finished,
            'budget' => $budget,
            'total_score' => $total,
            'rating' => GadRating::fromScore($total),
            'gad_attribution_percent' => $percent,
            'submitted_at' => $submittedAt ?? now()->subDays(3),
            'returned_at' => now(),
        ]);
    }
}
