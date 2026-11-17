<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Enums\DehorningMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DehorningResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $method = $this['method'] ?? null;
        $methodLabel = null;
        if ($method !== null) {
            $methodEnum = DehorningMethod::tryFrom($method);
            $methodLabel = $methodEnum?->label();
        }

        return [
            'id'            => $this['id'],
            'caravan_id'    => $this['caravan_id'],
            'dehorned_on'   => $this['dehorned_on'],
            'method'        => $method,
            'method_label'  => $methodLabel,
            'notes'         => $this['notes'] ?? null,
            'category_id'   => $this['category_id'] ?? null,
            'category_code' => $this['category_code'] ?? null,
            'category_name' => $this['category_name'] ?? null,
            'voided_at'     => $this['voided_at'] ?? null,
            'void_reason'   => $this['void_reason'] ?? null,
        ];
    }
}
