<?php

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Admin\AgentController;
use App\Http\Controllers\Admin\AgentCreatorController;
use App\Http\Controllers\Admin\AgentRequestController;
use App\Http\Controllers\Admin\ApplicationController as AdminApplicationController;
use App\Http\Controllers\Admin\BulkPasswordController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\GiftController;
use App\Http\Controllers\Admin\GiftEligibilityController;
use App\Http\Controllers\Admin\GstDatabaseUpdateController;
use App\Http\Controllers\Admin\GstReminderController;
use App\Http\Controllers\Admin\LeadController;
use App\Http\Controllers\Admin\MarginPayoutController;
use App\Http\Controllers\Admin\MarketerController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\PayoutController;
use App\Http\Controllers\Admin\ServiceController as AdminServiceController;
use App\Http\Controllers\Admin\ServiceDeploymentController;
use App\Http\Controllers\Admin\ServicePreviewController;
use App\Http\Controllers\Admin\SystemHealthController;
use App\Http\Controllers\Admin\TabBadgeController;
use App\Http\Controllers\Admin\TeamController;
use App\Http\Controllers\Agent\ApplicationController as AgentApplicationController;
use App\Http\Controllers\Agent\CommissionController;
use App\Http\Controllers\Agent\CouponController;
use App\Http\Controllers\Agent\DashboardController as AgentDashboardController;
use App\Http\Controllers\Agent\MarginLedgerController;
use App\Http\Controllers\Agent\SubAgentController;
use App\Http\Controllers\Agent\SubAgentPricingController;
use App\Http\Controllers\AgentCreator\AgentController as AgentCreatorAgentController;
use App\Http\Controllers\ApplicationDocumentController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Front\ApplicationController;
use App\Http\Controllers\Front\ItrLookupController;
use App\Http\Controllers\Front\PageController;
use App\Http\Controllers\Front\ServiceController;
use App\Http\Controllers\Front\ServiceDraftController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SpecialistReviewController;
use App\Http\Controllers\StorageMediaController;
use App\Http\Controllers\Team\DashboardController;
use App\Http\Middleware\ResolveServiceRateCard;
use App\Models\Application;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

// Deprecated KPI and Switch Server routes moved/removed
/*
|--------------------------------------------------------------------------
| Public

|--------------------------------------------------------------------------
*/

Route::get('/create-dummies', function () {
    $service = Service::where('slug', 'like', '%itr%')->first();
    if (! $service) {
        return 'ITR service not found';
    }

    $agent = User::where('role', 'AGENT')->first();

    Application::factory(10)->create([
        'service_id' => $service->id,
        'agent_id' => $agent ? $agent->id : User::factory()->create(['role' => 'AGENT'])->id,
        'status' => ApplicationStatus::IN_PROGRESS,
        'payment_status' => PaymentStatus::PAID,
        'form_data' => [
            'applicant_name' => 'Dummy User '.rand(1000, 9999),
            'pan_number' => 'ABCDE'.rand(1000, 9999).'F',
            'mobile' => '9876543210',
        ],
    ]);

    return 'Dummies created';
});

Route::get('/', function () {
    if (! auth()->check()) {
        return redirect()->route('admin.dashboard');
    }

    $user = auth()->user();
    $role = strtoupper((string) $user->role);

    if ($user->isAdmin()) {
        return redirect()->route('admin.dashboard');
    }

    return match ($role) {
        'MARKETER' => redirect()->route('marketer.dashboard'),
        'TEAM' => redirect()->route('team.dashboard'),
        'AGENT_CREATOR' => redirect()->route('agent-creator.dashboard'),
        default => redirect()->route('agent.dashboard'),
    };
})->name('home');

// --- NEW PUBLIC TRACKING ROUTE ---
Route::get('/track/{application}', [ApplicationController::class, 'track'])
    ->name('tracking.show')
    ->middleware('signed'); // This is the magic lock!
// ---------------------------------

Route::get('/pages/{slug}', [PageController::class, 'show'])
    ->name('pages.show');

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
*/

Route::middleware('guest')->group(function () {

    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->name('login');

    Route::post('login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
});

Route::middleware('auth')->group(function () {

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    Route::put('password', [PasswordController::class, 'update'])
        ->name('password.update');
});

// The page that shows the "Forgot Password" form
Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])
    ->middleware('guest')
    ->name('password.request');

