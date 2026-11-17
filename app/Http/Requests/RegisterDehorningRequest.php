<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Core\Enums\DehorningMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterDehorningRequest extends FormRequest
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
            'dehorned_on' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['nullable', Rule::enum(DehorningMethod::class)],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.caravan_id' => ['required', 'integer', 'distinct'],
        ];
    }
}
