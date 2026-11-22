<?php

namespace Database\Factories;

use App\Models\ErrorLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ErrorLog>
 */
class ErrorLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fingerprint' => sha1(Str::random()),
            'source' => 'web',
            'exception' => 'RuntimeException',
            'message' => fake()->sentence(),
            'file' => 'app/Http/Controllers/ExampleController.php',
            'line' => fake()->numberBetween(10, 300),
            'trace' => "#0 app/Http/Controllers/ExampleController.php:42 App\Http\Controllers\ExampleController->show()",
            'method' => 'GET',
            'url' => 'http://localhost/api/example',
            'route' => 'example.show',
            'ip_address' => '127.0.0.1',
            'request_id' => (string) Str::uuid(),
            'occurrences' => 1,
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ];
    }

    public function resolved(?User $by = null, mixed $at = null): static
    {
        return $this->state(fn () => [
            'resolved_at' => $at ?? now(),
            'resolved_by' => $by?->id ?? User::factory()->admin(),
        ]);
    }
}
