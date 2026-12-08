<?php

declare(strict_types=1);

namespace App\Http\Requests\Task;

use App\Core\Interfaces\ICompanyContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RecordTaskWhatsAppNotificationRequest extends FormRequest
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
        $companyId = (int) app(ICompanyContext::class)->getCompanyId();

        return [
            'employee_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('company_id', $companyId)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'employee_id.required' => 'Indicá a qué empleado se le notificó la tarea.',
            'employee_id.exists' => 'El empleado seleccionado no pertenece a esta empresa.',
        ];
    }
}
