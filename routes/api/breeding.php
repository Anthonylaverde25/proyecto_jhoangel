<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AbortionAiController;
use App\Http\Controllers\Api\BatchController;
use App\Http\Controllers\Api\BirthController;
use App\Http\Controllers\Api\BirthOrderAiController;
use App\Http\Controllers\Api\BirthOrderController;
use App\Http\Controllers\Api\CalfBreedProposalController;
use App\Http\Controllers\Api\CalvingProgressController;
use App\Http\Controllers\Api\CaravanController;
use App\Http\Controllers\Api\ImportOCRGestationController;
use App\Http\Controllers\Api\ObtainPar01OrderController;
use App\Http\Controllers\Api\PaternityController;
use App\Http\Controllers\Api\ProcessDest01Controller;
use App\Http\Controllers\Api\ProcessLser01Controller;
use App\Http\Controllers\Api\ProcessPar01Controller;
use App\Http\Controllers\Api\ServiceIncidentController;
use App\Http\Controllers\Api\ServiceOrderAiController;
use App\Http\Controllers\Api\ServiceOrderController;
use App\Http\Controllers\Api\ServiceOrderInseminationController;
use App\Http\Controllers\Api\ServiceOrderIssuanceController;
use App\Http\Controllers\Api\ServiceOrderWhatsAppShareController;
use App\Http\Controllers\Api\VoidServiceOrderController;
use App\Http\Controllers\Api\WeaningDeviationController;
use App\Http\Controllers\Api\WeaningOrderAiController;
use App\Http\Controllers\Api\MilestoneWeighingController;
use App\Http\Controllers\Api\WeaningOrderController;
use Illuminate\Support\Facades\Route;

/*
| Reproducción (breeding.*), one submodule per stage of the breeding cycle: service, tacto,
| calving and weaning. FOREMAN views and operates every stage but never voids.
|
| Voiding is decided by the use case, not the route: discarding something that never started
| (a draft, a planned service) is operating it; cutting an issued or running order, or an
| insemination, is voiding it.
*/

// ─── Selectors (open): where every bull is, which are busy ───────────────────
Route::get('/service-orders/bull-locations', [ServiceOrderIssuanceController::class, 'bullLocations']);
Route::get('/service-orders/busy-bulls', [ServiceOrderIssuanceController::class, 'busyBulls']);
Route::get('/service-orders/bulls-retired-for-health', [ServiceOrderIssuanceController::class, 'bullsRetiredForHealth']);

// ─── Servicio (breeding.services) ────────────────────────────────────────────
Route::middleware('permission:breeding.services.view,breeding.diagnosis.view,herd.orders.view')->group(function (): void {
    // The tacto tray lists and opens the same orders.
    Route::get('/service-orders/pending-tacto-females', [ServiceOrderIssuanceController::class, 'pendingTactoFemales']);
    // Suggested re-checks of the tacto (empties scanned too early), for the screens and the AI clients.
    Route::get('/service-orders/empties-to-confirm', [ServiceOrderAiController::class, 'emptiesToConfirm']);
    // Females that would enter a service without their rest after calving, for the sheets that start one.
    Route::get('/service-orders/postpartum-rest', [ServiceOrderIssuanceController::class, 'postpartumRest']);
    Route::match(['get', 'post'], '/service-orders/start-review', [ServiceOrderIssuanceController::class, 'startReview']);
    Route::get('/service-orders', [ServiceOrderController::class, 'index']);
    Route::get('/service-orders/{id}', [ServiceOrderController::class, 'show']);
    Route::get('/service-orders/{id}/whatsapp-share', ServiceOrderWhatsAppShareController::class)->whereNumber('id');
    Route::get('/batches/{id}/service-orders', [BatchController::class, 'serviceOrders'])->whereNumber('id');
});

Route::middleware('permission:breeding.services.view')->group(function (): void {
    Route::get('/service-incidents', [ServiceIncidentController::class, 'index']);
    // Potreros 2.7b: the place timeline and the incidents of an order, for its detail.
    Route::get('/service-orders/{id}/place', [ServiceIncidentController::class, 'place'])->whereNumber('id');
    Route::get('/service-orders/{id}/bull-replacements', [ServiceOrderController::class, 'getBullReplacements'])->whereNumber('id');
    Route::get('/service-orders/{id}/bull-history', [ServiceOrderController::class, 'bullHistory'])->whereNumber('id');
    Route::get('/service-orders/{id}/bull-origins', [ServiceOrderController::class, 'bullOrigins'])->whereNumber('id');
    Route::get('/service-orders/{id}/inseminations', [ServiceOrderInseminationController::class, 'index'])->whereNumber('id');
    Route::get('/inseminations', [ServiceOrderInseminationController::class, 'search']);
});

