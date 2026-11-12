<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\BirthHistoryEntity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read BirthHistoryEntity $resource
 */
class BirthHistoryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'gestation_id'          => $this->resource->getGestationId(),
            'mother_id'             => $this->resource->getMotherId(),
            'mother_identification' => $this->resource->getMotherIdentification(),
            'birth_date'            => $this->resource->getBirthDate(),
            'notes'                 => $this->resource->getNotes(),
            'calf_id'               => $this->resource->getCalfId(),
            'calf_identification'   => $this->resource->getCalfIdentification(),
            'calf_label'            => $this->resource->getCalfLabel(),
            'calf_is_tagged'        => $this->resource->getCalfIdentification() !== null,
            'calf_death_date'       => $this->resource->getCalfDeathDate(),
            'is_nursing'            => $this->resource->isNursing(),
            'calf_sex'              => $this->resource->getCalfSex(),
            'calf_batch_name'       => $this->resource->getCalfBatchName(),
            'calf_batch_id'         => $this->resource->getCalfBatchId(),
            'calf_category_id'      => $this->resource->getCalfCategoryId(),
            'calf_subcategory_id'   => $this->resource->getCalfSubcategoryId(),
            'calf_is_castrated'     => $this->resource->isCalfCastrated(),
            'mother_batch_id'       => $this->resource->getMotherBatchId(),
            'mother_batch_name'     => $this->resource->getMotherBatchName(),
            // A calf pending in an open order cannot be ordered or weaned by another one.
            'open_order_code'       => $this->resource->getOpenOrderCode(),
            // The last weight after birth; null when the calf was only weighed at birth.
            'calf_weight'           => $this->resource->getCalfWeight(),
            'calf_weighing_date'    => $this->resource->getCalfWeighingDate(),
        ];
    }
}
