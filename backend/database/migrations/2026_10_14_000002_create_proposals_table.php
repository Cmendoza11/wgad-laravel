<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposals', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->foreignId('sender_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('assigned_scorer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16)->default('pending')->index();
            $table->string('file_path');
            $table->string('original_filename');
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('file_size');
            $table->decimal('total_score', 5, 2)->nullable();
            $table->string('rating', 32)->nullable();
            $table->text('scoring_notes')->nullable();
            $table->string('graded_excel_path')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['assigned_scorer_id', 'status']);
            $table->index(['sender_id', 'created_at']);
        });

        Schema::create('proposal_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scorer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('score', 5, 2)->nullable();
            $table->text('comment')->nullable();
            $table->timestamps();

            $table->unique(['proposal_id', 'question_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_scores');
        Schema::dropIfExists('proposals');
    }
};
