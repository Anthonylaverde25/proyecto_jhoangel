<?php

declare(strict_types=1);

namespace App\Application\UseCases\EntryOrders;

use App\Application\Services\OrderWhatsAppRecipientResolver;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEntryOrderRepository;
use App\Core\Services\EntryOrderWhatsAppMessageBuilder;

/**
 * Builds the WhatsApp share payload (message + deep link) for a firm, still-open entry order.
 * Drafts, completed, closed-incomplete, and cancelled orders cannot be communicated.
 */
final class BuildEntryOrderWhatsAppShareUseCase
{
    public function __construct(
        private readonly IEntryOrderRepository $repository,
        private readonly OrderWhatsAppRecipientResolver $recipientResolver,
        private readonly EntryOrderWhatsAppMessageBuilder $messageBuilder
    ) {
    }

    /**
     * @return array{
     *   order_id: int,
     *   order_code: string,
     *   employee: array{id: int, name: string, phone: string},
     *   whatsapp_phone: string,
     *   message: string,
     *   whatsapp_url: string
     * }
     *
     * @throws EntryOrderDomainException
     */
    public function __invoke(int $orderId, int $companyId, ?int $requestedEmployeeId = null): array
    {
        $order = $this->repository->findById($orderId, $companyId) ?? throw EntryOrderDomainException::notFound();

        if (!$order->canShareWhatsApp()) {
            throw EntryOrderDomainException::invalid(
                "La orden {$order->getCode()} está {$order->getStatus()->label()}: sólo se comunican órdenes confirmadas abiertas.",
                'ORDER_NOT_COMMUNICABLE'
            );
        }

        $targetEmployeeId = $requestedEmployeeId ?? $order->getEmployeeId();
        if ($targetEmployeeId === null) {
            throw EntryOrderDomainException::invalid(
                'Elegí un miembro del personal para enviar la orden por WhatsApp.',
                'EMPLOYEE_REQUIRED',
                'employee_id'
            );
        }

        try {
            $recipient = $this->recipientResolver->resolve($targetEmployeeId, $companyId);
        } catch (\DomainException $e) {
            throw EntryOrderDomainException::invalid($e->getMessage(), 'INVALID_RECIPIENT', 'employee_id');
        }

        $message = $this->messageBuilder->build($order, $recipient['employee']->firstName);
        $whatsappUrl = 'https://api.whatsapp.com/send?phone=' . $recipient['whatsapp_phone'] . '&text=' . rawurlencode($message);

        return [
            'order_id' => (int) $order->getId(),
            'order_code' => $order->getCode(),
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
