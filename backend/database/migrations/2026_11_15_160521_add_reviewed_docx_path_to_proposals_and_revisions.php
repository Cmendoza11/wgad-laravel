<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The proponent's document with the GAD evaluator's comment written into it, produced when a proposal is returned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->string('reviewed_docx_path')->nullable()->after('graded_excel_path');
        });

        Schema::table('proposal_revisions', function (Blueprint $table) {
            $table->string('reviewed_docx_path')->nullable()->after('graded_excel_path');
        });
    }

    public function down(): void
    {
        Schema::table('proposal_revisions', function (Blueprint $table) {
            $table->dropColumn('reviewed_docx_path');
        });

        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('reviewed_docx_path');
        });
    }
};
