<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Application\Services\OrderWhatsAppRecipientResolver;
use App\Core\Exceptions\ExitOrderDomainException;
use App\Core\Services\ExitOrderWhatsAppMessageBuilder;

/**
 * Builds the WhatsApp share payload (message + deep link) for a firm, still-open exit order.
 */
final class BuildExitOrderWhatsAppShareUseCase
{
    public function __construct(
        private readonly ExitOrderOfCompany $orderOfCompany,
        private readonly OrderWhatsAppRecipientResolver $recipientResolver,
        private readonly ExitOrderWhatsAppMessageBuilder $messageBuilder,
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
     */
    public function __invoke(int $orderId, int $companyId, ?int $requestedEmployeeId = null): array
    {
        $order = ($this->orderOfCompany)($orderId, $companyId);

        if (!$order->canShareWhatsApp()) {
            throw ExitOrderDomainException::on(
                'status',
                "La orden {$order->getCode()} está {$order->getStatus()->label()}: sólo se comunican órdenes abiertas."
            );
        }

        $targetEmployeeId = $requestedEmployeeId ?? $order->getEmployeeId();
        if ($targetEmployeeId === null) {
            throw ExitOrderDomainException::on(
                'employee_id',
                'Elegí un miembro del personal para enviar la orden por WhatsApp.'
            );
        }

        try {
            $recipient = $this->recipientResolver->resolve($targetEmployeeId, $companyId);
        } catch (\DomainException $e) {
            throw ExitOrderDomainException::on('employee_id', $e->getMessage());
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
