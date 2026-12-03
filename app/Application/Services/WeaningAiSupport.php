<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\UseCases\Caravans\ListBirthHistoryUseCase;
use App\Core\Entities\BirthHistoryEntity;
use App\Core\Entities\WeaningOrderEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Exceptions\Dest01ValidationException;
use App\Core\Exceptions\DomainException;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IWeaningOrderRepository;
use App\Core\Services\CaravanTagMatcher;
use App\Core\Services\CategoryTransitionPolicy;
use App\Core\ValueObjects\CaravanTagMatch;

/**
 * What the weaning writes of an AI client share: calves told by their tag as said, the category a
 * calf takes told by its name, and the refusals of the weaning use cases turned into doubts about
 * the calf the user named. It adds no rule: the use cases decide, this only translates words.
 */
final class WeaningAiSupport
{
    public const NOT_FOUND = 'NOT_FOUND';
    public const AMBIGUOUS = 'AMBIGUOUS';
    public const NUMBER_TO_CONFIRM = 'NUMBER_TO_CONFIRM';
    public const DUPLICATE = 'DUPLICATE';
    public const CATEGORY_UNKNOWN = 'CATEGORY_UNKNOWN';
    public const REJECTED = 'REJECTED';
    public const ALREADY_WEANED = 'ALREADY_WEANED';

    public function __construct(
        private readonly ListBirthHistoryUseCase $births,
        private readonly IAnimalCategoryRepository $categories,
        private readonly IWeaningOrderRepository $orders,
        private readonly CategoryTransitionPolicy $transitions = new CategoryTransitionPolicy(),
    ) {
    }

    /** @var list<array<string, mixed>>|null weaned calves, read once per request and only when needed */
    private ?array $weaned = null;

    /**
     * Every calf still at foot with its tag: the only calves a weaning may take.
     *
     * @return list<array{caravan_id: int, identification: string, batch_id: ?int, batch_name: ?string, sex: ?string, is_castrated: bool, category_id: ?int, subcategory_id: ?int, open_order_code: ?string, mother_identification: string}>
     */
    public function calvesAtFoot(): array
    {
        $calves = array_filter(
            ($this->births)(),
            static fn (BirthHistoryEntity $b): bool => $b->isNursing() && $b->getCalfIdentification() !== null && $b->getCalfDeathDate() === null
        );

        return array_values(array_map(static fn (BirthHistoryEntity $b): array => [
            'caravan_id' => $b->getCalfId(),
            'identification' => (string) $b->getCalfIdentification(),
            'batch_id' => $b->getCalfBatchId(),
            'batch_name' => $b->getCalfBatchName(),
            'sex' => $b->getCalfSex(),
            'is_castrated' => $b->isCalfCastrated(),
            'category_id' => $b->getCalfCategoryId(),
            'subcategory_id' => $b->getCalfSubcategoryId(),
            'open_order_code' => $b->getOpenOrderCode(),
            'mother_identification' => $b->getMotherIdentification(),
        ], $calves));
    }

    /**
     * The calf a tag said names among `$candidates`, or the doubt to ask. A tag recognised only by
     * its number is a suggestion: it records nothing until the user confirms the full tag.
     *
     * @template T of array{identification: string}
     * @param list<T> $candidates
     * @return array{candidate: ?T, match: ?string, problem: ?array<string, mixed>}
     */
    public function matchCalf(string $said, array $candidates, bool $dryRun, string $notFoundMessage, int $companyId): array
    {
        $match = CaravanTagMatcher::match($said, $candidates);

        if (!$match->isFound() && $match->kind !== CaravanTagMatch::AMBIGUOUS && ($weaned = $this->alreadyWeaned($said, $companyId)) !== null) {
            return ['candidate' => null, 'match' => null, 'problem' => $weaned];
        }

        if (!$match->isFound()) {
            return ['candidate' => null, 'match' => null, 'problem' => $match->kind === CaravanTagMatch::AMBIGUOUS
                ? self::problem($said, self::AMBIGUOUS, sprintf('«%s» coincide con varias crías: %s. ¿Cuál es?', $said, self::tags($match->options)), $match->options)
                : self::problem($said, self::NOT_FOUND, $notFoundMessage . ($match->options !== [] ? ' ¿Quisiste decir ' . self::tags($match->options) . '?' : ''), $match->options)];
        }

        if ($match->kind === CaravanTagMatch::NUMBER && !$dryRun) {
            return ['candidate' => null, 'match' => null, 'problem' => self::problem(
                $said,
                self::NUMBER_TO_CONFIRM,
                sprintf('«%s» sería %s: confirmalo con el usuario y mandá la caravana completa.', $said, $match->match['identification']),
                [$match->match]
            )];
        }

        return ['candidate' => $match->match, 'match' => $match->kind, 'problem' => null];
    }

