<?php

declare(strict_types=1);

use App\Http\Controllers\Api\BullClinicalHistoryController;
use App\Http\Controllers\Api\BullHealthEvaluationController;
use App\Http\Controllers\Api\ProcessLabResultsController;
use App\Http\Controllers\Api\SanitaryExposureAlertController;
use App\Http\Controllers\Api\ProcessTor01Controller;
use Illuminate\Support\Facades\Route;

// Service orders, tacto, inseminations: routes/api/breeding.php (Reproducción).

// Females that served with a bull found positive to a contagious pathogen.
// A sanitary fact (Sanidad → health.evaluations), not a breeding one.
Route::controller(SanitaryExposureAlertController::class)->prefix('sanitary-exposure-alerts')->group(function (): void {
    Route::get('/', 'index')->middleware('permission:health.evaluations.view');
    // A read (POST for the list of females): the tacto screen warns about exposed females with it.
    Route::post('/open-for-females', 'openForFemales')->middleware('permission:health.evaluations.view,breeding.diagnosis.view');
    Route::get('/{id}', 'show')->whereNumber('id')->middleware('permission:health.evaluations.view');
    Route::post('/{id}/review-females', 'reviewFemales')->whereNumber('id')->middleware('permission:health.evaluations.write');
    Route::post('/{id}/resolve', 'resolve')->whereNumber('id')->middleware('permission:health.evaluations.write');
});

// Pre-service, bull health and veterinary diagnoses (Sanidad → health.evaluations). Reading the
// bulls and pathogens stays open: every screen that picks a bull for service reads the verdict to
// hide the unfit ones. Recording or changing it is guarded.
Route::controller(BullHealthEvaluationController::class)->group(function (): void {
    Route::get('/pre-service/bulls', 'getBulls');
    Route::get('/pathogens', 'getPathogens');
    Route::post('/pre-service/bull-evaluations', 'registerBullEvaluation')->middleware('permission:health.evaluations.write');

    // Chute planilla: a full working day issues an extraction act (ADR-11 / ADR-13).
    Route::post('/pre-service/evaluation-sheets', 'registerEvaluationSheet')->middleware('permission:health.evaluations.write');
    Route::post('/caravans/{caravanId}/diagnoses', 'createDiagnosis')->middleware('permission:health.evaluations.write');
    Route::patch('/diagnoses/{id}/resolve', 'resolveDiagnosis')->middleware('permission:health.evaluations.write');
});

Route::get('/pre-service/bulls/{caravanId}/clinical-history', BullClinicalHistoryController::class)
    ->middleware('permission:health.evaluations.view');
Route::post('/pre-service/lab-results', ProcessLabResultsController::class)
    ->middleware('permission:health.evaluations.write');

// TOR-01 (pre-service chute sheet, scanned): it records bull evaluations, so it is Sanidad too,
// dry run included. Moved out of legacy.php; the SPA and the mobile scanner send a token.
Route::post('/work-templates/tor-01/process', ProcessTor01Controller::class)
    ->middleware(['permission:health.evaluations.write', 'dry.run']);
