<?php

use App\Http\Controllers\FuneralController;
use App\Http\Controllers\FuneralEnrolController;
use App\Http\Controllers\FuneralReceiptController;
use App\Http\Controllers\FuneralRecordController;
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

    // The record screen: "record funeral payments" alone (Finance Officers do not have "view funeral").
    // Saving also checks funeral.recording_enabled inside the controller, so a switched-off system writes nothing.
    Route::middleware('permission:record funeral payments')->group(function () {
        Route::get('/record', [FuneralRecordController::class, 'show'])->name('record');
        Route::post('/record', [FuneralRecordController::class, 'store'])->name('record.store');
    });

    // A receipt opens for anyone who records, manages or views funeral. The id is looked up inside the controller so that
    // a forbidden role gets 403 for any id and never learns whether a receipt exists.
    Route::middleware('permission:record funeral payments|manage funeral|view funeral')->group(function () {
        Route::get('/receipts/{receiptId}', [FuneralReceiptController::class, 'show'])->whereNumber('receiptId')->name('receipts.show');
    });

    Route::middleware('permission:manage funeral')->group(function () {
        Route::post('/{membership}/link', [FuneralController::class, 'link'])->whereNumber('membership')->name('link');
        Route::post('/{membership}/unlink', [FuneralController::class, 'unlink'])->whereNumber('membership')->name('unlink');
        Route::post('/{membership}/withdraw', [FuneralController::class, 'withdraw'])->whereNumber('membership')->name('withdraw');
        Route::post('/{membership}/reinstate', [FuneralController::class, 'reinstate'])->whereNumber('membership')->name('reinstate');
        Route::post('/{membership}/start', [FuneralController::class, 'setStart'])->whereNumber('membership')->name('start');
        Route::get('/{membership}/levies', [FuneralController::class, 'leviesPreview'])->whereNumber('membership')->name('levies.preview');
        Route::post('/{membership}/levies', [FuneralController::class, 'leviesConfirm'])->whereNumber('membership')->name('levies.confirm');
        // Enrol a church member who has no funeral record (Stage 3b): a confirm screen, then the save.
        Route::get('/enrol', [FuneralEnrolController::class, 'preview'])->name('enrol.preview');
        Route::post('/enrol', [FuneralEnrolController::class, 'store'])->name('enrol.store');
    });
});
