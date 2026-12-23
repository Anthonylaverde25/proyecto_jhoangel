<?php

declare(strict_types=1);

namespace App\Providers;

use App\Core\Interfaces\IActivityRepository;
use App\Core\Interfaces\IAnimalCategoryRepository;
use App\Core\Interfaces\IBatchOverviewRepository;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBatchTypeRepository;
use App\Core\Interfaces\IBirthOrderRepository;
use App\Core\Interfaces\ICalvingHistory;
use App\Core\Interfaces\ICalvingProgressRepository;
use App\Core\Interfaces\IBreedRepository;
use App\Core\Interfaces\IBreedingEligibilityRepository;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Core\Interfaces\ICaravanCastrationRepository;
use App\Core\Interfaces\ICaravanDehorningRepository;
use App\Core\Interfaces\ICaravanDatasheetReader;
use App\Core\Interfaces\IMortalityReader;
use App\Core\Interfaces\IReproductiveHistoryReader;
use App\Core\Interfaces\ICaravanDeathRepository;
use App\Core\Interfaces\ICaravanLineageRepository;
use App\Core\Interfaces\ICaravanMovementRepository;
use App\Core\Interfaces\ICaravanRegistrationSubmissionRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\ICaravanWeightRepository;
use App\Core\Interfaces\ICategoryChangeRepository;
use App\Core\Interfaces\IDeathCauseRepository;
use App\Core\Interfaces\IEntryOrderRepository;
use App\Core\Interfaces\IFarmRepository;
use App\Core\Interfaces\IFieldMappingResolver;
use App\Core\Interfaces\IPaternityRepository;
use App\Core\Interfaces\IServiceOrderBullHistoryRepository;
use App\Core\Interfaces\IExitedAnimalReader;
use App\Core\Interfaces\IActivityMovementReader;
use App\Core\Interfaces\IReplacementHeiferReader;
use App\Core\Interfaces\IExitOrderRepository;
use App\Core\Interfaces\IExitSaleReversalRepository;
use App\Core\Interfaces\IServiceSaleRepository;
use App\Core\Interfaces\IPartnerRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Interfaces\ITransferOrderRepository;
use App\Core\Interfaces\IWeaningOrderDeviationRepository;
use App\Core\Interfaces\IWeaningOrderRepository;
use App\Core\Interfaces\IWeighingOrderRepository;
use App\Core\Interfaces\IWeighingTypeRepository;
use App\Core\Interfaces\IWorkTemplateRepository;
use App\Core\Interfaces\IWorkdayRepository;
use App\Infrastructure\Observers\CaravanBatchAssignmentObserver;
use App\Infrastructure\Observers\CaravanMovementServiceExposureObserver;
use App\Infrastructure\Persistence\EloquentActivityRepository;
use App\Infrastructure\Persistence\EloquentAnimalCategoryRepository;
use App\Infrastructure\Persistence\EloquentBatchOverviewRepository;
use App\Infrastructure\Persistence\EloquentBatchRepository;
use App\Infrastructure\Persistence\EloquentBatchTypeRepository;
use App\Infrastructure\Persistence\EloquentBirthOrderRepository;
use App\Infrastructure\Persistence\DatabaseCalvingHistory;
use App\Infrastructure\Persistence\DatabaseCalvingProgressRepository;
use App\Infrastructure\Persistence\EloquentBreedRepository;
use App\Infrastructure\Persistence\EloquentBreedingEligibilityRepository;
use App\Infrastructure\Persistence\EloquentBreedingStepRepository;
use App\Infrastructure\Persistence\EloquentCaravanCastrationRepository;
use App\Infrastructure\Persistence\EloquentCaravanDehorningRepository;
use App\Infrastructure\Persistence\EloquentCaravanDatasheetReader;
use App\Infrastructure\Persistence\EloquentReproductiveHistoryReader;
use App\Infrastructure\Persistence\EloquentCaravanDeathRepository;
use App\Infrastructure\Persistence\EloquentCaravanLineageRepository;
use App\Infrastructure\Persistence\EloquentCaravanMovementRepository;
use App\Infrastructure\Persistence\EloquentCaravanRegistrationSubmissionRepository;
use App\Infrastructure\Persistence\EloquentCaravanRepository;
use App\Infrastructure\Persistence\EloquentCaravanWeightRepository;
use App\Infrastructure\Persistence\EloquentCategoryChangeRepository;
use App\Infrastructure\Persistence\EloquentDeathCauseRepository;
use App\Infrastructure\Persistence\EloquentEntryOrderRepository;
use App\Infrastructure\Persistence\EloquentFarmRepository;
use App\Infrastructure\Persistence\EloquentFieldMappingResolver;
use App\Infrastructure\Persistence\EloquentPaternityRepository;
use App\Infrastructure\Persistence\EloquentServiceOrderBullHistoryRepository;
use App\Infrastructure\Persistence\EloquentExitedAnimalReader;
use App\Infrastructure\Persistence\EloquentActivityMovementReader;
use App\Infrastructure\Persistence\EloquentReplacementHeiferReader;
use App\Infrastructure\Persistence\EloquentExitOrderRepository;
use App\Infrastructure\Persistence\EloquentExitSaleReversalRepository;
use App\Infrastructure\Persistence\EloquentServiceSaleRepository;
use App\Infrastructure\Persistence\EloquentPartnerRepository;
use App\Infrastructure\Persistence\EloquentServiceOrderIncidentRepository;
use App\Infrastructure\Persistence\EloquentServiceOrderRepository;
use App\Infrastructure\Persistence\EloquentTransferOrderRepository;
use App\Infrastructure\Persistence\EloquentWeaningOrderDeviationRepository;
use App\Infrastructure\Persistence\EloquentWeaningOrderRepository;
use App\Infrastructure\Persistence\EloquentWeighingOrderRepository;
use App\Infrastructure\Persistence\EloquentWeighingTypeRepository;
use App\Infrastructure\Persistence\EloquentWorkTemplateRepository;
use App\Infrastructure\Persistence\EloquentWorkdayRepository;
use App\Models\Caravan;
use App\Models\CaravanMovement;
use Illuminate\Support\ServiceProvider;