// The route that actually sends the email
Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
    ->middleware('guest')
    ->name('password.email');

// The link the user clicks inside their email
Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])
    ->middleware('guest')
    ->name('password.reset');

// The route that processes the new password submission
Route::post('/reset-password', [NewPasswordController::class, 'store'])
    ->middleware('guest')
    ->name('password.store');
/*
|--------------------------------------------------------------------------
| Agent Routes
|--------------------------------------------------------------------------
*/
Route::get('/auto-login', [AuthenticatedSessionController::class, 'crossServerLogin']);

Route::middleware(['auth', 'throttle:30,1,application-files:'])->prefix('application-files/{application}')->group(function (): void {
    Route::get('/export/{format}', [ApplicationDocumentController::class, 'export'])->whereIn('format', ['zip', 'pdf'])->name('application.files.export');
    Route::post('/{media}', [ApplicationDocumentController::class, 'update'])->whereNumber('media')->name('application.files.update');
});

Route::post('/agent/validate-coupon', [CouponController::class, 'validateCoupon'])->middleware(['auth', 'agent', 'throttle:60,1,agent-coupon:'])->name('agent.validate_coupon');

Route::middleware(['auth', 'agent', 'sidebar', ResolveServiceRateCard::class])->prefix('services')->group(function () {

    Route::get('/', [ServiceController::class, 'index'])
        ->name('services.index');

    Route::get('/lookup/pincode/{pincode}', [ItrLookupController::class, 'pincode'])
        ->middleware('throttle:60,1,agent-lookup:')->name('services.lookup.pincode');
    Route::get('/lookup/ifsc/{ifsc}', [ItrLookupController::class, 'ifsc'])
        ->middleware('throttle:60,1,agent-lookup:')->name('services.lookup.ifsc');

    Route::get('/{slug}', [ServiceController::class, 'show'])
        ->name('services.show');

    Route::post('/{slug}/quote', [ServiceController::class, 'quote'])->middleware('throttle:90,1,agent-quote:')->name('services.quote');

    Route::post('/{slug}/client-match', [ServiceController::class, 'returningClient'])
        ->middleware('throttle:30,1,agent-client-match:')->name('services.client-match');
    Route::post('/{slug}/previous-client', [ServiceController::class, 'returningClient'])
        ->middleware('throttle:15,1,agent-history:')->name('services.previous-client');
    Route::post('/itr-filing/returning-client', [ServiceController::class, 'returningClient'])
        ->middleware('throttle:15,1,agent-history:')->name('services.returning-client');

    Route::post('/{slug}/draft/part', [ServiceDraftController::class, 'upload'])
        ->middleware('throttle:600,1,agent-upload:')->name('services.draft.upload');
    Route::post('/{slug}/draft', [ServiceDraftController::class, 'store'])
        ->middleware('throttle:60,1,agent-draft:')->name('services.draft.store');
    Route::post('/{slug}/resume', [ServiceDraftController::class, 'resume'])
        ->middleware('throttle:30,1,agent-resume:')->name('services.draft.resume');

    Route::post('/{slug}/apply', [ApplicationController::class, 'store'])
        ->middleware('throttle:20,1,agent-apply:')
        ->name('applications.store');

});

