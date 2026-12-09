<?php

use App\Http\Controllers\NonStaffRecipientController;
use App\Http\Controllers\NonStaffRunController;
use App\Http\Controllers\PayrollReportController;
use App\Http\Controllers\PayrollRunController;
use App\Http\Controllers\PayrollSettingsController;
use App\Http\Controllers\PayrollStaffController;
use Illuminate\Support\Facades\Route;

/*
 * Payroll and non-staff emoluments. Loaded from routes/web.php inside the 'auth' group.
 * Salaries are confidential: every route needs 'manage payroll' (staff payroll) or
 * 'manage non-staff emoluments', held by Super Admin and, through `php artisan payroll:grant`, by named
 * users only. Reopening a finalised run is Super Admin only (role middleware). Every response is no-store.
 */
Route::middleware(['no-store'])->group(function () {

    // ── Staff payroll ────────────────────────────────────────────────────────
    Route::middleware('permission:manage payroll')->prefix('payroll')->name('payroll.')->group(function () {
        Route::get('/staff', [PayrollStaffController::class, 'index'])->name('staff.index');
        Route::get('/staff/create', [PayrollStaffController::class, 'create'])->name('staff.create');
        Route::post('/staff', [PayrollStaffController::class, 'store'])->name('staff.store');
        Route::get('/staff/{staff}/edit', [PayrollStaffController::class, 'edit'])->whereNumber('staff')->name('staff.edit');
        Route::put('/staff/{staff}', [PayrollStaffController::class, 'update'])->whereNumber('staff')->name('staff.update');
        Route::patch('/staff/{staff}/toggle-active', [PayrollStaffController::class, 'toggleActive'])->whereNumber('staff')->name('staff.toggle-active');

        Route::get('/runs', [PayrollRunController::class, 'index'])->name('runs.index');
        Route::post('/runs', [PayrollRunController::class, 'store'])->name('runs.store');
        Route::get('/runs/{run}', [PayrollRunController::class, 'show'])->whereNumber('run')->name('runs.show');
        Route::post('/runs/{run}/regenerate', [PayrollRunController::class, 'regenerate'])->whereNumber('run')->name('runs.regenerate');
        Route::post('/runs/{run}/lines/{line}/exclude', [PayrollRunController::class, 'exclude'])->whereNumber(['run', 'line'])->name('runs.lines.exclude');
        Route::post('/runs/{run}/lines/{line}/include', [PayrollRunController::class, 'include'])->whereNumber(['run', 'line'])->name('runs.lines.include');
        Route::get('/runs/{run}/payslips', [PayrollReportController::class, 'payslips'])->whereNumber('run')->name('runs.payslips');
        Route::get('/runs/{run}/payslips/{line}', [PayrollReportController::class, 'payslip'])->whereNumber(['run', 'line'])->name('runs.payslip');
        Route::get('/runs/{run}/bank-schedule', [PayrollReportController::class, 'bank'])->whereNumber('run')->name('runs.bank');
        Route::get('/runs/{run}/paye-schedule', [PayrollReportController::class, 'paye'])->whereNumber('run')->name('runs.paye');
        Route::get('/runs/{run}/ssnit-schedule', [PayrollReportController::class, 'ssnit'])->whereNumber('run')->name('runs.ssnit');
        Route::post('/runs/{run}/finalise', [PayrollRunController::class, 'finalise'])->whereNumber('run')->name('runs.finalise');

        Route::get('/settings', [PayrollSettingsController::class, 'index'])->name('settings');
        Route::put('/settings/start-month', [PayrollSettingsController::class, 'updateStartMonth'])->name('settings.start-month');
        Route::post('/settings/rates', [PayrollSettingsController::class, 'storeRates'])->name('settings.rates.store');
        Route::delete('/settings/rates/{rateSet}', [PayrollSettingsController::class, 'destroyRates'])->whereNumber('rateSet')->name('settings.rates.destroy');
        Route::post('/settings/bands', [PayrollSettingsController::class, 'storeBands'])->name('settings.bands.store');
        Route::delete('/settings/bands/{bandSet}', [PayrollSettingsController::class, 'destroyBands'])->whereNumber('bandSet')->name('settings.bands.destroy');
    });

    // ── Non-staff emoluments: fixed monthly allowances, paid in full ───────────
    Route::middleware('permission:manage non-staff emoluments')->prefix('non-staff')->name('non-staff.')->group(function () {
        Route::get('/recipients', [NonStaffRecipientController::class, 'index'])->name('recipients.index');
        Route::get('/recipients/create', [NonStaffRecipientController::class, 'create'])->name('recipients.create');
        Route::post('/recipients', [NonStaffRecipientController::class, 'store'])->name('recipients.store');
        Route::get('/recipients/{recipient}/edit', [NonStaffRecipientController::class, 'edit'])->whereNumber('recipient')->name('recipients.edit');
        Route::put('/recipients/{recipient}', [NonStaffRecipientController::class, 'update'])->whereNumber('recipient')->name('recipients.update');
        Route::patch('/recipients/{recipient}/toggle-active', [NonStaffRecipientController::class, 'toggleActive'])->whereNumber('recipient')->name('recipients.toggle-active');

        Route::get('/runs', [NonStaffRunController::class, 'index'])->name('runs.index');
        Route::post('/runs', [NonStaffRunController::class, 'store'])->name('runs.store');
        Route::get('/runs/{run}', [NonStaffRunController::class, 'show'])->whereNumber('run')->name('runs.show');
        Route::post('/runs/{run}/regenerate', [NonStaffRunController::class, 'regenerate'])->whereNumber('run')->name('runs.regenerate');
        Route::post('/runs/{run}/lines/{line}/exclude', [NonStaffRunController::class, 'exclude'])->whereNumber(['run', 'line'])->name('runs.lines.exclude');
        Route::post('/runs/{run}/lines/{line}/include', [NonStaffRunController::class, 'include'])->whereNumber(['run', 'line'])->name('runs.lines.include');
        Route::post('/runs/{run}/finalise', [NonStaffRunController::class, 'finalise'])->whereNumber('run')->name('runs.finalise');
        Route::get('/runs/{run}/vouchers.xlsx', [NonStaffRunController::class, 'vouchersExcel'])->whereNumber('run')->name('runs.vouchers.excel');
        Route::get('/runs/{run}/vouchers.pdf', [NonStaffRunController::class, 'vouchersPdf'])->whereNumber('run')->name('runs.vouchers.pdf');
    });

    // Reopening a finalised run: Super Admin only (Kelvin, who holds the payroll permission directly, cannot).
    Route::middleware(['role:Super Admin', 'permission:manage payroll'])->prefix('payroll')->name('payroll.')->group(function () {
        Route::post('/runs/{run}/reopen', [PayrollRunController::class, 'reopen'])->whereNumber('run')->name('runs.reopen');
    });
    Route::middleware(['role:Super Admin', 'permission:manage non-staff emoluments'])->prefix('non-staff')->name('non-staff.')->group(function () {
        Route::post('/runs/{run}/reopen', [NonStaffRunController::class, 'reopen'])->whereNumber('run')->name('runs.reopen');
    });
});
