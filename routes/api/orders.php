<?php

declare(strict_types=1);

use App\Http\Controllers\Api\EntryOrderAiController;
use App\Http\Controllers\Api\EntryOrderController;
use App\Http\Controllers\Api\ExitOrderController;
use App\Http\Controllers\Api\TransferOrderController;
use Illuminate\Support\Facades\Route;

/*
 * Management orders: each one is issued, printed, executed (or registered from its scanned
 * planilla) and closed or cancelled.
 */

// Transfer orders (CACT-01). Hacienda → Traslados issues them; the field (herd.orders.execute)
// executes them from its tray; cancelling an issued order is voiding (herd.transfers.void, not
// the foreman), discarding a draft is not.
Route::controller(TransferOrderController::class)->prefix('transfer-orders')->group(function (): void {
    Route::get('/', 'index')->middleware('permission:herd.transfers.view,herd.orders.view');
    Route::get('/by-code/{code}', 'byCode')->middleware('permission:herd.transfers.view,herd.orders.view');
    Route::get('/{id}', 'show')->whereNumber('id')->middleware('permission:herd.transfers.view,herd.orders.view');

    Route::post('/', 'store')->middleware('permission:herd.transfers.write');
    Route::post('/batch', 'storeMany')->middleware('permission:herd.transfers.write');
    Route::put('/{id}', 'update')->whereNumber('id')->middleware('permission:herd.transfers.write');
    Route::patch('/{id}/assignee', 'assign')->whereNumber('id')->middleware('permission:herd.transfers.write,herd.orders.execute');
    Route::get('/{id}/whatsapp-share', 'whatsappShare')->whereNumber('id')->middleware('permission:herd.transfers.write,herd.orders.execute');
    Route::post('/{id}/whatsapp-notified', 'recordWhatsAppNotification')->whereNumber('id')->middleware('permission:herd.transfers.write,herd.orders.execute');
    Route::post('/{id}/issue', 'issue')->whereNumber('id')->middleware('permission:herd.transfers.write');
    Route::post('/{id}/printed', 'printed')->whereNumber('id')->middleware('permission:herd.transfers.write,herd.orders.execute');
    // A transfer already done in the field, registered after the fact.
    Route::post('/register', 'register')->middleware('permission:herd.transfers.write,herd.orders.execute');

    Route::post('/{id}/execute', 'execute')->whereNumber('id')->middleware('permission:herd.orders.execute');
    Route::post('/{id}/close-incomplete', 'closeIncomplete')->whereNumber('id')->middleware('permission:herd.orders.execute');

    // Discarding a draft needs write; cancelling an issued order needs void (checked by the use case).
    Route::post('/{id}/cancel', 'cancel')->whereNumber('id')->middleware('permission:herd.transfers.write,herd.transfers.void');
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
    Route::patch('/{id}/assignee', 'assign')->whereNumber('id')->middleware('permission:commercial.purchases.write,herd.orders.execute');
    Route::get('/{id}/whatsapp-share', 'whatsappShare')->whereNumber('id')->middleware('permission:commercial.purchases.write,herd.orders.execute');
    Route::post('/{id}/whatsapp-notified', 'recordWhatsAppNotification')->whereNumber('id')->middleware('permission:commercial.purchases.write,herd.orders.execute');
    Route::post('/{id}/confirm', 'confirm')->whereNumber('id')->middleware('permission:commercial.purchases.write');
    Route::post('/{id}/printed', 'printed')->whereNumber('id')->middleware('permission:commercial.purchases.write,herd.orders.execute');
    Route::post('/{id}/dtes', 'loadDte')->whereNumber('id')->middleware('permission:herd.orders.execute');
    Route::patch('/{id}/dtes/{dteId}', 'correctDteHeadCount')->whereNumber(['id', 'dteId'])->middleware('permission:herd.orders.execute');
    Route::put('/{id}/dtes/{dteId}/document', 'attachDteDocument')->whereNumber(['id', 'dteId'])->middleware('permission:herd.orders.execute');
    Route::post('/{id}/receive', 'receive')->whereNumber('id')->middleware(['permission:herd.orders.execute', 'dry.run']);
    // "Registrar viaje": another truck of the purchase came off, with its DTE and every caravan.
    Route::post('/{id}/trips', 'registerTrip')->whereNumber('id')->middleware(['permission:herd.orders.execute', 'dry.run']);
    // Where the troop goes is decided by purchases and may be corrected by the field when it arrives.
    Route::put('/{id}/destinations', 'redistribute')->whereNumber('id')->middleware('permission:herd.orders.execute,commercial.purchases.write');
    Route::post('/{id}/pending-heads/write-off', 'writeOffPending')->whereNumber('id')->middleware('permission:commercial.purchases.void');
    Route::post('/{id}/tri', 'readTri')->whereNumber('id')->middleware('permission:herd.orders.execute');
    Route::post('/{id}/receipt-sheets', 'issueReceiptSheet')->whereNumber('id')->middleware('permission:herd.orders.execute');
    Route::post('/{id}/receipt-sheets/{sheetId}/printed', 'receiptSheetPrinted')->whereNumber(['id', 'sheetId'])->middleware('permission:herd.orders.execute');
    Route::patch('/{id}/receipt-sheets/{sheetId}', 'configureReceiptSheet')->whereNumber(['id', 'sheetId'])->middleware('permission:herd.orders.execute');
    Route::post('/{id}/incidents/{incidentId}/resolve', 'resolveIncident')->whereNumber(['id', 'incidentId'])->middleware('permission:herd.orders.execute');
    Route::post('/{id}/deviations/{deviationId}/review', 'reviewDeviation')->whereNumber(['id', 'deviationId'])->middleware('permission:herd.orders.execute');
    Route::post('/{id}/close-incomplete', 'closeIncomplete')->whereNumber('id')->middleware('permission:commercial.purchases.void');
    Route::post('/{id}/cancel', 'cancel')->whereNumber('id')->middleware('permission:commercial.purchases.void');
});

