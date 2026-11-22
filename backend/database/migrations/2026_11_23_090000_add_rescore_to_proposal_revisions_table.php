<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Re-scoring keeps the earlier evaluation: before a scorer reopens a returned proposal, its score, rating, item scores
 * and files are saved as a proposal_revisions row of kind "rescore", with the reason and who reopened it. A revision
 * number can now have several rows (the proponent's revision, and each re-score of it), so the unique key becomes a
 * plain index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_revisions', function (Blueprint $table) {
            $table->string('kind', 16)->default('revision');
            $table->text('reason')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
        });

        Schema::table('proposal_revisions', function (Blueprint $table) {
            $table->index(['proposal_id', 'revision']);
            $table->dropUnique(['proposal_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::table('proposal_revisions', function (Blueprint $table) {
            $table->unique(['proposal_id', 'revision']);
            $table->dropIndex(['proposal_id', 'revision']);
            $table->dropConstrainedForeignId('reopened_by');
            $table->dropColumn(['kind', 'reason', 'reopened_at']);
        });
    }
};
