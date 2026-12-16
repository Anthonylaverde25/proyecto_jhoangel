<?php

declare(strict_types=1);

namespace App\Application\Services\Paternity;

use App\Core\Interfaces\ICompanyContext;
use App\Core\Interfaces\IMaleServiceAgeRepository;
use App\Core\Interfaces\IPaternityRepository;
use App\Core\Interfaces\IPedigreeRepository;
use App\Core\Services\ConceptionWindow;
use App\Core\Services\SireEligibility;
use App\Core\ValueObjects\MaleServiceAge;

/**
 * Checks a sire chosen for a calf against its estimated conception: the same rule the screens use
 * to offer him, so a sire that could not be the father never gets in by another door (API, MCP,
 * PAR-01 sheet). Shared by the paternity confirmation and every calving registration.
 */
final class SireCheck
{
    public function __construct(
        private readonly IPaternityRepository $repository,
        private readonly SireEligibility $eligibility,
        private readonly ?IPedigreeRepository $pedigreeRepository = null,
        private readonly ?ICompanyContext $companyContext = null,
        private readonly ?IMaleServiceAgeRepository $serviceAges = null,
    ) {
    }

    /**
     * @return array{refusal: ?string, notice: ?string} why he cannot be the father, or what the
     *         user should know when he can (castrated after the conception)
     */
    public function check(int $fatherId, string $calfBirthDate, ?int $calfId = null, ?int $companyId = null): array
    {
        if ($calfId !== null && $fatherId === $calfId) {
            return ['refusal' => 'La cría no puede ser su propio padre.', 'notice' => null];
        }

        if ($calfId !== null && $this->pedigreeRepository !== null) {
            $resolvedCompanyId = $companyId ?? $this->companyContext?->getCompanyId();
            if ($resolvedCompanyId !== null) {
                $this->pedigreeRepository->flushCache($resolvedCompanyId);
                $graph = $this->pedigreeRepository->graphForCompany($resolvedCompanyId);
                if ($graph->wouldCreateCycle("caravan:{$calfId}", "caravan:{$fatherId}")) {
                    return [
                        'refusal' => 'Ciclo genealógico inválido: el padre elegido es descendiente de la cría.',
                        'notice' => null,
                    ];
                }
            }
        }

        $male = $this->repository->findSireFacts([$fatherId])[$fatherId] ?? null;
        if ($male === null) {
            return ['refusal' => null, 'notice' => null];
        }

        $window = ConceptionWindow::forBirth($calfBirthDate);
        $refusal = $this->eligibility->refusal($male, $window, $this->serviceAge($companyId));

        return [
            'refusal' => $refusal,
            'notice' => $refusal === null ? $this->eligibility->castrationNotice($male, $window) : null,
        ];
    }

    private function serviceAge(?int $companyId): int
    {
        $company = $companyId ?? $this->companyContext?->getCompanyId();
        $age = $company !== null ? $this->serviceAges?->forCompany((int) $company) : null;

        return ($age ?? new MaleServiceAge())->monthsForPaternity();
    }
}
