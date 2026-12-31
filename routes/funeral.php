<?php

use App\Http\Controllers\FuneralController;
use Illuminate\Support\Facades\Route;

/*
 * The Funeral page. Loaded from routes/web.php inside the 'auth' group.
 * Viewing needs 'view funeral'; linking and unlinking need 'manage funeral'. Every response is no-store.
 */
Route::middleware(['no-store'])->prefix('funeral')->name('funeral.')->group(function () {
    Route::middleware('permission:view funeral')->group(function () {
        Route::get('/', [FuneralController::class, 'index'])->name('index');
        Route::get('/not-linked', [FuneralController::class, 'holding'])->name('holding');
        Route::get('/events', [FuneralController::class, 'events'])->name('events');
        Route::get('/arrears', [FuneralController::class, 'arrears'])->name('arrears');
        Route::get('/{membership}', [FuneralController::class, 'show'])->whereNumber('membership')->name('show');
    });

    Route::middleware('permission:manage funeral')->group(function () {
        Route::post('/{membership}/link', [FuneralController::class, 'link'])->whereNumber('membership')->name('link');
        Route::post('/{membership}/unlink', [FuneralController::class, 'unlink'])->whereNumber('membership')->name('unlink');
    });
});
