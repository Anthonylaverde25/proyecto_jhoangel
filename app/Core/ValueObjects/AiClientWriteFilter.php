<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\AiChannel;
use App\Core\Enums\AiWriteAction;

/** Which AI writes of a company to list, newest first. Dates are inclusive days (Y-m-d). */
final readonly class AiClientWriteFilter
{
    public function __construct(
        public int $companyId,
        public ?AiChannel $channel = null,
        public ?AiWriteAction $action = null,
        public ?int $userId = null,
        public ?string $from = null,
        public ?string $to = null,
        public ?string $search = null,
        public int $page = 1,
        public int $perPage = 50,
    ) {
    }
}
