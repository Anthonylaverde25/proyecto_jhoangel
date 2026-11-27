<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateAssistantConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('title') && is_string($this->input('title'))) {
            $this->merge(['title' => trim($this->input('title'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'min:1', 'max:160'],
            'archived' => ['sometimes', 'required', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (!$this->has('title') && !$this->has('archived')) {
                $validator->errors()->add('conversation', 'Debés enviar al menos un campo para actualizar (title o archived).');
            }

            if ((int) $this->header('X-Company-ID') <= 0) {
                $validator->errors()->add('company', 'Falta la compañía activa (X-Company-ID).');
            }
        });
    }
}
