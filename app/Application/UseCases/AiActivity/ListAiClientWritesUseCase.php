<?php

declare(strict_types=1);

namespace App\Application\UseCases\AiActivity;

use App\Core\Interfaces\IAiClientWriteRepository;
use App\Core\ValueObjects\AiClientWriteFilter;
use App\Core\ValueObjects\AiClientWriteRow;

/** What the AI channels recorded in the active company, newest first (Configuración → Registros de IA). */
final class ListAiClientWritesUseCase
{
    public function __construct(private readonly IAiClientWriteRepository $writes)
    {
    }

    /** @return array{items: list<AiClientWriteRow>, total: int, page: int, per_page: int, channel_counts: array<string, int>} */
    public function __invoke(AiClientWriteFilter $filter): array
    {
        return $this->writes->paginate($filter);
    }
}
