<?php

declare(strict_types=1);

namespace App\Application\UseCases\Task;

use App\Application\Services\OrderWhatsAppRecipientResolver;
use App\Core\Access\TaskAccessPolicy;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ICompanyRepository;
use App\Core\Interfaces\ITaskRepository;
use App\Core\Services\TaskWhatsAppMessageBuilder;
use DomainException;

/**
 * Builds the WhatsApp share payload (message + deep link) for a pending company task.
 * Restricted to OWNER and ADMIN so staff phone numbers stay protected server-side.
 */
final class BuildTaskWhatsAppShareUseCase
{
    public function __construct(
        private readonly ITaskRepository $tasks,
        private readonly IAccessControl $access,
        private readonly ICompanyRepository $companies,
        private readonly OrderWhatsAppRecipientResolver $recipientResolver,
        private readonly TaskWhatsAppMessageBuilder $messageBuilder,
    ) {
    }

    /**
     * @return array{
     *   task_id: int,
     *   employee: array{id: int, name: string, phone: string},
     *   whatsapp_phone: string,
     *   message: string,
     *   whatsapp_url: string
     * }|null
     *
     * @throws DomainException
     */
    public function __invoke(int $taskId, int $companyId, int $actorUserId, ?int $requestedEmployeeId = null): ?array
    {
        $policy = TaskAccessPolicy::resolve($this->access, $actorUserId, $companyId);
        $policy->assertCanNotifyWhatsApp();

        $task = $this->tasks->findForCompany($taskId, $companyId);
        if ($task === null) {
            return null;
        }

        if (!$task->canShareWhatsApp()) {
            throw new DomainException('Solo se pueden notificar por WhatsApp las tareas pendientes.');
        }

        $targetEmployeeId = $requestedEmployeeId ?? $task->getAssignee()?->id;
        if ($targetEmployeeId === null) {
            throw new DomainException('Elegí un miembro del personal para enviar la tarea por WhatsApp.');
        }

        $recipient = $this->recipientResolver->resolve($targetEmployeeId, $companyId);
        $companyName = $this->companies->findById($companyId)?->getName() ?? '';

        $message = $this->messageBuilder->build(
            $task,
            $companyName,
            $recipient['employee']->firstName,
        );
        $whatsappUrl = 'https://api.whatsapp.com/send?phone=' . $recipient['whatsapp_phone'] . '&text=' . rawurlencode($message);

        return [
            'task_id' => (int) $task->getId(),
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
