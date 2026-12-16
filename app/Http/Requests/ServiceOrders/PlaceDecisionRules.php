<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceOrders;

use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;

/**
 * The user's answers to the place review, as every request that puts bulls and females together
 * carries them.
 */
final class PlaceDecisionRules
{
    /** @return array<string, mixed> */
    public static function rules(string $prefix = ''): array
    {
        return [
            "{$prefix}place_decisions" => 'nullable|array',
            "{$prefix}place_decisions.*.group" => 'required|string|max:60',
            "{$prefix}place_decisions.*.action" => 'required|string|in:' . implode(',', PlaceGroup::ACTIONS),
            "{$prefix}place_decisions.*.destination_batch_id" => 'nullable|integer|min:1',
            "{$prefix}place_decisions.*.destination_paddock_id" => 'nullable|integer|min:1',
            "{$prefix}place_decisions.*.reason" => 'nullable|string|max:255',
        ];
    }

    /** @return list<PlaceDecision> */
    public static function read(mixed $rows): array
    {
        return array_values(array_map(
            static fn (array $row): PlaceDecision => PlaceDecision::fromArray($row),
            array_filter((array) $rows, 'is_array')
        ));
    }
}
