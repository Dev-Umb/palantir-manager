<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_inquiries', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 24)->unique();
            $table->string('channel', 10);
            $table->char('visitor_hash', 64)->nullable()->unique();
            $table->timestamp('expires_at')->nullable();
            $table->string('mail_key', 100)->nullable()->unique();
            $table->text('contact');
            $table->text('subject');
            $table->string('source', 160)->nullable();
            $table->string('language', 8)->nullable();
            $table->boolean('unread')->default(true);
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('last_activity_at');
            $table->timestamps();
            $table->index(['channel', 'last_activity_at']);
            $table->index(['closed_at', 'unread', 'last_activity_at']);
        });

        Schema::create('website_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('website_inquiry_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('sender', 10);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->text('attachments')->nullable();
            $table->string('delivery', 16);
            $table->timestamps();
            $table->unique(['website_inquiry_id', 'sender', 'request_id'], 'website_message_request_unique');
            $table->index(['website_inquiry_id', 'id']);
        });

        Schema::create('website_mailboxes', function (Blueprint $table) {
            $table->id();
            $table->string('address')->unique();
            $table->text('password');
            $table->string('epoch', 36)->nullable();
            $table->unsignedBigInteger('cursor')->default(0);
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->char('test_hash', 64)->nullable();
            $table->boolean('sync_failed')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_messages');
        Schema::dropIfExists('website_inquiries');
        Schema::dropIfExists('website_mailboxes');
    }
};
