<?php

declare(strict_types=1);

namespace App\Http\Requests\EntryOrders;

use App\Application\DTOs\EntryOrders\ReceiveDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Registers caravans of animals already received by count on a DTE from an AI client (assistant,
 * MCP, WhatsApp). Sex, category and breed are resolved by EntryOrderReceptionService, which checks
 * duplicates, catalog breeds and weight bounds.
 */
final class IdentifyEntryOrderCaravansByAiRequest extends FormRequest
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
            'animals' => 'required|array|min:1|max:50',
            'animals.*.caravana' => 'required|string|max:30',
            'animals.*.batch_id' => 'nullable|integer',
            'animals.*.to_transit' => 'nullable|boolean',
            'animals.*.sex' => 'nullable|string|max:1',
            'animals.*.breed_position' => 'nullable|integer|min:1|max:10',
            'animals.*.category_position' => 'nullable|integer|min:1|max:10',
            'animals.*.breed_text' => 'nullable|string|max:40',
            'animals.*.color_text' => 'nullable|string|max:40',
            'animals.*.category_text' => 'nullable|string|max:40',
            'animals.*.weight' => 'nullable|numeric|gt:0|max:2000',
            'animals.*.weight_is_average' => 'nullable|boolean',
            'animals.*.body_condition' => 'nullable|numeric',
            'animals.*.arrival_findings' => 'nullable|array|max:3',
            'animals.*.arrival_findings.*' => 'string|in:EYE,EAR,LIMB',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...ReceiveEntryOrderRequest::animalMessages(),
            'animals.*.arrival_findings.*.in' => 'Las lesiones al arribo son ojo (EYE), oreja (EAR) o aplomo (LIMB).',
        ];
    }

    /**
     * Builds the reception DTO without received_head_count so EntryOrderReceptionService runs in
     * identifying mode (keeping the real arrival date on each caravan).
     */
    public function toDto(): ReceiveDTO
    {
        return ReceiveDTO::fromArray([
            ...$this->validated(),
            'received_at' => now()->toDateString(),
            'method' => 'MANUAL',
        ]);
    }
}
