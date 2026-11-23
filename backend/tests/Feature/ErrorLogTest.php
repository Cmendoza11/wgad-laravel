<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ErrorLog;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Admin → Error Logs: unhandled server errors are saved (without secrets), grouped, traced to the request's audit
 * entries through the request ID, and resolved by an administrator.
 */
class ErrorLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Routes that fail on purpose, behind the same middleware group as the real API.
        Route::middleware('api')->group(function () {
            Route::get('api/v1/test/boom', function () {
                Audit::log('proposal_updated', 'Something the user did just before the error');

                throw new RuntimeException('Mail login failed: password=Hunter2! api_key: sk-live-123');
            })->name('test.boom');
            Route::get('api/v1/test/query', fn () => DB::table('no_such_table')->where('email', 'private@example.com')->get());
        });
    }

    public function test_an_unhandled_error_is_saved_with_its_request_and_without_secrets()
    {
        $user = User::factory()->sender()->create();

        $response = $this->actingAs($user)->getJson('/api/v1/test/boom?token=reset-secret');

        $response->assertInternalServerError();
        $requestId = $response->headers->get('X-Request-Id');
        $this->assertNotEmpty($requestId);

        $error = ErrorLog::sole();
        $this->assertSame(RuntimeException::class, $error->exception);
        $this->assertSame('Mail login failed: password=[hidden] api_key: [hidden]', $error->message);
        $this->assertSame('web', $error->source);
        $this->assertSame('GET', $error->method);
        $this->assertSame(url('api/v1/test/boom'), $error->url);
        $this->assertSame('test.boom', $error->route);
        $this->assertSame($user->id, $error->user_id);
        $this->assertSame($requestId, $error->request_id);
        $this->assertSame('tests/Feature/ErrorLogTest.php', $error->file);
        $this->assertStringNotContainsString('Hunter2', (string) $error->trace);

        // The audit entry the same request wrote carries the same ID.
        $this->assertSame($requestId, AuditLog::where('action', 'proposal_updated')->sole()->request_id);
    }

    public function test_a_database_error_is_saved_without_the_values_bound_into_the_query()
    {
        $this->getJson('/api/v1/test/query')->assertInternalServerError();

        $error = ErrorLog::sole();
        $this->assertSame(QueryException::class, $error->exception);
        $this->assertStringContainsString('select * from "no_such_table" where "email" = ?', $error->message);
        $this->assertStringNotContainsString('private@example.com', $error->message);
    }

    public function test_the_same_open_error_is_counted_on_one_row_and_a_resolved_one_starts_a_new_row()
    {
        $this->getJson('/api/v1/test/boom');
        $this->getJson('/api/v1/test/boom');
        $first = ErrorLog::sole();
        $first->forceFill(['resolved_at' => now()])->save();

        $this->getJson('/api/v1/test/boom');

        $this->assertSame(2, $first->fresh()->occurrences);
        $this->assertSame(2, ErrorLog::count());
        $this->assertNull(ErrorLog::latest('id')->first()->resolved_at);
    }

    public function test_a_failure_to_save_the_error_does_not_change_the_response()
    {
        Schema::drop('error_logs');

        $this->getJson('/api/v1/test/boom')->assertInternalServerError();
    }

    public function test_client_errors_are_not_saved()
    {
        $this->getJson('/api/v1/admin/error-logs')->assertUnauthorized();
        $this->actingAs(User::factory()->sender()->create())->getJson('/api/v1/admin/error-logs')->assertForbidden();
        $this->getJson('/api/v1/no-such-route')->assertNotFound();

        $this->assertSame(0, ErrorLog::count());
    }

    public function test_every_response_carries_a_request_id_and_a_client_cannot_choose_it()
    {
        $chosen = '11111111-1111-4111-8111-111111111111';

        $response = $this->getJson('/up', ['X-Request-Id' => $chosen]);

        $response->assertOk();
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $response->headers->get('X-Request-Id'));
        $this->assertNotSame($chosen, $response->headers->get('X-Request-Id'));
    }

    public function test_the_list_shows_open_errors_by_default_with_counts()
    {
        $admin = User::factory()->admin()->create();
        $open = ErrorLog::factory()->create(['message' => 'Open one']);
        ErrorLog::factory()->resolved($admin)->create(['message' => 'Fixed one']);

        $response = $this->actingAs($admin)->getJson(route('admin.error-logs.index'));

        $response->assertOk()
            ->assertJsonPath('counts.open', 1)
            ->assertJsonPath('counts.resolved', 1)
            ->assertJsonCount(1, 'errors.data')
            ->assertJsonPath('errors.data.0.id', $open->id)
            ->assertJsonMissingPath('errors.data.0.trace');
    }

    public function test_the_list_can_be_searched_by_the_reference_a_user_quotes()
    {
        $admin = User::factory()->admin()->create();
        $wanted = ErrorLog::factory()->create(['request_id' => '9f8e7d6c-0000-4000-8000-000000000001']);
        ErrorLog::factory()->create(['request_id' => '1a2b3c4d-0000-4000-8000-000000000002']);

        $response = $this->actingAs($admin)->getJson(route('admin.error-logs.index', ['search' => '9f8e7d6c']));

        $response->assertOk()->assertJsonCount(1, 'errors.data')->assertJsonPath('errors.data.0.id', $wanted->id);
    }

    public function test_the_detail_shows_the_trace_and_the_audit_entries_of_the_same_request()
    {
        $admin = User::factory()->admin()->create();
        $error = ErrorLog::factory()->create(['request_id' => '5c5c5c5c-0000-4000-8000-000000000005']);
        AuditLog::create(['action' => 'proposal_submitted', 'details' => 'Same request', 'request_id' => $error->request_id]);
        AuditLog::create(['action' => 'user_login', 'details' => 'Another request', 'request_id' => '6d6d6d6d-0000-4000-8000-000000000006']);

        $response = $this->actingAs($admin)->getJson(route('admin.error-logs.show', $error));

        $response->assertOk()
            ->assertJsonPath('error.trace', $error->trace)
            ->assertJsonCount(1, 'relatedActivity')
            ->assertJsonPath('relatedActivity.0.action', 'proposal_submitted');
    }

    public function test_an_admin_resolves_and_reopens_an_error_and_both_are_audited()
    {
        $admin = User::factory()->admin()->create();
        $error = ErrorLog::factory()->create(['exception' => 'App\\Exceptions\\MailFailed', 'message' => 'SMTP down']);

        $this->actingAs($admin)->postJson(route('admin.error-logs.resolve', $error))->assertOk();

        $this->assertNotNull($error->fresh()->resolved_at);
        $this->assertSame($admin->id, $error->fresh()->resolved_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'error_resolved', 'details' => "Error #{$error->id} marked resolved: MailFailed — SMTP down"]);

        $this->actingAs($admin)->postJson(route('admin.error-logs.reopen', $error))->assertOk();

        $this->assertNull($error->fresh()->resolved_at);
        $this->assertNull($error->fresh()->resolved_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'error_reopened', 'user_id' => $admin->id]);
    }

    public static function nonAdminRoles(): array
    {
        return ['scorer' => ['scorer'], 'proponent' => ['sender']];
    }

    #[DataProvider('nonAdminRoles')]
    public function test_only_admins_can_see_or_resolve_error_logs(string $state)
    {
        $user = User::factory()->{$state}()->create();
        $error = ErrorLog::factory()->create();

        $this->actingAs($user)->getJson(route('admin.error-logs.show', $error))->assertForbidden();
        $this->actingAs($user)->postJson(route('admin.error-logs.resolve', $error))->assertForbidden();

        $this->assertNull($error->fresh()->resolved_at);
    }

    public function test_the_list_rejects_an_unknown_status_filter()
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->getJson(route('admin.error-logs.index', ['status' => 'deleted']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'The selected status is invalid.']);
    }

    public function test_old_resolved_and_long_quiet_errors_are_pruned()
    {
        $this->travelTo('2026-11-22 08:00:00');
        $oldResolved = ErrorLog::factory()->resolved(at: '2026-08-01 00:00:00')->create();
        $recentResolved = ErrorLog::factory()->resolved(at: '2026-10-01 00:00:00')->create();
        $quiet = ErrorLog::factory()->create(['last_seen_at' => '2026-05-01 00:00:00']);
        $stillHappening = ErrorLog::factory()->create(['first_seen_at' => '2026-01-01 00:00:00', 'last_seen_at' => '2026-11-20 00:00:00']);

        $this->artisan('model:prune', ['--model' => [ErrorLog::class]])->assertSuccessful();

        $this->assertModelMissing($oldResolved);
        $this->assertModelMissing($quiet);
        $this->assertModelExists($recentResolved);
        $this->assertModelExists($stillHappening);
    }
}
