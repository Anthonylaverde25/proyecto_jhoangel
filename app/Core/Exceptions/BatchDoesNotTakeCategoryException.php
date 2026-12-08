<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * Animals would enter a batch whose type does not receive their category (or sex): a novillo into
 * "Novillitos de Recría", a heifer calf into "Ternero en Recría Macho". Nothing moves; the operator
 * picks another batch or creates one of the right type.
 */
final class BatchDoesNotTakeCategoryException extends DomainException
{
    /**
     * @param array<int, string> $refused caravan id => "TAG: reason"
     */
    public function __construct(string $message, private readonly array $refused = [])
    {
        parent::__construct($message);
    }

    public function getErrorCode(): string
    {
        return 'BATCH_DOES_NOT_TAKE_CATEGORY';
    }

    /** @return array<int, string> caravan id => "TAG: reason" */
    public function getRefused(): array
    {
        return $this->refused;
    }
}
