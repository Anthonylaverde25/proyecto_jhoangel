<?php

declare(strict_types=1);

namespace App\Http\Requests\Assistant;

use Illuminate\Foundation\Http\FormRequest;

final class TranscribeDictationRequest extends FormRequest
{
    private const MAX_KILOBYTES = 16 * 1024;

    public function authorize(): bool
    {
        return true;
    }

    /** The format is checked by ai-agent: browsers' audio-only WebM is sniffed as video here. @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'audio' => ['required', 'file', 'max:' . self::MAX_KILOBYTES],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'audio.required' => 'Falta el audio.',
            'audio.file' => 'Falta el audio.',
            'audio.max' => 'El audio es demasiado largo.',
        ];
    }
}
