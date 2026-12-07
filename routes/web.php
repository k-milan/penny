<?php

declare(strict_types=1);

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountShareTokenController;
use App\Http\Controllers\AllocationController;
use App\Http\Controllers\BillSplitController;
use App\Http\Controllers\BillTrackerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\IncomeFromTemplateController;
use App\Http\Controllers\IncomeTemplateController;
use App\Http\Controllers\InstallmentPlanController;
use App\Http\Controllers\PaymentQrCodeController;
use App\Http\Controllers\PreviewController;
use App\Http\Controllers\PublicAccountShareController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\RecalculateUnallocatedController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserEmailResetNotification;
use App\Http\Controllers\UserEmailVerification;
use App\Http\Controllers\UserEmailVerificationNotificationController;
use App\Http\Controllers\UserPasswordController;
use App\Http\Controllers\UserProfileController;
use App\Http\Controllers\UserTwoFactorAuthenticationController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    if (Auth::check()) {
        return redirect()->route('dashboard');
    }

    return Inertia::render('landing');
})->name('home');

Route::get('preview', PreviewController::class)->name('preview');
Route::get('share/account/{token}', PublicAccountShareController::class)->name('accounts.share');
Route::get('payment-qr-codes/{publicId}/image', [PaymentQrCodeController::class, 'image'])->name('payment-qr-codes.image');

Route::middleware(['auth'])->group(function (): void {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('transactions/income', [IncomeFromTemplateController::class, 'create'])->name('transactions.income');
    Route::get('transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::get('bills', [BillTrackerController::class, 'index'])->name('bills.index');
    Route::patch('bills/{billPeriod}', [BillTrackerController::class, 'update'])->name('bills.update');
    Route::post('transactions', [TransactionController::class, 'store'])->name('transactions.store');
    Route::post('purchases', [PurchaseController::class, 'store'])->name('purchases.store');
    Route::get('bill-splits/create', [BillSplitController::class, 'create'])->name('bill-splits.create');
    Route::post('bill-splits', [BillSplitController::class, 'store'])->name('bill-splits.store');
    Route::patch('transactions/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
    Route::delete('transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');
    Route::post('allocations/recalculate-unallocated', RecalculateUnallocatedController::class)->name('allocations.recalculate-unallocated');
    Route::resource('accounts', AccountController::class)->only([
        'index', 'create', 'store', 'show', 'edit', 'update', 'destroy',
    ]);
    Route::post('accounts/{account}/installment-plans', [InstallmentPlanController::class, 'store'])->name('accounts.installment-plans.store');
    Route::patch('accounts/{account}/installment-plans/{installmentPlan}', [InstallmentPlanController::class, 'reschedule'])->name('accounts.installment-plans.reschedule');
    Route::patch('accounts/{account}/installment-plans/{installmentPlan}/stop', [InstallmentPlanController::class, 'stop'])->name('accounts.installment-plans.stop');
    Route::post('accounts/{account}/share-token', AccountShareTokenController::class)->name('accounts.share-token');
    Route::resource('payment-qr-codes', PaymentQrCodeController::class)->only(['index', 'store', 'destroy']);
    Route::resource('allocations', AllocationController::class)->only([
        'index', 'create', 'store', 'show', 'edit', 'update', 'destroy',
    ]);
    Route::resource('income-templates', IncomeTemplateController::class)->only([
        'index', 'create', 'store', 'edit', 'update', 'destroy',
    ]);
});

Route::middleware('auth')->group(function (): void {
    // User...
    Route::delete('user', [UserController::class, 'destroy'])->name('user.destroy');

    // User Profile...
    Route::redirect('settings', '/settings/profile');
    Route::get('settings/profile', [UserProfileController::class, 'edit'])->name('user-profile.edit');
    Route::patch('settings/profile', [UserProfileController::class, 'update'])->name('user-profile.update');

    // User Password...
    Route::get('settings/password', [UserPasswordController::class, 'edit'])->name('password.edit');
    Route::put('settings/password', [UserPasswordController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('password.update');

    // Appearance...
    Route::get('settings/appearance', fn () => Inertia::render('appearance/update'))->name('appearance.edit');

    // User Two-Factor Authentication...
    Route::get('settings/two-factor', [UserTwoFactorAuthenticationController::class, 'show'])
        ->name('two-factor.show');
});

Route::middleware('guest')->group(function (): void {
    // User...
    Route::get('register', [UserController::class, 'create'])
        ->name('register');
    Route::post('register', [UserController::class, 'store'])
        ->name('register.store');

    // User Password...
    Route::get('reset-password/{token}', [UserPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('reset-password', [UserPasswordController::class, 'store'])
        ->name('password.store');

    // User Email Reset Notification...
    Route::get('forgot-password', [UserEmailResetNotification::class, 'create'])
        ->name('password.request');
    Route::post('forgot-password', [UserEmailResetNotification::class, 'store'])
        ->name('password.email');

    // Session...
    Route::get('login', [SessionController::class, 'create'])
        ->name('login');
    Route::post('login', [SessionController::class, 'store'])
        ->name('login.store');
});

Route::middleware('auth')->group(function (): void {
    // User Email Verification...
    Route::get('verify-email', [UserEmailVerificationNotificationController::class, 'create'])
        ->name('verification.notice');
    Route::post('email/verification-notification', [UserEmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    // User Email Verification...
    Route::get('verify-email/{id}/{hash}', [UserEmailVerification::class, 'update'])
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    // Session...
    Route::post('logout', [SessionController::class, 'destroy'])
        ->name('logout');
});
