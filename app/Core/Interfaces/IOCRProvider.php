<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use Illuminate\Http\UploadedFile;

/**
 * Reads a scanned sheet (one of our work templates or an official document) into structured data.
 */
interface IOCRProvider
{
    /**
     * @param UploadedFile $file         The sheet image or PDF.
     * @param int          $companyId    The active company, scoping the template lookup.
     * @param ?string      $templateCode Forces the schema to read it with, skipping detection
     *                                   (official documents such as a TRI carry no code of ours).
     * @return array{identified_template: mixed, context: array<string, mixed>, data: array<int, mixed>, detection_confidence: float, status: string}
     *
     * @throws \RuntimeException If the reader is unreachable or fails.
     */
    public function analyze(UploadedFile $file, int $companyId, ?string $templateCode = null): array;
}
