<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->foreignId('office_id')->nullable()->after('sender_id')->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('revision')->default(1)->after('status');
            $table->decimal('budget', 14, 2)->nullable()->after('file_size');
            // Share of the budget that counts toward the GAD budget (HGDG), fixed when the proposal is returned.
            $table->unsignedTinyInteger('gad_attribution_percent')->nullable()->after('rating');
            // When the current revision was submitted (created_at stays the date of the first submission).
            $table->timestamp('submitted_at')->nullable()->after('graded_excel_path');

            $table->index(['status', 'submitted_at']);
        });

        DB::table('proposals')->whereNull('submitted_at')->update(['submitted_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropIndex(['status', 'submitted_at']);
            $table->dropConstrainedForeignId('office_id');
            $table->dropColumn(['revision', 'budget', 'gad_attribution_percent', 'submitted_at']);
        });
    }
};
