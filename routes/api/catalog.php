<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\BreedPurityThresholdSettingsController;
use App\Http\Controllers\Api\ForageController;
use App\Http\Controllers\Api\ItemCategoryController;
use App\Http\Controllers\Api\ItemController;
use App\Http\Controllers\Api\ItemPresentationController;
use App\Http\Controllers\Api\MaleServiceAgeSettingsController;
use App\Http\Controllers\Api\MilestoneWeighingController;
use App\Http\Controllers\Api\PaddockBoundaryController;
use App\Http\Controllers\Api\PaddockController;
use App\Http\Controllers\Api\PartnerContactController;
use App\Http\Controllers\Api\PartnerController;
use App\Http\Controllers\Api\ProviderController;
use App\Http\Controllers\Api\ServiceReminderSettingsController;
use App\Http\Controllers\Api\UnitOfMeasureController;
use App\Http\Controllers\Api\WeighingTypeController;
use Illuminate\Support\Facades\Route;

// Configuración → Hacienda: the order of the productive flow and the weighing types in use. Moved
// out of legacy.php; reading both lists is still served there.
Route::middleware('permission:settings.livestock.write')->group(function (): void {
    Route::put('/activities/config', [ActivityController::class, 'updateConfig']);
    Route::patch('/activities/{id}/toggle', [ActivityController::class, 'toggle'])->whereNumber('id');
    Route::patch('/weighing-types/{id}/active', [WeighingTypeController::class, 'toggle'])->whereNumber('id');
    // How late a birth or weaning weight may still be taken (Configuración → Hacienda).
    Route::put('/settings/milestone-weighing-windows', [MilestoneWeighingController::class, 'saveWindows']);
    // Every how many days a natural service is asked by WhatsApp where it is (P27).
    Route::put('/settings/service-reminder', [ServiceReminderSettingsController::class, 'save']);
    // From what age an entire male can serve, and how long before to warn about him.
    Route::put('/settings/male-service-age', [MaleServiceAgeSettingsController::class, 'save']);
    // From what share of one breed a calf is that breed instead of Cruza (D13).
    Route::put('/settings/breed-purity-threshold', [BreedPurityThresholdSettingsController::class, 'save']);
});

// Paddocks and pens of the company: reading is open (selectors); the catalog is Configuración → Hacienda.
Route::get('/paddocks', [PaddockController::class, 'index']);
// Read before confirming a sale, a death, a transfer, a weaning or a reception: open to the screens
// that move animals, each guarded by its own permission when it writes.
Route::post('/paddocks/movement-forecast', [PaddockController::class, 'movementForecast']);
Route::middleware('permission:settings.livestock.write')->group(function (): void {
    Route::post('/paddocks', [PaddockController::class, 'store']);
    Route::patch('/paddocks/{id}', [PaddockController::class, 'update'])->whereNumber('id');
    Route::patch('/paddocks/{id}/active', [PaddockController::class, 'setActive'])->whereNumber('id');
    // The outline is a fact of the paddock, like its hectares: drawn from the map with this permission (MP2).
    Route::put('/paddocks/{id}/boundary', [PaddockBoundaryController::class, 'update'])->whereNumber('id');
    Route::delete('/paddocks/{id}/boundary', [PaddockBoundaryController::class, 'destroy'])->whereNumber('id');
});

// Forages of the company: reading is open (the paddock's land use picks from them).
Route::get('/forages', [ForageController::class, 'index']);
Route::middleware('permission:settings.livestock.write')->group(function (): void {
    Route::post('/forages', [ForageController::class, 'store']);
    Route::patch('/forages/{id}', [ForageController::class, 'update'])->whereNumber('id');
    Route::patch('/forages/{id}/active', [ForageController::class, 'setActive'])->whereNumber('id');
});

// The scales are read by every screen that loads births or weanings.
Route::get('/settings/milestone-weighing-windows', [MilestoneWeighingController::class, 'windows']);
Route::get('/settings/service-reminder', [ServiceReminderSettingsController::class, 'show']);
Route::get('/settings/male-service-age', [MaleServiceAgeSettingsController::class, 'show']);
// Read by the screens that register births, to show where a proposal comes from.
Route::get('/settings/breed-purity-threshold', [BreedPurityThresholdSettingsController::class, 'show']);

// Catalog of items and services (Delivery B1): per company. Reading units and categories is open
// to any member (selectors); creating and changing them is Configuración → Insumos.
Route::controller(UnitOfMeasureController::class)->prefix('units-of-measure')->group(function (): void {
    Route::get('/', 'index');

    Route::middleware('permission:settings.supplies.write')->group(function (): void {
        Route::post('/', 'store');
        Route::patch('/{id}', 'update')->whereNumber('id');
        Route::patch('/{id}/active', 'setActive')->whereNumber('id');
    });
});

Route::controller(ItemCategoryController::class)->prefix('item-categories')->group(function (): void {
    Route::get('/', 'index');

    Route::middleware('permission:settings.supplies.write')->group(function (): void {
        Route::post('/', 'store');
        Route::patch('/{id}', 'update')->whereNumber('id');
        Route::patch('/{id}/active', 'setActive')->whereNumber('id');
    });
});

Route::controller(ItemController::class)->prefix('items')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::get('/{id}', 'show')->whereNumber('id');
    Route::patch('/{id}', 'update')->whereNumber('id');
    Route::patch('/{id}/active', 'setActive')->whereNumber('id');
    Route::put('/{id}/providers', 'syncProviders')->whereNumber('id');
});

Route::controller(ItemPresentationController::class)->prefix('items/{id}/presentations')->group(function (): void {
    Route::post('/', 'store')->whereNumber('id');
    Route::patch('/{presentationId}', 'update')->whereNumber(['id', 'presentationId']);
    Route::patch('/{presentationId}/active', 'setActive')->whereNumber(['id', 'presentationId']);
});

// Suppliers and customers ("Clientes y proveedores"); its roles decide what it may be linked to (C2).
// Access is per side (commercial.suppliers / commercial.customers) and depends on the partner's
// roles, so it is checked in the controller (PartnerAccess), not on the route.
Route::controller(PartnerController::class)->prefix('partners')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::get('/{id}', 'show')->whereNumber('id');
    Route::put('/{id}', 'update')->whereNumber('id');
    Route::patch('/{id}/roles', 'updateRoles')->whereNumber('id');
});

Route::controller(PartnerContactController::class)->prefix('partners/{id}/contacts')->group(function (): void {
    Route::post('/', 'store')->whereNumber('id');
    Route::put('/{contactId}', 'update')->whereNumber(['id', 'contactId']);
    Route::patch('/{contactId}/default', 'setDefault')->whereNumber(['id', 'contactId']);
    Route::delete('/{contactId}', 'destroy')->whereNumber(['id', 'contactId']);
});

// Transitional alias of /partners (egreso plan v5, 03 §2); the rest of /providers is still in
// legacy.php.
Route::patch('/providers/{id}/roles', [ProviderController::class, 'updateRoles'])->whereNumber('id');
