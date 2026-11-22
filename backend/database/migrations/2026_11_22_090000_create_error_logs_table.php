<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Error logs: every unhandled server error (500) and failed background job, kept in the database so the administrator
 * can see, trace and resolve them without access to the server's log files. The same error repeating while it is still
 * open is one row with a growing occurrence count (fingerprint = exception class + file + line + source).
 *
 * audit_logs.request_id: the ID of the HTTP request (also sent back as the X-Request-Id header) that wrote the entry,
 * so an error can be traced to what the user did in the same request.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_logs', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 40)->index();
            $table->string('source', 16)->default('web');
            $table->string('exception', 255);
            $table->text('message');
            $table->string('file', 255)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->text('trace')->nullable();
            $table->string('method', 10)->nullable();
            $table->string('url', 500)->nullable();
            $table->string('route', 150)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->uuid('request_id')->nullable()->index();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->timestamp('resolved_at')->nullable()->index();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->uuid('request_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['request_id']);
            $table->dropColumn('request_id');
        });

        Schema::dropIfExists('error_logs');
    }
};
