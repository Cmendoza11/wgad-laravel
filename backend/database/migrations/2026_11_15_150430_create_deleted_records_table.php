<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The recycle bin: a copy of every deleted account, proposal and college/office, kept apart from the live
     * tables so an administrator can see what was deleted, by whom, and restore it (App\Support\RecycleBin).
     */
    public function up(): void
    {
        Schema::create('deleted_records', function (Blueprint $table) {
            $table->id();
            $table->string('record_type', 20);
            $table->unsignedBigInteger('record_id');
            $table->string('label');
            $table->json('snapshot');
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at')->useCurrent();
            $table->foreignId('restored_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('restored_at')->nullable();

            $table->index(['record_type', 'record_id']);
            $table->index('restored_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_records');
    }
};
