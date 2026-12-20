<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reimbursement_draft_voucher_pdfs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('draft_id')->constrained('reimbursement_drafts')->cascadeOnDelete();
            $table->string('category', 32);
            $table->char('fingerprint', 64);
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('page_count')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->timestamps();
            $table->unique(['draft_id', 'category']);
            $table->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reimbursement_draft_voucher_pdfs');
    }
};
