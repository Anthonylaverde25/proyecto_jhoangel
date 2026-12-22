<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

final class ExitOrderUseCases
{
    public function __construct(
        public readonly ListExitOrdersUseCase $list,
        public readonly GetExitOrderUseCase $get,
        public readonly FindExitOrderByCodeUseCase $byCode,
        public readonly IssueExitOrderUseCase $issue,
        public readonly UpdateExitOrderUseCase $update,
        public readonly ExecuteExitOrderUseCase $execute,
        public readonly RegisterExitUseCase $register,
        public readonly CloseIncompleteExitOrderUseCase $closeIncomplete,
        public readonly CancelExitOrderUseCase $cancel,
        public readonly PreviewExitSaleVoidUseCase $voidPreview,
        public readonly VoidExitSaleUseCase $voidSale,
        public readonly ListBullsInServiceUseCase $bullsInService,
        public readonly ForecastExitServiceUseCase $serviceForecast,
        public readonly AddExitOrderDteUseCase $addDte,
        public readonly RemoveExitOrderDteUseCase $removeDte,
        public readonly RegisterDeathOnExitLineUseCase $deathOnLine,
        public readonly ListCalvesAtFootUseCase $calvesAtFoot,
        public readonly ListExitedAnimalsUseCase $exitedAnimals,
        public readonly AssignExitOrderUseCase $assign,
        public readonly BuildExitOrderWhatsAppShareUseCase $whatsappShare,
        public readonly RecordExitOrderWhatsAppNotificationUseCase $recordWhatsAppNotification,
    ) {
    }
}
