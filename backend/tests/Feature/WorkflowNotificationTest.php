<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\TwoFactorCodeNotification;
use App\Notifications\WorkflowNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class WorkflowNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_workflow_notifications_are_in_app_only_by_default()
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $waiting = User::factory()->scorer()->inactive()->create();

        $this->actingAs($admin)->patchJson(route('admin.users.update', $waiting), ['is_active' => true])->assertOk();

        Notification::assertSentTo($waiting, WorkflowNotification::class, fn ($notification, array $channels) => $channels === ['database']);
    }

    public function test_workflow_notifications_are_also_emailed_when_turned_on()
    {
        config(['wgad.mail_notifications' => true]);
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $waiting = User::factory()->scorer()->inactive()->create(['name' => 'Ana Reyes']);

        $this->actingAs($admin)->patchJson(route('admin.users.update', $waiting), ['is_active' => true])->assertOk();

        Notification::assertSentTo($waiting, WorkflowNotification::class, function (WorkflowNotification $notification, array $channels) use ($waiting) {
            $mail = $notification->toMail($waiting);

            return $channels === ['database', 'mail'] && $mail->subject === 'Account approved' && $mail->greeting === 'Hello Ana Reyes,';
        });
    }

    public function test_emails_link_to_the_page_in_the_app_and_are_signed_by_the_gad_office()
    {
        $mail = (new WorkflowNotification('New proposal to score', "You have been assigned 'Women in Agriculture'.", url: '/scoring/7'))
            ->toMail(User::factory()->make(['name' => 'Ana']));

        $this->assertSame('http://localhost:5173/scoring/7', $mail->actionUrl);
        $this->assertStringContainsString('Gender and Development (GAD) Office', $mail->salutation);

        // The branded layout names the institution and campus in every e-mail's header and footer.
        $html = (string) $mail->render();
        $this->assertStringContainsString('Mindoro State University – Bongabong Campus', $html);
        $this->assertStringContainsString('#6a30cf', $html);
    }

    public function test_one_time_codes_are_shown_in_the_large_code_box()
    {
        $html = (string) (new TwoFactorCodeNotification('069571'))->toMail(User::factory()->make(['name' => 'Ana']))->render();

        $this->assertMatchesRegularExpression('/class="code-value"[^>]*>\s*069571\s*</', $html);
    }

    public function test_in_app_notifications_are_stored_at_once_while_emails_wait_for_the_queue()
    {
        config(['wgad.mail_notifications' => true, 'queue.default' => 'database']);
        $admin = User::factory()->admin()->create();
        $waiting = User::factory()->scorer()->inactive()->create();

        $this->actingAs($admin)->patchJson(route('admin.users.update', $waiting), ['is_active' => true])->assertOk();

        $this->assertCount(1, $waiting->notifications);
        $this->assertDatabaseCount('jobs', 1);
    }
}
