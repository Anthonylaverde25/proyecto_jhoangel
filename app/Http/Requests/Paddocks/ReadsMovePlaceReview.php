<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\ValueObjects\Place\PlaceDecision;
use App\Http\Requests\ServiceOrders\PlaceDecisionRules;

/**
 * The place review of a move or a rotation, as the request carries it: the user's answer per group
 * (`place_decisions`, the same shape as the start of a service). The preview takes the answers given
 * so far, since one may open another question.
 */
trait ReadsMovePlaceReview
{
    /** @return array<string, mixed> */
    protected function placeReviewRules(): array
    {
        return [
            ...PlaceDecisionRules::rules(),
            // Several services in the target paddock (a juntada): the one a batch without bulls joins.
            'join_order_id' => ['nullable', 'integer', 'min:1'],
            // Two services that split up: the bulls that go with the moving batches (the rest stay).
            'bull_ids_going' => ['sometimes', 'array', 'min:1'],
            'bull_ids_going.*' => ['integer', 'min:1'],
            // Two services that split up the same day they joined: whether they were together at all.
            'same_day_together' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    /** @return list<PlaceDecision> */
    public function placeDecisions(): array
    {
        return PlaceDecisionRules::read($this->validated('place_decisions'));
    }

    public function joinOrderId(): ?int
    {
        $id = $this->validated('join_order_id');

        return $id === null ? null : (int) $id;
    }

    /** @return list<int>|null null: each order keeps its own bulls */
    public function bullIdsGoing(): ?array
    {
        return $this->has('bull_ids_going')
            ? array_values(array_unique(array_map('intval', (array) $this->validated('bull_ids_going'))))
            : null;
    }

    /** null: not answered (asked only when a juntada splits up the day it began) */
    public function sameDayTogether(): ?bool
    {
        $value = $this->validated('same_day_together');

        return $value === null ? null : (bool) $value;
    }
}
