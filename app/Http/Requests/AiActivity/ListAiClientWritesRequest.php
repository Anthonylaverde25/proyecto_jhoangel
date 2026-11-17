<?php

declare(strict_types=1);

namespace App\Http\Requests\AiActivity;

use App\Core\Enums\AiChannel;
use App\Core\Enums\AiWriteAction;
use App\Core\ValueObjects\AiClientWriteFilter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListAiClientWritesRequest extends FormRequest
{
    private const DEFAULT_PER_PAGE = 50;
    private const MAX_PER_PAGE = 200;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'channel' => ['nullable', 'string', Rule::in(array_column(AiChannel::cases(), 'value'))],
            'action' => ['nullable', 'string', Rule::in(array_column(AiWriteAction::cases(), 'value'))],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
        ];
    }

    public function toFilter(int $companyId): AiClientWriteFilter
    {
        $channel = $this->validated('channel');
        $action = $this->validated('action');
        $search = $this->validated('search');

        return new AiClientWriteFilter(
            companyId: $companyId,
            channel: $channel !== null ? AiChannel::from((string) $channel) : null,
            action: $action !== null ? AiWriteAction::from((string) $action) : null,
            userId: $this->validated('user_id') !== null ? (int) $this->validated('user_id') : null,
            from: $this->validated('from'),
            to: $this->validated('to'),
            search: $search !== null ? trim((string) $search) : null,
            page: (int) ($this->validated('page') ?? 1),
            perPage: (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE),
        );
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'channel.in' => 'El canal debe ser asistente, MCP o WhatsApp.',
            'action.in' => 'La acción no existe.',
            'to.after_or_equal' => 'La fecha "hasta" no puede ser anterior a "desde".',
        ];
    }
}
