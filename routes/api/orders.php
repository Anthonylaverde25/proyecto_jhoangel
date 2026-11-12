<?php

declare(strict_types=1);

use App\Http\Controllers\Api\BirthOrderController;
use App\Http\Controllers\Api\EntryOrderController;
use App\Http\Controllers\Api\ExitOrderController;
use App\Http\Controllers\Api\TransferOrderController;
use App\Http\Controllers\Api\WeaningDeviationController;
use App\Http\Controllers\Api\WeaningOrderController;
use Illuminate\Support\Facades\Route;

/*
 * Management orders: each one is issued, printed, executed (or registered from its scanned
 * planilla) and closed or cancelled.
 */

// Transfer orders (CACT-01).
Route::controller(TransferOrderController::class)->prefix('transfer-orders')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::post('/batch', 'storeMany');
    Route::post('/register', 'register');
    Route::get('/by-code/{code}', 'byCode');
    Route::get('/{id}', 'show')->whereNumber('id');
    Route::put('/{id}', 'update')->whereNumber('id');
    Route::post('/{id}/issue', 'issue')->whereNumber('id');
    Route::post('/{id}/printed', 'printed')->whereNumber('id');
    Route::post('/{id}/execute', 'execute')->whereNumber('id');
    Route::post('/{id}/close-incomplete', 'closeIncomplete')->whereNumber('id');
    Route::post('/{id}/cancel', 'cancel')->whereNumber('id');
});

// Weaning orders (DEST-01).
Route::controller(WeaningOrderController::class)->prefix('weaning-orders')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::post('/register', 'register');
    Route::get('/by-code/{code}', 'byCode');
    Route::get('/{id}', 'show')->whereNumber('id');
    Route::put('/{id}', 'update')->whereNumber('id');
    Route::post('/{id}/issue', 'issue')->whereNumber('id');
    Route::post('/{id}/printed', 'printed')->whereNumber('id');
    Route::post('/{id}/execute', 'execute')->whereNumber('id');
    Route::post('/{id}/close-incomplete', 'closeIncomplete')->whereNumber('id');
    Route::post('/{id}/cancel', 'cancel')->whereNumber('id');
});

// Weaning deviations from the order: recorded and reviewed, they never block.
Route::controller(WeaningDeviationController::class)->prefix('weaning-deviations')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/review', 'review');
});

// External livestock entry orders (ING-02): the purchase waits for its DTE.
// Commercial (purchases) decides the order; the field (herd.orders.execute) receives it: DTEs,
// reception, TRI, receipt sheets, findings and the destination per category.
Route::controller(EntryOrderController::class)->prefix('entry-orders')->group(function (): void {
    Route::get('/', 'index')->middleware('permission:commercial.purchases.view,herd.orders.view');
    Route::get('/next-number', 'nextNumber')->middleware('permission:commercial.purchases.write');
    Route::post('/', 'store')->middleware(['permission:commercial.purchases.write', 'dry.run']);
    Route::post('/register', 'register')->middleware(['permission:commercial.purchases.write', 'dry.run']);
    Route::get('/by-code/{code}', 'byCode')->middleware('permission:commercial.purchases.view,herd.orders.view');
    Route::get('/{id}', 'show')->whereNumber('id')->middleware('permission:commercial.purchases.view,herd.orders.view');
    Route::put('/{id}', 'update')->whereNumber('id')->middleware('permission:commercial.purchases.write');
    Route::post('/{id}/confirm', 'confirm')->whereNumber('id')->middleware('permission:commercial.purchases.write');
    Route::post('/{id}/printed', 'printed')->whereNumber('id')->middleware('permission:commercial.purchases.write,herd.orders.execute');
    Route::post('/{id}/dtes', 'loadDte')->whereNumber('id')->middleware('permission:herd.orders.execute');
    Route::patch('/{id}/dtes/{dteId}', 'correctDteHeadCount')->whereNumber(['id', 'dteId'])->middleware('permission:herd.orders.execute');
    Route::put('/{id}/dtes/{dteId}/document', 'attachDteDocument')->whereNumber(['id', 'dteId'])->middleware('permission:herd.orders.execute');
    Route::post('/{id}/receive', 'receive')->whereNumber('id')->middleware(['permission:herd.orders.execute', 'dry.run']);
    // Where the troop goes is decided by purchases and may be corrected by the field when it arrives.
    Route::put('/{id}/destinations', 'redistribute')->whereNumber('id')->middleware('permission:herd.orders.execute,commercial.purchases.write');
    Route::post('/{id}/pending-heads/write-off', 'writeOffPending')->whereNumber('id')->middleware('permission:commercial.purchases.void');
    Route::post('/{id}/tri', 'readTri')->whereNumber('id')->middleware('permission:herd.orders.execute');
    Route::post('/{id}/receipt-sheets', 'issueReceiptSheet')->whereNumber('id')->middleware('permission:herd.orders.execute');
    Route::post('/{id}/receipt-sheets/{sheetId}/printed', 'receiptSheetPrinted')->whereNumber(['id', 'sheetId'])->middleware('permission:herd.orders.execute');
    Route::patch('/{id}/receipt-sheets/{sheetId}', 'configureReceiptSheet')->whereNumber(['id', 'sheetId'])->middleware('permission:herd.orders.execute');
    Route::post('/{id}/incidents/{incidentId}/resolve', 'resolveIncident')->whereNumber(['id', 'incidentId'])->middleware('permission:herd.orders.execute');
    Route::post('/{id}/close-incomplete', 'closeIncomplete')->whereNumber('id')->middleware('permission:commercial.purchases.void');
    Route::post('/{id}/cancel', 'cancel')->whereNumber('id')->middleware('permission:commercial.purchases.void');
});

