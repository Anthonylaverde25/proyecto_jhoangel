<?php

declare(strict_types=1);

namespace App\Infrastructure\OCR;

use App\Core\Interfaces\IOCRProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads scanned sheets through the ai-agent microservice (POST /api/v1/templates/analyze), which
 * detects the template code, loads its schema_definition from the tenant database and extracts
 * header fields and table rows guided by it.
 *
 * Returns the agent's payload as is:
 *  [
 *    'identified_template' => template | null,
 *    'context'             => ['lote' => ..., 'fecha' => ..., ...],
 *    'data'                => [['mapped_rows' => [{key: {value, confidence}}], 'total_detected' => N]],
 *  ]
 */
class AiAgentOCRProvider implements IOCRProvider
{
    public function analyze(UploadedFile $file, int $companyId, ?string $templateCode = null): array
    {
        $baseUrl = rtrim((string) config('services.ai_agent.url', 'http://localhost:8001'), '/');

        if (function_exists('set_time_limit')) {
            @set_time_limit(220);
        }

        if ($baseUrl === '') {
            throw new \RuntimeException('AI Agent microservice URL is not configured. Set AI_AGENT_URL in .env');
        }

        Log::info('[AiAgentOCRProvider] Forwarding worksheet to ai-agent', [
            'url'        => "{$baseUrl}/api/v1/templates/analyze",
            'company_id' => $companyId,
            'file_name'  => $file->getClientOriginalName(),
            'file_size'  => $file->getSize(),
            'mime_type'  => $file->getMimeType(),
        ]);

        $fileContents = file_get_contents($file->getRealPath());
        if ($fileContents === false || $fileContents === '') {
            $fileContents = 'file_data';
        }

        $response = Http::withHeaders([
            'X-Company-ID' => (string) $companyId,
            'Accept'       => 'application/json',
        ])
            ->timeout(200)
            ->connectTimeout(10)
            ->attach('document', $fileContents, $file->getClientOriginalName(), [
                'Content-Type' => $file->getMimeType() ?? 'image/png',
            ])
            ->post("{$baseUrl}/api/v1/templates/analyze", $templateCode !== null ? ['template_code' => $templateCode] : []);

        if ($response->failed()) {
            $errorBody = $response->json() ?? ['detail' => $response->body()];
            Log::error('[AiAgentOCRProvider] Microservice returned error', [
                'status' => $response->status(),
                'body'   => $errorBody,
            ]);
            throw new \RuntimeException(
                'Template identification failed: ' . ($errorBody['detail'] ?? $errorBody['message'] ?? 'Unknown error from ai-agent')
            );
        }

        $payload = $response->json();

        Log::info('[AiAgentOCRProvider] Received response from ai-agent', [
            'status'    => $payload['status'] ?? 'unknown',
            'template'  => $payload['identified_template']['code'] ?? 'none',
            'row_count' => isset($payload['data'][0]['total_detected']) ? $payload['data'][0]['total_detected'] : 0,
        ]);

        return [
            'identified_template'  => $payload['identified_template'] ?? null,
            'context'              => $payload['context'] ?? [],
            'data'                 => $payload['data'] ?? [],
            'detection_confidence' => $payload['detection_confidence'] ?? 0.0,
            'status'               => $payload['status'] ?? 'unknown',
        ];
    }
}
