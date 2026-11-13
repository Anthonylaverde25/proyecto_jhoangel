<?php

declare(strict_types=1);

use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AnimalCategoryController;
use App\Http\Controllers\Api\BatchTypeController;
use App\Http\Controllers\Api\BreedController;
use App\Http\Controllers\Api\FarmController;
use App\Http\Controllers\Api\FieldMappingController;
use App\Http\Controllers\Api\ProviderController;
use App\Http\Controllers\Api\WorkTemplateController;
use App\Http\Controllers\Api\WorkTemplateIdentifyController;
use Illuminate\Support\Facades\Route;

/*
 * Endpoints not yet distributed into their bounded-context files. Since 2026-11-13 they sit
 * behind `auth:sanctum` like every other route (the SPA, mobile-scanner, ai-agent and the
 * WhatsApp channel were verified to send a token). Still pending: each one moves to its own file
 * with its module permission. Hacienda (herd.php) and Reproducción (breeding.php) already
 * left; what is left are platform routes and reference catalogs. Do not add routes here.
 */

// Platform: OCR field mappings, farms, the legacy provider resource (guarded by PartnerAccess).
Route::get('/field-mappings/{model}', [FieldMappingController::class, 'index']);
Route::post('/field-mappings/learn', [FieldMappingController::class, 'learn']);

Route::apiResource('providers', ProviderController::class)->only(['index', 'store', 'show', 'update']);
Route::apiResource('farms', FarmController::class)->only(['index', 'store', 'show']);

// Reference catalogs.
Route::get('/breeds', [BreedController::class, 'index']);

// Writes (config, toggle) live in catalog.php behind settings.livestock.write.
Route::get('/activities', [ActivityController::class, 'index']);

Route::get('/batch-types', [BatchTypeController::class, 'index']);
Route::get('/animal-categories', [AnimalCategoryController::class, 'index']);
Route::get('/animal-categories/{id}/subcategories', [AnimalCategoryController::class, 'subcategories']);

// Work templates: catalog and identification. Each sheet is processed where its module lives:
// TOR-01 in service.php, ING-01 and CACT-01 in herd.php, LSER-01, PAR-01 and DEST-01 in breeding.php.
Route::prefix('work-templates')->group(function (): void {
    Route::get('/', [WorkTemplateController::class, 'index']);
    Route::post('/identify', WorkTemplateIdentifyController::class);
    Route::get('/{code}', [WorkTemplateController::class, 'show']);
});
