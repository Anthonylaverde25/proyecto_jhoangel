<?php

declare(strict_types=1);

namespace App\Http\Requests\Task;

use App\Core\Entities\TaskEntity;
use App\Core\Enums\TaskStatus;
use App\Core\Enums\TaskUrgency;
use App\Core\Interfaces\ICompanyContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Partial edit of a task: only the fields sent change. `provider_ids` replaces the whole list.
 */
class UpdateTaskRequest extends FormRequest
{
    private const EDITABLE = ['description', 'urgency', 'status', 'provider_ids', 'employee_id', 'scheduled_for'];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $companyId = (int) app(ICompanyContext::class)->getCompanyId();

        return [
            'description' => ['sometimes', 'required', 'string', 'min:3', 'max:' . TaskEntity::MAX_DESCRIPTION_LENGTH],
            'urgency' => ['sometimes', 'required', 'string', Rule::in(TaskUrgency::codes())],
            'status' => ['sometimes', 'required', 'string', Rule::in(TaskStatus::codes())],
            'employee_id' => ['sometimes', 'nullable', 'integer', Rule::exists('employees', 'id')->where('company_id', $companyId)],
            'scheduled_for' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'provider_ids' => ['sometimes', 'present', 'array', 'max:' . TaskEntity::MAX_PROVIDERS],
            'provider_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('partners', 'id')->where('company_id', $companyId),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (!$this->hasAny(self::EDITABLE)) {
                    $validator->errors()->add('task', 'Indicá qué cambiar de la tarea: texto, urgencia, estado, proveedores, responsable o fecha.');
                }
            },
        ];
    }

    public function description(): ?string
    {
        return $this->has('description') ? (string) $this->validated('description') : null;
    }

    public function urgency(): ?TaskUrgency
    {
        return $this->has('urgency') ? TaskUrgency::from((string) $this->validated('urgency')) : null;
    }

    public function status(): ?TaskStatus
    {
        return $this->has('status') ? TaskStatus::from((string) $this->validated('status')) : null;
    }

    /** Whether the assignee is being changed (to an employee, or to nobody with null). */
    public function changesAssignee(): bool
    {
        return $this->has('employee_id');
    }

    public function employeeId(): ?int
    {
        $id = $this->validated('employee_id');

        return $id !== null ? (int) $id : null;
    }

    /** Whether the scheduled day is being changed (to a day, or to none with null). */
    public function changesSchedule(): bool
    {
        return $this->has('scheduled_for');
    }

    public function scheduledFor(): ?\DateTimeImmutable
    {
        $day = $this->validated('scheduled_for');

        return $day !== null ? new \DateTimeImmutable((string) $day) : null;
    }

    /** @return list<int>|null null when the providers are not being changed */
    public function providerIds(): ?array
    {
        if (!$this->has('provider_ids')) {
            return null;
        }

        return array_values(array_map('intval', (array) ($this->validated('provider_ids') ?? [])));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'employee_id.exists' => 'El responsable no es un empleado de esta empresa.',
            'scheduled_for.date_format' => 'La fecha programada no es válida.',
            'description.min' => 'La tarea debe tener al menos 3 caracteres.',
            'description.max' => 'La tarea no puede superar los ' . TaskEntity::MAX_DESCRIPTION_LENGTH . ' caracteres.',
            'urgency.in' => 'La urgencia debe ser no urgente, urgente o muy urgente.',
            'status.in' => 'El estado debe ser pendiente o terminada.',
            'provider_ids.max' => 'Una tarea puede tener como máximo ' . TaskEntity::MAX_PROVIDERS . ' proveedores.',
            'provider_ids.*.distinct' => 'Un proveedor está repetido en la tarea.',
            'provider_ids.*.exists' => 'Uno de los proveedores no existe en esta empresa.',
            'provider_ids.*.integer' => 'Los proveedores se indican por su id.',
        ];
    }
}
