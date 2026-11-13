<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\AppInfoController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfficeController;
use App\Http\Controllers\ProposalFileController;
use App\Http\Controllers\Scorer\ScoringController;
use App\Http\Controllers\Sender\ProposalController as SenderProposalController;
use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use Illuminate\Support\Facades\Route;

/*
| JSON API for the React frontend (../frontend). Every route here is prefixed with /api and rate limited.
| The frontend first calls GET /sanctum/csrf-cookie, then logs in; Sanctum keeps the session in a cookie.
*/

// Guests
Route::get('app-info', AppInfoController::class)->name('app-info');
Route::get('offices', [OfficeController::class, 'index'])->name('offices.index');
Route::post('login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login');
Route::get('register', [RegisteredUserController::class, 'create'])->name('register.options');

Route::middleware('throttle:auth-forms')->group(function () {
    Route::post('register', [RegisteredUserController::class, 'store'])->name('register');
    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])->name('password.email');
    Route::post('reset-password', [NewPasswordController::class, 'store'])->name('password.store');
});

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('user', [AuthenticatedSessionController::class, 'show'])->name('user');
    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    // Self-service account deletion is intentionally not offered: proposals and the audit trail belong to the account.
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');

    Route::get('proposals/{proposal}/file', [ProposalFileController::class, 'original'])->name('proposals.file');
    Route::get('proposals/{proposal}/graded', [ProposalFileController::class, 'graded'])->name('proposals.graded');
    Route::get('proposals/{proposal}/results', [ScoringController::class, 'results'])->name('proposals.results');
    Route::scopeBindings()->group(function () {
        Route::get('proposals/{proposal}/revisions/{revision}/file', [ProposalFileController::class, 'revisionFile'])->name('proposals.revisions.file');
        Route::get('proposals/{proposal}/revisions/{revision}/graded', [ProposalFileController::class, 'revisionGraded'])->name('proposals.revisions.graded');
    });

    Route::middleware('role:sender')->prefix('sender')->name('sender.')->group(function () {
        Route::get('proposals', [SenderProposalController::class, 'index'])->name('proposals.index');
        Route::post('proposals', [SenderProposalController::class, 'store'])->middleware('throttle:uploads')->name('proposals.store');
        Route::post('proposals/{proposal}/revisions', [SenderProposalController::class, 'revise'])->middleware('throttle:uploads')->name('proposals.revise');
        Route::delete('proposals/{proposal}', [SenderProposalController::class, 'destroy'])->name('proposals.destroy');
    });

    Route::middleware('role:scorer,admin')->prefix('scoring')->name('scoring.')->group(function () {
        Route::get('/', [ScoringController::class, 'index'])->name('index');
        Route::get('{proposal}', [ScoringController::class, 'show'])->name('show');
        Route::get('{proposal}/status', [ScoringController::class, 'status'])->name('status');
        Route::put('{proposal}/scores/{question}', [ScoringController::class, 'saveScore'])->name('scores.save');
        Route::post('{proposal}/scores/{question}/reset', [ScoringController::class, 'resetScore'])->name('scores.reset');
        Route::post('{proposal}/ai/run', [ScoringController::class, 'runAi'])->middleware('throttle:ai')->name('ai.run');
        Route::post('{proposal}/ai/accept-all', [ScoringController::class, 'acceptAllAi'])->name('ai.accept-all');
        Route::post('{proposal}/ai/accept/{question}', [ScoringController::class, 'acceptAi'])->name('ai.accept');
        Route::post('{proposal}/finalize', [ScoringController::class, 'finalize'])->name('finalize');
    });

    Route::middleware('role:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('dashboard', Admin\DashboardController::class)->name('dashboard');

        Route::get('users', [Admin\UserController::class, 'index'])->name('users.index');
        Route::patch('users/{user}', [Admin\UserController::class, 'update'])->name('users.update');

        Route::get('proposals', [Admin\ProposalController::class, 'index'])->name('proposals.index');
        Route::get('proposals/export', [Admin\ProposalController::class, 'export'])->name('proposals.export');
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
        Route::get('report', [Admin\AuditLogController::class, 'report'])->name('report');
    });
});
