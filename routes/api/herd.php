<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AnimalsOutOfBatchTypeController;
use App\Http\Controllers\Api\BatchController;
use App\Http\Controllers\Api\BreedingStepController;
use App\Http\Controllers\Api\CaravanCategoryChangeController;
use App\Http\Controllers\Api\CaravanController;
use App\Http\Controllers\Api\CastrationController;
use App\Http\Controllers\Api\ChangeCaravanCategoryController;
use App\Http\Controllers\Api\DeathController;
use App\Http\Controllers\Api\DehorningController;
use App\Http\Controllers\Api\GeneticsController;
use App\Http\Controllers\Api\ReplacementReleasePreviewController;
use App\Http\Controllers\Api\HerdSummaryController;
use App\Http\Controllers\Api\ImportCaravansController;
use App\Http\Controllers\Api\ListActivityMovementsController;
use App\Http\Controllers\Api\ListReplacementHeifersController;
use App\Http\Controllers\Api\LookupCaravansController;
use App\Http\Controllers\Api\MalesAtRiskController;
use App\Http\Controllers\Api\ObtainCact01OrderController;
use App\Http\Controllers\Api\OperationalKpiController;
use App\Http\Controllers\Api\PaddockBoundaryController;
use App\Http\Controllers\Api\PaddockController;
use App\Http\Controllers\Api\PaddockCoverController;
use App\Http\Controllers\Api\PaddockEnvironmentController;
use App\Http\Controllers\Api\PaddockWaterloggingController;
use App\Http\Controllers\Api\PaddockWaterTableController;
use App\Http\Controllers\Api\PaddockWaterTableSalinityController;
use App\Http\Controllers\Api\PassHeifersToGrowingController;
use App\Http\Controllers\Api\PaternityController;
use App\Http\Controllers\Api\ProcessCact01Controller;
use App\Http\Controllers\Api\ProcessIng01Controller;
use App\Http\Controllers\Api\RecordAiWeighingController;
use App\Http\Controllers\Api\RegisterNewCaravansController;
use App\Http\Controllers\Api\ResolveCact01SourceBatchController;
use App\Http\Controllers\Api\TagCalvesAiController;
use App\Http\Controllers\Api\TagCalvesController;
use App\Http\Controllers\Api\WeighingOrderController;
use App\Http\Controllers\Api\WeighingTypeController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\MilestoneWeighingController;

/*
| Hacienda (herd.*): caravans, batches, weighings and transfers. Transfer orders live in
| orders.php with the other management orders.
|
| Open to any member on purpose: the lists and lookups of caravans and batches and the
| reference catalogs. Orders, sales, service, consumption and the assistant pick from them.
| The herd screens, the detail and history of a record and every write are guarded.
*/

// ─── Selectors and reference data (open) ─────────────────────────────────────
Route::get('/caravans/summary', [CaravanController::class, 'summary']);
Route::get('/caravans', [CaravanController::class, 'index']);
// Electronic reader at the chute: which tags exist.
Route::post('/caravans/lookup', LookupCaravansController::class);
Route::get('/weighing-types', [WeighingTypeController::class, 'index']);
Route::get('/death-causes', [DeathController::class, 'causes']);
Route::get('/death-batches', [DeathController::class, 'deathBatches']);
Route::get('/dashboard/operational-kpis', [OperationalKpiController::class, 'index']);
Route::get('/dashboard/herd-summary', HerdSummaryController::class);

// "Paternidad pendiente": the males that can be chosen as sire (id and tag only).
Route::get('/paternity/sire-options', [PaternityController::class, 'sireOptions']);

