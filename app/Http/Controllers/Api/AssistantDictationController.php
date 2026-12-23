<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Assistant\StartDictationUseCase;
use App\Application\UseCases\Assistant\TranscribeDictationUseCase;
use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\Exceptions\AudioTranscriptionException;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\TranscribeDictationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Dictation of the web assistant. It only turns speech into text for the message box: the person
 * reviews it and sends it as any typed message.
 */
final class AssistantDictationController extends Controller
{
    public function __construct(
        private readonly StartDictationUseCase $start,
        private readonly TranscribeDictationUseCase $transcribe,
        private readonly ICompanyContext $companyContext,
    ) {
    }

    public function session(Request $request): JsonResponse
    {
        $companyId = $this->companyId();

        try {
            $session = ($this->start)($this->userId($request), $companyId);
        } catch (AssistantUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $this->trace('live', $request, $companyId);

        return response()->json(['data' => [
            'client_secret' => $session->clientSecret,
            'expires_at' => $session->expiresAt,
            'url' => $session->url,
            'sample_rate' => $session->sampleRate,
        ]])->header('Cache-Control', 'no-store');
    }

    public function transcription(TranscribeDictationRequest $request): JsonResponse
    {
        $companyId = $this->companyId();
        $audio = $request->file('audio');

        try {
            $text = ($this->transcribe)(
                $this->userId($request),
                $companyId,
                (string) $audio->getContent(),
                (string) $audio->getClientMimeType(),
            );
        } catch (AudioTranscriptionException) {
            return response()->json(['message' => 'No se pudo usar ese audio. Probá dictarlo más corto o escribilo.'], 422);
        } catch (AssistantUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $this->trace('recording', $request, $companyId);

        return response()->json(['data' => ['text' => $text]]);
    }

    private function companyId(): int
    {
        $companyId = $this->companyContext->getCompanyId();
        abort_if($companyId === null, 422, 'Falta la compañía activa (X-Company-ID).');

        return (int) $companyId;
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()->getAuthIdentifier();
    }

    /** Who dictated and when, to explain the provider's bill. Never what was said. */
    private function trace(string $mode, Request $request, int $companyId): void
    {
        Log::info('[Dictation] started', [
            'mode' => $mode,
            'user_id' => $this->userId($request),
            'company_id' => $companyId,
        ]);
    }
}
