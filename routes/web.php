<?php

use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\AiContractIntakeController;
use App\Http\Controllers\AiController;
use App\Http\Controllers\AiQuotationController;
use App\Http\Controllers\AiRunController;
use App\Http\Controllers\AiWriteProposalController;
use App\Http\Controllers\ApprovalSmsController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AttachmentPreviewController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FeishuEventController;
use App\Http\Controllers\FinanceShipmentController;
use App\Http\Controllers\MiniappSessionController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OntologyController;
use App\Http\Controllers\ProjectContractAmountController;
use App\Http\Controllers\ProjectContractUploadController;
use App\Http\Controllers\ProjectCustomerController;
use App\Http\Controllers\ProjectCustomerProfilePreviewController;
use App\Http\Controllers\RbacController;
use App\Http\Controllers\RelationOptionsController;
use App\Http\Controllers\TenderConversionController;
use App\Http\Controllers\VisualizationController;
use App\Http\Controllers\WebWechatLoginController;
use App\Http\Controllers\WechatAccountController;
use App\Http\Controllers\WechatNotificationController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/feishu/events', FeishuEventController::class)
    ->middleware('throttle:feishu-webhook')
    ->name('webhooks.feishu.events');

require __DIR__.'/timebook.php';

Route::post('/miniapp/wechat/login', [WechatAccountController::class, 'login'])->middleware('throttle:10,1')->name('miniapp.wechat.login');

Route::get('/miniapp/session', [MiniappSessionController::class, 'show'])->name('miniapp.session.show');
Route::post('/miniapp/session', [MiniappSessionController::class, 'store'])->middleware('throttle:login')->name('miniapp.session.store');
Route::delete('/miniapp/session', [MiniappSessionController::class, 'destroy'])->name('miniapp.session.destroy');

Route::middleware(['auth', 'throttle:30,1'])->group(function () {
    Route::get('/miniapp/web-login/{id}', [WebWechatLoginController::class, 'inspect']);
    Route::post('/miniapp/web-login/{id}', [WebWechatLoginController::class, 'decide']);
});

Route::middleware('guest')->group(function () {
    Route::post('/login/wechat', [WebWechatLoginController::class, 'create'])->middleware('throttle:6,1');
    Route::get('/login/wechat/{id}', [WebWechatLoginController::class, 'status'])->middleware('throttle:60,1');
    Route::post('/login/wechat/{id}/consume', [WebWechatLoginController::class, 'consume'])->middleware('throttle:10,1');

    Route::get('/login', [AuthController::class, 'login'])->name('login');
    Route::post('/login', [AuthController::class, 'authenticate'])->middleware('throttle:login')->name('login.store');
    Route::get('/register', [AuthController::class, 'register'])->name('register');
    Route::post('/register', [AuthController::class, 'store'])->middleware('throttle:registration')->name('register.store');
});