    /**
     * A tag that names no calf to wean but one already weaned: say when, with which order and where
     * it is, so the user knows there is nothing to do with it (or that they meant another calf).
     *
     * @return array<string, mixed>|null
     */
    private function alreadyWeaned(string $said, int $companyId): ?array
    {
        $this->weaned ??= $this->orders->weanedCalves($companyId);
        $match = CaravanTagMatcher::match($said, $this->weaned);
        $calves = $match->isFound() ? [$match->match] : ($match->kind === CaravanTagMatch::AMBIGUOUS ? $match->options : []);
        if ($calves === []) {
            return null;
        }

        $told = implode('; ', array_map(static function (array $calf): string {
            $when = $calf['weaned_on'] !== null ? ' el ' . date('d/m/Y', (int) strtotime($calf['weaned_on'])) : '';
            $with = $calf['order_code'] !== null ? " con la orden {$calf['order_code']}" : '';
            $where = $calf['batch_name'] !== null ? ", está en {$calf['batch_name']}" : '';

            return "{$calf['identification']} ya se destetó{$when}{$with}{$where}";
        }, $calves));

        return self::problem(
            $said,
            self::ALREADY_WEANED,
            count($calves) === 1
                ? "{$told}: no se incluye."
                : "«{$said}» no es una cría al pie; puede ser una ya destetada: {$told}. No se incluye.",
            $calves
        );
    }

    /**
     * The category (and subcategory) a calf of this sex and castration takes at weaning, told by its
     * name ("torito", "vaquillona reposición"), or the doubt that lists the ones it may take.
     *
     * @return array{pair: ?array{0: int, 1: ?int}, name: ?string, problem: ?array<string, mixed>}
     */
    public function categoryFor(string $said, string $text, ?string $sex, bool $isCastrated): array
    {
        $options = $this->weaningOptions($sex, $isCastrated);
        $wanted = self::normalize($text);
        $found = array_values(array_filter($options, static fn (array $o): bool => in_array($wanted, $o['keys'], true)));
        if ($found === [] && $wanted !== '') {
            // Said short ("vaquillona reposición" for "Vaquillona de Reposición"): every word said is in its name.
            $words = explode(' ', $wanted);
            $found = array_values(array_filter($options, static fn (array $o): bool => array_diff($words, explode(' ', $o['keys'][0])) === []));
        }

        if (count($found) === 1) {
            return ['pair' => $found[0]['pair'], 'name' => $found[0]['name'], 'problem' => null];
        }

        $names = implode(', ', array_column($options, 'name'));

        return ['pair' => null, 'name' => null, 'problem' => self::problem(
            $said,
            self::CATEGORY_UNKNOWN,
            "«{$text}» no es una categoría que {$said} pueda tomar al destetarse. Puede quedar como está o pasar a: {$names}."
        )];
    }

    /** A category and subcategory pair as people read it. */
    public function pairName(?int $categoryId, ?int $subcategoryId): ?string
    {
        if ($categoryId === null) {
            return null;
        }

        $category = $this->categories->findById($categoryId);
        if ($category === null) {
            return null;
        }

        foreach ($category->getSubcategories() as $sub) {
            if ($sub->getId() === $subcategoryId) {
                return $category->getName() . ' / ' . $sub->getName();
            }
        }

        return $category->getName();
    }

    /**
     * One weaning order as the AI tells it: its activity and where its calves go. The code only when
     * it was recorded: a check is rolled back and its code would be given to the next order.
     *
     * @param list<int>|null $onlyCaravanIds the calves of this weaning, when it takes only some of the order
     * @return array{code: ?string, activity: ?string, head_count: int, destinations: list<array{batch: string, new: bool, head_count: int}>}
     */
    public static function orderSummary(WeaningOrderEntity $order, bool $recorded, ?array $onlyCaravanIds = null): array
    {
        $animals = array_values(array_filter(
            $order->getAnimals(),
            static fn ($a): bool => $onlyCaravanIds === null || in_array($a->getCaravanId(), $onlyCaravanIds, true)
        ));

        $destinations = [];
        foreach ($order->getDestinations() as $destination) {
            $count = count(array_filter($animals, static fn ($a): bool => $a->getDestinationKey() === $destination->getKey()));
            if ($count === 0) {
                continue;
            }

            $destinations[] = [
                'batch' => $destination->staysInPlace()
                    ? 'Quedan en su lote'
                    : (string) ($destination->getResolvedBatchName() ?? $destination->getTargetBatchName() ?? $destination->getNewBatchName() ?? $destination->getLabel()),
                'new' => $destination->isNewBatch(),
                'head_count' => $count,
            ];
        }

        return [
            'code' => $recorded ? $order->getCode() : null,
            'activity' => $order->getDestinationActivityName(),
            'head_count' => count($animals),
            'destinations' => $destinations,
        ];
    }

