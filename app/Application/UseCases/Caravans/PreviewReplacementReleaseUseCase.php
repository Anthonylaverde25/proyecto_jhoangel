<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\Services\ReplacementReleaseOnFattening;

/**
 * Which animals of a planned movement stop being replacement because they go to Invernada. Read
 * only: the screen shows them and asks the user to confirm before moving.
 */
final class PreviewReplacementReleaseUseCase
{
    public function __construct(private readonly ReplacementReleaseOnFattening $release)
    {
    }

    /**
     * @param list<array{caravan_id: int, target_batch_id?: ?int, target_activity_id?: ?int, target_batch_name?: ?string, target_category_id?: ?int, target_subcategory_id?: ?int}> $moves
     * @return list<array<string, mixed>>
     */
    public function __invoke(array $moves): array
    {
        return $this->release->preview($moves);
    }
}
