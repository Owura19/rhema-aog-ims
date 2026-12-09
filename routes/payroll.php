<?php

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

        Route::get('/settings', [PayrollSettingsController::class, 'index'])->name('settings');
        Route::put('/settings/start-month', [PayrollSettingsController::class, 'updateStartMonth'])->name('settings.start-month');
        Route::post('/settings/rates', [PayrollSettingsController::class, 'storeRates'])->name('settings.rates.store');
        Route::delete('/settings/rates/{rateSet}', [PayrollSettingsController::class, 'destroyRates'])->whereNumber('rateSet')->name('settings.rates.destroy');
        Route::post('/settings/bands', [PayrollSettingsController::class, 'storeBands'])->name('settings.bands.store');
        Route::delete('/settings/bands/{bandSet}', [PayrollSettingsController::class, 'destroyBands'])->whereNumber('bandSet')->name('settings.bands.destroy');
    });
});
