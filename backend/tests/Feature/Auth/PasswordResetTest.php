<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_link_points_to_the_frontend()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->postJson('/api/v1/forgot-password', ['email' => $user->email])->assertOk();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            return str_starts_with($url, 'http://localhost:5173/reset-password/'.$notification->token);
        });
    }

    public function test_password_can_be_reset_with_valid_token()
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->postJson('/api/v1/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $this->postJson('/api/v1/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'N3w-Passw0rd!',
                'password_confirmation' => 'N3w-Passw0rd!',
            ])->assertOk();

            return true;
        });

        $this->assertTrue(Hash::check('N3w-Passw0rd!', $user->fresh()->password));
    }

    public function test_reset_cannot_reuse_the_current_password()
    {
        Notification::fake();

        $user = User::factory()->create(['password' => 'Same-Passw0rd!']);

        $this->postJson('/api/v1/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $reset = fn (string $password) => $this->postJson('/api/v1/reset-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => $password,
                'password_confirmation' => $password,
            ]);

            $reset('Same-Passw0rd!')->assertJsonValidationErrors(['password' => 'not used recently']);
            // The rejected attempt leaves the e-mailed link usable.
            $reset('N3w-Passw0rd!')->assertOk();

            return true;
        });
    }
}
