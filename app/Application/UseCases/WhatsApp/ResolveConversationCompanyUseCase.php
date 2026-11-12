<?php

declare(strict_types=1);

namespace App\Application\UseCases\WhatsApp;

use App\Application\DTOs\WhatsApp\ResolvedConversationCompanyDTO;
use App\Core\Entities\CompanyEntity;
use App\Core\Entities\WhatsAppConversationEntity;
use App\Core\Interfaces\ICompanyRepository;
use App\Core\Interfaces\IWhatsAppConversationRepository;
use App\Core\Services\CompanyMentionMatcher;
use App\Core\ValueObjects\InboundWhatsAppMessage;
use App\Core\ValueObjects\WhatsAppMessageRecord;
use DateTimeImmutable;

/**
 * Decides which company a WhatsApp message runs in, or whether the channel must ask first
 * with an interactive list (plan v2, Part 02 §2 & §4).
 */
final class ResolveConversationCompanyUseCase
{
    private const SWITCH_COMMANDS = [
        'cambiar empresa',
        'cambiar de empresa',
        'empresa',
        'otra empresa',
        'elegir empresa',
    ];

    public function __construct(
        private readonly ICompanyRepository $companies,
        private readonly IWhatsAppConversationRepository $conversations,
        private readonly CompanyMentionMatcher $matcher,
    ) {
    }

    public function __invoke(
        WhatsAppConversationEntity $conversation,
        WhatsAppMessageRecord $message,
        ?DateTimeImmutable $now = null
    ): ResolvedConversationCompanyDTO {
        $now ??= new DateTimeImmutable();

        $userCompanies = $this->companies->getForUser($conversation->getUserId());
        /** @var array<int, CompanyEntity> $byId */
        $byId = [];
        /** @var array<int, string> $namesById */
        $namesById = [];

        foreach ($userCompanies as $company) {
            $id = (int) $company->getId();
            if ($id > 0) {
                $byId[$id] = $company;
                $namesById[$id] = $company->getName();
            }
        }

        if ($byId === []) {
            return ResolvedConversationCompanyDTO::noCompanies();
        }

        // Single company: never ask, never show the list.
        if (count($byId) === 1) {
            $onlyCompany = reset($byId);
            $onlyId = (int) $onlyCompany->getId();

            if ($conversation->getActiveCompanyId() !== $onlyId) {
                $this->conversations->setActiveCompany($conversation->getId(), $onlyId);
            }
            if ($conversation->getPendingMessageId() !== null) {
                $this->conversations->setPendingMessage($conversation->getId(), null);
            }

            return ResolvedConversationCompanyDTO::ready($onlyCompany, $message, false);
        }

        $idleHours = (int) config('whatsapp.conversation.idle_hours', 6);
        $previousInboundAt = $this->conversations->previousInboundAt($conversation->getId(), $message->id);
        $activeId = $conversation->getActiveCompanyId();
        $hasValidActive = $activeId !== null && isset($byId[$activeId]);
        $startsAnew = !$hasValidActive || $conversation->startsAnew($previousInboundAt, $now, $idleHours);

        if ($message->kind === InboundWhatsAppMessage::KIND_LIST) {
            $chosen = $this->resolveListChoice($message->choiceId ?? $message->body ?? '', $byId, $namesById);
            if ($chosen === null) {
                return ResolvedConversationCompanyDTO::askCompany(array_values($byId), false);
            }

            return $this->activateAfterExplicitSelection($conversation, $chosen, $now);
        }

        $body = (string) ($message->body ?? '');
        $normalizedPhrase = implode(' ', $this->matcher->tokens($body));

        if (in_array($normalizedPhrase, self::SWITCH_COMMANDS, true)) {
            if ($conversation->getPendingMessageId() !== null) {
                $this->conversations->setPendingMessage($conversation->getId(), null);
            }

            return ResolvedConversationCompanyDTO::askCompany(array_values($byId), false);
        }

        $matchedIds = $this->matcher->match($body, $namesById);

        if (count($matchedIds) > 1) {
            $candidates = array_values(array_map(fn (int $id): CompanyEntity => $byId[$id], $matchedIds));
            $this->conversations->markMessage($message->id, WhatsAppMessageRecord::STATUS_PENDING_COMPANY);
            $this->conversations->setPendingMessage($conversation->getId(), $message->id);

            return ResolvedConversationCompanyDTO::askCompany($candidates, true);
        }

        if (count($matchedIds) === 1) {
            $matchedId = $matchedIds[0];
            $chosen = $byId[$matchedId];

            if (
                $conversation->getPendingMessageId() !== null
                && $this->isOnlyCompanyName($body, $chosen->getName())
            ) {
                return $this->activateAfterExplicitSelection($conversation, $chosen, $now);
            }

            $announcedSwitch = !$startsAnew && $activeId !== null && $activeId !== $matchedId;
            $this->conversations->setActiveCompany($conversation->getId(), $matchedId);

            if ($conversation->getPendingMessageId() !== null) {
                $this->conversations->setPendingMessage($conversation->getId(), null);
            }

            return ResolvedConversationCompanyDTO::ready($chosen, $message, $announcedSwitch);
        }

        if ($startsAnew) {
            $this->conversations->markMessage($message->id, WhatsAppMessageRecord::STATUS_PENDING_COMPANY);
            $this->conversations->setPendingMessage($conversation->getId(), $message->id);

            return ResolvedConversationCompanyDTO::askCompany(array_values($byId), false);
        }

        return ResolvedConversationCompanyDTO::ready($byId[$activeId], $message, false);
    }

