<?php

declare(strict_types=1);

namespace App\Http\Requests\WeighingOrders;

/**
 * A paddock weighing from an AI channel: the same body as the screen's, plus `dry_run`, the review
 * shown to the user before they say yes.
 */
class AiPaddockWeighingRequest extends RegisterPaddockWeighingRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [...parent::rules(), 'dry_run' => ['sometimes', 'boolean']];
    }

    public function dryRun(): bool
    {
        return $this->boolean('dry_run');
    }
}
