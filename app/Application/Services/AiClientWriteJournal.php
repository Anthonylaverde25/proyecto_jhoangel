<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\AiWriteAction;
use App\Core\Interfaces\IAiClientWriteRepository;
use App\Core\ValueObjects\AiClientOrigin;
use App\Core\ValueObjects\AiWriteSubject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Runs one AI write and leaves its trace (ai_client_writes) in the same transaction: a record never
 * stays without the channel that wrote it, nor a trace without its record. A write that changed nothing
 * (a replayed request, an order already closed, a verdict already recorded) leaves no row.
 */
final class AiClientWriteJournal
{
    public function __construct(
        private readonly IAiClientWriteRepository $writes,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T                          $write      the use case call, unchanged
     * @param callable(T): list<AiWriteSubject>      $subjectsOf the records the result touched
     *
     * @return T
     */
    public function within(AiClientOrigin $origin, AiWriteAction $action, callable $write, callable $subjectsOf): mixed
    {
        return DB::transaction(function () use ($origin, $action, $write, $subjectsOf): mixed {
            $result = $write();
            $this->writes->record((string) Str::uuid(), $origin, $action, $subjectsOf($result));

            return $result;
        });
    }
}
