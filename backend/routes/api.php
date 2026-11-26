<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\AppInfoController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\FirstPasswordController;
use App\Http\Controllers\Auth\GoogleSignInController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfficeController;
use App\Http\Controllers\ProposalFileController;
use App\Http\Controllers\ProposalHistoryController;
use App\Http\Controllers\Scorer\DeletedProposalController;
use App\Http\Controllers\Scorer\ProposalInboxController;
use App\Http\Controllers\Scorer\ScoredProposalController;
use App\Http\Controllers\Scorer\ScoringController;
use App\Http\Controllers\Scorer\TeamReviewController;
use App\Http\Controllers\Sender\ProposalController as SenderProposalController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\WalkthroughController;
use Illuminate\Support\Facades\Route;

/*
| JSON API for the React frontend (../frontend). Every route here is prefixed with /api/v1 (bootstrap/app.php) and rate limited.
| The frontend first calls GET /sanctum/csrf-cookie, then logs in; Sanctum keeps the session in a cookie.
*/

// Guests
Route::get('app-info', AppInfoController::class)->name('app-info');
Route::get('offices', [OfficeController::class, 'index'])->name('offices.index');
Route::post('login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login');
Route::middleware('throttle:two-factor')->group(function () {
    Route::post('login/two-factor', [AuthenticatedSessionController::class, 'verifyTwoFactor'])->name('login.two-factor');
    Route::post('login/two-factor/resend', [AuthenticatedSessionController::class, 'resendTwoFactor'])->name('login.two-factor.resend');
});
Route::get('register', [RegisteredUserController::class, 'create'])->name('register.options');
Route::get('register/google', [GoogleSignInController::class, 'profile'])->name('register.google.show');

Route::middleware('throttle:auth-forms')->group(function () {
    Route::post('register', [RegisteredUserController::class, 'store'])->name('register');
    Route::post('register/google', [GoogleSignInController::class, 'register'])->name('register.google');
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])->name('password.email');
    Route::post('reset-password', [NewPasswordController::class, 'store'])->name('password.store');
});

// Signed in, but possibly still on the one-time password: only these work until the user chooses their own.
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('user', [AuthenticatedSessionController::class, 'show'])->name('user');
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::put('password/first', [FirstPasswordController::class, 'update'])->middleware('throttle:password-change')->name('password.first');
});

