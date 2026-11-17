<?php

declare(strict_types=1);

namespace App\Application\UseCases\Dehornings;

use App\Application\DTOs\RegisterDehorningDTO;
use App\Core\Exceptions\RegisterDehorningException;
use App\Core\Interfaces\ICaravanDehorningRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Services\DehorningPolicy;
use Illuminate\Support\Facades\DB;

final class RegisterDehorningUseCase
{
    public function __construct(
        private readonly ICaravanRepository $caravanRepository,
        private readonly ICaravanDehorningRepository $dehorningRepository,
        private readonly DehorningPolicy $policy = new DehorningPolicy()
    ) {
    }

    /**
     * @return list<array{
     *     id: int,
     *     caravan_id: int,
     *     dehorned_on: string,
     *     method: ?string,
     *     notes: ?string,
     *     category_id: ?int,
     *     category_code: ?string,
     *     category_name: ?string,
     *     voided_at: ?string,
     *     void_reason: ?string
     * }>
     *
     * @throws RegisterDehorningException
     */
    public function __invoke(RegisterDehorningDTO $dto): array
    {
        return DB::transaction(function () use ($dto): array {
            $caravanIds = array_map(fn (array $item) => (int) $item['caravan_id'], $dto->items);

            $activeDehornings = $this->dehorningRepository->activeByCaravans($caravanIds);

            $errors = [];
            $caravansById = [];

            // 1. Validate date
            $today = date('Y-m-d');
            if ($dto->dehornedOn > $today) {
                $errors['dehorned_on'] = ['La fecha de descorne no puede ser futura.'];
            }

            // 2. Validate row by row
            foreach ($dto->items as $index => $item) {
                $caravanId = (int) $item['caravan_id'];
                $fieldKey = "items.{$index}.caravan_id";

                $caravan = $this->caravanRepository->findById($caravanId);
                if ($caravan === null || $caravan->getCompanyId() !== $dto->companyId) {
                    $errors[$fieldKey][] = 'La caravana no existe o no pertenece a la empresa.';
                    continue;
                }

                $caravansById[$caravanId] = $caravan;

                // Dead or exited animals
                if ($caravan->isDead()) {
                    $errors[$fieldKey][] = 'El animal está muerto.';
                    continue;
                }
                if ($caravan->getExit() !== null) {
                    $errors[$fieldKey][] = 'El animal ya egresó del establecimiento.';
                    continue;
                }

                // Sex, male category and existing active dehorning
                $activeDehorning = $activeDehornings[$caravanId] ?? null;
                $refusal = $this->policy->refusal($caravan->getSex(), $caravan->getCategoryCode(), $activeDehorning);
                if ($refusal !== null) {
                    $errors[$fieldKey][] = $refusal;
                    continue;
                }

                // Birth date check
                $birthDate = $caravan->getLineage()?->getBirthDate();
                if ($birthDate !== null && $dto->dehornedOn < $birthDate) {
                    $errors[$fieldKey][] = "La fecha de descorne no puede ser anterior al nacimiento ({$birthDate}).";
                }
            }

            if ($errors !== []) {
                throw RegisterDehorningException::many($errors);
            }

            // 3. Persist all dehornings without mutating category or reproductive condition
            $results = [];

            foreach ($dto->items as $item) {
                $caravanId = (int) $item['caravan_id'];
                $caravan = $caravansById[$caravanId];

                $categoryId = $caravan->getCategoryId();

                $dehorningId = $this->dehorningRepository->save(
                    companyId: $dto->companyId,
                    caravanId: $caravanId,
                    dehornedOn: $dto->dehornedOn,
                    method: $dto->method,
                    notes: $dto->notes,
                    categoryId: $categoryId,
                    userId: $dto->userId
                );

                $results[] = [
                    'id' => $dehorningId,
                    'caravan_id' => $caravanId,
                    'dehorned_on' => $dto->dehornedOn,
                    'method' => $dto->method?->value,
                    'notes' => $dto->notes,
                    'category_id' => $categoryId,
                    'category_code' => $caravan->getCategoryCode(),
                    'category_name' => $caravan->getCategoryName(),
                    'voided_at' => null,
                    'void_reason' => null,
                ];
            }

            return $results;
        });
    }
}
