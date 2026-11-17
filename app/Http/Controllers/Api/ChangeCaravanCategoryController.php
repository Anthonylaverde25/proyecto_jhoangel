<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\Services\AiClientWriteJournal;
use App\Application\Services\AiWriteSubjects;
use App\Application\UseCases\CategoryChanges\ChangeCaravanCategoryUseCase;
use App\Application\UseCases\CategoryChanges\ListCaravanCategoryOptionsUseCase;
use App\Core\Enums\AiWriteAction;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Interfaces\ICompanyContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Caravans\ChangeCaravanCategoryRequest;
use App\Http\Support\AiClientOriginResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Manual category changes: from the web system (one or many animals) and from an AI client (one). */
final class ChangeCaravanCategoryController extends Controller
{
    public function __construct(
        private readonly ICompanyContext $companyContext,
        private readonly ChangeCaravanCategoryUseCase $changeCategory,
        private readonly ListCaravanCategoryOptionsUseCase $listOptions
    ) {
    }

    /** The categories the caravan may take today, and the cause each one needs. */
    public function options(Request $request, int $id): JsonResponse
    {
        $date = $request->query('occurred_on');
        $occurredOn = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null;

        return response()->json(['data' => ($this->listOptions)($this->companyId(), $id, $occurredOn)]);
    }

    public function store(ChangeCaravanCategoryRequest $request): JsonResponse
    {
        $results = ($this->changeCategory)($request->toDto($this->companyId(), CategoryChangeSource::MANUAL));

        return response()->json(['data' => $results], 201);
    }

    /** One caravan, on behalf of an AI client, after the user confirmed (see RestrictMcpTokenScope). */
    public function storeFromAi(
        ChangeCaravanCategoryRequest $request,
        int $id,
        AiClientWriteJournal $journal,
        AiClientOriginResolver $origins,
    ): JsonResponse {
        $result = $journal->within(
            $origins->resolve($request),
            AiWriteAction::CATEGORY_CHANGE,
            fn (): ?array => ($this->changeCategory)($request->toDto($this->companyId(), CategoryChangeSource::AI, $id))[0] ?? null,
            AiWriteSubjects::categoryChange(...),
        );

        return response()->json(['data' => $result], 201);
    }

    private function companyId(): int
    {
        return (int) $this->companyContext->getCompanyId();
    }
}
