<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\DTOs\RegisterGestationDiagnosisDTO;
use App\Application\DTOs\ServiceOrders\CloseServiceOrderDTO;
use App\Application\DTOs\ServiceOrders\IssueServiceOrdersDTO;
use App\Application\DTOs\ServiceOrders\StartBatchServiceOrderDTO;
use App\Application\UseCases\Batches\StartBatchServiceOrderUseCase;
use App\Application\UseCases\Caravans\RegisterGestationDiagnosisUseCase;
use App\Application\UseCases\Paddocks\MoveBatchWithPlaceReviewUseCase;
use App\Application\UseCases\ServiceOrders\CloseServiceOrderWithBullWithdrawalUseCase;
use App\Application\UseCases\ServiceOrders\IssueServiceOrdersUseCase;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceMethod;
use App\Core\Interfaces\ICompanyContext;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\ServicePlaceChoice;
use App\Models\BullHealthEvaluation;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Recría heifers that meet the bulls of a service. Every name ends in (TEST) and every tag starts with RH-.
 *  - Norte: «Vientres» and «Vacas 2» (Cría), «Vaquillonas 1» (Recría, replacement) and «Novillos 3»: let the
 *    bulls out for Vientres and answer about the other two; the steers are never asked about.
 *  - Sur: «Servicio Sur» under a running service with two bulls: any batch that arrives is asked about.
 *  - Este: «Vaquillonas 2» (Recría, replacement) with a planned service and its own bull: moved to Sur, the
 *    plan is given up or kept, and the bull goes or does not.
 *  - Oeste: «Vaquillonas 3» (Recría, commercial; two light ones and one without weight) and «Vaquillonas 5»
 *    (Invernada, four empty heifers and a cow): what they are for, and «Pasar a Recría».
 *  - Bajo and Loma: «Vaquillonas 4» was three days with the bulls of «Vacas 4» without planning it, and then
 *    had her own service in Loma, whose bull already left: its tacto is pending. Loaded with 5 months, the
 *    closing asks when they got pregnant.
 *  - Monte, Bañado, Alto and Costa: «Vaquillonas 6» to «9» (Recría), each with its service over, its tacto
 *    loaded and the order still to be closed, to pass the pregnant ones to Cría: 6 all pregnant replacement
 *    heifers; 7 four pregnant and two empty; 8 six pregnant fattening heifers; 9 a general batch with four
 *    pregnant ones and two novillitos, that cannot become Cría as a whole.
 *  - «Torada»: free fit bulls RH-T-07, 08 and 09.
 * The services are made with the same use cases as the screen. A batch that exists is never touched: to start
 * over, run GrowingHeifersServiceResetSeeder.
 *     php artisan tenants:seed --class=GrowingHeifersServiceTestSeeder
 */
class GrowingHeifersServiceTestSeeder extends Seeder
{
    private const SUFFIX = ' (TEST)';
    /** Days ago every batch entered its paddock. */
    private const SINCE = 200;

    private const PADDOCKS = ['Norte', 'Sur', 'Este', 'Oeste', 'Bajo', 'Loma', 'Monte', 'Bañado', 'Alto', 'Costa'];

