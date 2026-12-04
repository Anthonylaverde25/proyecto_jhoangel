<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * A moment of the calf's life whose weight is capital: the birth and the weaning weight measure the
 * cow, the bull and every replacement decision. Each has its own scale of how late the weight may
 * still be taken (see MilestoneWeighingWindow).
 */
enum WeighingMilestone: string
{
    case BIRTH = 'BIRTH';
    case WEANING = 'WEANING';

    public function label(): string
    {
        return match ($this) {
            self::BIRTH => 'Nacimiento',
            self::WEANING => 'Destete',
        };
    }

    /** The weight it gives: "peso al nacer", "peso al destete". */
    public function weightLabel(): string
    {
        return match ($this) {
            self::BIRTH => 'peso al nacer',
            self::WEANING => 'peso de destete',
        };
    }

    /** The weighing type a weight taken within the scale is recorded with. */
    public function weighingType(): WeighingTypeCode
    {
        return match ($this) {
            self::BIRTH => WeighingTypeCode::BIRTH,
            self::WEANING => WeighingTypeCode::WEANING,
        };
    }
}