final class LivestockServiceProvider extends ServiceProvider
{
    /**
     * All container bindings for the Livestock domain.
     *
     * @var array<class-string, class-string>
     */
    public array $bindings = [
        IActivityRepository::class => EloquentActivityRepository::class,
        IAnimalCategoryRepository::class => EloquentAnimalCategoryRepository::class,
        IBatchOverviewRepository::class => EloquentBatchOverviewRepository::class,
        IBatchRepository::class => EloquentBatchRepository::class,
        IBatchTypeRepository::class => EloquentBatchTypeRepository::class,
        IBirthOrderRepository::class => EloquentBirthOrderRepository::class,
        ICalvingProgressRepository::class => DatabaseCalvingProgressRepository::class,
        ICalvingHistory::class => DatabaseCalvingHistory::class,
        IBreedRepository::class => EloquentBreedRepository::class,
        IBreedingEligibilityRepository::class => EloquentBreedingEligibilityRepository::class,
        IBreedingStepRepository::class => EloquentBreedingStepRepository::class,
        ICaravanCastrationRepository::class => EloquentCaravanCastrationRepository::class,
        ICaravanDehorningRepository::class => EloquentCaravanDehorningRepository::class,
        ICaravanDatasheetReader::class => EloquentCaravanDatasheetReader::class,
        IReproductiveHistoryReader::class => EloquentReproductiveHistoryReader::class,
        IMortalityReader::class => \App\Infrastructure\Persistence\EloquentMortalityReader::class,
        ICaravanDeathRepository::class => EloquentCaravanDeathRepository::class,
        ICaravanLineageRepository::class => EloquentCaravanLineageRepository::class,
        ICaravanMovementRepository::class => EloquentCaravanMovementRepository::class,
        ICaravanRegistrationSubmissionRepository::class => EloquentCaravanRegistrationSubmissionRepository::class,
        ICaravanRepository::class => EloquentCaravanRepository::class,
        ICaravanWeightRepository::class => EloquentCaravanWeightRepository::class,
        \App\Core\Interfaces\IMilestoneWeighingRepository::class => \App\Infrastructure\Persistence\EloquentMilestoneWeighingRepository::class,
        ICategoryChangeRepository::class => EloquentCategoryChangeRepository::class,
        IDeathCauseRepository::class => EloquentDeathCauseRepository::class,
        IEntryOrderRepository::class => EloquentEntryOrderRepository::class,
        IFarmRepository::class => EloquentFarmRepository::class,
        IFieldMappingResolver::class => EloquentFieldMappingResolver::class,
        IPaternityRepository::class => EloquentPaternityRepository::class,
        \App\Core\Interfaces\IMaleServiceAgeRepository::class => \App\Infrastructure\Persistence\EloquentMaleServiceAgeRepository::class,
        \App\Core\Interfaces\IBreedPurityThresholdRepository::class => \App\Infrastructure\Persistence\EloquentBreedPurityThresholdRepository::class,
        \App\Core\Interfaces\IBreedCompositionRepository::class => \App\Infrastructure\Persistence\EloquentBreedCompositionRepository::class,
        \App\Core\Interfaces\IPaddockRepository::class => \App\Infrastructure\Persistence\EloquentPaddockRepository::class,
        \App\Core\Interfaces\IPaddockBoundaryRepository::class => \App\Infrastructure\Persistence\EloquentPaddockBoundaryRepository::class,
        \App\Core\Interfaces\IForageRepository::class => \App\Infrastructure\Persistence\EloquentForageRepository::class,
        \App\Core\Interfaces\IPaddockCoverRepository::class => \App\Infrastructure\Persistence\EloquentPaddockCoverRepository::class,
        \App\Core\Interfaces\IPaddockEnvironmentRepository::class => \App\Infrastructure\Persistence\EloquentPaddockEnvironmentRepository::class,
        \App\Core\Interfaces\IPaddockWaterloggingRepository::class => \App\Infrastructure\Persistence\EloquentPaddockWaterloggingRepository::class,
        \App\Core\Interfaces\IPaddockWaterTableRepository::class => \App\Infrastructure\Persistence\EloquentPaddockWaterTableRepository::class,
        \App\Core\Interfaces\IPaddockWaterTableSalinityRepository::class => \App\Infrastructure\Persistence\EloquentPaddockWaterTableSalinityRepository::class,
        \App\Core\Interfaces\ICompanyForageCatalogRepository::class => \App\Infrastructure\Persistence\EloquentCompanyForageCatalogRepository::class,
        \App\Core\Interfaces\IServiceOrderPlaceRepository::class => \App\Infrastructure\Persistence\EloquentServiceOrderPlaceRepository::class,
        \App\Core\Interfaces\IServicePlaceReader::class => \App\Infrastructure\Persistence\EloquentServicePlaceReader::class,
        \App\Core\Interfaces\IServiceOrderReminderRepository::class => \App\Infrastructure\Persistence\EloquentServiceOrderReminderRepository::class,
        IPartnerRepository::class => EloquentPartnerRepository::class,
        IExitOrderRepository::class => EloquentExitOrderRepository::class,
        IExitSaleReversalRepository::class => EloquentExitSaleReversalRepository::class,
        IServiceSaleRepository::class => EloquentServiceSaleRepository::class,
        IExitedAnimalReader::class => EloquentExitedAnimalReader::class,
        IActivityMovementReader::class => EloquentActivityMovementReader::class,
        IReplacementHeiferReader::class => EloquentReplacementHeiferReader::class,
        IServiceOrderBullHistoryRepository::class => EloquentServiceOrderBullHistoryRepository::class,
        IServiceOrderIncidentRepository::class => EloquentServiceOrderIncidentRepository::class,
        IServiceOrderRepository::class => EloquentServiceOrderRepository::class,
        ITransferOrderRepository::class => EloquentTransferOrderRepository::class,
        IWeaningOrderDeviationRepository::class => EloquentWeaningOrderDeviationRepository::class,
        IWeaningOrderRepository::class => EloquentWeaningOrderRepository::class,
        IWeighingOrderRepository::class => EloquentWeighingOrderRepository::class,
        IWeighingTypeRepository::class => EloquentWeighingTypeRepository::class,
        IWorkTemplateRepository::class => EloquentWorkTemplateRepository::class,
        IWorkdayRepository::class => EloquentWorkdayRepository::class,
    ];

    /**
     * Bootstrap livestock domain services and observers.
     */
    public function register(): void
    {
        $this->app->scoped(\App\Application\Services\EmptiedBatchPaddockCloser::class);
        // One per request: what moved replacement heifers to Invernada, read by ConfirmReplacementRelease.
        $this->app->scoped(\App\Application\Services\ReplacementReleaseLog::class);
    }

    public function boot(): void
    {
        CaravanMovement::observe(CaravanMovementServiceExposureObserver::class);
        CaravanMovement::observe(\App\Infrastructure\Observers\CaravanMovementPaddockStayObserver::class);
        \App\Models\Company::observe(\App\Infrastructure\Observers\CompanyForageCatalogObserver::class);
        Caravan::observe(CaravanBatchAssignmentObserver::class);
    }
}
