<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DehorningCandidateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $ageMonths = null;
        if (!empty($this['birth_date'])) {
            try {
                $birth = new \DateTime($this['birth_date']);
                $now = new \DateTime();
                $diff = $now->diff($birth);
                $ageMonths = ($diff->y * 12) + $diff->m;
            } catch (\Throwable) {
                $ageMonths = null;
            }
        }

        return [
            'id'                      => $this['id'],
            'identification'          => $this['caravan_number'] ?? $this['tag_number'],
            'caravan_number'          => $this['caravan_number'],
            'tag_number'              => $this['tag_number'],
            'visual_tag'              => $this['tag_number'],
            'category_id'             => $this['category_id'],
            'category_code'           => $this['category_code'],
            'category_name'           => $this['category_name'],
            'birth_date'              => $this['birth_date'],
            'age_months'              => $ageMonths,
            'is_nursing'              => $this['is_nursing'],
            'castration_status'       => $this['castration_status'],
            'castration_status_label' => $this['castration_status_label'],
            'preselected'             => true,
        ];
    }
}