// ─── Caravanas (herd.animals) ────────────────────────────────────────────────
Route::middleware('permission:herd.animals.view')->group(function (): void {
    // Mortality: one row per death, for the screen and the AI channels.
    Route::get('/deaths', [DeathController::class, 'index']);
    Route::get('/caravans/{id}', [CaravanController::class, 'show'])->whereNumber('id');
    Route::get('/caravans/{id}/datasheet', [CaravanController::class, 'datasheet'])->whereNumber('id');
    // What a weighing would count as: the birth or weaning weight still missing, or a control.
    Route::get('/caravans/{id}/milestone-weighing', [MilestoneWeighingController::class, 'forCaravan'])->whereNumber('id');
    // The events are shown only with a breeding permission (checked by the use case).
    Route::get('/caravans/{id}/reproductive-history', [CaravanController::class, 'reproductiveHistory'])->whereNumber('id');
    Route::get('/caravans/movements', [CaravanController::class, 'allMovements']);
    Route::get('/caravans/{id}/movements', [CaravanController::class, 'movements']);
    Route::get('/caravans/{id}/pedigree', [GeneticsController::class, 'pedigree'])->whereNumber('id');
    Route::get('/caravans/{id}/descendants', [GeneticsController::class, 'descendants'])->whereNumber('id');
    Route::get('/genetics/kinship', [GeneticsController::class, 'kinship']);
    Route::get('/genetics/inbreeding', [GeneticsController::class, 'inbreeding']);
    Route::get('/genetics/mating-simulation', [GeneticsController::class, 'matingSimulation']);
    Route::get('/caravans/{id}/category-changes', [CaravanCategoryChangeController::class, 'index'])->whereNumber('id');
    Route::get('/caravans/{id}/category-options', [ChangeCaravanCategoryController::class, 'options'])->whereNumber('id');
    Route::get('/batches/{batchId}/untagged-calves', [TagCalvesController::class, 'index'])->whereNumber('batchId');
    Route::get('/batches/{batchId}/castration-candidates', [CastrationController::class, 'candidates'])->whereNumber('batchId');
    Route::get('/batches/{batchId}/dehorning-candidates', [DehorningController::class, 'candidates'])->whereNumber('batchId');
    // Before a movement: the replacement heifers that will stop being replacement in Invernada.
    Route::post('/caravans/replacement-release/preview', ReplacementReleasePreviewController::class);
    // Replacement heifers of the own herd, one flat row each (assistant and MCP reads).
    Route::get('/replacement/heifers', ListReplacementHeifersController::class);
});

Route::middleware('permission:herd.animals.write')->group(function (): void {
    Route::post('/caravans', [CaravanController::class, 'upsert']);
    // Back to the breed proposed by the parents, after it was chosen by hand (3.4).
    Route::post('/caravans/{id}/breed/proposal', [\App\Http\Controllers\Api\CalfBreedProposalController::class, 'revert'])->whereNumber('id');
    Route::post('/caravans/bulk', [CaravanController::class, 'bulkStore']);
    Route::post('/caravans/import', ImportCaravansController::class);
    Route::post('/caravans/register-new', RegisterNewCaravansController::class);
    Route::post('/caravans/tag', [TagCalvesController::class, 'store']);
    // The calves an AI client tags, each told by its mother (see RestrictMcpTokenScope).
    Route::post('/caravans/ai-tag-calves', TagCalvesAiController::class);
    Route::post('/caravans/deaths', [DeathController::class, 'store']);
    // The only death registration open to an AI client (see RestrictMcpTokenScope): one caravan.
    Route::post('/caravans/{id}/ai-death', [DeathController::class, 'storeFromAi'])->whereNumber('id');
    Route::post('/caravans/castrations', [CastrationController::class, 'store']);
    Route::post('/caravans/dehornings', [DehorningController::class, 'store']);
    // The rancher's own breeding flag, independent of the veterinary verdict.
    Route::post('/caravans/bulk-breeding-eligibility', [CaravanController::class, 'bulkBreedingEligibility']);
    // Manual category change: the owner's decision or a load correction, always in the category history.
    Route::post('/caravans/category-changes', [ChangeCaravanCategoryController::class, 'store']);
    Route::post('/caravans/{id}/ai-category-change', [ChangeCaravanCategoryController::class, 'storeFromAi'])->whereNumber('id');
    // ING-01 (direct purchase sheet, scanned): registers the animals that came in.
    Route::post('/work-templates/ing-01/process', ProcessIng01Controller::class)->middleware('dry.run');
});

