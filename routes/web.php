<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\Admin\FirmController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\ClientAccountReconciliationController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ContactNoteController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FirmSetupController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\MatterController;
use App\Http\Controllers\MatterExpenseController;
use App\Http\Controllers\MatterNoteController;
use App\Http\Controllers\MatterTimeEntryController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SuperAdmin\BackupController;
use App\Http\Controllers\SuperAdmin\DashboardController as SuperAdminDashboardController;
use App\Http\Controllers\SuperAdmin\FirmController as SuperAdminFirmController;
use App\Http\Controllers\SuperAdmin\UserController as SuperAdminUserController;
use App\Http\Controllers\TablePreferenceController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TimeController;
use App\Http\Controllers\TransactionController;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check() && auth()->user()->hasRole('super_admin')) {
        return redirect()->route('superadmin.dashboard');
    }

    return redirect()->route('dashboard');
});

// --- Auth ---
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->name('register.store');

    Route::get('/forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:5,1')
        ->name('password.update');

    // Socialite routes removed to enforce simple email/password login
});

// --- Firm Setup (public token link) ---
// Unauthenticated and password-setting, so both ends are rate limited.
Route::middleware('throttle:10,1')->group(function () {
    Route::get('/firm/setup/{token}', [FirmSetupController::class, 'show'])->name('firm.setup.complete');
    Route::put('/firm/setup/{token}', [FirmSetupController::class, 'update'])->name('firm.setup.update');
});

// --- Two-Factor ---
Route::middleware('auth')->group(function () {
    // The challenge itself is reachable before the second factor is presented.
    Route::get('/two-factor', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('/two-factor', [TwoFactorController::class, 'verify'])
        ->middleware('throttle:5,1')
        ->name('two-factor.verify');

    // Enrolling in or removing 2FA requires a session that has already cleared
    // the challenge -- otherwise a stolen password alone could disable it.
    Route::middleware('requires.two.factor')->group(function () {
        Route::get('/two-factor/setup', [TwoFactorController::class, 'setup'])->name('two-factor.setup');
        Route::post('/two-factor/enable', [TwoFactorController::class, 'enable'])
            ->middleware('throttle:5,1')
            ->name('two-factor.enable');
        Route::delete('/two-factor', [TwoFactorController::class, 'disable'])
            ->middleware('throttle:5,1')
            ->name('two-factor.disable');
        Route::get('/two-factor/recovery-codes', [TwoFactorController::class, 'recovery'])
            ->name('two-factor.recovery');
        Route::post('/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecovery'])
            ->middleware('throttle:5,1')
            ->name('two-factor.recovery.regenerate');
    });

    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});

// --- Email verification ---
Route::middleware('auth')->group(function () {
    Route::get('/email/verify', fn (Request $request) => inertia('Auth/VerifyEmail', [
        'status' => session('status'),
        'email' => $request->user()->email,
    ]))->name('verification.notice');

    // EmailVerificationRequest validates the signature and the id/hash pair.
    Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->route('dashboard');
        }

        if ($request->user()->markEmailAsVerified()) {
            event(new Verified($request->user()));
        }

        return redirect()->route('dashboard')->with('success', 'Email verified.');
    })->middleware(['signed', 'throttle:6,1'])->name('verification.verify');

    Route::post('/email/verification-notification', function (Request $request) {
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->route('dashboard');
        }

        $request->user()->sendEmailVerificationNotification();

        return back()->with('status', 'verification-link-sent');
    })->middleware('throttle:6,1')->name('verification.send');
});