Route::middleware(['auth', 'agent', 'sidebar'])->prefix('agent')->name('agent.')->group(function () {

    Route::get('/dashboard', [AgentDashboardController::class, 'index'])
        ->name('dashboard');

    Route::get('/applications', [AgentApplicationController::class, 'index'])
        ->name('applications.index');

    Route::get('/applications/data', [AgentApplicationController::class, 'data'])
        ->name('applications.data');

    Route::get('/applications/export', [AgentApplicationController::class, 'export'])
        ->name('applications.export');

    Route::get('/applications/{application}/export-single', [AgentApplicationController::class, 'exportSingle'])
        ->name('applications.exportSingle');

    Route::get('/specialist-reviews', [SpecialistReviewController::class, 'index'])->name('reviews.index');
    Route::post('/specialist-reviews/{application}', [SpecialistReviewController::class, 'update'])->name('reviews.update');

    Route::get('/applications/{application}', [AgentApplicationController::class, 'show'])
        ->name('applications.show');

    Route::delete('/applications/{application}', [AgentApplicationController::class, 'destroy'])
        ->name('applications.destroy');

    Route::post('/applications/{id}/restore', [AgentApplicationController::class, 'restore'])
        ->name('applications.restore');

    Route::patch('/applications/{application}/cancel', [AgentApplicationController::class, 'cancel'])
        ->name('applications.cancel');

    Route::patch('/applications/{application}/notes', [AgentApplicationController::class, 'updateNotes'])
        ->name('applications.update-notes');

    Route::get('/documents/{media}', [AgentApplicationController::class, 'viewDocument'])
        ->name('documents.view');

    Route::get('/documents/{media}/download', [AgentApplicationController::class, 'downloadDocument'])
        ->name('documents.download');

    Route::get('/applications/{id}/balance-sheet', [AgentApplicationController::class, 'balanceSheetForm'])->name('applications.balance-sheet');
    Route::post('/applications/{id}/balance-sheet/generate', [AgentApplicationController::class, 'generateBalanceSheetPdf'])->name('applications.balance-sheet.generate');
    Route::get('/applications/{application}/renew-gst-annual', [AgentApplicationController::class, 'renewGstAnnual'])->name('applications.renew-gst-annual');

    // ==========================================
    // PARENT AGENT ONLY: TEAM, PRICING, COMMISSIONS, PAYOUTS & GIFTS
    // ==========================================
    Route::middleware(['parent_agent_only'])->group(function () {

        Route::get('/gifts', [AgentDashboardController::class, 'gifts'])
            ->name('gifts');

        Route::get('/commissions', [CommissionController::class, 'commissions'])
            ->name('commissions');

        Route::get('/commissions/table', [CommissionController::class, 'commissionsTable'])
            ->name('commissions.table');

        Route::get('/payouts', [CommissionController::class, 'payouts'])
            ->name('payouts');

        Route::get('/payouts/table', [CommissionController::class, 'payoutsTable'])
            ->name('payouts.table');

        // Team / Sub-Agents Management
        Route::get('/team', [SubAgentController::class, 'index'])->name('sub-agents.index');
        Route::get('/team/data', [SubAgentController::class, 'data'])->name('sub-agents.data');
        Route::get('/team/create', [SubAgentController::class, 'create'])->name('sub-agents.create');
        Route::post('/team', [SubAgentController::class, 'store'])->name('sub-agents.store');
        Route::get('/team/bulk-create', [SubAgentController::class, 'bulkCreate'])->name('sub-agents.bulk-create');
        Route::post('/team/bulk-store', [SubAgentController::class, 'bulkStore'])->name('sub-agents.bulk-store');
        Route::post('/team/import-csv', [SubAgentController::class, 'importCsv'])->name('sub-agents.import-csv');
        Route::get('/team/download-template', [SubAgentController::class, 'downloadTemplate'])->name('sub-agents.download-template');
        Route::get('/team/{subAgent}/edit', [SubAgentController::class, 'edit'])->name('sub-agents.edit');
        Route::put('/team/{subAgent}', [SubAgentController::class, 'update'])->name('sub-agents.update');
        Route::patch('/team/{subAgent}/toggle-status', [SubAgentController::class, 'toggleStatus'])->name('sub-agents.toggle-status');
        Route::post('/team/{subAgent}/reset-password', [SubAgentController::class, 'resetPassword'])->name('sub-agents.reset-password');
        Route::post('/team/bulk-action', [SubAgentController::class, 'bulkAction'])->name('sub-agents.bulk-action');

        // Custom Team Pricing
        Route::get('/team-pricing', [SubAgentPricingController::class, 'index'])->name('team-pricing.index');
        Route::post('/team-pricing/{slug}', [SubAgentPricingController::class, 'updateTiers'])->name('team-pricing.tiers');
        Route::post('/team-pricing', [SubAgentPricingController::class, 'update'])->name('team-pricing.update');

        // Margin Earnings & Refund Ledger
        Route::get('/margin-ledger', [MarginLedgerController::class, 'index'])->name('margin-ledger.index');
        Route::get('/margin-ledger/data', [MarginLedgerController::class, 'data'])->name('margin-ledger.data');
        Route::get('/margin-ledger/payouts', [MarginLedgerController::class, 'payoutsData'])->name('margin-ledger.payouts');
        Route::post('/margin-ledger/bank-details', [MarginLedgerController::class, 'updateBankDetails'])->name('margin-ledger.update-bank');
    });

});