Route::middleware('permission:breeding.services.write')->group(function (): void {
    // How a service order comes to exist: started or planned over its batches, or registered afterwards.
    Route::post('/service-orders/issue', [ServiceOrderIssuanceController::class, 'issue']);
    Route::post('/service-orders/register', [ServiceOrderIssuanceController::class, 'register']);
    // Potreros 2.6: incidents without an order (P13/P16) and the incident actions.
    Route::post('/service-incidents/{id}/resolve', [ServiceIncidentController::class, 'resolve'])->whereNumber('id');
    Route::post('/service-incidents/{id}/register-service', [ServiceIncidentController::class, 'registerService'])->whereNumber('id');
    // Potreros 2.9: the same action from an AI channel, with its review step.
    Route::post('/service-incidents/{id}/ai-register-service', [ServiceIncidentController::class, 'aiRegisterService'])->whereNumber('id');
    Route::post('/service-orders/{id}/incidents/{incidentId}/set-aside', [ServiceIncidentController::class, 'setAside'])->whereNumber(['id', 'incidentId']);
    Route::post('/service-orders/{id}/start', [ServiceOrderIssuanceController::class, 'startPlanned'])->whereNumber('id');
    Route::patch('/service-orders/{id}/planned', [ServiceOrderIssuanceController::class, 'updatePlanned'])->whereNumber('id');
    Route::post('/service-orders', [ServiceOrderController::class, 'store']);
    Route::post('/service-orders/{id}/approve', [ServiceOrderController::class, 'approve']);
    // Cancelling or rejecting a running order through it is voiding (checked by the use case).
    Route::patch('/service-orders/{id}/status', [ServiceOrderController::class, 'updateStatus']);
    Route::post('/service-orders/{id}/upload-pdf', [ServiceOrderController::class, 'uploadPdf']);
    Route::post('/service-orders/{id}/replace-bull', [ServiceOrderController::class, 'replaceBull'])->whereNumber('id');
    Route::post('/service-orders/{id}/retire-bull', [ServiceOrderController::class, 'retireBull'])->whereNumber('id');
    Route::post('/service-orders/{id}/close-service', [ServiceOrderController::class, 'closeService'])->whereNumber('id');
    // Before ending a service: the paddock it shares (a juntada) and its batches still there.
    Route::get('/service-orders/{id}/juntada', [ServiceOrderController::class, 'juntada'])->whereNumber('id');
    // The same withdrawal from an AI client (assistant, MCP): checked first, each bull back to his origin unless said.
    Route::post('/service-orders/ai-withdraw-bulls', [ServiceOrderAiController::class, 'withdrawBulls']);
    // AI service orders (semen S-B): inseminations, end of service, repaso bulls.
    Route::post('/service-orders/{id}/inseminations', [ServiceOrderInseminationController::class, 'store'])->whereNumber('id');
    Route::post('/service-orders/{id}/end-service', [ServiceOrderInseminationController::class, 'endService'])->whereNumber('id');
    Route::post('/service-orders/{id}/repaso-bulls', [ServiceOrderInseminationController::class, 'addRepasoBulls'])->whereNumber('id');
    Route::post('/batches/{id}/start-service', [BatchController::class, 'startService']);
    // LSER-01 (service list, scanned).
    Route::post('/work-templates/lser-01/process', ProcessLser01Controller::class)->middleware('dry.run');
});

Route::middleware('permission:breeding.services.write,breeding.diagnosis.write,herd.orders.execute')->group(function (): void {
    Route::patch('/service-orders/{id}/assignee', [ServiceOrderController::class, 'assign'])->whereNumber('id');
    Route::post('/service-orders/{id}/whatsapp-notified', [ServiceOrderController::class, 'recordWhatsAppNotification'])->whereNumber('id');
});

Route::post('/service-orders/{id}/inseminations/{inseminationId}/void', [ServiceOrderInseminationController::class, 'void'])
    ->whereNumber(['id', 'inseminationId'])
    ->middleware('permission:breeding.services.void');
// A started order loaded by mistake is undone as if it never happened (owner / admin).
Route::post('/service-orders/{id}/void', VoidServiceOrderController::class)
    ->whereNumber('id')
    ->middleware('permission:breeding.services.void');

