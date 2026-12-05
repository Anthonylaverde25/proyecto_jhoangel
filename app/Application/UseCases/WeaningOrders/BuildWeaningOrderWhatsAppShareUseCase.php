<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Application\Services\OrderWhatsAppRecipientResolver;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IWeaningOrderRepository;
use App\Core\Services\WeaningOrderWhatsAppMessageBuilder;

/**
 * Builds the WhatsApp share payload (message + deep link) for a firm, still-open weaning order.
 * Drafts, executed, closed-incomplete, and cancelled orders cannot be communicated.
 */
final class BuildWeaningOrderWhatsAppShareUseCase
{
    public function __construct(
        private readonly IWeaningOrderRepository $repository,
        private readonly OrderWhatsAppRecipientResolver $recipientResolver,
        private readonly WeaningOrderWhatsAppMessageBuilder $messageBuilder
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
     * @throws WeaningOrderDomainException
     */
    public function __invoke(int $orderId, int $companyId, ?int $requestedEmployeeId = null): array
    {
        $order = $this->repository->findById($orderId, $companyId) ?? throw WeaningOrderDomainException::notFound();

        if (!$order->canShareWhatsApp()) {
            throw WeaningOrderDomainException::domainError(
                "La orden {$order->getCode()} está {$order->getStatus()->label()}: sólo se comunican órdenes emitidas abiertas.",
                'ORDER_NOT_COMMUNICABLE'
            );
        }

        $targetEmployeeId = $requestedEmployeeId ?? $order->getEmployeeId();
        if ($targetEmployeeId === null) {
            throw WeaningOrderDomainException::domainError(
                'Elegí un miembro del personal para enviar la orden por WhatsApp.',
                'EMPLOYEE_REQUIRED'
            );
        }

        try {
            $recipient = $this->recipientResolver->resolve($targetEmployeeId, $companyId);
        } catch (\DomainException $e) {
            throw WeaningOrderDomainException::domainError($e->getMessage(), 'INVALID_RECIPIENT');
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