    private function activateAfterExplicitSelection(
        WhatsAppConversationEntity $conversation,
        CompanyEntity $chosen,
        DateTimeImmutable $now
    ): ResolvedConversationCompanyDTO {
        $chosenId = (int) $chosen->getId();
        $this->conversations->setActiveCompany($conversation->getId(), $chosenId);

        $pendingId = $conversation->getPendingMessageId();
        $this->conversations->setPendingMessage($conversation->getId(), null);

        if ($pendingId !== null) {
            $pending = $this->conversations->findMessage($pendingId);
            $pendingMinutes = (int) config('whatsapp.conversation.pending_minutes', 30);

            if ($pending !== null && $pending->createdAt >= $now->modify("-{$pendingMinutes} minutes")) {
                return ResolvedConversationCompanyDTO::ready($chosen, $pending, false);
            }

            if ($pending !== null) {
                $this->conversations->markMessage($pending->id, WhatsAppMessageRecord::STATUS_ANSWERED, $chosenId);
            }
        }

        return ResolvedConversationCompanyDTO::selectedIdle($chosen);
    }

    /**
     * @param array<int, CompanyEntity> $byId
     * @param array<int, string> $namesById
     */
    private function resolveListChoice(string $rawChoice, array $byId, array $namesById): ?CompanyEntity
    {
        $trimmed = trim($rawChoice);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, 'company:')) {
            $id = (int) substr($trimmed, strlen('company:'));
            if (isset($byId[$id])) {
                return $byId[$id];
            }
        }

        if (ctype_digit($trimmed)) {
            $id = (int) $trimmed;
            if (isset($byId[$id])) {
                return $byId[$id];
            }
        }

        $matched = $this->matcher->match($trimmed, $namesById);
        if (count($matched) === 1 && isset($byId[$matched[0]])) {
            return $byId[$matched[0]];
        }

        foreach ($byId as $company) {
            if (mb_strtolower(trim($company->getName())) === mb_strtolower($trimmed)) {
                return $company;
            }
        }

        return null;
    }

    private function isOnlyCompanyName(string $body, string $companyName): bool
    {
        $bodyTokens = $this->matcher->tokens($body);
        $companyTokens = $this->matcher->tokens($companyName);

        return $bodyTokens !== [] && $bodyTokens === $companyTokens;
    }
}
