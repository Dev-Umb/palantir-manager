<?php

use App\Http\Controllers\ExcelQuotationController;
use App\Http\Middleware\EnsureExcelQuotationEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', EnsureExcelQuotationEnabled::class])
    ->prefix('miniapp/quotation-assistant/sessions')->name('excel-quotation.')
    ->controller(ExcelQuotationController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('throttle:30,1,excel-store')->name('store');
        Route::get('/{session}', 'show')->name('show');
        Route::post('/{session}/template', 'template')->middleware('throttle:12,1,excel-template')->name('template');
        Route::post('/{session}/messages', 'message')->middleware('throttle:30,1,excel-message')->name('message');
        Route::patch('/{session}/fill-plan', 'adjust')->middleware('throttle:60,1,excel-adjust')->name('adjust');
        Route::post('/{session}/generate', 'generate')->middleware('throttle:12,1,excel-generate')->name('generate');
        Route::get('/{session}/files/{file}/download', 'download')->scopeBindings()->name('download');
    });
