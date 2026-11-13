<?php

declare(strict_types=1);

namespace App\Application\UseCases\Employees;

use App\Core\Entities\EmployeeEntity;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Interfaces\IEmployeeRepository;
use RuntimeException;

/** "Configuración → Personal": the active company's employees, with their access when they have one. */
final class ListEmployeesUseCase
{
    public function __construct(
        private readonly IEmployeeRepository $employees,
        private readonly ICompanyContext $context,
    ) {
    }

    /** @return list<EmployeeEntity> */
    public function __invoke(): array
    {
        $companyId = $this->context->getCompanyId() ?? throw new RuntimeException('No active company.');

        return $this->employees->listForCompany($companyId);
    }
}