    /** batch => [activity, type, paddock, tag prefix, [[how many, category, subcategory, weight], …]] */
    private const BATCHES = [
        'Torada' => ['CRIA', 'OPERATIONAL', null, 'RH-T', [[13, 'TORO', null, 760]]],
        'Vientres' => ['CRIA', 'OPERATIONAL', 'Norte', 'RH-V', [[8, 'VACA', 'RODEO_GENERAL', 440]]],
        'Vacas 2' => ['CRIA', 'OPERATIONAL', 'Norte', 'RH-W', [[5, 'VACA', 'RODEO_GENERAL', 430]]],
        'Vaquillonas 1' => ['RECRIA', 'GROWING_REPLACEMENT_FEMALES', 'Norte', 'RH-Q1', [[6, 'VAQUILLONA', 'REPOSICION', 330]]],
        'Novillos 3' => ['RECRIA', 'GROWING_ADULT_STEERS', 'Norte', 'RH-N', [[4, 'NOVILLO', null, 380]]],
        'Servicio Sur' => ['CRIA', 'OPERATIONAL', 'Sur', 'RH-S', [[6, 'VACA', 'RODEO_GENERAL', 435]]],
        'Vaquillonas 2' => ['RECRIA', 'GROWING_REPLACEMENT_FEMALES', 'Este', 'RH-Q2', [[6, 'VAQUILLONA', 'REPOSICION', 335]]],
        'Vaquillonas 3' => ['RECRIA', 'GROWING_HEIFERS', 'Oeste', 'RH-Q3', [[3, 'VAQUILLONA', null, 340], [2, 'VAQUILLONA', null, 210], [1, 'VAQUILLONA', null, null]]],
        'Vaquillonas 5' => ['INVERNADA', 'OPERATIONAL', 'Oeste', 'RH-Q5', [[4, 'VAQUILLONA', null, 345], [1, 'VACA', 'RODEO_GENERAL', 450]]],
        'Vacas 4' => ['CRIA', 'OPERATIONAL', 'Bajo', 'RH-X', [[4, 'VACA', 'RODEO_GENERAL', 440]]],
        'Vaquillonas 4' => ['RECRIA', 'GROWING_REPLACEMENT_FEMALES', 'Loma', 'RH-Q4', [[5, 'VAQUILLONA', 'REPOSICION', 335]]],
        'Vaquillonas 6' => ['RECRIA', 'GROWING_REPLACEMENT_FEMALES', 'Monte', 'RH-Q6', [[6, 'VAQUILLONA', 'REPOSICION', 340]]],
        'Vaquillonas 7' => ['RECRIA', 'GROWING_REPLACEMENT_FEMALES', 'Bañado', 'RH-Q7', [[6, 'VAQUILLONA', 'REPOSICION', 338]]],
        'Vaquillonas 8' => ['RECRIA', 'GROWING_HEIFERS', 'Alto', 'RH-Q8', [[6, 'VAQUILLONA', null, 345]]],
        'Vaquillonas 9' => ['RECRIA', 'OPERATIONAL', 'Costa', 'RH-Q9', [[4, 'VAQUILLONA', 'REPOSICION', 336], [2, 'NOVILLITO', null, 260]]],
    ];

    /** The ones with the tacto loaded: batch => [its bull, pregnant, empty]. */
    private const DIAGNOSED = [
        'Vaquillonas 6' => ['RH-T-10', 6, 0],
        'Vaquillonas 7' => ['RH-T-11', 4, 2],
        'Vaquillonas 8' => ['RH-T-12', 6, 0],
        'Vaquillonas 9' => ['RH-T-13', 4, 0],
    ];

    private int $companyId;
    private int $userId;
    /** @var array<string, int> */
    private array $paddocks = [];
    /** @var array<string, int> */
    private array $batches = [];

    public function run(
        StartBatchServiceOrderUseCase $start,
        IssueServiceOrdersUseCase $issue,
        MoveBatchWithPlaceReviewUseCase $move,
        CloseServiceOrderWithBullWithdrawalUseCase $withdraw,
        RegisterGestationDiagnosisUseCase $diagnose,
    ): void {
        $company = Company::query()->orderBy('id')->first();
        $userId = User::query()->orderBy('id')->value('id');
        if ($company === null || $userId === null) {
            $this->command?->warn('GrowingHeifersServiceTestSeeder: falta la empresa o un usuario. Se omite.');

            return;
        }
        $this->companyId = (int) $company->id;
        $this->userId = (int) $userId;
        app(ICompanyContext::class)->setCompanyId($this->companyId);

        $created = DB::transaction(function () use ($start, $issue, $move, $withdraw, $diagnose): array {
            foreach (self::PADDOCKS as $name) {
                $this->paddocks[$name] = $this->paddock($name);
            }
            $new = [];
            foreach (array_keys(self::BATCHES) as $name) {
                if ($this->batch($name)) {
                    $new[] = $name;
                }
            }

            // Each service only with its batches just made: what the user already operated stays as it is.
            if ($this->allNew(['Torada', 'Servicio Sur'], $new)) {
                $this->start($start, 'Servicio Sur', ['RH-T-01', 'RH-T-02'], -20);
            }
            if ($this->allNew(['Torada', 'Vaquillonas 2'], $new)) {
                $issue(IssueServiceOrdersDTO::fromArray([
                    'service_method' => ServiceMethod::NATURAL->value,
                    'start_date' => $this->day(15),
                    'lots' => [['batch_id' => $this->batches['Vaquillonas 2'], 'service_type' => 'single', 'male_caravan_ids' => $this->bulls(['RH-T-03'])]],
                ], $this->companyId, $this->userId));
            }
            if ($this->allNew(['Torada', 'Vacas 4', 'Vaquillonas 4'], $new)) {
                $this->twoServices($start, $move, $withdraw);
            }
            foreach (self::DIAGNOSED as $name => [$bull, $pregnant, $empty]) {
                // Its own bull, added to a Torada that already existed: this one needs no starting over.
                if (in_array($name, $new, true)) {
                    $this->bullIfMissing($bull);
                    $this->diagnosedService($start, $withdraw, $diagnose, $name, $bull, $pregnant, $empty);
                }
            }

            return $new;
        });
        $this->call(PaddockBoundaryDemoSeeder::class);

        $this->command?->info(sprintf(
            'GrowingHeifersServiceTestSeeder: %d lotes nuevos, %d ya existían y no se tocaron.',
            count($created),
            count(self::BATCHES) - count($created)
        ));
    }

