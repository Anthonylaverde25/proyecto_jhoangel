<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\ServiceOrderWhatsAppMessageBuilder;
use App\Core\Services\WhatsAppPhoneNormalizer;

/**
 * Resolves a service order and a company staff member to build a WhatsApp message and deep link
 * without exposing the staff directory's phone numbers in open selectors.
 */
final class BuildServiceOrderWhatsAppShareUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $serviceOrders,
        private readonly IEmployeeRepository $employees,
        private readonly ServiceOrderWhatsAppMessageBuilder $messageBuilder
    ) {
    }

    /**
     * Returns null when the service order does not exist in the active company.
     *
     * @return array{
     *   order_id: int,
     *   order_code: string,
     *   employee: array{id: int, name: string, phone: string},
     *   whatsapp_phone: string,
     *   message: string,
     *   whatsapp_url: string
     * }|null
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $orderId, int $employeeId, int $companyId): ?array
    {
        $order = $this->serviceOrders->findWhatsAppShareContext($orderId, $companyId);
        if ($order === null) {
            return null;
        }

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw ServiceOrderDomainException::domainError('El miembro del personal seleccionado no pertenece a la empresa.');
        }

        $whatsappPhone = WhatsAppPhoneNormalizer::normalize($employee->phone);
        if ($whatsappPhone === null) {
            throw ServiceOrderDomainException::domainError(
                'El miembro del personal seleccionado no tiene un número de teléfono válido para WhatsApp.'
            );
        }

        $message = $this->messageBuilder->build($order, $employee->firstName);
        $whatsappUrl = 'https://api.whatsapp.com/send?phone=' . $whatsappPhone . '&text=' . rawurlencode($message);

        return [
            'order_id' => $order['id'],
            'order_code' => $order['code'],
            'employee' => [
                'id' => $employee->id,
                'name' => trim($employee->firstName . ' ' . $employee->lastName),
                'phone' => $employee->phone,
            ],
            'whatsapp_phone' => $whatsappPhone,
            'message' => $message,
            'whatsapp_url' => $whatsappUrl,
        ];
    }
}
