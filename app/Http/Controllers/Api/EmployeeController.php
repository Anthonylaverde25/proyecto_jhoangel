<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Application\UseCases\Employees\ListEmployeesUseCase;
use App\Http\Controllers\Controller;
use App\Http\Resources\EmployeeResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class EmployeeController extends Controller
{
    public function index(ListEmployeesUseCase $list): AnonymousResourceCollection
    {
        return EmployeeResource::collection($list());
    }

    /**
     * Selector of the staff (who a task is scheduled for): open to every member, name only, no
     * contact data.
     */
    public function options(ListEmployeesUseCase $list): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'data' => array_map(
                static fn (\App\Core\Entities\EmployeeEntity $employee): array => [
                    'id' => $employee->id,
                    'name' => $employee->firstName . ' ' . $employee->lastName,
                ],
                $list()
            ),
        ]);
    }
}
