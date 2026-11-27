<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class SendAssistantMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('message') && is_string($this->input('message'))) {
            $this->merge(['message' => trim($this->input('message'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'min:1', 'max:4000'],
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

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'message.required' => 'Falta la pregunta.',
            'message.min' => 'Falta la pregunta.',
            'message.max' => 'El mensaje no puede superar los 4000 caracteres.',
        ];
    }
}
