<?php

declare(strict_types=1);

namespace App\Http\Requests\BirthOrders;

use Illuminate\Foundation\Http\FormRequest;

/** The calving of the company or of one batch; calvings counted between `from` and `to` (default: the last 6 months). */
class CalvingProgressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'batch_id' => 'nullable|integer|min:1',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ];
    }

    public function batchId(): ?int
    {
        $id = $this->validated('batch_id');

        return $id !== null ? (int) $id : null;
    }

    public function from(): string
    {
        return (string) ($this->validated('from') ?? (new \DateTimeImmutable('today'))->modify('-6 months')->format('Y-m-d'));
    }

    public function to(): string
    {
        return (string) ($this->validated('to') ?? (new \DateTimeImmutable('today'))->format('Y-m-d'));
    }
}
