<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\UseCases\ServiceOrders\GetServiceOrderDiagnosisUseCase;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\CaravanTagMatcher;
use App\Core\ValueObjects\CaravanTagMatch;

/**
 * The vientres a dictated tacto can refer to, and which one each said tag is.
 *
 * With an order (the user named the batch or the order) only its vientres are in scope; without
 * one, every vientre of every order whose tacto is open: a cow has her tacto in one open order,
 * so the tag alone tells the order. A tag never resolves to a guess: several candidates or none
 * become a problem the user answers.
 *
 * @phpstan-type Candidate array{identification: string, caravan_id: int, order_id: int, order_code: string, batch_name: ?string, female: array<string, mixed>}
 * @phpstan-type Problem array{said: string, kind: string, message: string, options: list<array{identification: string, order_code: string, batch_name: ?string}>}
 */
final class TactoTagResolver
{
    public const NOT_FOUND = 'NOT_FOUND';
    public const AMBIGUOUS = 'AMBIGUOUS';
    public const OTHER_ORDER = 'OTHER_ORDER';
    public const NUMBER_TO_CONFIRM = 'NUMBER_TO_CONFIRM';
    public const DUPLICATE = 'DUPLICATE';

    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly GetServiceOrderDiagnosisUseCase $getDiagnosis,
    ) {
    }

    /**
     * The vientres in scope and those of the other open orders (to say where a stray tag is).
     *
     * @return array{in_scope: list<Candidate>, elsewhere: list<Candidate>, scoped_code: ?string}
     *
     * @throws ServiceOrderDomainException
     */
    public function scope(int $companyId, ?int $orderId): array
    {
        $openIds = $this->orders->findOpenOrderIdsHoldingFemales(null, $companyId);
        $inScope = [];
        $elsewhere = [];
        $scopedCode = null;

        if ($orderId !== null) {
            $detail = ($this->getDiagnosis)($orderId, $companyId);
            $this->assertAcceptsDiagnosis($detail);
            $inScope = $this->candidatesOf($detail);
            $scopedCode = (string) $detail['code'];
        }

        foreach ($openIds as $openId) {
            if ($openId === $orderId) {
                continue;
            }
            $detail = ($this->getDiagnosis)($openId, $companyId);
            if (!ServiceOrderStatus::from((string) $detail['status'])->acceptsDiagnosis()) {
                continue;
            }
            if ($orderId === null) {
                // With the bulls of two orders: the tacto goes to her service, so she is there once.
                array_push($inScope, ...array_values(array_filter(
                    $this->candidatesOf($detail),
                    static fn (array $c): bool => ($c['female']['other_order'] ?? null) === null
                )));
            } else {
                array_push($elsewhere, ...$this->candidatesOf($detail));
            }
        }

        if ($orderId === null && $inScope === []) {
            throw ServiceOrderDomainException::domainError('No hay órdenes de servicio con el tacto abierto.');
        }

        return ['in_scope' => $inScope, 'elsewhere' => $elsewhere, 'scoped_code' => $scopedCode];
    }

    /**
     * Each dictated row to its vientre, or a problem. A tag found by its number alone is a
     * suggestion: it is shown while checking, and refused when recording, which takes the full
     * tag the user confirmed.
     *
     * @param list<array{tag: string, is_pregnant: bool, gestation_stage: ?string, gestation_months: ?float, empty_destination_batch_id: ?int}> $rows
     * @param array{in_scope: list<Candidate>, elsewhere: list<Candidate>, scoped_code: ?string} $scope
     * @return array{resolved: list<array{row: array<string, mixed>, candidate: Candidate, match: string}>, problems: list<Problem>}
     */
    public function resolve(array $rows, array $scope, bool $checking): array
    {
        $resolved = [];
        $problems = [];
        $seen = [];

        foreach ($rows as $row) {
            $said = $row['tag'];
            $match = CaravanTagMatcher::match($said, $scope['in_scope']);

            if (!$match->isFound()) {
                $problems[] = $this->unresolved($said, $match, $scope);
                continue;
            }

            /** @var Candidate $candidate */
            $candidate = $match->match;
            if ($match->kind === CaravanTagMatch::NUMBER && !$checking) {
                $problems[] = $this->problem($said, self::NUMBER_TO_CONFIRM, sprintf(
                    '«%s» sería %s: confirmalo con el usuario y mandá la caravana completa.',
                    $said,
                    $candidate['identification']
                ), [$candidate]);
                continue;
            }

            if (isset($seen[$candidate['caravan_id']])) {
                $problems[] = $this->problem($said, self::DUPLICATE, sprintf(
                    '%s aparece dos veces: dictá un solo resultado por vientre.',
                    $candidate['identification']
                ), [$candidate]);
                continue;
            }
            $seen[$candidate['caravan_id']] = true;

            $resolved[] = ['row' => $row, 'candidate' => $candidate, 'match' => $match->kind];
        }

        return ['resolved' => $resolved, 'problems' => $problems];
    }

    /**
     * @param array{in_scope: list<Candidate>, elsewhere: list<Candidate>, scoped_code: ?string} $scope
     * @return Problem
     */
    private function unresolved(string $said, CaravanTagMatch $match, array $scope): array
    {
        if ($match->kind === CaravanTagMatch::AMBIGUOUS) {
            return $this->problem($said, self::AMBIGUOUS, sprintf(
                '«%s» coincide con %d vientres: %s. ¿Cuál es?',
                $said,
                $match->optionCount,
                $this->tags($match->options) . ($match->optionCount > count($match->options) ? '…' : '')
            ), $match->options);
        }

        $elsewhere = CaravanTagMatcher::match($said, $scope['elsewhere']);
        if ($elsewhere->isFound()) {
            /** @var Candidate $other */
            $other = $elsewhere->match;

            return $this->problem($said, self::OTHER_ORDER, sprintf(
                '%s es de la orden %s (%s), no de %s.',
                $other['identification'],
                $other['order_code'],
                $other['batch_name'] ?? 'sin lote',
                $scope['scoped_code']
            ), [$other]);
        }

        $where = $scope['scoped_code'] !== null
            ? "un vientre de la orden {$scope['scoped_code']}"
            : 'un vientre de ninguna orden con el tacto abierto';
        $hint = $match->options !== [] ? ' ¿Quisiste decir ' . $this->tags($match->options) . '?' : '';

        return $this->problem($said, self::NOT_FOUND, "«{$said}» no es {$where}.{$hint}", $match->options);
    }

    /**
     * @param list<Candidate> $options
     * @return Problem
     */
    private function problem(string $said, string $kind, string $message, array $options): array
    {
        return [
            'said' => $said,
            'kind' => $kind,
            'message' => $message,
            'options' => array_map(static fn (array $c): array => [
                'identification' => $c['identification'],
                'order_code' => $c['order_code'],
                'batch_name' => $c['batch_name'],
            ], $options),
        ];
    }

    /** @param list<Candidate> $candidates */
    private function tags(array $candidates): string
    {
        return implode(', ', array_map(static fn (array $c): string => $c['identification'], $candidates));
    }

    /**
     * @param array<string, mixed> $detail
     * @return list<Candidate>
     */
    private function candidatesOf(array $detail): array
    {
        return array_values(array_map(static fn (array $female): array => [
            'identification' => (string) $female['identification'],
            'caravan_id' => (int) $female['female_caravan_id'],
            'order_id' => (int) $detail['order_id'],
            'order_code' => (string) $detail['code'],
            'batch_name' => $detail['batch_name'] !== null ? (string) $detail['batch_name'] : null,
            'female' => $female,
        ], $detail['females']));
    }

    /**
     * Same refusals as the screen, before any tag is looked at.
     *
     * @param array<string, mixed> $detail
     *
     * @throws ServiceOrderDomainException
     */
    private function assertAcceptsDiagnosis(array $detail): void
    {
        $status = ServiceOrderStatus::from((string) $detail['status']);
        if ($status->acceptsDiagnosis()) {
            return;
        }

        throw ServiceOrderDomainException::domainError($status === ServiceOrderStatus::SUCCESS
            ? "La orden {$detail['code']} ya está cerrada con su diagnóstico. Una pérdida posterior se registra como pérdida de gestación."
            : "La orden {$detail['code']} no está en servicio: no admite diagnósticos.");
    }
}
