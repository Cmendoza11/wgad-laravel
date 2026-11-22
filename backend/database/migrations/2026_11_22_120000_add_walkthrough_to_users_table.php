<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The guided tours (walkthroughs) a user has finished or skipped, e.g. ["proponent"], so a tour shows once per
 * account on any device. Emptied from Settings → Walkthrough to see them again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('walkthrough_completed')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('walkthrough_completed');
        });
    }
};
