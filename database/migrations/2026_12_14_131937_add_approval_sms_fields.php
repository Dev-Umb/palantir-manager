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
        Schema::table('wechat_account_bindings', function (Blueprint $table): void {
            $table->text('sms_phone')->nullable();
            $table->uuid('sms_version')->nullable();
            $table->boolean('sms_prompted')->default(false);
        });
        Schema::table('reimbursement_notices', function (Blueprint $table): void {
            $table->uuid('sms_version')->nullable();
            $table->string('sms_status', 16)->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reimbursement_notices', function (Blueprint $table): void {
            $table->dropIndex(['sms_status']);
            $table->dropColumn(['sms_version', 'sms_status']);
        });
        Schema::table('wechat_account_bindings', function (Blueprint $table): void {
            $table->dropColumn(['sms_phone', 'sms_version', 'sms_prompted']);
        });
    }
};
