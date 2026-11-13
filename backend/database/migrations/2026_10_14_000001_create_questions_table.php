<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('questions', function (Blueprint $table) {
            $table->id();
            $table->string('item_code', 16)->unique();
            // Main items (1–10) have no parent; sub-items (3.1, 6.2, ...) point at their main item.
            $table->string('parent_code', 16)->nullable()->index();
            $table->string('category', 128);
            $table->text('question_text');
            $table->decimal('max_score', 5, 2);
            $table->json('allowed_scores');
            $table->unsignedInteger('sort_order')->default(0)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedInteger('excel_row')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('questions');
    }
};
