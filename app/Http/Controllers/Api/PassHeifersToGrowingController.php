<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Batches\PassHeifersToGrowingUseCase;
use App\Core\Exceptions\Cact01ValidationException;
use App\Core\Exceptions\PassToGrowingException;
use App\Http\Controllers\Api\Concerns\ResolvesActiveCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Batches\PassHeifersToGrowingRequest;
use Illuminate\Http\JsonResponse;

/** «Pasar a Recría» from the list of batches of a service (herd.transfers.write). */
final class PassHeifersToGrowingController extends Controller
{
    use ResolvesActiveCompany;

    public function __construct(private readonly PassHeifersToGrowingUseCase $pass)
    {
    }

    public function __invoke(PassHeifersToGrowingRequest $request, int $id): JsonResponse
    {
        try {
            return response()->json(($this->pass)($request->toDTO($id, $this->activeCompanyId())), 201);
        } catch (Cact01ValidationException $e) {
            // The sheet's errors are per row; this screen has one list of animals.
            $messages = array_column($e->getHeaderErrors(), 'message');
            foreach ($e->getRowErrors() as $row) {
                $messages[] = $row['caravana'] . ': ' . implode(' ', array_column($row['errors'], 'message'));
            }
            throw PassToGrowingException::on('caravan_ids', implode(' ', array_slice(array_unique($messages), 0, 3)) ?: $e->getMessage());
        }
    }
}
