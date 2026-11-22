<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin → Audit trail: following one request (X-Request-Id) and exporting the trail as CSV.
 */
class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_trail_can_be_narrowed_to_one_request()
    {
        $admin = User::factory()->admin()->create();
        $wanted = AuditLog::create(['action' => 'proposal_submitted', 'request_id' => '7a7a7a7a-0000-4000-8000-000000000007']);
        AuditLog::create(['action' => 'user_login', 'request_id' => '8b8b8b8b-0000-4000-8000-000000000008']);

        $response = $this->actingAs($admin)->getJson(route('admin.audit-logs.index', ['request_id' => $wanted->request_id]));

        $response->assertOk()->assertJsonCount(1, 'logs.data')->assertJsonPath('logs.data.0.id', $wanted->id);
    }

    public function test_the_request_filter_must_be_a_request_id()
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->getJson(route('admin.audit-logs.index', ['request_id' => "1' or '1'='1"]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['request_id' => 'The request id field must be a valid UUID.']);
    }

    public function test_the_trail_exports_to_csv_with_formula_cells_neutralised_and_the_export_is_audited()
    {
        $admin = User::factory()->admin()->create(['name' => 'Gad Admin']);
        AuditLog::create([
            'user_id' => $admin->id,
            'action' => 'profile_updated',
            'details' => '=HYPERLINK("http://evil.example","Click")',
            'ip_address' => '10.0.0.5',
            'request_id' => '3c3c3c3c-0000-4000-8000-000000000003',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.audit-logs.export', ['action' => 'profile_updated']));

        $response->assertOk()->assertDownload();
        $rows = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr($response->streamedContent(), 3))));
        $this->assertSame(['ID', 'Date and time', 'User', 'E-mail', 'Role', 'Action', 'Proposal', 'Details', 'IP address', 'Request ID'], $rows[0]);
        $this->assertCount(2, $rows);
        $this->assertSame('Gad Admin', $rows[1][2]);
        $this->assertSame('\'=HYPERLINK("http://evil.example","Click")', $rows[1][7]);
        $this->assertSame('3c3c3c3c-0000-4000-8000-000000000003', $rows[1][9]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'audit_logs_exported', 'user_id' => $admin->id]);
    }

    public function test_only_admins_can_export_the_trail()
    {
        $scorer = User::factory()->scorer()->create();

        $this->actingAs($scorer)->get(route('admin.audit-logs.export'))->assertForbidden();

        $this->assertDatabaseMissing('audit_logs', ['action' => 'audit_logs_exported']);
    }
}
