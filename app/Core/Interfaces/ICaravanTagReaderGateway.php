<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Exceptions\AssistantUnavailableException;
use App\Core\ValueObjects\CaravanTagRead;

/**
 * Reads the number printed on an ear tag from a photo (WhatsApp chute identification).
 */
interface ICaravanTagReaderGateway
{
    /**
     * @throws AssistantUnavailableException when ai-agent or its vision provider cannot read it
     */
    public function read(string $imageBytes, string $mimeType): CaravanTagRead;
}
