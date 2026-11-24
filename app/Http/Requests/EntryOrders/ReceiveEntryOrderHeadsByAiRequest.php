<?php

declare(strict_types=1);

namespace App\Http\Requests\EntryOrders;

use App\Application\DTOs\EntryOrders\ReceiveDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Recibir" from an AI client (assistant, MCP, WhatsApp): the head of one DTE that arrived, by
 * count and without caravans, and how many went to each batch. It never changes the order's plan:
 * what the person decided applies to these head only. Head sent elsewhere than a plan of several
 * batches are declared as deviations, with the reason the person gave.
 */
final class ReceiveEntryOrderHeadsByAiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'dte_id' => 'required|integer',
            // Today unless the person said another day.
            'received_at' => 'nullable|date|before_or_equal:today',
            'received_head_count' => 'required|integer|min:0|max:5000',
            'heads_by_batch' => 'nullable|array|max:20',
            // Without batch_id: the transit batch, which the reception may create.
            'heads_by_batch.*.batch_id' => 'nullable|integer',
            'heads_by_batch.*.head_count' => 'required|integer|min:0|max:5000',
            // Why head are missing or over the DTE.
            'reason' => 'nullable|string|max:1000',
            'destination_reason' => 'nullable|string|max:255',
            'declared_deviations' => 'nullable|array|max:60',
            'declared_deviations.*.planned_batch_id' => 'required|integer',
            'declared_deviations.*.actual_batch_id' => 'nullable|integer',
            'declared_deviations.*.head_count' => 'required|integer|min:1|max:5000',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'received_at.before_or_equal' => 'La fecha de recepción no puede ser futura.',
        ];
    }

    /** The same reception the screen sends with "Recibir": by count, no caravans, no new plan. */
    public function toDto(): ReceiveDTO
    {
        return ReceiveDTO::fromArray([
            ...$this->validated(),
            'received_at' => $this->validated('received_at') ?? now()->toDateString(),
            'method' => 'MANUAL',
            'animals' => [],
        ]);
    }
}