// Calving orders (PAR-01).
Route::controller(BirthOrderController::class)->prefix('birth-orders')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::post('/register', 'register');
    Route::get('/by-code/{code}', 'byCode');
    Route::get('/open-mothers', 'openMothers');
    Route::get('/mothers-in-open-service', 'mothersInOpenService');
    Route::get('/{id}', 'show')->whereNumber('id');
    Route::put('/{id}', 'update')->whereNumber('id');
    Route::post('/{id}/issue', 'issue')->whereNumber('id');
    Route::post('/{id}/printed', 'printed')->whereNumber('id');
    Route::post('/{id}/execute', 'execute')->whereNumber('id');
    Route::post('/{id}/close-incomplete', 'closeIncomplete')->whereNumber('id');
    Route::post('/{id}/cancel', 'cancel')->whereNumber('id');
});

// Exit orders of livestock: issue and execute, or register an exit that already happened
// (egreso plan v5, 05 §3). Commercial (sales) issues, prices and closes; the field
// (herd.orders.execute) loads the truck, the DTE and a death on the line.
Route::controller(ExitOrderController::class)->group(function (): void {
    Route::get('/exit-batches', 'exitBatches');

    Route::prefix('exit-orders')->group(function (): void {
        Route::get('/', 'index')->middleware('permission:commercial.sales.view,herd.orders.view');
        Route::post('/', 'store')->middleware('permission:commercial.sales.write');
        Route::post('/register', 'register')->middleware('permission:commercial.sales.write');
        Route::get('/calves-at-foot', 'calvesAtFoot')->middleware('permission:commercial.sales.view,herd.orders.view');
        Route::get('/animals', 'exitedAnimals')->middleware('permission:commercial.sales.view');
        Route::get('/code/{code}', 'byCode')->middleware('permission:commercial.sales.view,herd.orders.view');
        Route::get('/{id}', 'show')->whereNumber('id')->middleware('permission:commercial.sales.view,herd.orders.view');
        Route::put('/{id}', 'update')->whereNumber('id')->middleware('permission:commercial.sales.write');
        Route::post('/{id}/execute', 'execute')->whereNumber('id')->middleware('permission:herd.orders.execute');
        Route::post('/{id}/close', 'close')->whereNumber('id')->middleware('permission:commercial.sales.void');
        Route::post('/{id}/cancel', 'cancel')->whereNumber('id')->middleware('permission:commercial.sales.void');
        Route::post('/{id}/dtes', 'addDte')->whereNumber('id')->middleware('permission:herd.orders.execute');
        Route::delete('/{id}/dtes/{dteId}', 'removeDte')->whereNumber(['id', 'dteId'])->middleware('permission:herd.orders.execute');
        Route::post('/{id}/animals/{caravanId}/death', 'deathOnLine')->whereNumber(['id', 'caravanId'])->middleware('permission:herd.orders.execute');
    });
});
