<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Earlier evaluations of a proposal. When a proponent submits a revised document, the returned evaluation
 * (file, scores, rating, graded workbook) is copied here and the proposal starts a new round.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposal_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('revision');
            $table->string('title');
            $table->string('file_path');
            $table->string('original_filename');
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('file_size');
            $table->decimal('budget', 14, 2)->nullable();
            $table->foreignId('scorer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('total_score', 5, 2)->nullable();
            $table->string('rating', 32)->nullable();
            $table->unsignedTinyInteger('gad_attribution_percent')->nullable();
            $table->text('scoring_notes')->nullable();
            $table->string('graded_excel_path')->nullable();
            $table->json('item_scores')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();

            $table->unique(['proposal_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_revisions');
    }
};
