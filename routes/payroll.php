<?php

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

    // Reopening a finalised run: Super Admin only (Kelvin, who holds the payroll permission directly, cannot).
    Route::middleware(['role:Super Admin', 'permission:manage payroll'])->prefix('payroll')->name('payroll.')->group(function () {
        Route::post('/runs/{run}/reopen', [PayrollRunController::class, 'reopen'])->whereNumber('run')->name('runs.reopen');
    });
});
