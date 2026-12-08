<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\BatchEntity;
use App\Core\Entities\CaravanEntity;
use App\Core\Exceptions\BatchDoesNotTakeCategoryException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Services\BatchCategoryFit;

/**
 * The door of a batch: an animal only enters a batch whose type receives its category, subcategory
 * and sex (BatchCategoryFit). Checked by every path that moves animals as they are (the movers,
 * the quick transfer, the assignment of a purchase, the card). Orders that change the category at
 * the chute check the category the animal WILL have (transfer and weaning roster builders).
 *
 * Births are not entries: a calf is born where its mother is, and a category that changes inside
 * a batch is reported as out of its batch type, never refused.
 */
final class BatchEntryGuard
{
    /** Tag sample per kind of animal, so a whole batch refused still reads in one line. */
    private const TAGS_SHOWN = 3;

    private ?BatchCategoryFit $fit = null;

    public function __construct(
        private readonly IBatchTypeRepository $batchTypeRepository,
        private readonly IAnimalCategoryRepository $categoryRepository
    ) {
    }

    public function fit(): BatchCategoryFit
    {
        return $this->fit ??= new BatchCategoryFit($this->batchTypeRepository->findAllActiveWithAcceptedCategories());
    }

    /**
     * Why each animal cannot enter the batch, by caravan id; empty when all of them can.
     *
     * @param iterable<CaravanEntity> $caravans as they are before moving
     * @param bool $skipResident an animal already in the batch does not enter it again; false when
     *                           the caravans already carry the target batch (a card being saved)
     * @return array<int, string> caravan id => "TAG: reason"
     */
    public function refusals(iterable $caravans, BatchEntity $target, bool $skipResident = true): array
    {
        $typeId = $target->getBatchTypeId();
        $fit = $this->fit();

        if (!$fit->isRestricted($typeId)) {
            return [];
        }

        $namer = new CategoryPairNamer($this->categoryRepository);
        $refused = [];

        foreach ($caravans as $caravan) {
            if (($skipResident && $caravan->getBatchId() === $target->getId()) || $fit->acceptsCaravan($typeId, $caravan)) {
                continue;
            }

            $refused[(int) ($caravan->getId() ?? 0)] = "{$caravan->label()}: es "
                . $namer->name((int) $caravan->getCategoryId(), $caravan->getSubcategoryId(), $caravan->getSex());
        }

        return $refused;
    }

    /**
     * @param iterable<CaravanEntity> $caravans
     *
     * @throws BatchDoesNotTakeCategoryException
     */
    public function assertEnters(iterable $caravans, BatchEntity $target, bool $skipResident = true): void
    {
        $refused = $this->refusals($caravans, $target, $skipResident);

        if ($refused === []) {
            return;
        }

        $typeName = $this->fit()->typeName($target->getBatchTypeId());
        $message = "El lote '{$target->getName()}' es de {$typeName} y no recibe estos animales: "
            . self::byCategory($refused)
            . '. Elegí otro lote o creá uno del tipo que corresponde.';

        throw new BatchDoesNotTakeCategoryException($message, $refused);
    }

    /**
     * "RX-1 es Novillo; 16 son Vaquillona / Vaquillona de Reposición (RX-2, RX-3, RX-4 y 13 más)".
     *
     * @param array<int, string> $refused caravan id => "TAG: es Category"
     */
    private static function byCategory(array $refused): string
    {
        $tagsByCategory = [];

        foreach ($refused as $line) {
            [$tag, $category] = explode(': es ', $line, 2) + [1 => ''];
            $tagsByCategory[$category][] = $tag;
        }

        $parts = [];

        foreach ($tagsByCategory as $category => $tags) {
            if (count($tags) === 1) {
                $parts[] = "{$tags[0]} es {$category}";
                continue;
            }

            $shown = implode(', ', array_slice($tags, 0, self::TAGS_SHOWN));
            $rest = count($tags) - self::TAGS_SHOWN;
            $parts[] = count($tags) . " son {$category} ({$shown}" . ($rest > 0 ? " y {$rest} más" : '') . ')';
        }

        return implode('; ', $parts);
    }
}
