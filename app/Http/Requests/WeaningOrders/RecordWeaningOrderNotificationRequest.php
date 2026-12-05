<?php

declare(strict_types=1);

namespace App\Http\Requests\WeaningOrders;

use Illuminate\Foundation\Http\FormRequest;

final class RecordWeaningOrderNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