Route::middleware('auth')->group(function () {
    Route::get('/finance-shipments', [FinanceShipmentController::class, 'index'])->name('finance-shipments.index');
    Route::get('/finance-shipments/ledgers/{ledger}', [FinanceShipmentController::class, 'showLedger'])->name('finance-shipments.ledgers.show');
    Route::put('/finance-shipments/ledgers/{ledger}', [FinanceShipmentController::class, 'saveLedger'])->name('finance-shipments.ledgers.save');
    Route::post('/finance-shipments/ledgers/{ledger}/preview', [FinanceShipmentController::class, 'previewLedger'])->name('finance-shipments.ledgers.preview');
    Route::post('/finance-shipments/ledgers/{ledger}/commit', [FinanceShipmentController::class, 'commitLedger'])->name('finance-shipments.ledgers.commit');
    Route::put('/finance-shipments/ledgers/{ledger}/association', [FinanceShipmentController::class, 'associate'])->name('finance-shipments.ledgers.associate');
    Route::put('/finance-shipments/ledgers/{ledger}/title', [FinanceShipmentController::class, 'renameLedger'])->name('finance-shipments.ledgers.rename');
    Route::put('/finance-shipments/{project}/title', [FinanceShipmentController::class, 'renameProject'])->name('finance-shipments.rename');
    Route::get('/finance-shipments/{project}', [FinanceShipmentController::class, 'show'])->name('finance-shipments.show');
    Route::put('/finance-shipments/{project}', [FinanceShipmentController::class, 'save'])->name('finance-shipments.save');
    Route::post('/finance-shipments/{project}/preview', [FinanceShipmentController::class, 'preview'])->name('finance-shipments.preview');
    Route::post('/finance-shipments/{project}/commit', [FinanceShipmentController::class, 'commit'])->name('finance-shipments.commit');
    Route::post('/settings/wechat/code', [WechatAccountController::class, 'issue'])->middleware('throttle:6,1')->name('settings.wechat.code');
    Route::post('/miniapp/wechat/refresh', [WechatAccountController::class, 'refresh'])->middleware('throttle:10,1')->name('miniapp.wechat.refresh');
    Route::get('/miniapp/approval-sms', [ApprovalSmsController::class, 'show']);
    Route::post('/miniapp/approval-sms', [ApprovalSmsController::class, 'update'])->middleware('throttle:10,1');
    Route::get('/miniapp/wechat/subscriptions', [WechatNotificationController::class, 'status'])->name('miniapp.wechat.subscriptions.show');
    Route::post('/miniapp/wechat/subscriptions', [WechatNotificationController::class, 'store'])->middleware('throttle:12,1')->name('miniapp.wechat.subscriptions.store');
    Route::delete('/settings/wechat', [WechatAccountController::class, 'destroy'])->middleware('throttle:6,1')->name('settings.wechat.destroy');
    Route::get('/settings', [AccountSettingsController::class, 'index'])->name('settings.index');
    Route::put('/settings/email', [AccountSettingsController::class, 'updateEmail'])->middleware('throttle:6,1')->name('settings.email');
    Route::put('/settings/password', [AccountSettingsController::class, 'updatePassword'])->middleware('throttle:6,1')->name('settings.password');

    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/visualization', VisualizationController::class)->middleware('permission:dashboard.view')->name('visualization');
    Route::get('/', VisualizationController::class)->middleware('permission:dashboard.view')->name('home');
    Route::get('/dashboard', DashboardController::class)->middleware('permission:dashboard.view')->name('dashboard');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::patch('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::patch('/tender-notifications/{notification}/read', [NotificationController::class, 'markTenderRead'])
        ->name('tender-notifications.read');
    Route::middleware('permission:ai.harness.view')->group(function () {
        Route::get('/ai', [AiController::class, 'index'])->name('ai.index');
        Route::get('/ai/contracts', [AiContractIntakeController::class, 'index'])->name('ai.contracts.index');
        Route::get('/ai/contracts/projects', [AiContractIntakeController::class, 'projects'])->name('ai.contracts.projects');
        Route::get('/ai/contracts/projects/{project}', [AiContractIntakeController::class, 'project'])->name('ai.contracts.project');
        Route::post('/ai/contracts', [AiContractIntakeController::class, 'store'])->middleware('throttle:ai-post')->name('ai.contracts.store');
        Route::get('/ai/contracts/{intake}', [AiContractIntakeController::class, 'show'])->name('ai.contracts.show');
        Route::post('/ai/contracts/{intake}/retry', [AiContractIntakeController::class, 'retry'])->middleware('throttle:ai-post')->name('ai.contracts.retry');
        Route::post('/ai/contracts/{intake}/preview', [AiContractIntakeController::class, 'preview'])->middleware('throttle:ai-post')->name('ai.contracts.preview');
        Route::post('/ai/contracts/{intake}/confirm', [AiContractIntakeController::class, 'confirm'])->middleware('throttle:ai-post')->name('ai.contracts.confirm');
        Route::post('/ai/runs/{run}/quotations/{artifact}', [AiQuotationController::class, 'generate'])->middleware('throttle:ai-post')->name('ai.quotations.generate');
        Route::get('/ai/runs/{run}/quotations/{artifact}/download', [AiQuotationController::class, 'download'])->name('ai.quotations.download');
        Route::post('/ai/runs', [AiRunController::class, 'store'])->middleware('throttle:ai-post')->name('ai.runs.store');
        Route::get('/ai/runs/{run}', [AiRunController::class, 'show'])->name('ai.runs.show');
        Route::get('/ai/runs/{run}/events', [AiRunController::class, 'events'])->name('ai.runs.events');
        Route::post('/ai/runs/{run}/cancel', [AiRunController::class, 'cancel'])->middleware('throttle:ai-post')->name('ai.runs.cancel');
        Route::post('/ai/runs/{run}/proposals/{proposal}/confirm', [AiWriteProposalController::class, 'confirm'])
            ->middleware('throttle:ai-post')
            ->name('ai.proposals.confirm');
        Route::post('/ai/runs/{run}/proposals/{proposal}/reject', [AiWriteProposalController::class, 'reject'])
            ->middleware('throttle:ai-post')
            ->name('ai.proposals.reject');
        Route::post('/ai/messages', [AiController::class, 'messages'])->middleware('throttle:ai-post')->name('ai.messages');
        Route::get('/ai/conversations/{conversation}', [AiController::class, 'show'])->name('ai.conversations.show');
    });
    Route::get('/attachment-previews/{record}/{field}/{index?}', [AttachmentPreviewController::class, 'show'])
        ->whereNumber('index')->name('attachments.preview');
    Route::get('/attachment-content/{record}/{field}/{index?}', [AttachmentPreviewController::class, 'content'])
        ->whereNumber('index')->name('attachments.content');
    Route::get('/attachments/{record}/{field}/{index?}', AttachmentController::class)
        ->whereNumber('index')
        ->name('attachments.download');

    Route::post('/projects/{project}/contract-uploads', ProjectContractUploadController::class)
        ->middleware('throttle:20,1')->name('projects.contract-uploads.store');

    Route::get('/relation-options', RelationOptionsController::class)->name('relation-options.index');
    Route::post('/projects/{project}/contract-amount/sync', ProjectContractAmountController::class)
        ->name('projects.contract-amount.sync');
    Route::get('/project-customers/{customer}', [ProjectCustomerController::class, 'show'])->name('project-customers.show');
    Route::post('/project-customers', [ProjectCustomerController::class, 'store'])->name('project-customers.store');
    Route::post('/project-customer-profile/preview', ProjectCustomerProfilePreviewController::class)
        ->name('project-customer-profile.preview');
    Route::put('/project-customers/{customer}', [ProjectCustomerController::class, 'update'])->name('project-customers.update');
    Route::post('/project-customers/{customer}/contacts', [ProjectCustomerController::class, 'storeContact'])->name('project-customers.contacts.store');
    Route::put('/project-customers/{customer}/contacts/{contact}', [ProjectCustomerController::class, 'updateContact'])->name('project-customers.contacts.update');
    Route::get('/objects/{object}/export.csv', [OntologyController::class, 'exportCsv'])->name('objects.export');
    Route::get('/objects/{object?}', [OntologyController::class, 'index'])->name('objects.index');
    Route::post('/objects/{object}', [OntologyController::class, 'store'])->name('objects.store');
    Route::put('/records/{record}', [OntologyController::class, 'update'])->name('records.update');
    Route::delete('/records/{record}', [OntologyController::class, 'destroy'])->name('records.destroy');
    Route::post('/records/{record}/convert-to-project', TenderConversionController::class)
        ->name('tenders.convert');

    Route::middleware('permission:rbac.manage')->group(function () {
        Route::post('/admin/users/{user}/wechat/code', [WechatAccountController::class, 'adminIssue'])->middleware('throttle:6,1')->name('rbac.users.wechat.code');
        Route::delete('/admin/users/{user}/wechat', [WechatAccountController::class, 'adminDestroy'])->middleware('throttle:6,1')->name('rbac.users.wechat.destroy');
        Route::put('/admin/users/{user}/password', [RbacController::class, 'resetPassword'])->middleware('throttle:6,1')->name('rbac.users.password');
        Route::get('/admin/rbac', [RbacController::class, 'index'])->name('rbac.index');
        Route::put('/admin/users/{user}/roles', [RbacController::class, 'updateUserRoles'])->name('rbac.users.roles');
        Route::delete('/admin/users/{user}', [RbacController::class, 'destroyUser'])->name('rbac.users.destroy');
        Route::put('/admin/roles/{role}/permissions', [RbacController::class, 'updateRolePermissions'])->name('rbac.roles.permissions');
    });
});

require __DIR__.'/procurement_hub.php';

require __DIR__.'/quotations.php';

require __DIR__.'/support_library.php';

require __DIR__.'/reimbursements.php';

require __DIR__.'/material_arrivals.php';

require __DIR__.'/template_accessories.php';

require __DIR__.'/excel_quotation.php';
