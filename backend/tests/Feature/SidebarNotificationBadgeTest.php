<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\WorkflowNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sidebar shows how many unread notifications point to each page; opening that page clears them.
 */
class SidebarNotificationBadgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_session_payload_counts_unread_notifications_per_page(): void
    {
        $admin = User::factory()->admin()->create();
        $admin->notify(new WorkflowNotification('New registration', 'Approve it', null, '/admin/users?status=pending'));
        $admin->notify(new WorkflowNotification('Another registration', 'Approve it', null, '/admin/users'));
        $admin->notify(new WorkflowNotification('New proposal', 'Assign it', null, '/admin/proposals?status=pending'));
        $admin->notify(new WorkflowNotification('No link', 'Just news'));
        $admin->notifications()->where('data->title', 'New proposal')->first()->markAsRead();

        $this->actingAs($admin)->getJson('/api/v1/user')
            ->assertOk()
            ->assertJsonPath('notifications.unread', 3)
            ->assertJsonPath('notifications.by_path', ['/admin/users' => 2]);
    }

    public function test_opening_a_page_marks_only_its_notifications_read(): void
    {
        $scorer = User::factory()->scorer()->create();
        $scorer->notify(new WorkflowNotification('AI scoring finished', 'Review it', null, '/scoring/5'));
        $scorer->notify(new WorkflowNotification('New proposal', 'Accept it', null, '/scoring/proposals?stage=pending'));

        $this->actingAs($scorer)->postJson(route('notifications.read-path'), ['path' => '/scoring/proposals'])
            ->assertOk()
            ->assertJsonPath('by_path', ['/scoring/5' => 1]);

        $this->assertSame(1, $scorer->unreadNotifications()->count());
    }

    public function test_another_users_notifications_are_never_touched(): void
    {
        $sender = User::factory()->sender()->create();
        $other = User::factory()->sender()->create();
        $other->notify(new WorkflowNotification('Your proposal has been scored', 'See it', null, '/sender'));

        $this->actingAs($sender)->postJson(route('notifications.read-path'), ['path' => '/sender'])
            ->assertOk()
            ->assertJsonPath('by_path', []);

        $this->assertSame(1, $other->unreadNotifications()->count());
    }

    public function test_a_path_is_required(): void
    {
        $this->actingAs(User::factory()->sender()->create())
            ->postJson(route('notifications.read-path'), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('path');
    }
}
