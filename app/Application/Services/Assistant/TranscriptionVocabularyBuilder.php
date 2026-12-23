<?php

declare(strict_types=1);

namespace App\Application\Services\Assistant;

use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICompanyRepository;
use App\Core\Interfaces\IPaddockRepository;

/**
 * Names a person says out loud and speech-to-text would misspell: their companies, and the batches and
 * paddocks of the active one. Shared by WhatsApp voice notes and the web dictation.
 */
final class TranscriptionVocabularyBuilder
{
    public function __construct(
        private readonly ICompanyRepository $companies,
        private readonly IBatchRepository $batches,
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    /** @return list<string> */
    public function __invoke(int $userId, ?int $activeCompanyId): array
    {
        $terms = [];
        foreach ($this->companies->getForUser($userId) as $company) {
            $terms[] = $company->getName();
        }

        if ($activeCompanyId !== null) {
            array_push($terms, ...$this->batches->findActiveNamesByCompanyId($activeCompanyId));
            foreach ($this->paddocks->findAll($activeCompanyId, onlyActive: true) as $paddock) {
                $terms[] = $paddock->name;
            }
        }

        return array_values(array_unique(array_filter(
            array_map('trim', $terms),
            static fn (string $term): bool => $term !== '',
        )));
    }
}
