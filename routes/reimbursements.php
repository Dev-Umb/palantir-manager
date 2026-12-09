<?php

use App\Http\Controllers\ReimbursementBatchController;
use App\Http\Controllers\ReimbursementController;
use App\Http\Controllers\ReimbursementDraftController;
use App\Http\Controllers\ReimbursementEvidenceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'reimbursement-access'])->prefix('reimbursements')->name('reimbursements.')->group(function (): void {
    Route::get('/', [ReimbursementController::class, 'index'])->name('index');
    Route::get('/create', [ReimbursementController::class, 'create'])->name('create');
    Route::post('/drafts', [ReimbursementDraftController::class, 'store'])->middleware('throttle:120,1')->name('drafts.store');
    Route::prefix('batches')->name('batches.')->middleware('throttle:240,1')->group(function (): void {
        Route::get('/', [ReimbursementBatchController::class, 'index'])->name('index');
        Route::post('/', [ReimbursementBatchController::class, 'store'])->name('store');
        Route::get('/{batch}', [ReimbursementBatchController::class, 'show'])->whereUuid('batch')->name('show');
        Route::post('/{batch}/files/bulk', [ReimbursementBatchController::class, 'bulkReserve'])->whereUuid('batch')->name('bulk-reserve');
        Route::post('/{batch}/files/bulk-confirm', [ReimbursementBatchController::class, 'bulkConfirm'])->whereUuid('batch')->name('bulk-confirm');
        Route::post('/{batch}/files', [ReimbursementBatchController::class, 'reserve'])->whereUuid('batch')->name('reserve');
        Route::post('/{batch}/start', [ReimbursementBatchController::class, 'start'])->whereUuid('batch')->name('start');
        Route::post('/{batch}/files/{file}/confirm', [ReimbursementBatchController::class, 'confirm'])->name('confirm');
    });
    Route::get('/drafts', [ReimbursementDraftController::class, 'index'])->name('drafts.index');
    Route::get('/drafts/{draft}', [ReimbursementDraftController::class, 'show'])->whereUuid('draft')->name('drafts.show');
    Route::put('/drafts/{draft}', [ReimbursementDraftController::class, 'update'])->whereUuid('draft')->middleware('throttle:120,1')->name('drafts.update');
    Route::delete('/drafts/{draft}', [ReimbursementDraftController::class, 'destroy'])->whereUuid('draft')->middleware('throttle:30,1')->name('drafts.destroy');
    Route::get('/drafts/{draft}/files/{upload}', [ReimbursementDraftController::class, 'file'])->whereUuid('draft')->name('drafts.file');
    Route::get('/approvals', [ReimbursementController::class, 'approvals'])->name('approvals');
    Route::get('/options', [ReimbursementController::class, 'options'])->name('options');
    Route::post('/', [ReimbursementController::class, 'submit'])->middleware('throttle:30,1')->name('submit');
    Route::post('/uploads', [ReimbursementController::class, 'upload'])->middleware('throttle:30,1')->name('upload');
    Route::post('/uploads/{upload}/recognize', [ReimbursementController::class, 'recognizeInvoice'])->middleware('throttle:12,1')->name('uploads.recognize');
    Route::get('/uploads/{upload}/evidence', [ReimbursementEvidenceController::class, 'show'])->name('uploads.evidence');
    Route::post('/uploads/{upload}/evidence', [ReimbursementEvidenceController::class, 'start'])->middleware('throttle:60,1')->name('uploads.evidence.start');
    Route::post('/uploads/{upload}/evidence/review', [ReimbursementEvidenceController::class, 'review'])->middleware('throttle:60,1')->name('uploads.evidence.review');
    Route::get('/uploads/{upload}/preview', [ReimbursementEvidenceController::class, 'preview'])->name('uploads.preview');
    Route::get('/workflow', [ReimbursementController::class, 'workflow'])->name('workflow');
    Route::put('/workflow', [ReimbursementController::class, 'saveWorkflow'])->name('workflow.save');
    Route::get('/notices', [ReimbursementController::class, 'notices'])->name('notices');
    Route::patch('/notices/{notice}/read', [ReimbursementController::class, 'readNotice'])->name('notices.read');
    Route::get('/versions/{version}', [ReimbursementController::class, 'show'])->name('show');
    Route::post('/versions/{version}/withdraw', [ReimbursementController::class, 'withdraw'])->middleware('throttle:30,1')->name('withdraw');
    Route::post('/versions/{version}/decision', [ReimbursementController::class, 'decide'])->name('decide');
    Route::get('/versions/{version}/invoices.zip', [ReimbursementController::class, 'zip'])->name('zip');
    Route::get('/versions/{version}/files/{upload}', [ReimbursementController::class, 'file'])->name('file');
});
