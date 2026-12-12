<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('excel_quotation_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160)->default('新报价');
            $table->string('status', 32)->default('awaiting_template');
            $table->uuid('template_file_id')->nullable();
            $table->uuid('latest_output_file_id')->nullable();
            $table->json('workbook_blueprint')->nullable();
            $table->json('parameter_ledger')->nullable();
            $table->json('fill_plan')->nullable();
            $table->unsignedInteger('plan_version')->default(0);
            $table->string('active_run_status', 24)->nullable();
            $table->text('active_run_error')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'updated_at']);
        });
        Schema::create('excel_quotation_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('session_id')->constrained('excel_quotation_sessions')->cascadeOnDelete();
            $table->string('role', 16);
            $table->text('content')->nullable();
            $table->json('cards')->nullable();
            $table->json('answers')->nullable();
            $table->uuid('client_request_id')->nullable();
            $table->string('status', 24)->default('completed');
            $table->timestamps();
            $table->unique(['session_id', 'client_request_id'], 'excel_turn_request_unique');
        });
        Schema::create('excel_quotation_files', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('session_id')->constrained('excel_quotation_sessions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->unsignedInteger('revision')->default(0);
            $table->string('original_name');
            $table->string('stored_disk', 32);
            $table->string('stored_path', 500);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->unique(['session_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excel_quotation_files');
        Schema::dropIfExists('excel_quotation_messages');
        Schema::dropIfExists('excel_quotation_sessions');
    }
};
