<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\ValueObjects\LiveTranscriptionSession;

/** Issues the permit of a live dictation. The audio itself never goes through this API. */
interface ILiveTranscriptionGateway
{
    /**
     * @param list<string> $vocabulary Names that guide the transcription
     *
     * @throws AssistantUnavailableException when ai-agent or the upstream provider is unavailable
     */
    public function openSession(array $vocabulary): LiveTranscriptionSession;
}
