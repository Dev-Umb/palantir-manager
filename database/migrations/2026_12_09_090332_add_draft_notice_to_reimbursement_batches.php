<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('reimbursement_batches', function (Blueprint $table): void {
            $table->string('draft_notice_status')->nullable()->index();
            $table->string('draft_notice_binding')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reimbursement_batches', function (Blueprint $table): void {
            $table->dropIndex(['draft_notice_status']);
            $table->dropColumn(['draft_notice_status', 'draft_notice_binding']);
        });
    }
};