    /** «Vaquillonas 4»: three days with the bulls of Vacas 4 without planning it, then her own service. */
    private function twoServices(
        StartBatchServiceOrderUseCase $start,
        MoveBatchWithPlaceReviewUseCase $move,
        CloseServiceOrderWithBullWithdrawalUseCase $withdraw,
    ): void {
        $heifers = $this->batches['Vaquillonas 4'];
        $this->start($start, 'Vacas 4', ['RH-T-04', 'RH-T-05'], -160);

        $step = fn (string $paddock, int $day, array $decisions) => $move(
            $heifers, $this->paddocks[$paddock], $this->day($day), $this->companyId, $this->userId, PaddockStaySource::MANUAL, null, $decisions
        );
        $step('Bajo', -150, [new PlaceDecision("batch:{$heifers}", 'ACCEPT')]);
        $step('Loma', -147, []);

        $orderId = $this->start($start, 'Vaquillonas 4', ['RH-T-06'], -120);
        $withdraw(new CloseServiceOrderDTO($orderId, $this->companyId, $this->userId, $this->day(-30), $this->batches['Torada']));
    }

    private function bullIfMissing(string $tag): void
    {
        if ($this->bulls([$tag]) === []) {
            $this->animal($this->batches['Torada'], $tag, 'TORO', null, 760);
            DB::table('batches')->where('id', $this->batches['Torada'])->increment('caravans_count');
        }
    }

    /** A service over, with its tacto loaded and the order open: only its closing is left. */
    private function diagnosedService(
        StartBatchServiceOrderUseCase $start,
        CloseServiceOrderWithBullWithdrawalUseCase $withdraw,
        RegisterGestationDiagnosisUseCase $diagnose,
        string $name,
        string $bull,
        int $pregnant,
        int $empty,
    ): void {
        $orderId = $this->start($start, $name, [$bull], -130);
        $withdraw(new CloseServiceOrderDTO($orderId, $this->companyId, $this->userId, $this->day(-75), $this->batches['Torada']));

        $heifers = DB::table('caravans')->where('batch_id', $this->batches[$name])->where('sex', 'H')->orderBy('id')->limit($pregnant + $empty)->pluck('id');
        foreach ($heifers as $i => $id) {
            $isPregnant = $i < $pregnant;
            $diagnose(new RegisterGestationDiagnosisDTO(
                caravanId: (int) $id,
                serviceOrderId: $orderId,
                isPregnant: $isPregnant,
                gestationMonths: $isPregnant ? 3.0 : null,
                diagnosisDate: $this->day(-10),
                userId: $this->userId,
            ), $this->companyId);
        }
    }

    /** @param list<string> $bulls */
    private function start(StartBatchServiceOrderUseCase $start, string $batch, array $bulls, int $day): int
    {
        $paddock = (string) self::BATCHES[$batch][2];

        return (int) $start(new StartBatchServiceOrderDTO(
            batchId: $this->batches[$batch],
            companyId: $this->companyId,
            userId: $this->userId,
            maleCaravanIds: $this->bulls($bulls),
            plannedStartDate: $this->day($day),
            serviceType: count($bulls) === 1 ? 'single' : 'multi',
            place: ServicePlaceChoice::paddock($this->paddocks[$paddock]),
            // Fattening heifers: what they are for is left for later, and asked at the closing.
            placeDecisions: self::BATCHES[$batch][1] === 'GROWING_HEIFERS' ? [new PlaceDecision("heifers:{$this->batches[$batch]}", 'DECIDE_LATER')] : [],
        ))->getId();
    }

