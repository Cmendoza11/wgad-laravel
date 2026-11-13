<?php

namespace Database\Factories;

use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Proposal>
 */
class ProposalFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(5),
            'sender_id' => User::factory()->sender(),
            'status' => ProposalStatus::Pending,
            'file_path' => 'proposals/test/'.fake()->uuid().'.pdf',
            'original_filename' => 'proposal.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'budget' => fake()->randomFloat(2, 5000, 500000),
            'submitted_at' => now(),
        ];
    }

    public function grading(User $scorer): static
    {
        return $this->state(fn () => [
            'status' => ProposalStatus::NowGrading,
            'assigned_scorer_id' => $scorer->id,
            'assigned_at' => now(),
        ]);
    }
}
