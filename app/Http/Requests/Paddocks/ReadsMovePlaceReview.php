<?php

declare(strict_types=1);

namespace App\Http\Requests\Paddocks;

use App\Core\ValueObjects\Place\PlaceDecision;

/**
 * The place review of a move or a rotation, as the request carries it: the user's answer per group
 * (`place_decisions`, the same shape as the start of a service) and, for the preview, the batches
 * already added (`include_batch_ids`) so their own unfit females are asked about.
 */
trait ReadsMovePlaceReview
{
    /** @return array<string, mixed> */
    protected function placeReviewRules(): array
    {
        return [
            'place_decisions' => ['sometimes', 'array'],
            'place_decisions.*.group' => ['required', 'string', 'max:40'],
            'place_decisions.*.action' => ['required', 'string', 'in:SET_ASIDE,ACCEPT,MOVE,INCLUDE'],
            'place_decisions.*.destination_batch_id' => ['nullable', 'integer', 'min:1'],
            'place_decisions.*.destination_paddock_id' => ['nullable', 'integer', 'min:1'],
            'place_decisions.*.reason' => ['nullable', 'string', 'max:255'],
            'include_batch_ids' => ['sometimes', 'array'],
            'include_batch_ids.*' => ['integer'],
            // Several services in the target paddock (a juntada): the one a batch without bulls joins.
            'join_order_id' => ['nullable', 'integer', 'min:1'],
            // Two services that split up: the bulls that go with the moving batches (the rest stay).
            'bull_ids_going' => ['sometimes', 'array', 'min:1'],
            'bull_ids_going.*' => ['integer', 'min:1'],
        ];
    }

    /** Sent by the screen and the AI channels: the move answers the review (even with no answers). */
    public function answersPlaceReview(): bool
    {
        return $this->has('place_decisions');
    }

    /** @return list<PlaceDecision> */
    public function placeDecisions(): array
    {
        return array_values(array_map(
            static fn (array $row): PlaceDecision => PlaceDecision::fromArray($row),
            (array) ($this->validated('place_decisions') ?? [])
        ));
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

    /** @return list<int> */
    public function includedBatchIds(): array
    {
        return array_values(array_map('intval', (array) ($this->validated('include_batch_ids') ?? [])));
    }
}
