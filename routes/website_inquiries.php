<?php

use App\Http\Controllers\WebsiteInboxController;
use App\Http\Controllers\WebsiteInquiryController;
use App\Http\Middleware\EnsureWebsiteAdmin;
use App\Http\Middleware\EnsureWebsiteVisitor;
use Illuminate\Support\Facades\Route;

Route::prefix('api/inquiries')->middleware(EnsureWebsiteVisitor::class)->name('website.visitor.')->group(function () {
    Route::get('status', [WebsiteInquiryController::class, 'status'])->middleware('throttle:website-read')->name('status');
    Route::get('conversation', [WebsiteInquiryController::class, 'show'])->middleware('throttle:website-read')->name('show');
    Route::post('conversation', [WebsiteInquiryController::class, 'start'])->middleware('throttle:website-start')->name('start');
    Route::post('messages', [WebsiteInquiryController::class, 'store'])->middleware('throttle:website-write')->name('message');
});

Route::middleware(['web', 'auth', EnsureWebsiteAdmin::class])->prefix('admin/website-inquiries')->name('website.inbox.')->group(function () {
    Route::get('/', [WebsiteInboxController::class, 'index'])->name('index');
    Route::get('/threads', [WebsiteInboxController::class, 'threads'])->name('threads');
    Route::get('/threads/{id}', [WebsiteInboxController::class, 'show'])->whereNumber('id')->name('show');
    Route::post('/threads/{id}/read', [WebsiteInboxController::class, 'read'])->whereNumber('id')->name('read');
    Route::post('/threads/{id}/reply', [WebsiteInboxController::class, 'reply'])->whereNumber('id')->middleware('throttle:30,1')->name('reply');
    Route::patch('/threads/{id}', [WebsiteInboxController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/mailbox/connect', [WebsiteInboxController::class, 'connect'])->middleware('throttle:4,1')->name('connect');
    Route::post('/mailbox/sync', [WebsiteInboxController::class, 'sync'])->middleware('throttle:6,1')->name('sync');
});
