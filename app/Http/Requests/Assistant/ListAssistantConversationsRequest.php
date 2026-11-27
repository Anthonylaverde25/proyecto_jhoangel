<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ListAssistantConversationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('archived')) {
            $raw = $this->input('archived');
            if ($raw === 'true') {
                $this->merge(['archived' => true]);
            } elseif ($raw === 'false') {
                $this->merge(['archived' => false]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'archived' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:160'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ((int) $this->header('X-Company-ID') <= 0) {
                $validator->errors()->add('company', 'Falta la compañía activa (X-Company-ID).');
            }
        });
    }

    public function archived(): bool
    {
        return filter_var($this->validated('archived', false), FILTER_VALIDATE_BOOLEAN);
    }

    public function limit(): int
    {
        return (int) ($this->validated('limit') ?? 50);
    }

    public function search(): ?string
    {
        $search = $this->validated('search');

        return is_string($search) && trim($search) !== '' ? trim($search) : null;
    }
}