// ==========================================
//  AGENT CREATOR PORTAL ROUTES (Add Agent Only)
// ==========================================
Route::middleware(['auth', 'agent_creator'])->prefix('agent-creator')->name('agent-creator.')->group(function () {
    Route::get('/dashboard', [AgentCreatorAgentController::class, 'index'])->name('dashboard');
    Route::post('/agents', [AgentCreatorAgentController::class, 'store'])->name('agents.store');
    Route::post('/agents/update-password', [AgentCreatorAgentController::class, 'updatePassword'])
        ->middleware('throttle:15,1')
        ->name('agents.update-password');
});

// ==========================================
//  INTERNAL TEAM DASHBOARD ROUTES
// ==========================================
Route::middleware(['auth', 'team'])->prefix('team')->name('team.')->group(function () {

    // Core Dashboard & Task View
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/applications/{id}', [DashboardController::class, 'show'])->name('applications.show');
    Route::post('/applications/{id}/status', [DashboardController::class, 'updateStatus'])->name('applications.status');

    // Document Management (For Operators)
    Route::post('/applications/{id}/document', [DashboardController::class, 'uploadDocument'])->name('applications.uploadDocument');
    Route::delete('/documents/{id}', [DashboardController::class, 'deleteDocument'])->name('applications.deleteDocument');
    Route::get('/documents/{id}/view', [DashboardController::class, 'viewDocument'])->name('documents.view');
    Route::get('/documents/{id}/download', [DashboardController::class, 'downloadDocument'])->name('documents.download');

    // Balance Sheet Generation (For Operators)
    Route::get('/applications/{id}/balance-sheet', [DashboardController::class, 'balanceSheet'])->name('applications.balance-sheet');
    Route::post('/applications/{id}/balance-sheet', [DashboardController::class, 'generateBalanceSheet'])->name('applications.balance-sheet.generate');

});

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
*/
//

Route::match(['get', 'post'], '/update.php', ServiceDeploymentController::class)
    ->middleware(['b2b.only', 'auth', 'admin', 'throttle:12,1,service-deployment:'])
    ->name('admin.service-deployment');