    private function paddock(string $name): int
    {
        $key = ['company_id' => $this->companyId, 'name' => $name . self::SUFFIX];
        $id = DB::table('paddocks')->where($key)->value('id');

        return (int) ($id ?? DB::table('paddocks')->insertGetId($key + [
            'kind' => 'PASTURE', 'area_ha' => 80, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    /** Whether the batch was missing and has just been made with its animals and its paddock. */
    private function batch(string $name): bool
    {
        [$activity, $type, $paddock, $prefix, $groups] = self::BATCHES[$name];
        $key = ['company_id' => $this->companyId, 'name' => $name . self::SUFFIX];
        $existing = DB::table('batches')->where($key)->value('id');
        if ($existing !== null) {
            $this->batches[$name] = (int) $existing;

            return false;
        }

        $batchId = (int) DB::table('batches')->insertGetId($key + [
            'observaciones' => 'Escenario de prueba: vaquillonas de Recría en servicio.',
            'activity_id' => DB::table('activities')->where('code', $activity)->value('id'),
            'batch_type_id' => DB::table('batch_types')->where('code', $type)->value('id'),
            'caravans_count' => array_sum(array_column($groups, 0)),
            'is_active' => true,
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->batches[$name] = $batchId;

        $number = 0;
        foreach ($groups as [$count, $category, $subcategory, $weight]) {
            for ($i = 0; $i < $count; $i++) {
                $this->animal($batchId, sprintf('%s-%02d', $prefix, ++$number), $category, $subcategory, $weight);
            }
        }
        if ($paddock !== null) {
            DB::table('batch_paddock_stays')->insert([
                'company_id' => $this->companyId, 'batch_id' => $batchId, 'paddock_id' => $this->paddocks[$paddock],
                'entered_on' => $this->day(-self::SINCE), 'source' => PaddockStaySource::MANUAL->value,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return true;
    }

    private function animal(int $batchId, string $tag, string $category, ?string $subcategory, ?int $weight): void
    {
        $heifer = $category === 'VAQUILLONA';
        $born = $heifer ? '2024-09-15' : '2022-09-15';
        $id = (int) DB::table('caravans')->insertGetId([
            'company_id' => $this->companyId,
            'batch_id' => $batchId,
            'batch_assigned_at' => $this->day(-self::SINCE),
            'identification' => $tag,
            'tagged_at' => $born,
            'entry_date' => $born,
            'category_id' => DB::table('animal_categories')->where('code', $category)->value('id'),
            'subcategory_id' => $subcategory !== null ? DB::table('animal_subcategories')->where('code', $subcategory)->value('id') : null,
            'breed_id' => DB::table('breeds')->orderBy('id')->value('id'),
            'sex' => in_array($category, ['TORO', 'NOVILLO', 'NOVILLITO'], true) ? 'M' : 'H',
            'teeth' => $heifer ? 2 : 6,
            'entry_weight' => $weight,
            'is_breeding_eligible' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($category === 'TORO') {
            BullHealthEvaluation::withoutGlobalScopes()->create([
                'company_id' => $this->companyId,
                'caravan_id' => $id,
                'last_evaluation_date' => $this->day(-self::SINCE),
                'aplomo_notes' => 'Aplomos correctos verificados en manga.',
                'scrotal_circumference_cm' => 37.0,
                'body_condition_score' => 3.5,
                'libido' => 'ALTA',
                'status' => 'APT',
                'observations' => 'Escenario de prueba: toro apto para servicio.',
            ]);
        }
    }

    /** @param list<string> $tags @return list<int> */
    private function bulls(array $tags): array
    {
        return DB::table('caravans')->where('company_id', $this->companyId)->whereIn('identification', $tags)
            ->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** @param list<string> $names @param list<string> $new */
    private function allNew(array $names, array $new): bool
    {
        return array_diff($names, $new) === [];
    }

    private function day(int $offset): string
    {
        return now()->addDays($offset)->toDateString();
    }
}