    /**
     * A refusal of the weaning use cases as doubts about the calves the user named: each calf the
     * refusal names goes back with the words the user used for it; the rest is about the weaning.
     *
     * @param array<string, string> $saidByTag what the user said, by the calf's full tag (upper case)
     * @return list<array<string, mixed>>
     */
    public static function refusal(DomainException $e, array $saidByTag): array
    {
        $rows = match (true) {
            $e instanceof WeaningOrderDomainException => $e->getRowErrors(),
            $e instanceof Dest01ValidationException => $e->getRowErrors(),
            default => [],
        };
        $code = $e instanceof WeaningOrderDomainException ? $e->getErrorCode() : self::REJECTED;

        $problems = [];
        foreach ($rows as $row) {
            $tag = strtoupper(trim((string) ($row['caravana'] ?? '')));
            foreach ($row['errors'] ?? [] as $error) {
                $problems[] = self::problem($saidByTag[$tag] ?? $tag, (string) ($error['code'] ?? $code), (string) $error['message']);
            }
        }

        if ($e instanceof Dest01ValidationException) {
            foreach ($e->getHeaderErrors() as $error) {
                $problems[] = self::problem(null, (string) $error['code'], (string) $error['message']);
            }
        }

        return $problems !== [] ? $problems : [self::problem(null, $code, $e->getMessage())];
    }

    /**
     * @param list<array<string, mixed>> $options
     * @return array{said: ?string, kind: string, message: string, options: list<array{identification: string, batch_name: ?string}>}
     */
    public static function problem(?string $said, string $kind, string $message, array $options = []): array
    {
        return [
            'said' => $said,
            'kind' => $kind,
            'message' => $message,
            'options' => array_map(static fn (array $o): array => [
                'identification' => (string) $o['identification'],
                'batch_name' => $o['batch_name'] ?? null,
            ], $options),
        ];
    }

    /**
     * The categories a calf may take at weaning (the transition policy decides which), each with the
     * names it is said by: "vaquillona", "vaquillona / reposición", "vaquillona reposición".
     *
     * @return list<array{pair: array{0: int, 1: ?int}, name: string, keys: list<string>}>
     */
    private function weaningOptions(?string $sex, bool $isCastrated): array
    {
        $animalSex = AnimalSex::tryFrom((string) $sex);
        $options = [];

        foreach ($this->categories->all() as $category) {
            if ($animalSex === null || !in_array($category->getSex(), [$animalSex->value, 'BOTH'], true)) {
                continue;
            }
            if ($this->transitions->weaningRefusal($animalSex, $category->getCode(), $category->getName(), $isCastrated) !== null) {
                continue;
            }

            $name = $category->getName();
            $options[] = ['pair' => [(int) $category->getId(), null], 'name' => $name, 'keys' => [self::normalize($name), self::normalize($category->getCode())]];

            foreach ($category->getSubcategories() as $sub) {
                // "Vaquillona de Reposición" already says its category; "Reposición" alone does not.
                $full = str_starts_with(self::normalize($sub->getName()), self::normalize($name))
                    ? $sub->getName()
                    : $name . ' / ' . $sub->getName();
                $options[] = [
                    'pair' => [(int) $category->getId(), (int) $sub->getId()],
                    'name' => $full,
                    'keys' => [self::normalize($full), self::normalize($name . ' ' . $sub->getName()), self::normalize($sub->getName())],
                ];
            }
        }

        return $options;
    }

    private static function normalize(string $text): string
    {
        $plain = strtr(mb_strtolower(trim($text)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return trim((string) preg_replace('/[\s\/_\-]+/', ' ', $plain));
    }

    /** @param list<array<string, mixed>> $options */
    private static function tags(array $options): string
    {
        return implode(', ', array_map(static fn (array $o): string => (string) $o['identification'], $options));
    }
}
