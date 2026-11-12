<?php

declare(strict_types=1);

use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Middleware\VerifyMetaWebhookSignature;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| WhatsApp Cloud API Webhook Routes
|--------------------------------------------------------------------------
|
| Central webhook endpoint called by Meta. Tenancy is resolved from the
| configured administrator's tenant inside IngestWhatsAppWebhookUseCase.
|
*/

Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify']);

Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle'])
    ->middleware(VerifyMetaWebhookSignature::class);