Route::middleware(['auth', 'admin', 'sidebar'])->prefix('admin')->name('admin.')->group(function () {

    Route::post('/applications/{id}/assign', [AdminApplicationController::class, 'assignTeam'])->name('applications.assign');

    Route::match(['get', 'post'], '/settings/gst-database-update', GstDatabaseUpdateController::class)
        ->middleware('throttle:10,1')->name('gst-database-update');

    Route::get('/settings/system-health', SystemHealthController::class)
        ->name('system-health');

    Route::get('/dashboard', [AdminDashboardController::class, 'index'])
        ->name('dashboard');

    Route::get('/switch-server/{target}', [AdminDashboardController::class, 'switchServer'])
        ->name('switch_server');

    // ==========================================
    // ADMIN: BULK PASSWORD MANAGEMENT
    // ==========================================
    Route::get('/bulk-passwords', [BulkPasswordController::class, 'index'])->name('bulk-passwords.index');
    Route::post('/bulk-passwords', [BulkPasswordController::class, 'update'])->name('bulk-passwords.update');

    // ==========================================
    // ADMIN: TEAM / OPERATOR MANAGEMENT
    // ==========================================
    Route::get('/team', [TeamController::class, 'index'])->name('team.index');

    Route::get('/team/create', [TeamController::class, 'create'])->name('team.create');
    Route::get('/team/{id}/edit', [TeamController::class, 'edit'])->name('team.edit');

    Route::post('/team', [TeamController::class, 'store'])->name('team.store');
    Route::put('/team/{id}', [TeamController::class, 'update'])->name('team.update');

    Route::patch('/team/{id}/toggle-status', [TeamController::class, 'toggleStatus'])->name('team.toggle-status');

    Route::delete('/team/{id}', [TeamController::class, 'destroy'])->name('team.destroy');

    Route::get('/team/{id}/profile', [TeamController::class, 'show'])->name('team.show');
    Route::post('/team/{id}/rates', [TeamController::class, 'saveRates'])->name('team.save-rates');
    Route::get('/team/{id}/payout/create', [TeamController::class, 'createPayout'])->name('team.create-payout');
    Route::post('/team/{id}/payout', [TeamController::class, 'addPayout'])->name('team.add-payout');

    // Remote KPIs removed as requested

    Route::get('/applications', [AdminApplicationController::class, 'index'])
        ->name('applications.index');

    Route::get('/applications/data', [AdminApplicationController::class, 'data'])
        ->name('applications.data');

    Route::get('/applications/export', [AdminApplicationController::class, 'export'])
        ->name('applications.export');

    Route::post('/applications/bulk', [AdminApplicationController::class, 'bulk'])
        ->name('applications.bulk');

    Route::get('/specialist-reviews', [SpecialistReviewController::class, 'index'])->name('reviews.index');
    Route::post('/specialist-reviews/{application}', [SpecialistReviewController::class, 'update'])->name('reviews.update');

    Route::get('/applications/{application}', [AdminApplicationController::class, 'show'])
        ->name('applications.show');

    Route::delete('/applications/{application}', [AdminApplicationController::class, 'destroy'])
        ->name('applications.destroy');

    Route::post('/applications/{id}/restore', [AdminApplicationController::class, 'restore'])
        ->name('applications.restore');

    Route::patch('/applications/{application}/status', [AdminApplicationController::class, 'updateStatus'])
        ->name('applications.updateStatus');
    Route::patch('/applications/{application}/payout-override', [AdminApplicationController::class, 'updatePayoutOverride'])
        ->name('applications.overridePayout');

    Route::patch('/applications/{application}/payment-status', [AdminApplicationController::class, 'updatePaymentStatus'])
        ->name('applications.updatePaymentStatus');

    Route::post('/applications/{application}/documents', [AdminApplicationController::class, 'uploadDocument'])->name('applications.uploadDocument');
    Route::delete('/applications/documents/{media}', [AdminApplicationController::class, 'deleteDocument'])->name('applications.deleteDocument');

    Route::get('/applications/{application}/export-single', [AdminApplicationController::class, 'exportSingle'])
        ->name('applications.exportSingle');

    Route::post('/applications/{application}/credentials', [AdminApplicationController::class, 'storeCredentials'])->name('applications.storeCredentials');

    Route::get('/applications/{id}/balance-sheet', [AdminApplicationController::class, 'balanceSheetForm'])->name('applications.balance-sheet');

    Route::post('/applications/{id}/balance-sheet/generate', [AdminApplicationController::class, 'generateBalanceSheetPdf'])->name('applications.balance-sheet.generate');
    Route::post('/applications/{application}/gst-monthly-filing', [AdminApplicationController::class, 'updateGstMonthlyFiling'])->name('applications.gst-monthly-filing.update');

    /*
    |--------------------------------------------------------------------------
    | Payouts
    |--------------------------------------------------------------------------
    */

    Route::get('/payouts', [PayoutController::class, 'index'])
        ->name('payouts.index');

    Route::get('/payouts/table', [PayoutController::class, 'table'])
        ->name('payouts.table');

    Route::post('/payouts/preview', [PayoutController::class, 'preview'])
        ->name('payouts.preview');

    Route::post('/payouts/generate', [PayoutController::class, 'generate'])
        ->name('payouts.generate');

    Route::post('/payouts/{payout}/paid', [PayoutController::class, 'markPaid'])
        ->name('payouts.markPaid');

    Route::get('/payouts/{payout}', [PayoutController::class, 'show'])
        ->name('payouts.show');

    /*
    |--------------------------------------------------------------------------
    | Agency Margin Payouts (Manual Settlement)
    |--------------------------------------------------------------------------
    */

    Route::get('/margin-payouts', [MarginPayoutController::class, 'index'])
        ->name('margin-payouts.index');

    Route::get('/margin-payouts/table', [MarginPayoutController::class, 'table'])
        ->name('margin-payouts.table');

    Route::get('/margin-payouts/agent/{agent}/accrued', [MarginPayoutController::class, 'accruedDetails'])
        ->name('margin-payouts.accrued');

    Route::post('/margin-payouts/agent/{agent}/settle', [MarginPayoutController::class, 'settle'])
        ->name('margin-payouts.settle');

    Route::get('/margin-payouts/{payout}', [MarginPayoutController::class, 'show'])
        ->name('margin-payouts.show');

    /*
    |--------------------------------------------------------------------------
    | Agents
    |--------------------------------------------------------------------------
    */

    Route::get('/agents', [AgentController::class, 'index'])
        ->name('agents.index');

    Route::get('/agents/datatable', [AgentController::class, 'datatable'])
        ->name('agents.datatable');

    Route::get('/agents/export', [AgentController::class, 'export'])
        ->name('agents.export');

    Route::get('/agents/create', [AgentController::class, 'create'])
        ->name('agents.create');

    Route::post('/agents', [AgentController::class, 'store'])
        ->name('agents.store');

    Route::get('/agents/{agent}', [AgentController::class, 'show'])
        ->name('agents.show');

    Route::get('/agents/{agent}/edit', [AgentController::class, 'edit'])
        ->name('agents.edit');

    Route::put('/agents/{agent}', [AgentController::class, 'update'])
        ->name('agents.update');

    Route::patch('/agents/{agent}/toggle-status', [AgentController::class, 'toggleStatus'])
        ->name('agents.toggle-status');

    Route::delete('/agents/{agent}', [AgentController::class, 'destroy'])
        ->name('agents.destroy');

    Route::post('/agents/{id}/restore', [AgentController::class, 'restore'])
        ->name('agents.restore');

    /*
    |--------------------------------------------------------------------------
    | Agent Creators (Add-Agent Staff Management)
    |--------------------------------------------------------------------------
    */

    Route::get('/agent-creators', [AgentCreatorController::class, 'index'])
        ->name('agent-creators.index');

    Route::get('/agent-creators/create', [AgentCreatorController::class, 'create'])
        ->name('agent-creators.create');

    Route::post('/agent-creators', [AgentCreatorController::class, 'store'])
        ->name('agent-creators.store');

    Route::post('/agent-creators/test-email', [AgentCreatorController::class, 'testEmail'])
        ->name('agent-creators.test-email');

    Route::get('/agent-creators/{agentCreator}/edit', [AgentCreatorController::class, 'edit'])
        ->name('agent-creators.edit');

    Route::put('/agent-creators/{agentCreator}', [AgentCreatorController::class, 'update'])
        ->name('agent-creators.update');

    Route::patch('/agent-creators/{agentCreator}/toggle-status', [AgentCreatorController::class, 'toggleStatus'])
        ->name('agent-creators.toggle-status');

    Route::delete('/agent-creators/{agentCreator}', [AgentCreatorController::class, 'destroy'])
        ->name('agent-creators.destroy');

    /*
    |--------------------------------------------------------------------------
    | Agent Registration Requests (Approval Queue)
    |--------------------------------------------------------------------------
    */

    Route::get('/agent-requests', [AgentRequestController::class, 'index'])
        ->name('agent-requests.index');

    Route::post('/agent-requests/settings', [AgentRequestController::class, 'updateSettings'])
        ->name('agent-requests.settings');

    Route::post('/agent-requests/test-email', [AgentRequestController::class, 'testEmail'])
        ->name('agent-requests.test-email');

    Route::get('/agent-requests/{agentRequest}/review', [AgentRequestController::class, 'review'])
        ->middleware('signed')
        ->name('agent-requests.review');

    Route::post('/agent-requests/{agentRequest}/approve', [AgentRequestController::class, 'approve'])
        ->name('agent-requests.approve');

    Route::post('/agent-requests/{agentRequest}/reject', [AgentRequestController::class, 'reject'])
        ->name('agent-requests.reject');

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */
    Route::get('/gst-reminders', [GstReminderController::class, 'index'])->middleware('can:manage-gst-reminders')->name('gst-reminders.index');
    Route::post('/gst-reminders/{reminder}/stop', [GstReminderController::class, 'stop'])->middleware('can:manage-gst-reminders')->name('gst-reminders.stop');

    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])
        ->name('notifications.markAsRead');

    /*
    |--------------------------------------------------------------------------
    | B2B Only Modules (Services, Pages, Gifts)
    |--------------------------------------------------------------------------
    */
    Route::middleware(['b2b.only'])->group(function () {
        // Services
        Route::get('/services', [AdminServiceController::class, 'index'])->name('services.index');
        Route::get('/services/datatable', [AdminServiceController::class, 'datatable'])->name('services.datatable');
        Route::get('/services/create', [AdminServiceController::class, 'create'])->name('services.create');
        Route::get('/services/preview/{slug}', [ServicePreviewController::class, 'show'])->name('services.preview');
        Route::post('/services/preview/{slug}/estimate', [ServicePreviewController::class, 'estimate'])->name('services.preview.estimate');
        Route::post('/services/preview/{slug}/rates', [ServicePreviewController::class, 'saveRates'])->name('services.preview.rates');
        Route::post('/services', [AdminServiceController::class, 'store'])->name('services.store');
        Route::get('/services/{service}', [AdminServiceController::class, 'show'])->name('services.show');
        Route::get('/services/{service}/edit', [AdminServiceController::class, 'edit'])->name('services.edit');
        Route::post('/services/{service}/form', [AdminServiceController::class, 'saveForm'])->name('services.form');
        Route::put('/services/{service}', [AdminServiceController::class, 'update'])->name('services.update');
        Route::patch('/services/{service}/toggle-status', [AdminServiceController::class, 'toggleStatus'])->name('services.toggle-status');

        // Static Pages
        Route::get('/pages/datatable', [App\Http\Controllers\Admin\PageController::class, 'datatable'])->name('pages.datatable');
        Route::resource('pages', App\Http\Controllers\Admin\PageController::class)->except(['show']);
        Route::patch('/pages/{page}/toggle', [App\Http\Controllers\Admin\PageController::class, 'toggle'])->name('pages.toggle');

        // Gifts
        Route::get('gifts/eligibility', [GiftEligibilityController::class, 'hub'])->name('gifts.eligibility.hub');
        Route::get('gifts/eligibility/export', [GiftEligibilityController::class, 'export'])->name('gifts.eligibility.export');
        Route::resource('gifts', GiftController::class)->except(['show']);
        Route::get('gifts/{gift}/eligibility', [GiftEligibilityController::class, 'index'])->name('gifts.eligibility');
    });

    Route::get('/documents/{media}', [AdminApplicationController::class, 'viewDocument'])
        ->name('documents.view');

    Route::get('/documents/{media}/download', [AdminApplicationController::class, 'downloadDocument'])
        ->name('documents.download');
    Route::post('/applications/{id}/assign-team', [AdminApplicationController::class, 'assignTeam'])->name('applications.assign-team');

    // Promo & Coupon Management
    Route::get('/coupons', [App\Http\Controllers\Admin\CouponController::class, 'index'])->name('coupons.index');
    Route::post('/coupons', [App\Http\Controllers\Admin\CouponController::class, 'store'])->name('coupons.store');
    Route::post('/coupons/{id}/toggle', [App\Http\Controllers\Admin\CouponController::class, 'toggle'])->name('coupons.toggle');
    Route::delete('/coupons/{id}', [App\Http\Controllers\Admin\CouponController::class, 'destroy'])->name('coupons.destroy');

    // Dynamic Tab Badges Configuration
    Route::get('/tab-badges', [TabBadgeController::class, 'index'])->name('tab-badges.index');
    Route::post('/tab-badges', [TabBadgeController::class, 'update'])->name('tab-badges.update');
    Route::post('/tab-badges/reset', [TabBadgeController::class, 'reset'])->name('tab-badges.reset');

});

