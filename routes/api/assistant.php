<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AiActivityController;
use App\Http\Controllers\Api\AssistantController;
use App\Http\Controllers\Api\AssistantConversationController;
use App\Http\Controllers\Api\AssistantDictationController;
use App\Http\Controllers\Api\McpAuthorizationController;
use App\Http\Controllers\Api\McpConnectionController;
use App\Http\Controllers\Api\McpSessionController;
use App\Http\Controllers\Api\TaskController;
use Illuminate\Support\Facades\Route;

// Virtual assistant (drawer): legacy stateless chat endpoint, forwarded to ai-agent on behalf of the user.
// No `throttle` yet: the database cache store has no table in tenant context (see AGT-03).
Route::post('/assistant/chat', [AssistantController::class, 'chat']);

// Virtual assistant persisted multi-conversation threads, strictly scoped to (company, user).
Route::controller(AssistantConversationController::class)->prefix('assistant/conversations')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::get('/{uuid}', 'show');
    Route::patch('/{uuid}', 'update');
    Route::delete('/{uuid}', 'destroy');
    Route::post('/{uuid}/messages', 'sendMessage');
});

// Dictation for the message box: a permit to stream to the speech-to-text provider, and the recording
// as a backup when the live connection fails.
Route::controller(AssistantDictationController::class)->prefix('assistant/dictation')->group(function (): void {
    Route::post('/session', 'session');
    Route::post('/transcription', 'transcription');
});

// AI clients over MCP (Claude, Gemini): read-only connections served by ai-agent.
// RestrictMcpTokenScope keeps MCP tokens out of everything here but /mcp/session, and cuts the
// tokens of a member who no longer holds settings.ai.manage.
Route::prefix('mcp')->group(function (): void {
    // Configuración → Conexiones de IA: the member's own connections.
    Route::controller(McpConnectionController::class)->middleware('permission:settings.ai.manage')->group(function (): void {
        Route::get('/connections', 'index');
        Route::post('/connections', 'store');
        Route::delete('/connections/{id}', 'destroy')->whereNumber('id');
    });

    // OAuth consent screen of the SPA. Approving needs settings.ai.manage in the chosen company
    // (checked by the use case); denying stays open so the AI client gets a clean access_denied.
    Route::controller(McpAuthorizationController::class)->group(function (): void {
        Route::get('/oauth/authorization-request', 'show');
        Route::post('/oauth/authorize', 'approve');
    });

    // Identity behind an MCP token, read by ai-agent's token verifier.
    Route::get('/session', McpSessionController::class);
});

// Tasks of the active company. The screen writes on / and /{id}; the AI channels on /ai and /{id}/ai,
// which leave their trace in ai_client_writes (the only task writes an AI client token may perform).
Route::controller(TaskController::class)->prefix('tasks')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::post('/ai', 'storeFromAi');
    Route::get('/{id}', 'show')->whereNumber('id');
    Route::patch('/{id}', 'update')->whereNumber('id');
    Route::patch('/{id}/ai', 'updateFromAi')->whereNumber('id');
    Route::delete('/{id}', 'destroy')->whereNumber('id');
    Route::get('/{id}/whatsapp-share', 'whatsappShare')->whereNumber('id');
    Route::post('/{id}/whatsapp-notified', 'recordWhatsAppNotification')->whereNumber('id');
});

// Configuración → Registros de IA: what the AI channels recorded in the company.
Route::get('/ai-activity', [AiActivityController::class, 'index'])->middleware('permission:settings.ai_activity.view');
