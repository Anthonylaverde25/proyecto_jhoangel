<?php

declare(strict_types=1);

namespace App\Application\UseCases\Assistant;

use App\Application\Services\Assistant\TranscriptionVocabularyBuilder;
use App\Core\Interfaces\ILiveTranscriptionGateway;
use App\Core\ValueObjects\LiveTranscriptionSession;

/** Opens a live dictation that knows the names of the user's companies, batches and paddocks. */
final class StartDictationUseCase
{
    public function __construct(
        private readonly TranscriptionVocabularyBuilder $vocabulary,
        private readonly ILiveTranscriptionGateway $gateway,
    ) {
    }

    public function __invoke(int $userId, int $companyId): LiveTranscriptionSession
    {
        return $this->gateway->openSession(($this->vocabulary)($userId, $companyId));
    }
}