Route::post('/caravans/castrations/{id}/void', [CastrationController::class, 'void'])->whereNumber('id')
    ->middleware('permission:herd.animals.void');

Route::post('/caravans/dehornings/{id}/void', [DehorningController::class, 'void'])->whereNumber('id')
    ->middleware('permission:herd.animals.void');

// ─── Lotes (herd.batches) ────────────────────────────────────────────────────
// `reserve`, `out-of-type`, `males-at-risk` and `breeding-pending` must be declared before the resource's `{batch}`.
Route::get('/batches/reserve', [BatchController::class, 'reserve'])->middleware('permission:herd.batches.write');
// The animals whose batch type no longer receives them: a pending, resolved by moving them.
Route::get('/batches/out-of-type', AnimalsOutOfBatchTypeController::class)->middleware('permission:herd.batches.view');
// The males not castrated that live with females: castrate, separate or leave, the rancher decides.
Route::get('/batches/males-at-risk', MalesAtRiskController::class)->middleware('permission:herd.batches.view');
// Recría batches with pregnant or calved females: they pass to Cría, stay for sale or wait.
Route::get('/batches/breeding-pending', [BreedingStepController::class, 'pending'])->middleware('permission:herd.batches.view');
Route::get('/batches', [BatchController::class, 'index']);
Route::post('/batches', [BatchController::class, 'store'])->middleware('permission:herd.batches.write');
Route::get('/batches/{batch}', [BatchController::class, 'show'])->middleware('permission:herd.batches.view');

Route::middleware('permission:herd.batches.view')->group(function (): void {
    Route::get('/batches/{id}/overview', [BatchController::class, 'overview'])->whereNumber('id');
    // «¿Cómo pasan a Cría?», asked from the batch.
    Route::get('/batches/{id}/breeding-step', [BreedingStepController::class, 'show'])->whereNumber('id');
    Route::get('/batches/{id}/weights', [BatchController::class, 'getWeightHistory']);
    Route::get('/batches/{id}/weights/by-category', [BatchController::class, 'getCategoryWeightSeries'])->whereNumber('id');
});

Route::middleware('permission:herd.batches.write')->group(function (): void {
    Route::post('/batches/assign-to-own', [BatchController::class, 'assignExternalToOwn']);
    Route::patch('/batches/{id}/management', [BatchController::class, 'changeManagement']);
});

// ─── Potreros: dónde está cada lote (herd.batches) ───────────────────────────
Route::middleware('permission:herd.batches.view')->group(function (): void {
    Route::get('/paddocks/occupancy', [PaddockController::class, 'occupancy']);
    // Drawn outlines on the satellite map (MP1): archived paddocks included, shown in grey (MP9).
    Route::get('/paddocks/boundaries', [PaddockBoundaryController::class, 'index']);
    Route::get('/paddocks/{id}/history', [PaddockController::class, 'paddockHistory'])->whereNumber('id');
    Route::get('/batches/{id}/paddock-history', [PaddockController::class, 'batchHistory'])->whereNumber('id');
    // What the paddock was used for over time (forage, natural field, stubble, crop) and its plants.
    Route::get('/paddocks/{id}/covers', [PaddockCoverController::class, 'index'])->whereNumber('id');
    // The times it was under water; the current one also comes with the occupancy.
    Route::get('/paddocks/{id}/waterloggings', [PaddockWaterloggingController::class, 'index'])->whereNumber('id');
    // How deep its water table was each time it was measured; the last one also comes with the occupancy.
    Route::get('/paddocks/{id}/water-table-readings', [PaddockWaterTableController::class, 'index'])->whereNumber('id');
    // How salty it was each time a sample was drawn, with the ranges to read it by.
    Route::get('/paddocks/{id}/water-table-salinities', [PaddockWaterTableSalinityController::class, 'index'])->whereNumber('id');
});