Route::middleware(['auth:sanctum', 'active', 'password.set'])->group(function () {

    // Self-service account deletion is intentionally not offered: proposals and the audit trail belong to the account.
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('settings/password', [PasswordController::class, 'update'])->middleware('throttle:password-change')->name('password.update');
    Route::post('walkthrough/{tour}/complete', [WalkthroughController::class, 'complete'])->name('walkthrough.complete');
    Route::delete('walkthrough', [WalkthroughController::class, 'reset'])->name('walkthrough.reset');

    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('notifications/read-path', [NotificationController::class, 'readPath'])->name('notifications.read-path');
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');

    Route::middleware('throttle:downloads')->group(function () {
        Route::get('proposals/{proposal}/file', [ProposalFileController::class, 'original'])->name('proposals.file');
        Route::get('proposals/{proposal}/graded', [ProposalFileController::class, 'graded'])->name('proposals.graded');
        Route::get('proposals/{proposal}/score-form', [ProposalFileController::class, 'scoreForm'])->name('proposals.score-form');
        Route::get('proposals/{proposal}/reviewed', [ProposalFileController::class, 'reviewed'])->name('proposals.reviewed');
        Route::scopeBindings()->group(function () {
            Route::get('proposals/{proposal}/revisions/{revision}/file', [ProposalFileController::class, 'revisionFile'])->name('proposals.revisions.file');
            Route::get('proposals/{proposal}/revisions/{revision}/graded', [ProposalFileController::class, 'revisionGraded'])->name('proposals.revisions.graded');
            Route::get('proposals/{proposal}/revisions/{revision}/reviewed', [ProposalFileController::class, 'revisionReviewed'])->name('proposals.revisions.reviewed');
        });
    });
    Route::get('proposals/{proposal}/results', [ScoringController::class, 'results'])->name('proposals.results');
    Route::get('proposals/{proposal}/history', ProposalHistoryController::class)->name('proposals.history');

    Route::middleware('role:sender')->prefix('sender')->name('sender.')->group(function () {
        Route::get('proposals', [SenderProposalController::class, 'index'])->name('proposals.index');
        // Before {proposal}, so "all" is not read as a proposal id.
        Route::get('proposals/all', [SenderProposalController::class, 'browse'])->name('proposals.browse');
        Route::post('proposals', [SenderProposalController::class, 'store'])->middleware('throttle:uploads')->name('proposals.store');
        Route::post('proposals/autofill', [SenderProposalController::class, 'autofill'])->middleware('throttle:uploads')->name('proposals.autofill');
        Route::post('proposals/{proposal}/revisions', [SenderProposalController::class, 'revise'])->middleware('throttle:uploads')->name('proposals.revise');
        Route::delete('proposals/{proposal}', [SenderProposalController::class, 'destroy'])->name('proposals.destroy');
    });

    // Scoring is the scorers' work only. Administrators monitor and manage (admin/proposals: list, results, files,
    // assign a scorer, export), but never score, accept, reject or pass on proposals themselves.
    Route::middleware('role:scorer')->prefix('scoring')->name('scoring.')->group(function () {
        Route::get('/', [ScoringController::class, 'index'])->name('index');
        // Before {proposal}, so "deleted" is not read as a proposal id.
        Route::get('proposals', [ProposalInboxController::class, 'index'])->name('proposals.index');
        Route::get('proposals/board', [ProposalInboxController::class, 'board'])->name('proposals.board');
        Route::post('proposals/transfer', [ProposalInboxController::class, 'transfer'])->name('proposals.transfer');
        Route::post('proposals/{proposal}/accept', [ProposalInboxController::class, 'accept'])->name('proposals.accept');
        Route::post('proposals/{proposal}/reject', [ProposalInboxController::class, 'reject'])->name('proposals.reject');
        Route::get('history', [ScoredProposalController::class, 'index'])->name('history');
        Route::get('team', [TeamReviewController::class, 'index'])->name('team');
        Route::get('deleted', [DeletedProposalController::class, 'index'])->name('deleted.index');
        Route::post('deleted/{proposal}/restore', [DeletedProposalController::class, 'restore'])->withTrashed()->name('deleted.restore');
        Route::delete('{proposal}', [DeletedProposalController::class, 'destroy'])->name('destroy');
        Route::get('{proposal}', [ScoringController::class, 'show'])->name('show');
        Route::get('{proposal}/status', [ScoringController::class, 'status'])->name('status');
        Route::put('{proposal}/scores/{question}', [ScoringController::class, 'saveScore'])->name('scores.save');
        Route::post('{proposal}/scores/{question}/reset', [ScoringController::class, 'resetScore'])->name('scores.reset');
        Route::post('{proposal}/ai/run', [ScoringController::class, 'runAi'])->middleware('throttle:ai')->name('ai.run');
        Route::post('{proposal}/ai/accept-all', [ScoringController::class, 'acceptAllAi'])->name('ai.accept-all');
        Route::post('{proposal}/ai/accept/{question}', [ScoringController::class, 'acceptAi'])->name('ai.accept');
        Route::post('{proposal}/finalize', [ScoringController::class, 'finalize'])->name('finalize');
        Route::post('{proposal}/rescore', [ScoringController::class, 'rescore'])->name('rescore');
        Route::post('{proposal}/submit-to-main', [ScoringController::class, 'submitToMain'])->name('submit-to-main');
    });

    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('dashboard', Admin\DashboardController::class)->name('dashboard');

        Route::get('users', [Admin\UserController::class, 'index'])->name('users.index');
        Route::post('users', [Admin\UserController::class, 'store'])->name('users.store');
        Route::patch('users/{user}', [Admin\UserController::class, 'update'])->name('users.update');
        Route::delete('users/{user}', [Admin\UserController::class, 'destroy'])->name('users.destroy');
        Route::post('users/{user}/restore', [Admin\UserController::class, 'restore'])->withTrashed()->name('users.restore');
        Route::post('users/{user}/one-time-password', [Admin\UserController::class, 'sendOneTimePassword'])->middleware('throttle:exports')->name('users.one-time-password');

        Route::get('proposals', [Admin\ProposalController::class, 'index'])->name('proposals.index');
        Route::get('proposals/export', [Admin\ProposalController::class, 'export'])->middleware('throttle:exports')->name('proposals.export');
        Route::patch('proposals/{proposal}/assign', [Admin\ProposalController::class, 'assign'])->name('proposals.assign');
        Route::patch('proposals/{proposal}/status', [Admin\ProposalController::class, 'updateStatus'])->name('proposals.status');
        Route::delete('proposals/{proposal}', [Admin\ProposalController::class, 'destroy'])->name('proposals.destroy');

        Route::get('offices', [Admin\OfficeController::class, 'index'])->name('offices.index');
        Route::post('offices', [Admin\OfficeController::class, 'store'])->name('offices.store');
        Route::put('offices/{office}', [Admin\OfficeController::class, 'update'])->name('offices.update');
        Route::delete('offices/{office}', [Admin\OfficeController::class, 'destroy'])->name('offices.destroy');

        Route::get('questions', [Admin\QuestionController::class, 'index'])->name('questions.index');
        Route::put('questions/{question}', [Admin\QuestionController::class, 'update'])->name('questions.update');
        Route::post('questions/sync', [Admin\QuestionController::class, 'sync'])->name('questions.sync');

        Route::get('settings', [Admin\SettingController::class, 'index'])->name('settings.index');
        Route::put('settings', [Admin\SettingController::class, 'update'])->name('settings.update');

        Route::get('audit-logs', [Admin\AuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('audit-logs/export', [Admin\AuditLogController::class, 'export'])->middleware('throttle:exports')->name('audit-logs.export');

        // Error Logs: unhandled server errors and failed background jobs, traced to the request that caused them.
        Route::get('error-logs', [Admin\ErrorLogController::class, 'index'])->name('error-logs.index');
        Route::get('error-logs/{errorLog}', [Admin\ErrorLogController::class, 'show'])->name('error-logs.show');
        Route::post('error-logs/{errorLog}/resolve', [Admin\ErrorLogController::class, 'resolve'])->name('error-logs.resolve');
        Route::post('error-logs/{errorLog}/reopen', [Admin\ErrorLogController::class, 'reopen'])->name('error-logs.reopen');

        // File Manager: every proposal file by year → college/office → proposal → version (read and download only).
        Route::get('files', [Admin\FileManagerController::class, 'index'])->name('files.index');
        Route::get('files/archive', [Admin\FileManagerController::class, 'archive'])->middleware('throttle:exports')->name('files.archive');

        Route::get('recycle-bin', [Admin\RecycleBinController::class, 'index'])->name('recycle-bin.index');
        Route::post('recycle-bin/{record}/restore', [Admin\RecycleBinController::class, 'restore'])->name('recycle-bin.restore');
        Route::get('report', [Admin\AuditLogController::class, 'report'])->middleware('throttle:exports')->name('report');
    });
});
