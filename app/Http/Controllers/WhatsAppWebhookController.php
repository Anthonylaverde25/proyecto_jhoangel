<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Application\UseCases\WhatsApp\IngestWhatsAppWebhookUseCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Meta Cloud API webhook endpoint for the WhatsApp assistant channel (plan v2, Part 03 §1 & §2).
 *
 * Runs outside tenant-by-domain routing: tenancy is initialized from WHATSAPP_ADMIN_TENANT.
 */
final class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $verifyToken = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        $expectedToken = (string) config('whatsapp.verify_token', '');

        if ($mode === 'subscribe' && $expectedToken !== '' && hash_equals($expectedToken, $verifyToken)) {
            return response($challenge, Response::HTTP_OK)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', Response::HTTP_FORBIDDEN);
    }

    public function handle(Request $request, IngestWhatsAppWebhookUseCase $ingest): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = (array) $request->json()->all();

        ($ingest)($payload);

        return response()->json(['status' => 'ok'], Response::HTTP_OK);
    }
}