Route::middleware('permission:herd.batches.write')->group(function (): void {
    Route::post('/batches/{id}/paddock-move/preview', [PaddockController::class, 'previewMove'])->whereNumber('id');
    Route::post('/batches/{id}/paddock-move', [PaddockController::class, 'move'])->whereNumber('id');
    Route::post('/paddocks/{id}/rotate/preview', [PaddockController::class, 'previewRotation'])->whereNumber('id');
    Route::post('/paddocks/{id}/rotate', [PaddockController::class, 'rotate'])->whereNumber('id');
    Route::post('/paddocks/{id}/bring/preview', [PaddockController::class, 'previewBring'])->whereNumber('id');
    Route::post('/paddocks/{id}/bring', [PaddockController::class, 'bring'])->whereNumber('id');
    Route::post('/paddocks/{id}/covers', [PaddockCoverController::class, 'store'])->whereNumber('id');
    // Its plants, all at once, without closing the use: only the current one.
    Route::put('/paddocks/{id}/covers/{coverId}/forages', [PaddockCoverController::class, 'correctForages'])->whereNumber(['id', 'coverId']);
    Route::delete('/paddocks/{id}/covers/{coverId}', [PaddockCoverController::class, 'destroy'])->whereNumber(['id', 'coverId']);
    // Its kinds of land, all at once; they are read with the occupancy.
    Route::put('/paddocks/{id}/environments', [PaddockEnvironmentController::class, 'update'])->whereNumber('id');
    Route::post('/paddocks/{id}/waterloggings', [PaddockWaterloggingController::class, 'store'])->whereNumber('id');
    Route::put('/paddocks/{id}/waterloggings/{waterloggingId}', [PaddockWaterloggingController::class, 'update'])->whereNumber(['id', 'waterloggingId']);
    Route::delete('/paddocks/{id}/waterloggings/{waterloggingId}', [PaddockWaterloggingController::class, 'destroy'])->whereNumber(['id', 'waterloggingId']);
    Route::post('/paddocks/{id}/water-table-readings', [PaddockWaterTableController::class, 'store'])->whereNumber('id');
    Route::put('/paddocks/{id}/water-table-readings/{readingId}', [PaddockWaterTableController::class, 'update'])->whereNumber(['id', 'readingId']);
    Route::delete('/paddocks/{id}/water-table-readings/{readingId}', [PaddockWaterTableController::class, 'destroy'])->whereNumber(['id', 'readingId']);
    Route::post('/paddocks/{id}/water-table-salinities', [PaddockWaterTableSalinityController::class, 'store'])->whereNumber('id');
    Route::put('/paddocks/{id}/water-table-salinities/{sampleId}', [PaddockWaterTableSalinityController::class, 'update'])->whereNumber(['id', 'sampleId']);
    Route::delete('/paddocks/{id}/water-table-salinities/{sampleId}', [PaddockWaterTableSalinityController::class, 'destroy'])->whereNumber(['id', 'sampleId']);
    // The same moves from an AI client (see RestrictMcpTokenScope): `dry_run` is the review step.
    Route::post('/batches/{id}/ai-paddock-move', [PaddockController::class, 'aiMove'])->whereNumber('id');
    Route::post('/paddocks/{id}/ai-rotate', [PaddockController::class, 'aiRotate'])->whereNumber('id');
});

// ─── Pesadas (herd.weighings) ────────────────────────────────────────────────
Route::middleware('permission:herd.weighings.view')->group(function (): void {
    Route::get('/caravans/{id}/weights', [CaravanController::class, 'listWeights']);
    Route::get('/batches/{batchId}/weighing-orders', [WeighingOrderController::class, 'byBatch'])->whereNumber('batchId');
    Route::get('/paddocks/{id}/weighing-composition', [WeighingOrderController::class, 'paddockComposition'])->whereNumber('id');
});

