<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_station_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('original_name', 200);
            $table->string('disk', 32);
            $table->string('object_key')->unique();
            $table->unsignedBigInteger('size');
            $table->string('mime', 64);
            $table->string('sha256', 64)->nullable();
            $table->foreignUuid('stored_attachment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUuid('upload_id')->nullable()->unique()->constrained('reimbursement_uploads')->restrictOnDelete();
            $table->string('recognition_status', 24)->default('uploading');
            $table->string('category', 32)->nullable();
            $table->string('expense_type', 32)->nullable();
            $table->string('voucher_label', 32)->nullable();
            $table->date('occurred_on')->nullable();
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->unsignedSmallInteger('item_count')->default(0);
            $table->string('invoice_number', 100)->nullable();
            $table->string('summary', 200)->nullable();
            $table->json('recognition_result')->nullable();
            $table->json('manual_items')->nullable();
            $table->boolean('is_manually_edited')->default(false);
            $table->timestamp('manually_edited_at')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->json('issues')->nullable();
            $table->text('error_message')->nullable();
            $table->string('reimbursement_status', 24)->default('available');
            $table->foreignUuid('draft_id')->nullable()->constrained('reimbursement_drafts')->restrictOnDelete();
            $table->foreignId('reimbursement_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reimbursement_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reimbursed_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['user_id', 'deleted_at', 'reimbursement_status', 'occurred_on', 'created_at'], 'station_owner_date');
            $table->index(['user_id', 'deleted_at', 'reimbursement_status', 'category'], 'station_owner_category');
            $table->index(['user_id', 'deleted_at', 'sha256'], 'station_owner_sha');
            $table->index(['user_id', 'deleted_at', 'invoice_number'], 'station_owner_number');
            $table->index('draft_id');
            $table->index(['reimbursement_id', 'reimbursement_status'], 'station_reimbursement');
            $table->index(['recognition_status', 'updated_at'], 'station_recognition');
        });
        Schema::table('reimbursement_batches', function (Blueprint $table): void {
            $table->string('source', 24)->default('upload');
        });
    }

    public function down(): void
    {
        Schema::table('reimbursement_batches', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
        Schema::dropIfExists('invoice_station_items');
    }
};
