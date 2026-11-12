<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies Meta's X-Hub-Signature-256 HMAC-SHA256 header against WHATSAPP_APP_SECRET
 * in constant time (plan v2, Part 03 §1).
 */
final class VerifyMetaWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('whatsapp.app_secret', '');
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if ($secret === '' || !str_starts_with($signature, 'sha256=')) {
            return response()->json(['message' => 'Firma de webhook inválida.'], Response::HTTP_UNAUTHORIZED);
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

        if (!hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Firma de webhook inválida.'], Response::HTTP_UNAUTHORIZED);
        }

        return $next($request);
    }
}