Route::get('/weighing-orders/{id}', [WeighingOrderController::class, 'show'])
    ->whereNumber('id')
    ->middleware('permission:herd.weighings.view,herd.orders.view');

Route::middleware('permission:herd.weighings.write')->group(function (): void {
    Route::post('/caravans/{id}/weights', [CaravanController::class, 'recordWeight']);
    Route::post('/caravans/bulk-weights', [CaravanController::class, 'bulkRecordWeights']);
    Route::post('/weighing-orders/register-batch', [WeighingOrderController::class, 'registerBatch']);
    Route::post('/paddocks/{id}/weighings', [WeighingOrderController::class, 'registerPaddock'])->whereNumber('id');
    // The same weighings from an AI client (see RestrictMcpTokenScope): `dry_run` is the review step.
    Route::post('/batches/{id}/ai-weighings', [WeighingOrderController::class, 'aiRegisterBatch'])->whereNumber('id');
    Route::post('/paddocks/{id}/ai-weighings', [WeighingOrderController::class, 'aiRegisterPaddock'])->whereNumber('id');
    // One animal weighed, from an AI client.
    Route::post('/caravans/{id}/ai-weighing', RecordAiWeighingController::class)->whereNumber('id');
});

Route::middleware('permission:herd.weighings.write,herd.orders.execute')->group(function (): void {
    Route::patch('/weighing-orders/{id}/assignee', [WeighingOrderController::class, 'assign'])->whereNumber('id');
    Route::get('/weighing-orders/{id}/whatsapp-share', [WeighingOrderController::class, 'whatsappShare'])->whereNumber('id');
    Route::post('/weighing-orders/{id}/whatsapp-notified', [WeighingOrderController::class, 'recordWhatsAppNotification'])->whereNumber('id');
});

// ─── Traslados (herd.transfers) — transfer orders are in orders.php ──────────
Route::post('/caravans/bulk-transfer', [CaravanController::class, 'bulkTransfer'])->middleware('permission:herd.transfers.write');
// «Pasar a Recría»: heifers of a fattening batch that are going to a service.
Route::post('/batches/{id}/pass-to-growing', PassHeifersToGrowingController::class)->whereNumber('id')->middleware('permission:herd.transfers.write');
// «Pasar a Cría»: the pregnant females of a Recría batch, outside the closing of their tacto.
Route::post('/batches/{id}/breeding-step', [BreedingStepController::class, 'store'])->whereNumber('id')->middleware('permission:herd.transfers.write');
// The same step from an AI client (see RestrictMcpTokenScope): `dry_run` is the review step.
Route::post('/batches/{id}/ai-breeding-step', [BreedingStepController::class, 'storeByAi'])->whereNumber('id')->middleware('permission:herd.transfers.write');
// «Deshacer paso a Cría»: only on screen, never from an AI client.
Route::middleware('permission:herd.transfers.void')->group(function (): void {
    Route::get('/breeding-steps', [BreedingStepController::class, 'index']);
    Route::get('/breeding-steps/{id}/void-preview', [BreedingStepController::class, 'voidPreview'])->whereNumber('id');
    Route::post('/breeding-steps/{id}/void', [BreedingStepController::class, 'void'])->whereNumber('id');
});

// Animals moved between batches and activities, one flat row each (assistant and MCP reads).
Route::get('/activities/movements', ListActivityMovementsController::class)->middleware('permission:herd.transfers.view');

// CACT-01 (transfer sheet, scanned): the field executes the order it carries.
Route::middleware('permission:herd.orders.execute,herd.transfers.write')->group(function (): void {
    Route::post('/work-templates/cact-01/process', ProcessCact01Controller::class)->middleware('dry.run');
    Route::post('/work-templates/cact-01/order', ObtainCact01OrderController::class);
    Route::post('/work-templates/cact-01/source-batch', ResolveCact01SourceBatchController::class);
});
