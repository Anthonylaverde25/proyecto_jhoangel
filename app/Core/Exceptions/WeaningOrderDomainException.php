<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

/**
 * Carries a stable error code next to the message, like TransferOrderDomainException, so the
 * screen can tell the reasons apart without parsing text.
 *
 * A refusal that names calves also carries them one by one (`row_errors`, the shape of a DEST-01
 * row error), so the screen marks each calf on its grid instead of showing one long sentence.
 */
class WeaningOrderDomainException extends DomainException
{
    /**
     * @param list<array{caravana: string, errors: list<array{code: string, message: string}>}> $rowErrors
     */
    public function __construct(
        string $message,
        private readonly string $errorCode = 'WEANING_ORDER_ERROR',
        private readonly array $rowErrors = []
    ) {
        parent::__construct($message);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return list<array{caravana: string, errors: list<array{code: string, message: string}>}>
     */
    public function getRowErrors(): array
    {
        return $this->rowErrors;
    }

    /**
     * One refusal for several calves: the whole sentence as the message, and each calf with its own.
     *
     * @param array<string, string> $messageByTag what is wrong with each calf, by its tag
     */
    public static function forCalves(string $message, string $code, array $messageByTag): self
    {
        $rows = [];
        foreach ($messageByTag as $tag => $calfMessage) {
            $rows[] = ['caravana' => (string) $tag, 'errors' => [['code' => $code, 'message' => $calfMessage]]];
        }

        return new self($message, $code, $rows);
    }

    public static function invalidStateTransition(string $from, string $to): self
    {
        return new self("La orden de destete no puede pasar de {$from} a {$to}.", 'INVALID_STATE_TRANSITION');
    }

    public static function reasonRequired(string $action): self
    {
        return new self("Para {$action} la orden hay que indicar el motivo.", 'REASON_REQUIRED');
    }

    public static function notFound(): self
    {
        return new self('La orden de destete no existe.', 'WEANING_ORDER_NOT_FOUND');
    }

    public static function domainError(string $message, string $code = 'WEANING_ORDER_ERROR'): self
    {
        return new self($message, $code);
    }
}
