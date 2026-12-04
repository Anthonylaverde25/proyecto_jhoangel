<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\EmployeeEntity;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Services\WhatsAppPhoneNormalizer;

/**
 * Resolves a company staff member and validates their WhatsApp-ready phone number.
 * Shared across order types so phone numbers stay server-side and never leak to open selectors.
 */
final class OrderWhatsAppRecipientResolver
{
    public function __construct(private readonly IEmployeeRepository $employees)
    {
    }

    /**
     * @return array{
     *   employee: EmployeeEntity,
     *   name: string,
     *   whatsapp_phone: string
     * }
     *
     * @throws \DomainException
     */
    public function resolve(int $employeeId, int $companyId): array
    {
        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw new \DomainException('El miembro del personal seleccionado no pertenece a la empresa.');
        }

        $whatsappPhone = WhatsAppPhoneNormalizer::normalize($employee->phone);
        if ($whatsappPhone === null) {
            throw new \DomainException(
                'El miembro del personal seleccionado no tiene un número de teléfono válido para WhatsApp.'
            );
        }

        return [
            'employee' => $employee,
            'name' => trim($employee->firstName . ' ' . $employee->lastName),
            'whatsapp_phone' => $whatsappPhone,
        ];
    }
}
