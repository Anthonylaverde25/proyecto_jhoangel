<?php

declare(strict_types=1);

namespace App\Http\Requests\EntryOrders;

use App\Core\Enums\BatchNameMode;
use App\Core\Enums\SexComposition;
use App\Core\Enums\TroopCondition;
use App\Core\Interfaces\ICompanyContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The troop of an entry order as the "Nueva orden de ingreso" form sends it. Shape only: the rules
 * between fields live in EntryTroop and the ones against the catalogues in EntryOrderValidator, so
 * the paper and the screen are held to the same rules.
 *
 * A draft only needs its origin; the troop is required when the purchase is confirmed.
 */
final class StoreEntryOrderRequest extends FormRequest
{
    /** Required to confirm the purchase; a draft may leave it out. "Registrar ingreso" turns it into "required". */
    public const WHEN_CONFIRMED = 'required_if_accepted:confirm';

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
            'confirm' => 'sometimes|boolean',
            // Provider and origin farm of the order's own company (the database enforces it too).
            'provider_id' => ['required', 'integer', Rule::exists('partners', 'id')->where('company_id', $this->companyId())],
            'farm_id' => ['required', 'integer', Rule::exists('farms', 'id')->where('company_id', $this->companyId())],
            'auction_number' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
            'batch_name_mode' => ['required', Rule::enum(BatchNameMode::class)],
            'batch_name' => 'nullable|string|max:255',
            // One line per category bought, with its head; the order's head is their sum.
            'categories' => [self::WHEN_CONFIRMED, 'array', 'max:10'],
            'categories.*.category_id' => 'required|integer|exists:animal_categories,id',
            'categories.*.head_count' => 'nullable|integer|min:1|max:100000',
            'sex_composition' => [self::WHEN_CONFIRMED, 'nullable', Rule::enum(SexComposition::class)],
            'male_count' => 'nullable|integer|min:0',
            'female_count' => 'nullable|integer|min:0',
            // Optional: no longer asked on screen; a scanned ING-02 sheet still sends them.
            'condition' => ['nullable', Rule::enum(TroopCondition::class)],
            'age_min_months' => 'nullable|integer|min:0|max:255',
            'age_max_months' => 'nullable|integer|min:0|max:255',
            'knows_to_eat' => 'nullable|boolean',
            'tick_vaccinated' => 'nullable|boolean',
            'shrink_percent' => 'nullable|numeric|min:0|max:99.99',
            'estimated_weight' => [self::WHEN_CONFIRMED, 'nullable', 'numeric', 'gt:0', 'max:2000'],
            'min_weight' => 'nullable|numeric|gt:0|max:2000',
            'max_weight' => 'nullable|numeric|gt:0|max:2000',
            'purchase_date' => 'required|date|before_or_equal:today',
            'employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('company_id', $this->companyId())],
            'responsable' => 'nullable|string|max:255',
            'observations' => 'nullable|string|max:2000',
            'breeds' => [self::WHEN_CONFIRMED, 'array', 'max:10'],
            'breeds.*.breed_id' => 'required|integer|exists:breeds,id',
            'breeds.*.color_id' => 'nullable|integer|exists:colors,id',
            // The category line the breed belongs to; empty, the whole troop.
            'breeds.*.category_position' => 'nullable|integer|min:1|max:10',
            // Head of its line of this breed, optional; the sum is checked by the domain.
            'breeds.*.head_count' => 'nullable|integer|min:1|max:100000',
            // Of a category of both sexes (Ternero): how many of this breed are males and females.
            'breeds.*.male_count' => 'nullable|integer|min:0|max:100000',
            'breeds.*.female_count' => 'nullable|integer|min:0|max:100000',
            ...self::destinationRules(),
        ];
    }

    /**
     * Where the animals go, by category line (its position, 1, 2, 3…), optionally by breed (its
     * position) and by sex (ALL for the whole group, M or H). Whether the batch is own and active,
     * and whether the line can be split by breed or sex, is checked by the domain.
     *
     * @return array<string, mixed>
     */
    public static function destinationRules(): array
    {
        return [
            'destinations' => 'nullable|array|max:60',
            'destinations.*.category_position' => 'required|integer|min:1|max:10',
            'destinations.*.breed_position' => 'nullable|integer|min:1|max:10',
            'destinations.*.sex_scope' => 'required|string|in:ALL,M,H',
            'destinations.*.destination_batch_id' => 'required|integer|exists:batches,id',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'provider_id.required' => 'Elegí el proveedor.',
            'farm_id.required' => 'Elegí el establecimiento de origen.',
            'auction_number.regex' => 'La terminación de subasta lleva sólo letras y números.',
            'batch_name.required_if' => 'Escribí el nombre del lote.',
            'categories.required' => 'Declará al menos una categoría con sus cabezas.',
            'categories.min' => 'Declará al menos una categoría con sus cabezas.',
            'categories.*.category_id.required' => 'Elegí la categoría de cada renglón.',
            'categories.*.head_count.min' => 'Cada categoría lleva al menos una cabeza.',
            'sex_composition.required' => 'Indicá si la tropa es de machos, hembras o ambos.',
            'shrink_percent.max' => 'El desbaste es un porcentaje menor a 100.',
            'estimated_weight.required' => 'Indicá el peso aproximado.',
            'estimated_weight.gt' => 'El peso aproximado tiene que ser mayor a cero.',
            'purchase_date.required' => 'Indicá la fecha de compra.',
            'purchase_date.before_or_equal' => 'La fecha de compra no puede ser futura.',
            'employee_id.exists' => 'El responsable no es un empleado de esta empresa.',
            'breeds.required' => 'Declará al menos una raza.',
            'breeds.min' => 'Declará al menos una raza.',
            'breeds.*.breed_id.required' => 'Elegí la raza de cada renglón.',
            'categories.required_if_accepted' => 'Declará al menos una categoría con sus cabezas.',
            'sex_composition.required_if_accepted' => 'Indicá si la tropa es de machos, hembras o ambos.',
            'estimated_weight.required_if_accepted' => 'Indicá el peso aproximado.',
            'breeds.required_if_accepted' => 'Declará al menos una raza.',
            'destinations.*.destination_batch_id.exists' => 'El lote de destino no existe.',
            'destinations.*.sex_scope.in' => 'El destino es para toda la categoría (ALL), los machos (M) o las hembras (H).',
        ];
    }

    private function companyId(): ?int
    {
        return app(ICompanyContext::class)->getCompanyId();
    }
}