/*
|--------------------------------------------------------------------------
| CRM & Marketing Routes (Shared by Admin & Marketers)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'sidebar'])->prefix('crm')->name('crm.')->group(function () {

    // --- Marketers UI (Admin only) ---
    Route::middleware('admin')->group(function () {
        Route::get('/marketers', [MarketerController::class, 'index'])->name('marketers.index');
        Route::get('/marketers/datatable', [MarketerController::class, 'datatable'])->name('marketers.datatable');
        Route::get('/marketers/create', [MarketerController::class, 'create'])->name('marketers.create');
        Route::post('/marketers', [MarketerController::class, 'store'])->name('marketers.store');
        Route::get('/marketers/{id}/edit', [MarketerController::class, 'edit'])->name('marketers.edit');
        Route::put('/marketers/{id}', [MarketerController::class, 'update'])->name('marketers.update');
        Route::delete('/marketers/{id}', [MarketerController::class, 'destroy'])->name('marketers.destroy');
        Route::patch('/marketers/{user}/toggle-status', [MarketerController::class, 'toggleStatus'])->name('marketers.toggle-status');
    });

    // --- Leads UI (Admin + Marketer — controller scopes data by role) ---
    Route::middleware('marketer')->group(function () {
        Route::get('/leads/vle', [LeadController::class, 'indexVle'])->name('leads.vle.index');
        Route::get('/leads/vle/data', [LeadController::class, 'vleDatatable'])->name('leads.vle.data');
        Route::get('/leads/vle/create', [LeadController::class, 'createVle'])->name('leads.vle.create');
        Route::post('/leads/vle', [LeadController::class, 'storeVle'])->name('leads.vle.store');
        Route::get('/leads/{lead}/edit', [LeadController::class, 'edit'])->name('leads.edit');
        Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
        Route::get('/leads/datatable', [LeadController::class, 'datatable'])->name('leads.datatable');
        Route::get('/leads/create', [LeadController::class, 'create'])->name('leads.create');
        Route::post('/leads', [LeadController::class, 'store'])->name('leads.store');
        Route::patch('/leads/{lead}', [LeadController::class, 'update'])->name('leads.update');
    });
});

/*
|--------------------------------------------------------------------------
| Marketer Dashboard Route
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'marketer', 'sidebar'])->group(function () {
    Route::get('/marketer/dashboard', [LeadController::class, 'dashboard'])->name('marketer.dashboard');
    Route::get('/marketer/vle/create', [LeadController::class, 'createVle'])->name('marketer.vle.create');
    Route::post('/marketer/vle', [LeadController::class, 'storeVle'])->name('marketer.vle.store');
});
/*
|--------------------------------------------------------------------------
| Profile (Both Roles)
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {

    Route::get('/profile', [ProfileController::class, 'edit'])
        ->name('profile.edit');

    Route::patch('/profile', [ProfileController::class, 'update'])
        ->name('profile.update');

    Route::delete('/profile', [ProfileController::class, 'destroy'])
        ->name('profile.destroy');
});

/*
|--------------------------------------------------------------------------
| Payments
|--------------------------------------------------------------------------
*/

