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
        Route::post('/{membership}/withdraw', [FuneralController::class, 'withdraw'])->whereNumber('membership')->name('withdraw');
        Route::post('/{membership}/reinstate', [FuneralController::class, 'reinstate'])->whereNumber('membership')->name('reinstate');
        Route::post('/{membership}/start', [FuneralController::class, 'setStart'])->whereNumber('membership')->name('start');
        Route::get('/{membership}/levies', [FuneralController::class, 'leviesPreview'])->whereNumber('membership')->name('levies.preview');
        Route::post('/{membership}/levies', [FuneralController::class, 'leviesConfirm'])->whereNumber('membership')->name('levies.confirm');
    });
});
