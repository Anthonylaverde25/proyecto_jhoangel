<?php

declare(strict_types=1);

namespace App\Http\Requests\EntryOrders;

use App\Core\Interfaces\ICompanyContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CloseIncompleteEntryOrderRequest extends FormRequest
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
        $companyId = app(ICompanyContext::class)->getCompanyId();

        return [
            'reason' => 'required|string|max:1000',
            'completed_by_employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('company_id', $companyId)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'Indicá el motivo.',
            'completed_by_employee_id.exists' => 'El operario seleccionado no pertenece a esta empresa.',
        ];
    }
}
