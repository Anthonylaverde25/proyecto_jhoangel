<?php

declare(strict_types=1);

namespace App\Http\Requests\WeighingOrders;

/**
 * A batch weighing from an AI channel: the same body as the screen's, with the batch in the route,
 * plus `dry_run`, the review shown to the user before they say yes.
 */
class AiBatchWeighingRequest extends RegisterBatchWeighingRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['batch_id']);

        return [...$rules, 'dry_run' => ['sometimes', 'boolean']];
    }

    public function dryRun(): bool
    {
        return $this->boolean('dry_run');
    }
}
