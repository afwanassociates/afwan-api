<?php

use App\Http\Controllers\Accounts\ApprovalController;
use App\Http\Controllers\Accounts\CashBookController;
use App\Http\Controllers\Accounts\CashPaymentController;
use App\Http\Controllers\Accounts\CashReceiptController;
use App\Http\Controllers\Accounts\CashTransferController;
use App\Http\Controllers\Accounts\EditRequestController;
use App\Http\Controllers\Accounts\ExpenseController;
use App\Http\Controllers\Accounts\ExpenseTypeController;
use App\Http\Controllers\Accounts\LastBankDetailsController;
use App\Http\Controllers\Accounts\OwnerLoanController;
use App\Http\Controllers\Accounts\PartyBalanceController;
use App\Http\Controllers\Accounts\PartyController;
use App\Http\Controllers\Accounts\PartyLedgerController;
use App\Http\Controllers\Accounts\PartyPassportsController;
use App\Http\Controllers\Accounts\PartyTransactionController;
use App\Http\Controllers\Accounts\PassportRatesController;
use App\Http\Controllers\Accounts\PaymentReportController;
use App\Http\Controllers\Accounts\ReceiptOptionsController;
use App\Http\Controllers\Accounts\SettlementController;
use App\Http\Controllers\Accounts\StepDuesController;
use App\Http\Controllers\Accounts\StepPassportsController;
use App\Http\Controllers\Admin\CompanyController as AdminCompanyController;
use App\Http\Controllers\Admin\CountryController;
use App\Http\Controllers\Admin\MedicalCenterController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\ReferenceController as AdminReferenceController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Agents\AgentApprovalController;
use App\Http\Controllers\Agents\AgentAssignmentController;
use App\Http\Controllers\Agents\AgentChangeController;
use App\Http\Controllers\Agents\AgentCountsController;
use App\Http\Controllers\Agents\AgentGroupController;
use App\Http\Controllers\Agents\AgentPaymentsController;
use App\Http\Controllers\Agents\AgentReportController;
use App\Http\Controllers\Agents\AgentUndoController;
use App\Http\Controllers\Agents\RecruitmentAgentController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\BankAccounts\CompanyBankAccountController;
use App\Http\Controllers\DataEntry\BulkMedicalSlipController;
use App\Http\Controllers\DataEntry\CompanyController;
use App\Http\Controllers\DataEntry\CountryLookupController;
use App\Http\Controllers\DataEntry\DefaultsController;
use App\Http\Controllers\DataEntry\EntryModeController;
use App\Http\Controllers\DataEntry\MedicalCenterLookupController;
use App\Http\Controllers\DataEntry\MedicalDateController;
use App\Http\Controllers\DataEntry\MedicalQueueController;
use App\Http\Controllers\DataEntry\MedicalRecordController;
use App\Http\Controllers\DataEntry\MedicalSlipController;
use App\Http\Controllers\DataEntry\PassportEntryController;
use App\Http\Controllers\DataEntry\PassportHistoryController;
use App\Http\Controllers\DataEntry\PassportReturnController;
use App\Http\Controllers\DataEntry\PassportScanController;
use App\Http\Controllers\DataEntry\ReferenceController;
use App\Http\Controllers\DataEntry\StepActionController;
use App\Http\Controllers\DataEntry\StepBulkController;
use App\Http\Controllers\DataEntry\StepListController;
use App\Http\Controllers\DataEntry\StepMilestoneController;
use App\Http\Controllers\DataEntry\StepRecordController;
use App\Http\Controllers\DataEntry\StepUndoController;
use App\Http\Controllers\DataEntry\WorkflowConfigController;
use App\Http\Controllers\DataEntry\WorkflowSummaryController;
use App\Http\Controllers\MalaysiaAgents\MalaysiaAgentController;
use App\Http\Controllers\MalaysiaAgents\MalaysiaAgentPaymentsController;
use App\Http\Controllers\Reports\CompanyReportController;
use App\Http\Controllers\Reports\ReferenceOptionsController;
use App\Http\Controllers\Reports\ReferenceReportController;
use App\Http\Controllers\Reports\ReturnedPassportController;
use App\Http\Controllers\Reports\SummaryReportController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SuperAdmin\DataResetController;
use App\Http\Controllers\SuperAdmin\DateRulesController;
use App\Support\Workflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| Staff authentication (Sanctum SPA cookies). The SPA first calls
| GET /sanctum/csrf-cookie, then POST /api/login.
*/
Route::post('/login', [AuthController::class, 'login'])->name('login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // "role" with no arguments: any active user.
    Route::middleware('role')->group(function () {
        Route::get('/user', [AuthController::class, 'user'])->name('user');
        // Change one's own password (not the super admin: their reset feature stays as it is).
        Route::put('/user/password', [PasswordController::class, 'update'])->name('user.password');
        Route::get('/roles', RoleController::class)->name('roles');
    });

    /*
    | Work areas, listed per role in UserRole::areas(): super_admin also
    | enters admin; the heads enter their team's area. Admins have neither
    | passport entry nor accounts (only the reports and the approvals).
    | To add a role: add an enum case in App\Enums\UserRole and a group here.
    */
    Route::prefix('super-admin')->name('super-admin.')->middleware('role:super_admin')->group(function () {
        Route::get('/dashboard', fn (Request $request) => response()->json([
            'area' => 'super-admin',
            'message' => "Welcome, {$request->user()->name}.",
        ]))->name('dashboard');

        // Settings → Permissions: which role may open which page.
        Route::get('/permissions', [PermissionController::class, 'show'])->name('permissions.show');
        Route::put('/permissions', [PermissionController::class, 'update'])->name('permissions.update');
        Route::post('/permissions/reset', [PermissionController::class, 'reset'])->name('permissions.reset');

        // Settings → Date rules: validity periods, expiry warnings and passport limits.
        Route::get('/date-rules', [DateRulesController::class, 'show'])->name('date-rules.show');
        Route::put('/date-rules', [DateRulesController::class, 'update'])->name('date-rules.update');
        Route::delete('/date-rules/countries/{code}', [DateRulesController::class, 'destroyCountry'])
            ->where('code', '[A-Za-z]{2}')->name('date-rules.countries.destroy');

        // Settings → Danger zone: delete all data (a backup is written first). The delete
        // needs the typed confirmation and the password, and is limited to 5 tries a minute.
        Route::get('/data-reset', [DataResetController::class, 'show'])->name('data-reset.show');
        Route::post('/data-reset', [DataResetController::class, 'destroy'])
            ->middleware('throttle:5,1')->name('data-reset.destroy');
        Route::get('/data-reset/backups/{name}', [DataResetController::class, 'download'])->name('data-reset.backups.download');
        Route::delete('/data-reset/backups/{name}', [DataResetController::class, 'deleteBackup'])->name('data-reset.backups.destroy');
    });

    Route::prefix('admin')->name('admin.')->middleware('role:admin')->group(function () {
        Route::get('/dashboard', fn (Request $request) => response()->json([
            'area' => 'admin',
            'message' => "Welcome, {$request->user()->name}.",
        ]))->name('dashboard');

        // Settings (countries and the default countries): the super admin only, not the admin.
        // Countries are only ever added or deactivated, never deleted.
        Route::middleware('role:super_admin')->group(function () {
            Route::apiResource('countries', CountryController::class)->only(['index', 'store', 'update']);
            Route::get('/settings', [SettingsController::class, 'show'])->name('settings.show');
            Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
        });
    });

    // Full company and reference management: the operations head only (CompanyPolicy "manage"
    // and PartyPolicy "manageReferences"). A company or reference is
    // deleted only while it has no passports (a reference also nothing in accounts). Admins see
    // companies through the read-only reports.
    // Each page is opened by the roles Settings → Permissions allows (the operations head by
    // default); the policies ask the same permission.
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::apiResource('companies', AdminCompanyController::class)->middleware('permission:manage.companies');
        Route::apiResource('references', AdminReferenceController::class)->except('show')->middleware('permission:manage.references');
        // Medical centres the same way (MedicalCenterPolicy "manage"): deleted only while
        // no passport names one. Adding one is open to the passport team (data-entry route).
        Route::apiResource('medical-centers', MedicalCenterController::class)->except(['show', 'store'])->middleware('permission:manage.medical_centers');
        // Recruitment agents (RecruitmentAgentPolicy "manage"): never deleted, deactivated instead.
        Route::apiResource('recruitment-agents', RecruitmentAgentController::class)->only(['index', 'store', 'update'])->middleware('permission:agents.list');
    });

    // Staff accounts: admins manage the heads, accounts and data entry users; the accounts head
    // manages accounts users and the operations head data entry users (App\Policies\UserPolicy).
    Route::prefix('admin')->name('admin.')->middleware('role:admin,accounts_head,operation_head')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::patch('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
    });

    Route::prefix('data-entry')->name('data-entry.')->middleware('role:data_entry')->group(function () {
        Route::get('/dashboard', fn (Request $request) => response()->json([
            'area' => 'data-entry',
            'message' => "Welcome, {$request->user()->name}.",
        ]))->name('dashboard');

        // Passport records. Who may edit or delete is decided by the policies.
        Route::apiResource('passports', PassportEntryController::class)
            ->parameters(['passports' => 'passport']);

        // Step 2: medical results. Every write goes through App\Services\MedicalService.
        // The passport scan copy. Admin and super_admin reach these through the
        // role hierarchy; it is the only prefix that serves passport details.
        Route::get('/passports/{passport}/scan', [PassportScanController::class, 'show'])->name('passports.scan.show');
        Route::post('/passports/{passport}/scan', [PassportScanController::class, 'store'])->name('passports.scan.store');
        Route::patch('/passports/{passport}/medical-slip', MedicalSlipController::class)->name('passports.medical-slip');
        // The ticked passports' slip date: one final medical group (user, 2026-12-27).
        Route::post('/medical-slips/bulk', BulkMedicalSlipController::class)->name('medical-slips.bulk');
        // The ticked passports' agent's final groups, to add later slips to one (user, 2026-12-31).
        Route::get('/medical-slips/final-groups', [BulkMedicalSlipController::class, 'finalGroups'])->name('medical-slips.final-groups');
        Route::patch('/passports/{passport}/medical-date', MedicalDateController::class)->name('passports.medical-date');
        Route::patch('/passports/{passport}/entry-mode', EntryModeController::class)->name('passports.entry-mode');
        Route::post('/passports/{passport}/medical-result', [MedicalRecordController::class, 'result'])->name('passports.medical-result');
        // Cancel the current result (the operations head, until Calling starts): back to Pending.
        Route::post('/passports/{passport}/medical-result/cancel', [MedicalRecordController::class, 'cancel'])->name('passports.medical-result.cancel');
        Route::get('/passports/{passport}/medicals', [MedicalRecordController::class, 'index'])->name('passports.medicals.index');
        Route::patch('/medicals/{medical}', [MedicalRecordController::class, 'update'])->name('medicals.update');
        Route::delete('/medicals/{medical}', [MedicalRecordController::class, 'destroy'])->name('medicals.destroy');
        Route::get('/medical/queue', MedicalQueueController::class)->name('medical.queue');
        Route::get('/medical-centers', MedicalCenterLookupController::class)->name('medical-centers.index');
        // "Add new medical center" from the medical slip: data entry and the operations head.
        Route::post('/medical-centers', [MedicalCenterController::class, 'store'])->name('medical-centers.store');

        // Recruitment agent: data entry assigns or changes it, the operations head approves it
        // (operation-head routes). Every write goes through App\Services\AgentAssignmentService.
        Route::get('/passports/{passport}/agent-assignments', [AgentAssignmentController::class, 'index'])->name('passports.agent-assignments.index');
        Route::post('/passports/{passport}/agent-assignments', [AgentAssignmentController::class, 'store'])->name('passports.agent-assignments.store');
        Route::post('/agent-assignments/bulk', [AgentAssignmentController::class, 'bulk'])->name('agent-assignments.bulk');
        // A group of passports sent together: its medical list (print view).
        Route::get('/agent-groups', [AgentGroupController::class, 'index'])->name('agent-groups.index');
        Route::get('/agent-groups/{agentGroup}', [AgentGroupController::class, 'show'])->name('agent-groups.show');
        // The group page: every passport sent, where it is now (user, 2026-12-26).
        Route::get('/agent-groups/{agentGroup}/passports', [AgentGroupController::class, 'passports'])->name('agent-groups.passports');
        // A not-final group with no passport left with the agent (user, 2026-12-27).
        Route::delete('/agent-groups/{agentGroup}', [AgentGroupController::class, 'destroy'])->name('agent-groups.destroy');
        // Ask to undo the approved agent of the ticked passports (the operations head approves:
        // back to Waiting for Agent).
        Route::post('/agent-undo-requests/bulk', [AgentUndoController::class, 'bulk'])->name('agent-undo-requests.bulk');
        // The Passport Entry List tabs: no agent, and per approved agent.
        Route::get('/agent-counts', AgentCountsController::class)->name('agent-counts');

        // Steps 3 to 6 (calling, visa, bmet, flight; config/workflow.php). Every
        // write goes through App\Services\WorkflowService.
        Route::get('/passports/{passport}/steps', [StepRecordController::class, 'index'])->name('passports.steps.index');
        Route::get('/passports/{passport}/history', PassportHistoryController::class)->name('passports.history');
        // Return the passport to its owner (any step) and undo that: the operations head.
        Route::post('/passports/returns/bulk', [PassportReturnController::class, 'bulkStore'])->name('passports.returns.bulk-store');
        Route::post('/passports/returns/bulk-undo', [PassportReturnController::class, 'bulkDestroy'])->name('passports.returns.bulk-destroy');
        Route::post('/passports/{passport}/return', [PassportReturnController::class, 'store'])->name('passports.return.store');
        Route::delete('/passports/{passport}/return', [PassportReturnController::class, 'destroy'])->name('passports.return.destroy');
        // Undo Calling or Visa (the operations head; BMET and Flight have their own undos).
        Route::post('/passports/{passport}/undo-step/{step}', StepUndoController::class)
            ->whereIn('step', ['calling', 'visa'])->name('passports.undo-step');
        Route::post('/passports/{passport}/steps/{stepKey}', [StepRecordController::class, 'store'])
            ->whereIn('stepKey', app(Workflow::class)->recordStepKeys())
            ->name('passports.steps.store');
        // The step pages' actions: start a step, then record its result.
        // Calling is saved with one update instead (config single_update).
        Route::post('/passports/{passport}/steps/calling/update', [StepActionController::class, 'updateCalling'])
            ->name('passports.steps.calling.update');
        // Flight: the booking date (alongside BMET), then confirm (needs both).
        Route::post('/passports/{passport}/steps/flight/booking', [StepActionController::class, 'bookFlight'])
            ->name('passports.steps.flight.booking');
        Route::delete('/passports/{passport}/steps/flight/booking', [StepActionController::class, 'clearFlightBooking'])
            ->name('passports.steps.flight.booking.clear');
        Route::post('/passports/{passport}/steps/flight/confirm', [StepActionController::class, 'confirmFlight'])
            ->name('passports.steps.flight.confirm');
        Route::delete('/passports/{passport}/steps/flight/confirm', [StepActionController::class, 'undoFlight'])
            ->name('passports.steps.flight.undo');
        // BMET: Training done, Finger done (any order), then BMET clearance done.
        Route::post('/passports/{passport}/steps/{step}/{action}', [StepMilestoneController::class, 'store'])
            ->whereIn('step', app(Workflow::class)->milestoneStepKeys())
            ->whereIn('action', app(Workflow::class)->milestoneActionKeys())
            ->name('passports.steps.milestones.store');
        Route::delete('/passports/{passport}/steps/{step}/{action}', [StepMilestoneController::class, 'destroy'])
            ->whereIn('step', app(Workflow::class)->milestoneStepKeys())
            ->whereIn('action', app(Workflow::class)->milestoneActionKeys())
            ->name('passports.steps.milestones.destroy');
        // Bulk: one action for many passports (each checked as its single button is).
        Route::post('/steps/{step}/bulk', StepBulkController::class)
            ->whereIn('step', app(Workflow::class)->recordStepKeys())
            ->name('steps.bulk');
        Route::match(['post', 'patch'], '/passports/{passport}/steps/{step}/start', [StepActionController::class, 'start'])
            ->whereIn('step', app(Workflow::class)->startResultStepKeys())
            ->name('passports.steps.start');
        Route::post('/passports/{passport}/steps/{step}/result', [StepActionController::class, 'result'])
            ->whereIn('step', app(Workflow::class)->startResultStepKeys())
            ->name('passports.steps.result');
        Route::patch('/step-records/{stepRecord}', [StepRecordController::class, 'update'])->name('step-records.update');
        Route::delete('/step-records/{stepRecord}', [StepRecordController::class, 'destroy'])->name('step-records.destroy');

        // Search dropdowns and Quick Add for the passport team; editing (references) and
        // deleting (companies) are for the operations head and kept here for older clients
        // (same as /admin/...). References are client parties: nobody deletes them.
        Route::apiResource('references', ReferenceController::class)->only(['index', 'store']);
        Route::patch('/references/{reference}', [AdminReferenceController::class, 'update'])->name('references.update');
        Route::apiResource('companies', CompanyController::class)->only(['index', 'store']);
        Route::patch('/companies/{company}', [AdminCompanyController::class, 'update'])->name('companies.update');
        Route::delete('/companies/{company}', [AdminCompanyController::class, 'destroy'])->name('companies.destroy');
    });

    // Country list and default countries: data entry, and admins for the company form and
    // settings (admins no longer enter the data-entry area itself).
    Route::prefix('data-entry')->name('data-entry.')->middleware('role:data_entry,admin')->group(function () {
        Route::get('/countries', CountryLookupController::class)->name('countries.index');
        Route::get('/defaults', DefaultsController::class)->name('defaults');
    });

    // The step work lists and the step bar (its counts and step definitions), readable by
    // every staff role for the read-only reports (actions stay with the passport team).
    Route::prefix('data-entry')->name('data-entry.')->middleware('role:data_entry,accounts,admin')->group(function () {
        Route::get('/workflow/summary', WorkflowSummaryController::class)->name('workflow.summary');
        Route::get('/workflow/config', WorkflowConfigController::class)->name('workflow.config');
        Route::get('/steps/{step}/passports', StepListController::class)
            ->whereIn('step', app(Workflow::class)->recordStepKeys())
            ->name('steps.passports');
    });

    // Read-only reports for data entry, accounts, admin and super_admin.
    Route::prefix('reports')->name('reports.')->middleware('role:data_entry,accounts,admin')->group(function () {
        // Passport counts over every passport, for the dashboard cards.
        Route::get('/summary', SummaryReportController::class)->name('summary');
    });

    // The report pages: each opened by the roles Settings → Permissions allows (every staff
    // role by default). The company list and the reference options also feed the company and
    // reference filters of the other reports.
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::middleware('permission:report.companies,report.all_passports,report.returned_passports')->group(function () {
            Route::get('/companies', [CompanyReportController::class, 'index'])->name('companies.index');
            // The passports behind a totals-row number (every company).
            Route::get('/company-passports', [CompanyReportController::class, 'allPassports'])->name('companies.all-passports');
            Route::get('/companies/{company}/passports', [CompanyReportController::class, 'passports'])->name('companies.passports');
        });
        // The All Passports overview (lean, read only; same filters as view=overview).
        Route::get('/passports', [PassportEntryController::class, 'index'])->middleware('permission:report.all_passports')->name('passports');
        // Passports returned to their owners (read only; undo is on the data-entry route).
        Route::get('/returned-passports', ReturnedPassportController::class)->middleware('permission:report.returned_passports')->name('returned-passports');
        // Options of the reports' "Filter by reference" dropdown.
        Route::get('/references', ReferenceOptionsController::class)
            ->middleware('permission:report.companies,report.references,report.all_passports,report.returned_passports')
            ->name('references.index');
        // The reference-wise report (like the company report, without quota or balance).
        Route::middleware('permission:report.references')->group(function () {
            Route::get('/reference-report', [ReferenceReportController::class, 'index'])->name('reference-report.index');
            // The passports behind a totals-row number (every reference).
            Route::get('/reference-report/passports', [ReferenceReportController::class, 'allPassports'])->name('reference-report.all-passports');
            Route::get('/reference-report/{reference}/passports', [ReferenceReportController::class, 'passports'])->name('reference-report.passports');
        });
    });

    Route::prefix('operation-head')->name('operation-head.')->middleware('role:operation_head')->group(function () {
        Route::get('/dashboard', fn (Request $request) => response()->json([
            'area' => 'operation-head',
            'message' => "Welcome, {$request->user()->name}.",
        ]))->name('dashboard');
    });

    // Passport page: undo the approval of the passport's agent (back to waiting for approval).
    // Settings → Permissions: Undo an agent approval (the operations head by default).
    Route::prefix('operation-head')->name('operation-head.')->middleware('permission:agents.undo_approval')->group(function () {
        Route::post('/passports/{passport}/agent-approval/undo', [AgentApprovalController::class, 'undo'])->name('passports.agent-approval.undo');
    });

    // Recruitment Agent Approvals (and the undo agent requests): the roles Settings →
    // Permissions allows (the operations head by default). Nobody decides their own.
    Route::prefix('operation-head')->name('operation-head.')->middleware('permission:agents.approvals')->group(function () {
        // Agent Approvals: approve a recruitment agent assignment or return it for correction.
        Route::get('/agent-approvals', [AgentApprovalController::class, 'index'])->name('agent-approvals.index');
        Route::get('/agent-approvals/summary', [AgentApprovalController::class, 'summary'])->name('agent-approvals.summary');
        Route::post('/agent-approvals/bulk-approve', [AgentApprovalController::class, 'bulkApprove'])->name('agent-approvals.bulk-approve');
        // Reference-wise: the references waiting, and approve all of one reference.
        Route::get('/agent-approvals/references', [AgentApprovalController::class, 'references'])->name('agent-approvals.references');
        // Agent-wise counts (the Approved agent tab).
        Route::get('/agent-approvals/agents', [AgentApprovalController::class, 'agents'])->name('agent-approvals.agents');
        Route::post('/agent-approvals/approve-reference', [AgentApprovalController::class, 'approveReference'])->name('agent-approvals.approve-reference');
        Route::post('/agent-approvals/{assignment}/approve', [AgentApprovalController::class, 'approve'])->name('agent-approvals.approve');
        Route::post('/agent-approvals/{assignment}/return', [AgentApprovalController::class, 'sendBack'])->name('agent-approvals.return');
        // Data entry's undo requests: approve (back to Waiting for Agent) or reject.
        Route::get('/agent-undo-requests', [AgentUndoController::class, 'index'])->name('agent-undo-requests.index');
        Route::post('/agent-undo-requests/bulk-approve', [AgentUndoController::class, 'bulkApprove'])->name('agent-undo-requests.bulk-approve');
        Route::post('/agent-undo-requests/{assignment}/reject', [AgentUndoController::class, 'reject'])->name('agent-undo-requests.reject');
    });

    // The money summary on the dashboard. Settings → Permissions: Accounts summary (the super
    // admin, admin and the accounts team by default). Admins see it here only; no cash pages.
    Route::prefix('finance')->name('finance.')->middleware('permission:accounts.summary')->group(function () {
        Route::get('/summary', [CashBookController::class, 'finance'])->name('summary');
        // The dashboard charts (user, 2026-12-21): money in and out per month, expenses by type.
        Route::get('/monthly', [CashBookController::class, 'monthly'])->name('monthly');
        Route::get('/expenses', [CashBookController::class, 'expensesByType'])->name('expenses');
    });

    // The payment report: every passport with its reference, company, payment status and the
    // receipts behind it. Settings → Permissions: Payment Report (the super admin, admin and
    // accounts head by default).
    Route::get('/payment-report', PaymentReportController::class)->middleware('permission:report.payment')->name('payment-report');
    // Its Summary tab: received, paid and remaining in a date range (user, 2026-12-19).
    Route::get('/payment-report/summary', [CashBookController::class, 'rangeSummary'])
        ->middleware('permission:report.payment')->name('payment-report.summary');
    // Its Receipt & Payment Account, like the accounts team's monthly sheet (user, 2026-12-22).
    Route::get('/payment-report/receipt-payment', [CashBookController::class, 'receiptPayment'])
        ->middleware('permission:report.payment')->name('payment-report.receipt-payment');
    // The rates: the Payment Report and the Party Rates page.
    Route::get('/payment-report/rates', [PassportRatesController::class, 'index'])
        ->middleware('permission:report.payment,accounts.party_rates')->name('payment-report.rates');
    // Step payments by reference and company: passports per step, rates, paid and due (user,
    // 2026-12-10, the agent sheet).
    Route::get('/payment-report/steps', StepDuesController::class)
        ->middleware('permission:report.payment')->name('payment-report.steps');
    // The passports behind one of its counts (user, 2026-12-30).
    Route::get('/payment-report/steps/passports', StepPassportsController::class)
        ->middleware('permission:report.payment')->name('payment-report.steps.passports');
    Route::get('/payment-report/step-rates', [PassportRatesController::class, 'stepRates'])
        ->middleware('permission:report.payment,accounts.party_rates')->name('payment-report.step-rates');
    // The medical slip charge every reference pays per slip (user, 2026-12-31).
    Route::get('/payment-report/slip-charge', [PassportRatesController::class, 'slipCharge'])
        ->middleware('permission:report.payment,accounts.party_rates')->name('payment-report.slip-charge');
    // Passport prices (company rates, reference rates): Settings → Permissions
    // "Set passport prices" (the accounts head by default).
    Route::prefix('payment-report')->name('payment-report.')->middleware('permission:accounts.set_prices')->group(function () {
        Route::put('/rates/companies/{company}', [PassportRatesController::class, 'company'])->name('rates.company');
        Route::put('/rates/references', [PassportRatesController::class, 'reference'])->name('rates.reference');
        Route::put('/step-rates', [PassportRatesController::class, 'setStepRates'])->name('step-rates.set');
        Route::put('/slip-charge', [PassportRatesController::class, 'setSlipCharge'])->name('slip-charge.set');
    });

    Route::prefix('accounts-head')->name('accounts-head.')->middleware('role:accounts_head')->group(function () {
        Route::get('/dashboard', fn (Request $request) => response()->json([
            'area' => 'accounts-head',
            'message' => "Welcome, {$request->user()->name}.",
        ]))->name('dashboard');

    });

    // Agent Changes: does a passport moved to another agent still count for the old one? The
    // roles Settings → Permissions allows (the accounts head by default).
    Route::prefix('accounts-head')->name('accounts-head.')->middleware('permission:agents.changes')->group(function () {
        Route::get('/agent-changes', [AgentChangeController::class, 'index'])->name('agent-changes.index');
        Route::get('/agent-changes/summary', [AgentChangeController::class, 'summary'])->name('agent-changes.summary');
        Route::post('/agent-changes/{assignment}/decide', [AgentChangeController::class, 'decide'])->name('agent-changes.decide');
    });

    // Approval (Prepared → Approved): only approved entries count in the books. The accounts
    // team sees its own entries; approvers are the accounts head, admin and super admin
    // (App\Policies\AccountsEntryPolicy). Admins reach accounts only through this page.
    Route::prefix('accounts')->name('accounts.')->middleware('role:accounts,admin')->group(function () {
        // Approvals / My entries (Settings → Permissions; the accounts team and the approvers).
        Route::middleware('permission:accounts.approvals')->group(function () {
            Route::get('/approvals', [ApprovalController::class, 'index'])->name('approvals.index');
            Route::get('/approvals/summary', [ApprovalController::class, 'summary'])->name('approvals.summary');
            Route::post('/approvals/{type}/{id}/approve', [ApprovalController::class, 'approve'])
                ->where(['type' => 'cash-receipts|cash-payments|cash-transfers|party-transactions|owner-loan-bills|payment-moves|clearances', 'id' => '[0-9]+'])->name('approvals.approve');
            Route::post('/approvals/{type}/{id}/return', [ApprovalController::class, 'sendBack'])
                ->where(['type' => 'cash-receipts|cash-payments|cash-transfers|party-transactions|owner-loan-bills|payment-moves|clearances', 'id' => '[0-9]+'])->name('approvals.return');
            // Edit requests for approved cash entries: the super admin allows them and approves
            // the corrected entry (App\Services\EntryEdits).
            Route::get('/edit-requests', [EditRequestController::class, 'index'])->name('edit-requests.index');
            Route::post('/edit-requests/{editRequest}/grant', [EditRequestController::class, 'grant'])->name('edit-requests.grant');
            Route::post('/edit-requests/{editRequest}/decline', [EditRequestController::class, 'decline'])->name('edit-requests.decline');
            Route::post('/edit-requests/{editRequest}/approve', [EditRequestController::class, 'approve'])->name('edit-requests.approve');
            Route::post('/edit-requests/{editRequest}/return', [EditRequestController::class, 'sendBack'])->name('edit-requests.return');
            // An approved cash entry's edits and cancel, with what each changed.
            Route::get('/history/{type}/{id}', [EditRequestController::class, 'history'])
                ->where(['type' => 'cash-receipts|cash-payments|cash-transfers', 'id' => '[0-9]+'])->name('entries.history');
        });
        // Party settlement (user, 2026-12-10): a payment move or clearance (its letter), for the
        // team and the approvers; the super admin cancels an approved one.
        Route::middleware('permission:accounts.approvals,accounts.parties')->group(function () {
            Route::get('/clearances/{clearance}', [SettlementController::class, 'clearance'])->name('clearances.show');
            Route::get('/payment-moves/{move}', [SettlementController::class, 'move'])->name('payment-moves.show');
        });
        Route::post('/approvals/{type}/{id}/cancel', [SettlementController::class, 'cancel'])
            ->middleware('permission:accounts.approvals')
            ->where(['type' => 'payment-moves|clearances', 'id' => '[0-9]+'])->name('approvals.cancel');
        // The copy of a bill an owner paid with a company loan (approvers need to see it too).
        Route::get('/owner-loan-bills/{bill}/copy', [OwnerLoanController::class, 'billCopy'])->name('owner-loan-bills.copy');
        // An expense's bill copy (approvers need to see it too).
        Route::get('/cash-payments/{cash_payment}/bill-copy', [CashPaymentController::class, 'billCopy'])->name('cash-payments.bill-copy');
    });

    // Parties and cash: the accounts team only (accounts and the accounts head).
    Route::prefix('accounts')->name('accounts.')->middleware('role:accounts')->group(function () {
        Route::get('/dashboard', fn (Request $request) => response()->json([
            'area' => 'accounts',
            'message' => "Welcome, {$request->user()->name}.",
        ]))->name('dashboard');

        // Party / client management (clients and owners) and their ledgers.
        // Only the accounts head deletes, and only a party or owner with no passports and
        // nothing in accounts (PartyPolicy "delete"); any other one is deactivated.
        // Each page opened by the roles Settings → Permissions allows (the accounts team by
        // default). The party list and the cash settings also feed the cash and loan forms.
        Route::get('/parties', [PartyController::class, 'index'])
            ->middleware('permission:accounts.parties,accounts.cash,accounts.owner_loans')->name('parties.index');
        Route::get('/parties/{party}', [PartyController::class, 'show'])
            ->middleware('permission:accounts.parties,accounts.cash,accounts.owner_loans')->name('parties.show');
        Route::middleware('permission:accounts.parties')->group(function () {
            Route::post('/parties', [PartyController::class, 'store'])->name('parties.store');
            Route::match(['put', 'patch'], '/parties/{party}', [PartyController::class, 'update'])->name('parties.update');
            Route::delete('/parties/{party}', [PartyController::class, 'destroy'])->name('parties.destroy');
            Route::get('/parties/{party}/ledger', PartyLedgerController::class)->name('parties.ledger');
            Route::get('/parties/{party}/passports', PartyPassportsController::class)->name('parties.passports');
            // Its balance (received, refunded, charged): the refund form (user, 2026-12-31).
            Route::get('/parties/{party}/balance', PartyBalanceController::class)->name('parties.balance');
            // Settling the party's passports: moves between them and clearances.
            Route::get('/parties/{party}/settlement', [SettlementController::class, 'show'])->name('parties.settlement');
            Route::post('/parties/{party}/payment-moves', [SettlementController::class, 'storeMove'])->name('parties.payment-moves.store');
            Route::delete('/payment-moves/{move}', [SettlementController::class, 'destroyMove'])->name('payment-moves.destroy');
            Route::post('/parties/{party}/clearances', [SettlementController::class, 'storeClearance'])->name('parties.clearances.store');
            Route::delete('/clearances/{clearance}', [SettlementController::class, 'destroyClearance'])->name('clearances.destroy');
            // Receivable and refund lines entered by hand (payments come from cash receipts).
            Route::post('/parties/{party}/transactions', [PartyTransactionController::class, 'store'])->name('parties.transactions.store');
            Route::patch('/party-transactions/{transaction}', [PartyTransactionController::class, 'update'])->name('party-transactions.update');
            Route::delete('/party-transactions/{transaction}', [PartyTransactionController::class, 'destroy'])->name('party-transactions.destroy');
        });

        // Cash management. Every cash write runs through App\Services\CashBook, so cash in
        // hand, the bank and mobile banking never go negative on any day.
        Route::middleware('permission:accounts.cash')->group(function () {
            // Asking to edit an approved entry, and saving the corrected one for approval.
            Route::post('/edit-requests', [EditRequestController::class, 'store'])->name('edit-requests.store');
            Route::put('/cash-receipts/{cash_receipt}/edit', [EditRequestController::class, 'submitReceipt'])->name('cash-receipts.edit');
            Route::put('/cash-payments/{cash_payment}/edit', [EditRequestController::class, 'submitPayment'])->name('cash-payments.edit');
            Route::put('/cash-transfers/{cash_transfer}/edit', [EditRequestController::class, 'submitTransfer'])->name('cash-transfers.edit');
            Route::apiResource('cash-receipts', CashReceiptController::class);
            // Business types, countries and the default country for the cash receive form.
            Route::get('/receipt-options', ReceiptOptionsController::class)->name('receipt-options');
            Route::apiResource('cash-payments', CashPaymentController::class);
            // An expense's optional bill copy (user, 2026-12-24), while the payment may be edited.
            Route::post('/cash-payments/{cash_payment}/bill-copy', [CashPaymentController::class, 'storeBillCopy'])->name('cash-payments.bill-copy.store');
            Route::delete('/cash-payments/{cash_payment}/bill-copy', [CashPaymentController::class, 'destroyBillCopy'])->name('cash-payments.bill-copy.destroy');
            // Bank payments and receipts (user, 2026-12-14): our accounts to pick, and the other
            // side's bank from last time.
            Route::get('/bank-accounts/lookup', [CompanyBankAccountController::class, 'lookup'])->name('bank-accounts.lookup');
            Route::get('/last-bank', LastBankDetailsController::class)->name('last-bank');
            Route::apiResource('cash-transfers', CashTransferController::class);
            // Cash Management › Summary (user, 2026-12-24): counts per kind, and the money today.
            Route::get('/cash-summary', [CashBookController::class, 'cashSummary'])->name('cash-summary');
            Route::get('/cash-book', [CashBookController::class, 'index'])->name('cash-book');
            // What the company spent: expense payments and approved owner loan bills (export=csv).
            Route::get('/expenses', ExpenseController::class)->name('expenses');
        });
        // Loans the company gave owners (each open until the owner returns the money or shows
        // bills paid with it), and the owners' capital. Bills carry a copy of the bill.
        Route::middleware('permission:accounts.owner_loans')->group(function () {
            Route::get('/owner-loans', [OwnerLoanController::class, 'index'])->name('owner-loans');
            Route::post('/owner-loans/{loan}/bills', [OwnerLoanController::class, 'storeBill'])->name('owner-loans.bills.store');
            // POST (not PUT): a new copy may be uploaded with the edit (multipart).
            Route::post('/owner-loan-bills/{bill}', [OwnerLoanController::class, 'updateBill'])->name('owner-loan-bills.update');
            Route::delete('/owner-loan-bills/{bill}', [OwnerLoanController::class, 'destroyBill'])->name('owner-loan-bills.destroy');
        });
        // The opening cash in hand (set by the accounts head) and today's balance.
        Route::get('/cash-settings', [CashBookController::class, 'show'])
            ->middleware('permission:accounts.cash,accounts.owner_loans')->name('cash-settings.show');
    });

    // Recruitment agent ledgers: what the company paid each agent (no rate, no due). Read-only,
    // so outside the accounts team's group: whoever has Agent Payments on Settings → Permissions
    // (the accounts team, the admin and the super admin by default).
    Route::prefix('accounts')->name('accounts.')->middleware('permission:accounts.agent_payments')->group(function () {
        Route::get('/recruitment-agents', [AgentPaymentsController::class, 'index'])->name('recruitment-agents.index');
        Route::get('/recruitment-agents/{recruitmentAgent}', [AgentPaymentsController::class, 'show'])->name('recruitment-agents.show');
    });

    // Malaysia agents (user, 2026-12-13): the list (Malaysia Agents on Settings → Permissions, the
    // accounts team by default; never deleted, deactivated instead) and what each was paid
    // (Malaysia Agent Payments, read-only: the admin and the super admin too).
    Route::prefix('accounts')->name('accounts.')->middleware('permission:accounts.malaysia_agents')->group(function () {
        Route::apiResource('malaysia-agents', MalaysiaAgentController::class)->only(['index', 'store', 'update']);
    });
    Route::prefix('accounts')->name('accounts.')->middleware('permission:accounts.malaysia_agent_payments')->group(function () {
        Route::get('/malaysia-agent-payments', [MalaysiaAgentPaymentsController::class, 'index'])->name('malaysia-agent-payments.index');
        Route::get('/malaysia-agent-payments/{malaysiaAgent}', [MalaysiaAgentPaymentsController::class, 'show'])->name('malaysia-agent-payments.show');
    });
    // Our bank accounts (user, 2026-12-14): Bank Accounts on Settings → Permissions (the accounts
    // head by default); never deleted, deactivated instead.
    Route::prefix('accounts')->name('accounts.')->middleware('permission:accounts.bank_accounts')->group(function () {
        // Outside bank accounts we dealt with (before the {bank_account} routes).
        Route::get('/bank-accounts/outside', [CompanyBankAccountController::class, 'outside'])->name('bank-accounts.outside');
        Route::get('/bank-accounts/outside/{number}/ledger', [CompanyBankAccountController::class, 'outsideLedger'])
            ->where('number', '[0-9A-Za-z-]+')->name('bank-accounts.outside.ledger');
        Route::apiResource('bank-accounts', CompanyBankAccountController::class)->only(['index', 'store', 'update']);
        Route::get('/bank-accounts/{bank_account}/ledger', [CompanyBankAccountController::class, 'ledger'])->name('bank-accounts.ledger');
    });
    // What expenses are spent on (user, 2026-12-14): Expense Types on Settings → Permissions (the
    // accounts head by default); never deleted, deactivated instead.
    Route::prefix('accounts')->name('accounts.')->middleware('permission:accounts.expense_types')->group(function () {
        Route::apiResource('expense-types', ExpenseTypeController::class)->only(['index', 'store', 'update']);
    });
    // The expense type dropdown (expense payments, owner loan bills, the Expenses filter).
    Route::get('/accounts/expense-types-lookup', [ExpenseTypeController::class, 'lookup'])
        ->middleware('permission:accounts.cash,accounts.owner_loans')->name('accounts.expense-types.lookup');
    // The Malaysia agent dropdown on a cash payment: the accounts team.
    Route::get('/malaysia-agents/lookup', [MalaysiaAgentController::class, 'lookup'])
        ->middleware('role:accounts')->name('malaysia-agents.lookup');

    // The recruitment agent report (passport counts, no money): every staff role
    // (RecruitmentAgentPolicy "viewReport"). "role" with no arguments: any active user.
    Route::prefix('agent-report')->name('agent-report.')->middleware('permission:report.agents')->group(function () {
        Route::get('/', [AgentReportController::class, 'index'])->name('index');
        Route::get('/{agent}/passports', [AgentReportController::class, 'passports'])
            ->where('agent', 'none|[0-9]+')->name('passports');
    });

    // The recruitment agent dropdown: the passport team and the accounts team.
    Route::get('/recruitment-agents/lookup', [RecruitmentAgentController::class, 'lookup'])
        ->middleware('role:data_entry,accounts')->name('recruitment-agents.lookup');
});
