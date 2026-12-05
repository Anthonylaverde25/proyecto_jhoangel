<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\Services\OrderWhatsAppRecipientResolver;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\ServiceOrderWhatsAppMessageBuilder;

/**
 * Resolves a firm, still-open service order and a company staff member to build a WhatsApp message
 * and deep link without exposing the staff directory's phone numbers in open selectors.
 * Drafts, planned, closed, rejected, and voided orders cannot be communicated.
 */
final class BuildServiceOrderWhatsAppShareUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $serviceOrders,
        private readonly OrderWhatsAppRecipientResolver $recipientResolver,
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
    public function __invoke(int $orderId, ?int $employeeId, int $companyId): ?array
    {
        $order = $this->serviceOrders->findWhatsAppShareContext($orderId, $companyId);
        if ($order === null) {
            return null;
        }

        $status = ServiceOrderStatus::tryFrom((string) $order['status']);
        if ($status === null || !$status->isOpen()) {
            $statusLabel = $status?->label() ?? (string) $order['status'];

            throw ServiceOrderDomainException::domainError(
                "La orden {$order['code']} está {$statusLabel}: sólo se comunican órdenes de servicio abiertas.",
                'ORDER_NOT_COMMUNICABLE'
            );
        }

        $targetEmployeeId = $employeeId ?? ($order['employee_id'] ?? null);
        if ($targetEmployeeId === null) {
            throw ServiceOrderDomainException::domainError(
                'Elegí un miembro del personal para enviar la orden por WhatsApp.',
                'EMPLOYEE_REQUIRED'
            );
        }

        try {
            $recipient = $this->recipientResolver->resolve($targetEmployeeId, $companyId);
        } catch (\DomainException $e) {
            throw ServiceOrderDomainException::domainError($e->getMessage(), 'INVALID_RECIPIENT');
        }

        $message = $this->messageBuilder->build($order, $recipient['employee']->firstName);
        $whatsappUrl = 'https://api.whatsapp.com/send?phone=' . $recipient['whatsapp_phone'] . '&text=' . rawurlencode($message);

        return [
            'order_id' => $order['id'],
            'order_code' => $order['code'],
            'employee' => [
                'id' => $recipient['employee']->id,
                'name' => $recipient['name'],
                'phone' => $recipient['employee']->phone,
            ],
            'whatsapp_phone' => $recipient['whatsapp_phone'],
            'message' => $message,
            'whatsapp_url' => $whatsappUrl,
        ];
    }
}
