<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reimbursement_voucher_pdfs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('version_id')->constrained('reimbursement_versions')->restrictOnDelete();
            $table->string('category', 32);
            $table->json('item_indexes');
            $table->unsignedInteger('original_count');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('page_count')->nullable();
            $table->foreignUuid('stored_attachment_id')->nullable()->constrained('stored_attachments')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['version_id', 'category']);
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reimbursement_voucher_pdfs');
    }
};