// --- Authenticated & Tenant-Scoped ---
Route::middleware(['auth', 'verified', 'set.tenant', 'requires.two.factor', 'redirect.super.admin'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Matters
    Route::resource('matters', MatterController::class);
    Route::put('/matters/{matter}/hearing-date', [MatterController::class, 'updateHearingDate'])->name('matters.hearing-date');
    Route::get('/matters/{matter}/hearing-dates', [MatterController::class, 'hearingDates'])->name('matters.hearing-dates.index');
    Route::post('/matters/{matter}/hearing-dates', [MatterController::class, 'storeHearingDate'])->name('matters.hearing-dates.store');
    Route::delete('/matters/{matter}/hearing-dates/{event}', [MatterController::class, 'destroyHearingDate'])->name('matters.hearing-dates.destroy');
    Route::put('/matters/{matter}/deadline', [MatterController::class, 'updateDeadline'])->name('matters.deadline');
    Route::put('/matters/{matter}/responsible', [MatterController::class, 'updateResponsible'])->name('matters.responsible');
    Route::put('/matters/{matter}/status', [MatterController::class, 'updateStatus'])->name('matters.status');
    Route::post('/matters/{matter}/notes', [MatterNoteController::class, 'store'])->name('matters.notes.store');
    Route::put('/matters/{matter}/notes/{note}', [MatterNoteController::class, 'update'])->name('matters.notes.update');
    Route::delete('/matters/{matter}/notes/{note}', [MatterNoteController::class, 'destroy'])->name('matters.notes.destroy');
    Route::post('/matters/{matter}/time-entries', [MatterTimeEntryController::class, 'store'])->name('matters.time-entries.store');
    Route::post('/matters/{matter}/expenses', [MatterExpenseController::class, 'store'])->name('matters.expenses.store');
    Route::put('/matters/{matter}/expenses/{expense}', [MatterExpenseController::class, 'update'])->name('matters.expenses.update');
    Route::delete('/matters/{matter}/expenses/{expense}', [MatterExpenseController::class, 'destroy'])->name('matters.expenses.destroy');

    // Contacts
    Route::resource('contacts', ContactController::class);
    Route::post('/contacts/{contact}/notes', [ContactNoteController::class, 'store'])->name('contacts.notes.store');
    Route::put('/contacts/{contact}/notes/{note}', [ContactNoteController::class, 'update'])->name('contacts.notes.update');
    Route::delete('/contacts/{contact}/notes/{note}', [ContactNoteController::class, 'destroy'])->name('contacts.notes.destroy');

    // Billing
    Route::get('/billing', [InvoiceController::class, 'index'])->name('billing.index');
    Route::get('/billing/create', [InvoiceController::class, 'create'])->name('billing.create');
    Route::post('/billing', [InvoiceController::class, 'store'])->name('billing.store');
    Route::get('/billing/{invoice}', [InvoiceController::class, 'show'])->name('billing.show');
    Route::post('/billing/{invoice}', [InvoiceController::class, 'update'])->name('billing.update');
    Route::delete('/billing/{invoice}', [InvoiceController::class, 'destroy'])->name('billing.destroy');
    Route::post('/billing/{invoice}/payments', [InvoiceController::class, 'recordPayment'])->name('billing.payments.store');
    Route::post('/billing/{invoice}/send-email', [InvoiceController::class, 'sendEmail'])->name('billing.send-email');
    Route::post('/billing/{invoice}/reminder', [InvoiceController::class, 'sendReminder'])->name('billing.reminder');
    Route::post('/billing/{invoice}/emails/{invoiceEmail}/retry', [InvoiceController::class, 'retryEmail'])->name('billing.emails.retry');
    Route::post('/billing/{invoice}/duplicate', [InvoiceController::class, 'duplicate'])->name('billing.duplicate');
    Route::post('/billing/{invoice}/write-off', [InvoiceController::class, 'writeOff'])->name('billing.write-off');
    Route::get('/billing/{invoice}/pdf', [InvoiceController::class, 'downloadPdf'])->name('billing.pdf');

    // Time Tracking / Check-in & Check-out
    Route::post('/time/checkin', [TimeController::class, 'checkIn'])->name('time.checkin');
    Route::post('/time/checkout', [TimeController::class, 'checkOut'])->name('time.checkout');
    Route::post('/time/discard', [TimeController::class, 'discardSession'])->name('time.discard');
    Route::post('/time/pause', [TimeController::class, 'pauseSession'])->name('time.pause');
    Route::post('/time/resume', [TimeController::class, 'resumeSession'])->name('time.resume');
    Route::post('/time/timer/start', [TimeController::class, 'startTimer'])->name('time.timer.start');
    Route::post('/time/timer/stop', [TimeController::class, 'stopTimer'])->name('time.timer.stop');
    Route::post('/time/invoice', [TimeController::class, 'createInvoice'])->name('time.invoice');
    Route::get('/time/sessions', [TimeController::class, 'sessions'])->name('time.sessions');
    Route::get('/time', [TimeController::class, 'index'])->name('time.index');
    Route::post('/time', [TimeController::class, 'store'])->name('time.store');
    Route::put('/time/{entry}', [TimeController::class, 'update'])->name('time.update');
    Route::delete('/time/{entry}', [TimeController::class, 'destroy'])->name('time.destroy');

    // Transactions
    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::post('/transactions', [TransactionController::class, 'store'])->name('transactions.store');

    // Tasks
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
    Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
    Route::put('/tasks/{task}', [TaskController::class, 'update'])->name('tasks.update');
    Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('tasks.destroy');

    // Calendar
    Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');
    Route::post('/calendar', [CalendarController::class, 'store'])->name('calendar.store');
    Route::put('/calendar/{event}', [CalendarController::class, 'update'])->name('calendar.update');
    Route::delete('/calendar/{event}', [CalendarController::class, 'destroy'])->name('calendar.destroy');

    // Documents
    Route::get('/documents', [DocumentController::class, 'index'])->name('documents.index');
    Route::post('/documents', [DocumentController::class, 'store'])->name('documents.store');
    Route::get('/documents/{document}/view', [DocumentController::class, 'view'])->name('documents.view');
    Route::get('/documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
    Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');

    // Accounts
    Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');

    // Activities
    Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');

    // Reports
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');

    // Global search (the header's command palette)
    Route::get('/search', [SearchController::class, 'index'])->name('search');

    // Per-user table layouts (column order / widths / visibility)
    Route::get('/table-preferences', [TablePreferenceController::class, 'show'])->name('table-preferences.show');
    Route::put('/table-preferences', [TablePreferenceController::class, 'update'])->name('table-preferences.update');

    // Self-service settings (scoped to the authenticated user / their firm).
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::put('/settings/profile', [SettingsController::class, 'updateProfile'])->name('settings.profile');
    Route::put('/settings/preferences', [SettingsController::class, 'updatePreferences'])->name('settings.preferences');
    Route::put('/settings/password', [SettingsController::class, 'updatePassword'])
        ->middleware('throttle:5,1')
        ->name('settings.password');

    // SRA ledger: no update/delete routes exist by design (reversals only).
    Route::get('/ledger/cash-sheet', [LedgerController::class, 'cashSheet'])->name('ledger.cash-sheet');
    Route::get('/ledger/matters/{matter}', [LedgerController::class, 'matterLedger'])->name('ledger.matters.show');
    Route::post('/ledger/entries', [LedgerController::class, 'store'])->name('ledger.entries.store');
    Route::post('/ledger/reversals/{transaction}', [LedgerController::class, 'reverse'])->name('ledger.reversals.store');
    Route::get('/ledger/reconciliations', [LedgerController::class, 'reconciliations'])->name('ledger.reconciliations.index');
    Route::post('/ledger/reconciliations', [LedgerController::class, 'reconcile'])->name('ledger.reconciliations.store');
    Route::get('/ledger/reconciliations/sample-csv', [ClientAccountReconciliationController::class, 'sampleCsv'])->name('ledger.reconciliations.sample');
    Route::post('/ledger/reconciliations/prepare', [ClientAccountReconciliationController::class, 'prepare'])->name('ledger.reconciliations.prepare');
    Route::get('/ledger/reconciliations/{reconciliation}', [ClientAccountReconciliationController::class, 'show'])->whereUuid('reconciliation')->name('ledger.reconciliations.show');
    Route::put('/ledger/reconciliations/{reconciliation}', [ClientAccountReconciliationController::class, 'update'])->whereUuid('reconciliation')->name('ledger.reconciliations.update');
    Route::post('/ledger/reconciliations/{reconciliation}/refresh', [ClientAccountReconciliationController::class, 'refresh'])->whereUuid('reconciliation')->name('ledger.reconciliations.refresh');
    Route::post('/ledger/reconciliations/{reconciliation}/tick-all', [ClientAccountReconciliationController::class, 'tickAll'])->whereUuid('reconciliation')->name('ledger.reconciliations.tick-all');
    Route::post('/ledger/reconciliations/{reconciliation}/items/{item}/tick', [ClientAccountReconciliationController::class, 'tick'])->whereUuid(['reconciliation', 'item'])->name('ledger.reconciliations.items.tick');
    Route::put('/ledger/reconciliations/{reconciliation}/items/{item}/explanation', [ClientAccountReconciliationController::class, 'explainItem'])->whereUuid(['reconciliation', 'item'])->name('ledger.reconciliations.items.explain');
    Route::post('/ledger/reconciliations/{reconciliation}/statement', [ClientAccountReconciliationController::class, 'upload'])->whereUuid('reconciliation')->name('ledger.reconciliations.statement.store');
    Route::put('/ledger/reconciliations/{reconciliation}/mapping', [ClientAccountReconciliationController::class, 'applyMapping'])->whereUuid('reconciliation')->name('ledger.reconciliations.mapping');
    Route::delete('/ledger/reconciliations/{reconciliation}/statement', [ClientAccountReconciliationController::class, 'removeStatement'])->whereUuid('reconciliation')->name('ledger.reconciliations.statement.destroy');
    Route::get('/ledger/reconciliations/{reconciliation}/statement', [ClientAccountReconciliationController::class, 'downloadStatement'])->whereUuid('reconciliation')->name('ledger.reconciliations.statement.download');
    Route::post('/ledger/reconciliations/{reconciliation}/suggest', [ClientAccountReconciliationController::class, 'suggest'])->whereUuid('reconciliation')->name('ledger.reconciliations.suggest');
    Route::post('/ledger/reconciliations/{reconciliation}/matches', [ClientAccountReconciliationController::class, 'match'])->whereUuid('reconciliation')->name('ledger.reconciliations.matches.store');
    Route::delete('/ledger/reconciliations/{reconciliation}/matches/{match}', [ClientAccountReconciliationController::class, 'unmatch'])->whereUuid('reconciliation')->name('ledger.reconciliations.matches.destroy');
    Route::post('/ledger/reconciliations/{reconciliation}/lines/{line}/confirm', [ClientAccountReconciliationController::class, 'confirmSuggestion'])->whereUuid(['reconciliation', 'line'])->name('ledger.reconciliations.lines.confirm');
    Route::post('/ledger/reconciliations/{reconciliation}/lines/{line}/dismiss', [ClientAccountReconciliationController::class, 'dismissSuggestion'])->whereUuid(['reconciliation', 'line'])->name('ledger.reconciliations.lines.dismiss');
    Route::put('/ledger/reconciliations/{reconciliation}/lines/{line}/explanation', [ClientAccountReconciliationController::class, 'explainLine'])->whereUuid(['reconciliation', 'line'])->name('ledger.reconciliations.lines.explain');
    Route::put('/ledger/reconciliations/{reconciliation}/ledgers/{flag}/explanation', [ClientAccountReconciliationController::class, 'explainLedger'])->whereUuid(['reconciliation', 'flag'])->name('ledger.reconciliations.ledgers.explain');
    Route::put('/ledger/reconciliations/{reconciliation}/differences', [ClientAccountReconciliationController::class, 'explainDifferences'])->whereUuid('reconciliation')->name('ledger.reconciliations.differences');
    Route::post('/ledger/reconciliations/{reconciliation}/sign-off', [ClientAccountReconciliationController::class, 'signOff'])->whereUuid('reconciliation')->name('ledger.reconciliations.sign-off');
    Route::get('/ledger/reconciliations/{reconciliation}/pdf', [ClientAccountReconciliationController::class, 'pdf'])->whereUuid('reconciliation')->name('ledger.reconciliations.pdf');

    // Profile — every signed-in user can manage their own picture.
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])->name('profile.avatar.update');
    Route::delete('/profile/avatar', [ProfileController::class, 'destroyAvatar'])->name('profile.avatar.destroy');

    // Notifications (the header's bell)
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/recent', [NotificationController::class, 'recent'])->name('notifications.recent');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');

    // Admin
    Route::middleware('can:admin-panel')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/firm/setup', [FirmController::class, 'setup'])->name('firm.setup');
        Route::put('/firm', [FirmController::class, 'update'])->name('firm.update');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::post('/users', [UserController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::put('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
        Route::post('/users/{user}/reset-two-factor', [UserController::class, 'resetTwoFactor'])
            ->middleware('throttle:10,1')
            ->name('users.reset-two-factor');
        // Firm admins manage their own roles: create, set permissions per
        // role, and assign them to users. Built-ins (super_admin, firm_admin,
        // lawyer) are protected inside the controller.
        Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
        Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    });
});

