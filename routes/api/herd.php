<?php

declare(strict_types=1);

use App\Http\Controllers\Api\CaravanController;
use App\Http\Controllers\Api\ChangeCaravanCategoryController;
use App\Http\Controllers\Api\HerdSummaryController;
use App\Http\Controllers\Api\ListActivityMovementsController;
use App\Http\Controllers\Api\ListReplacementHeifersController;
use App\Http\Controllers\Api\LookupCaravansController;
use App\Http\Controllers\Api\OperationalKpiController;
use App\Http\Controllers\Api\PaternityController;
use App\Http\Controllers\Api\RecordAiWeighingController;
use App\Http\Controllers\Api\RegisterNewCaravansController;
use Illuminate\Support\Facades\Route;

// Electronic reader at the chute: strict registration of new animals.
Route::post('/caravans/lookup', LookupCaravansController::class);
Route::get('/caravans/{id}', [CaravanController::class, 'show'])->whereNumber('id');
Route::post('/caravans/register-new', RegisterNewCaravansController::class);

// The only write on the herd open to an AI client (see RestrictMcpTokenScope).
Route::post('/caravans/{id}/ai-weighing', RecordAiWeighingController::class)->whereNumber('id');

// Manual category change: the owner's decision or a load correction, always in the category history.
Route::get('/caravans/{id}/category-options', [ChangeCaravanCategoryController::class, 'options'])->whereNumber('id');
Route::post('/caravans/category-changes', [ChangeCaravanCategoryController::class, 'store']);
Route::post('/caravans/{id}/ai-category-change', [ChangeCaravanCategoryController::class, 'storeFromAi'])->whereNumber('id');

// "Paternidad pendiente": the males that can be chosen as sire (id and tag only).
Route::get('/paternity/sire-options', [PaternityController::class, 'sireOptions']);

Route::get('/dashboard/operational-kpis', [OperationalKpiController::class, 'index']);
Route::get('/dashboard/herd-summary', HerdSummaryController::class);

// Animals moved between batches and activities, one flat row each (assistant and MCP reads).
Route::get('/activities/movements', ListActivityMovementsController::class);

// Replacement heifers of the own herd, one flat row each (assistant and MCP reads).
Route::get('/replacement/heifers', ListReplacementHeifersController::class);
