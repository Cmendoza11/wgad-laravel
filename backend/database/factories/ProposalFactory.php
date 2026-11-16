<?php

namespace Database\Factories;

use App\Enums\GadRating;
use App\Enums\ProposalStatus;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Gad\ScoreCalculator;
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

    /**
     * Returned to the proponent with a final score (the rating and budget share follow from the score).
     */
    public function finished(User $scorer): static
    {
        return $this->state(function () use ($scorer) {
            $total = fake()->randomFloat(2, 0, 20);

            return [
                'status' => ProposalStatus::Finished,
                'assigned_scorer_id' => $scorer->id,
                'assigned_at' => now()->subDays(7),
                'total_score' => $total,
                'rating' => GadRating::fromScore($total),
                'gad_attribution_percent' => app(ScoreCalculator::class)->attributionPercent($total),
                'returned_at' => now(),
            ];
        });
    }

    /**
     * Turned away by the scorer before scoring, with one of the ready-made reasons.
     */
    public function rejected(User $scorer): static
    {
        return $this->state(fn () => [
            'status' => ProposalStatus::Rejected,
            'assigned_scorer_id' => $scorer->id,
            'assigned_at' => now()->subDay(),
            'rejection_reason' => fake()->randomElement(['wrong_document', 'incomplete', 'no_gender_content']),
            'rejected_at' => now(),
            'rejected_by' => $scorer->id,
        ]);
    }
}