// --- Super Admin (Platform Owner) ---
Route::middleware(['auth', 'verified', 'requires.two.factor', 'role:super_admin'])->prefix('superadmin')->name('superadmin.')->group(function () {
    Route::get('/dashboard', [SuperAdminDashboardController::class, 'index'])->name('dashboard');

    Route::get('/firms', [SuperAdminFirmController::class, 'index'])->name('firms.index');
    Route::post('/firms', [SuperAdminFirmController::class, 'store'])->name('firms.store');
    Route::get('/firms/{firm}', [SuperAdminFirmController::class, 'show'])->name('firms.show');
    Route::put('/firms/{firm}', [SuperAdminFirmController::class, 'update'])->name('firms.update');
    Route::delete('/firms/{firm}', [SuperAdminFirmController::class, 'destroy'])->name('firms.destroy');

    Route::get('/users', [SuperAdminUserController::class, 'index'])->name('users.index');
    Route::put('/users/{user}', [SuperAdminUserController::class, 'update'])->name('users.update');
    Route::delete('/users/{user}', [SuperAdminUserController::class, 'destroy'])->name('users.destroy');
    Route::put('/users/{user}/reset-password', [SuperAdminUserController::class, 'resetPassword'])->name('users.reset-password');

    // Backup System
    Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
    Route::post('/backups', [BackupController::class, 'store'])->name('backups.store');
    Route::post('/backups/upload', [BackupController::class, 'upload'])->name('backups.upload');
    Route::post('/backups/upload/chunk', [BackupController::class, 'uploadChunk'])->name('backups.upload.chunk');
    Route::post('/backups/upload/complete', [BackupController::class, 'uploadComplete'])->name('backups.upload.complete');
    Route::get('/backups/{filename}', [BackupController::class, 'download'])->name('backups.download');
    Route::post('/backups/restore', [BackupController::class, 'restore'])->name('backups.restore');
    Route::delete('/backups/{filename}', [BackupController::class, 'destroy'])->name('backups.destroy');
});
