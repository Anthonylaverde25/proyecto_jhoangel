<?php

declare(strict_types=1);

namespace App\Application\DTOs\WhatsApp;

use App\Core\Entities\CompanyEntity;
use App\Core\ValueObjects\WhatsAppMessageRecord;

/**
 * Outcome of resolving which company a WhatsApp turn runs in (plan v2, Part 02 §2).
 */
final readonly class ResolvedConversationCompanyDTO
{
    public const OUTCOME_READY = 'ready';
    public const OUTCOME_ASK_COMPANY = 'ask_company';
    public const OUTCOME_SELECTED_IDLE = 'selected_idle';
    public const OUTCOME_NO_COMPANIES = 'no_companies';

    /**
     * @param list<CompanyEntity> $candidates
     */
    private function __construct(
        public string $outcome,
        public ?CompanyEntity $company = null,
        public ?WhatsAppMessageRecord $messageToProcess = null,
        public bool $announcedSwitch = false,
        public array $candidates = [],
        public bool $ambiguousMention = false,
    ) {
    }

    public static function ready(
        CompanyEntity $company,
        WhatsAppMessageRecord $messageToProcess,
        bool $announcedSwitch
    ): self {
        return new self(
            outcome: self::OUTCOME_READY,
            company: $company,
            messageToProcess: $messageToProcess,
            announcedSwitch: $announcedSwitch,
        );
    }

    /**
     * @param list<CompanyEntity> $candidates
     */
    public static function askCompany(array $candidates, bool $ambiguousMention): self
    {
        return new self(
            outcome: self::OUTCOME_ASK_COMPANY,
            candidates: $candidates,
            ambiguousMention: $ambiguousMention,
        );
    }

    public static function selectedIdle(CompanyEntity $company): self
    {
        return new self(
            outcome: self::OUTCOME_SELECTED_IDLE,
            company: $company,
        );
    }

    public static function noCompanies(): self
    {
        return new self(outcome: self::OUTCOME_NO_COMPANIES);
    }
}
