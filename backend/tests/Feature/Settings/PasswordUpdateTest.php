<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_can_be_updated()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->putJson('/api/v1/settings/password', [
                'current_password' => 'password',
                'password' => 'N3w-Passw0rd!',
                'password_confirmation' => 'N3w-Passw0rd!',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('N3w-Passw0rd!', $user->refresh()->password));
    }

    public function test_correct_password_must_be_provided_to_update_password()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->putJson('/api/v1/settings/password', [
                'current_password' => 'wrong-password',
                'password' => 'N3w-Passw0rd!',
                'password_confirmation' => 'N3w-Passw0rd!',
            ])
            ->assertJsonValidationErrors('current_password');
    }

    public function test_a_recently_used_password_cannot_be_chosen_again()
    {
        $user = User::factory()->create(['password' => 'Old-Passw0rd!']);

        $change = fn (string $current, string $new) => $this->actingAs($user)->putJson('/api/v1/settings/password', [
            'current_password' => $current,
            'password' => $new,
            'password_confirmation' => $new,
        ]);

        $change('Old-Passw0rd!', 'Old-Passw0rd!')->assertJsonValidationErrors(['password' => 'not used recently']);
        $change('Old-Passw0rd!', 'N3w-Passw0rd!')->assertOk();
        $change('N3w-Passw0rd!', 'Old-Passw0rd!')->assertJsonValidationErrors(['password' => 'not used recently']);

        $this->assertDatabaseCount('password_histories', 1);
        $this->assertNotSame('Old-Passw0rd!', $user->passwordHistories()->value('password'), 'Only the hash is kept.');
    }

    public function test_password_history_keeps_only_the_latest_passwords()
    {
        $user = User::factory()->create();

        foreach (range(1, User::PASSWORD_HISTORY + 2) as $i) {
            $user->update(['password' => "Passw0rd-{$i}!"]);
        }

        $this->assertSame(User::PASSWORD_HISTORY, $user->passwordHistories()->count());
    }

    public function test_weak_passwords_are_rejected()
    {
        $user = User::factory()->create();

        foreach (['short1!A' => 'at least 10 characters', 'alllowercase1!' => 'uppercase and one lowercase', 'No-Numbers-Here!' => 'one number', 'NoSymbols12345' => 'one symbol'] as $password => $message) {
            $this->actingAs($user)
                ->putJson('/api/v1/settings/password', [
                    'current_password' => 'password',
                    'password' => $password,
                    'password_confirmation' => $password,
                ])
                ->assertJsonValidationErrors(['password' => $message]);
        }
    }
}