// ─── Tacto (breeding.diagnosis) ──────────────────────────────────────────────
Route::middleware('permission:breeding.diagnosis.view')->group(function (): void {
    Route::get('/service-orders/{id}/diagnosis', [ServiceOrderController::class, 'diagnosis'])->whereNumber('id');
    Route::match(['get', 'post'], '/service-orders/{id}/closing-preview', [ServiceOrderAiController::class, 'closingPreview'])->whereNumber('id');
});

Route::middleware('permission:breeding.diagnosis.write')->group(function (): void {
    Route::post('/service-orders/{id}/close-diagnosis', [ServiceOrderController::class, 'closeDiagnosis'])->whereNumber('id');
    Route::post('/service-orders/{id}/not-diagnosed', [ServiceOrderController::class, 'markNotDiagnosed'])->whereNumber('id');
    Route::post('/service-orders/{id}/incidents/{incidentId}/resolve', [ServiceOrderController::class, 'resolveIncident'])->whereNumber(['id', 'incidentId']);
    // Tacto from an AI client (assistant, MCP): dictated verdicts and closing with its decisions.
    Route::post('/service-orders/ai-diagnoses', [ServiceOrderAiController::class, 'diagnoses']);
    Route::post('/service-orders/{id}/ai-close', [ServiceOrderAiController::class, 'close'])->whereNumber('id');
    Route::post('/caravans/bulk-gestation-diagnosis', [CaravanController::class, 'bulkGestationDiagnosis']);
    Route::post('/caravans/{id}/gestation-diagnosis', [CaravanController::class, 'registerGestationDiagnosis']);
    Route::post('/caravans/{id}/gestation-loss', [CaravanController::class, 'gestationLoss']);
    Route::post('/caravans/{id}/abortion', [CaravanController::class, 'abortion']);
    // Abortions from an AI client (see RestrictMcpTokenScope), each female by her tag as said.
    Route::post('/caravans/ai-abortions', AbortionAiController::class);
    Route::post('/caravans/import-gestation-ocr', ImportOCRGestationController::class);
});

// ─── Parición (breeding.births) ──────────────────────────────────────────────
Route::middleware('permission:breeding.births.view,herd.orders.view')->group(function (): void {
    Route::get('/birth-orders', [BirthOrderController::class, 'index']);
    Route::get('/birth-orders/by-code/{code}', [BirthOrderController::class, 'byCode']);
    Route::get('/birth-orders/open-mothers', [BirthOrderController::class, 'openMothers']);
    Route::get('/birth-orders/mothers-in-open-service', [BirthOrderController::class, 'mothersInOpenService']);
    Route::get('/birth-orders/{id}', [BirthOrderController::class, 'show'])->whereNumber('id');
    Route::get('/caravans/births-history', [BirthController::class, 'index']);
    Route::get('/calving-progress', CalvingProgressController::class);
    Route::get('/paternity/pending', [PaternityController::class, 'pending']);
    Route::get('/batches/{id}/gestating-caravans', [CaravanController::class, 'gestatingByBatch']);
});

Route::middleware('permission:breeding.births.write')->group(function (): void {
    Route::post('/birth-orders', [BirthOrderController::class, 'store']);
    Route::post('/birth-orders/register', [BirthOrderController::class, 'register']);
    Route::post('/birth-orders/ai-births', [BirthOrderAiController::class, 'births']);
    Route::put('/birth-orders/{id}', [BirthOrderController::class, 'update'])->whereNumber('id');
    Route::post('/birth-orders/{id}/issue', [BirthOrderController::class, 'issue'])->whereNumber('id');
    Route::post('/birth-orders/{id}/printed', [BirthOrderController::class, 'printed'])->whereNumber('id');
    Route::post('/birth-orders/{id}/execute', [BirthOrderController::class, 'execute'])->whereNumber('id');
    Route::post('/birth-orders/{id}/close-incomplete', [BirthOrderController::class, 'closeIncomplete'])->whereNumber('id');
    // Discarding a draft is write; cancelling an issued order is void (checked by the use case).
    Route::post('/birth-orders/{id}/cancel', [BirthOrderController::class, 'cancel'])->whereNumber('id');
    Route::post('/caravans/bulk-birth', [CaravanController::class, 'bulkBirth']);
    // The breed of each calf, proposed from its parents before the calving is saved (3.2).
    Route::post('/births/breed-proposals', [CalfBreedProposalController::class, 'propose']);
    Route::post('/paternity/confirmations', [PaternityController::class, 'confirm']);
    // PAR-01 (calving sheet, scanned).
    Route::post('/work-templates/par-01/process', ProcessPar01Controller::class)->middleware('dry.run');
    Route::post('/work-templates/par-01/order', ObtainPar01OrderController::class);
});