// Route::middleware('auth')->group(function () {

//     Route::post('/applications/{application}/retry-payment', [ApplicationController::class, 'retryPayment'])
//         ->name('applications.retryPayment');

//     Route::get('/payment/result', [ApplicationController::class, 'result'])
//         ->name('payment.result');

// });

// Route::match(['GET', 'POST'], '/payment/redirect', [ApplicationController::class, 'redirect'])
//     ->name('payment.redirect');

// Route::post('/payment/webhook', [ApplicationController::class, 'webhook'])
//     ->name('payment.webhook');

/*
|--------------------------------------------------------------------------
| Payments
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {

    Route::post('/applications/{application}/retry-payment', [ApplicationController::class, 'retryPayment'])
        ->middleware('throttle:15,1,payment-retry:')
        ->name('applications.retryPayment');

    Route::post('/payment/success', [ApplicationController::class, 'paymentSuccess'])
        ->middleware('throttle:15,1,payment-confirm:')
        ->name('payment.success');

    Route::post('/payment/failure', [ApplicationController::class, 'paymentFailure'])
        ->middleware('throttle:15,1,payment-confirm:')
        ->name('payment.failure');

    Route::get('/payment/result', [ApplicationController::class, 'result'])
        ->middleware('throttle:15,1,payment-result:')
        ->name('payment.result');

    Route::get('/payment/status/{transactionId}', [ApplicationController::class, 'checkStatus'])
        ->middleware('throttle:15,1,payment-status:')
        ->name('payment.status');
});

Route::post('/payment/webhook', [ApplicationController::class, 'webhook'])
    ->middleware('throttle:60,1,payment-webhook:')
    ->name('payment.webhook');

// B2B Sync routes removed as requested

/*
|--------------------------------------------------------------------------
| Temporary Migration Route
|--------------------------------------------------------------------------
*/
Route::get('/run-session-migration', function () {
    try {
        Artisan::call('migrate', ['--force' => true]);

        return 'Migration successful! Output: '.Artisan::output();
    } catch (Throwable $e) {
        return 'Error: '.$e->getMessage();
    }
});

/*
|--------------------------------------------------------------------------
| Public Storage Media Direct Route (Fallback for non-symlinked environments)
|--------------------------------------------------------------------------
*/
Route::get('storage/{path}', [StorageMediaController::class, 'show'])
    ->where('path', '.*')
    ->name('storage.media.serve');

/*
|--------------------------------------------------------------------------
| Global Fallback Route (Catches all 404 Route Errors)
|--------------------------------------------------------------------------
*/
Route::fallback(function () {
    return redirect()->route('login');
});
