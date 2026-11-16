<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The main scorer can pass proposals to other scorers for help. While a helper has it, delegated_by is the main
 * scorer; the helper scores it and submits it back (helper_submitted_at), and the main scorer returns it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->foreignId('delegated_by')->nullable()->after('assigned_scorer_id')->constrained('users')->nullOnDelete();
            $table->foreignId('helper_scorer_id')->nullable()->after('delegated_by')->constrained('users')->nullOnDelete();
            $table->timestamp('helper_submitted_at')->nullable()->after('accepted_at');
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delegated_by');
            $table->dropConstrainedForeignId('helper_scorer_id');
            $table->dropColumn('helper_submitted_at');
        });
    }
};
