<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Exceptions\PaddockException;
use App\Core\Interfaces\IPaddockRepository;

/** Name and code are unique per company; the screen gets each per field. */
final class PaddockUniqueness
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
    ) {
    }

    public function check(int $companyId, string $name, ?string $code, ?int $exceptId = null): void
    {
        $errors = [];
        if ($this->paddocks->nameTaken($companyId, $name, $exceptId)) {
            $errors['name'] = ["Ya hay un potrero llamado {$name}."];
        }
        if ($code !== null && $this->paddocks->codeTaken($companyId, $code, $exceptId)) {
            $errors['code'] = ["El código {$code} ya está en uso."];
        }
        if ($errors !== []) {
            throw PaddockException::many($errors);
        }
    }
}
