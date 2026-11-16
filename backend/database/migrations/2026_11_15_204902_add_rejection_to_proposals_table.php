<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A scorer may turn a submitted proposal away before scoring it (wrong file, incomplete, ...), with a reason
 * the proponent sees. The proposal's status becomes "rejected" (proposals.status is a free string column).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->string('rejection_reason')->nullable()->after('scoring_notes');
            $table->text('rejection_note')->nullable()->after('rejection_reason');
            $table->timestamp('rejected_at')->nullable()->after('rejection_note');
            $table->foreignId('rejected_by')->nullable()->after('rejected_at')->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable()->after('assigned_at');
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['rejection_reason', 'rejection_note', 'rejected_at', 'accepted_at']);
        });
    }
};