// The same entry from an AI client (assistant, MCP, WhatsApp): load or correct a DTE and receive
// its head by count, each write traced with its channel (ai_client_writes).
Route::controller(EntryOrderAiController::class)->prefix('entry-orders')->middleware('permission:herd.orders.execute')->group(function (): void {
    Route::post('/{id}/ai-dtes', 'loadDte')->whereNumber('id');
    Route::put('/{id}/dtes/{dteId}/ai-document', 'attachDteDocument')->whereNumber(['id', 'dteId']);
    Route::patch('/{id}/dtes/{dteId}/ai-head-count', 'correctDteHeadCount')->whereNumber(['id', 'dteId']);
    Route::post('/{id}/ai-receive', 'receive')->whereNumber('id');
    Route::post('/{id}/ai-identify', 'identify')->whereNumber('id');
});

// Weaning (DEST-01) and calving (PAR-01) orders: routes/api/breeding.php (Reproducción).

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
        Route::get('/bulls-in-service', 'bullsInService')->middleware('permission:commercial.sales.view,herd.orders.view');
        Route::get('/service-forecast', 'serviceForecast')->middleware('permission:commercial.sales.view,herd.orders.view');
        Route::get('/animals', 'exitedAnimals')->middleware('permission:commercial.sales.view');
        Route::get('/code/{code}', 'byCode')->middleware('permission:commercial.sales.view,herd.orders.view');
        Route::get('/{id}', 'show')->whereNumber('id')->middleware('permission:commercial.sales.view,herd.orders.view');
        Route::put('/{id}', 'update')->whereNumber('id')->middleware('permission:commercial.sales.write');
        Route::patch('/{id}/assignee', 'assign')->whereNumber('id')->middleware('permission:commercial.sales.write,herd.orders.execute');
        Route::get('/{id}/whatsapp-share', 'whatsappShare')->whereNumber('id')->middleware('permission:commercial.sales.write,herd.orders.execute');
        Route::post('/{id}/whatsapp-notified', 'recordWhatsAppNotification')->whereNumber('id')->middleware('permission:commercial.sales.write,herd.orders.execute');
        Route::post('/{id}/execute', 'execute')->whereNumber('id')->middleware('permission:herd.orders.execute');
        Route::post('/{id}/close', 'close')->whereNumber('id')->middleware('permission:commercial.sales.void');
        Route::post('/{id}/cancel', 'cancel')->whereNumber('id')->middleware('permission:commercial.sales.void');
        Route::get('/{id}/void-preview', 'voidPreview')->whereNumber('id')->middleware('permission:commercial.sales.void');
        Route::post('/{id}/void', 'voidSale')->whereNumber('id')->middleware('permission:commercial.sales.void');
        Route::post('/{id}/dtes', 'addDte')->whereNumber('id')->middleware('permission:herd.orders.execute');
        Route::delete('/{id}/dtes/{dteId}', 'removeDte')->whereNumber(['id', 'dteId'])->middleware('permission:herd.orders.execute');
        Route::post('/{id}/animals/{caravanId}/death', 'deathOnLine')->whereNumber(['id', 'caravanId'])->middleware('permission:herd.orders.execute');
    });
});