Route::middleware('permission:breeding.births.write,herd.orders.execute')->group(function (): void {
    Route::patch('/birth-orders/{id}/assignee', [BirthOrderController::class, 'assign'])->whereNumber('id');
    Route::get('/birth-orders/{id}/whatsapp-share', [BirthOrderController::class, 'whatsappShare'])->whereNumber('id');
    Route::post('/birth-orders/{id}/whatsapp-notified', [BirthOrderController::class, 'recordWhatsAppNotification'])->whereNumber('id');
});

// ─── Pesadas de nacimiento y destete ──────────────────────────────────────────
Route::middleware('permission:breeding.births.view,breeding.weaning.view')->group(function (): void {
    // Calves born or weaned without weight that are still in time, and the problems raised.
    Route::get('/milestone-weighings/pending', [MilestoneWeighingController::class, 'pending']);
    Route::get('/milestone-weighings/incidents', [MilestoneWeighingController::class, 'incidents']);
});

Route::middleware('permission:breeding.births.write,breeding.weaning.write')->group(function (): void {
    Route::post('/milestone-weighings/weights', [MilestoneWeighingController::class, 'record']);
    Route::post('/milestone-weighings/incidents/{id}/resolve', [MilestoneWeighingController::class, 'resolveIncident'])->whereNumber('id');
});

// ─── Destete (breeding.weaning) ──────────────────────────────────────────────
Route::middleware('permission:breeding.weaning.view,herd.orders.view')->group(function (): void {
    Route::get('/weaning-orders', [WeaningOrderController::class, 'index']);
    Route::get('/weaning-orders/by-code/{code}', [WeaningOrderController::class, 'byCode']);
    Route::get('/weaning-orders/{id}', [WeaningOrderController::class, 'show'])->whereNumber('id');
    // Deviations from the order: recorded and reviewed, they never block.
    Route::get('/weaning-deviations', [WeaningDeviationController::class, 'index']);
});

Route::middleware('permission:breeding.weaning.write')->group(function (): void {
    Route::post('/weaning-orders', [WeaningOrderController::class, 'store']);
    Route::post('/weaning-orders/register', [WeaningOrderController::class, 'register']);
    // Weanings from an AI client (see RestrictMcpTokenScope): one that happened, or calves of an open order.
    Route::post('/weaning-orders/ai-register', [WeaningOrderAiController::class, 'register']);
    Route::post('/weaning-orders/ai-execute', [WeaningOrderAiController::class, 'execute']);
    Route::put('/weaning-orders/{id}', [WeaningOrderController::class, 'update'])->whereNumber('id');
    Route::patch('/weaning-orders/{id}/assignee', [WeaningOrderController::class, 'assign'])->whereNumber('id');
    Route::get('/weaning-orders/{id}/whatsapp-share', [WeaningOrderController::class, 'whatsappShare'])->whereNumber('id');
    Route::post('/weaning-orders/{id}/whatsapp-notified', [WeaningOrderController::class, 'recordWhatsAppNotification'])->whereNumber('id');
    Route::post('/weaning-orders/{id}/issue', [WeaningOrderController::class, 'issue'])->whereNumber('id');
    Route::post('/weaning-orders/{id}/printed', [WeaningOrderController::class, 'printed'])->whereNumber('id');
    Route::post('/weaning-orders/{id}/execute', [WeaningOrderController::class, 'execute'])->whereNumber('id');
    Route::post('/weaning-orders/{id}/close-incomplete', [WeaningOrderController::class, 'closeIncomplete'])->whereNumber('id');
    // Discarding a draft is write; cancelling an issued order is void (checked by the use case).
    Route::post('/weaning-orders/{id}/cancel', [WeaningOrderController::class, 'cancel'])->whereNumber('id');
    Route::post('/weaning-deviations/review', [WeaningDeviationController::class, 'review']);
    // DEST-01 (weaning sheet, scanned).
    Route::post('/work-templates/dest-01/process', ProcessDest01Controller::class)->middleware('dry.run');
});
