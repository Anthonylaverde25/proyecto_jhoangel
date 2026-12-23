<?php

declare(strict_types=1);

namespace App\Application\UseCases\Assistant;

use App\Application\Services\Assistant\TranscriptionVocabularyBuilder;
use App\Core\Interfaces\ITranscriptionGateway;

/** Backup of the live dictation: transcribes the recording the browser kept. Nothing is stored. */
final class TranscribeDictationUseCase
{
    public function __construct(
        private readonly TranscriptionVocabularyBuilder $vocabulary,
        private readonly ITranscriptionGateway $gateway,
    ) {
    }

    public function __invoke(int $userId, int $companyId, string $audioBytes, string $mimeType): string
    {
        $result = $this->gateway->transcribe($audioBytes, $mimeType, ($this->vocabulary)($userId, $companyId));

        return trim($result['text']);
    }
}
