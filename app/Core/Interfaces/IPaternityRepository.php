<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\SireFacts;

/**
 * Calves whose sire is not confirmed yet, and the confirmation of their paternity.
 */
interface IPaternityRepository
{
    /**
     * Calves of the company without a sire, with their mother, batch, gestation and service order,
     * and the candidate sires already kept on the gestation.
     *
     * @param int[]|null $calfIds only these calves (pending or not), for a confirmation
     * @return list<array{
     *     calf_id: int, calf_identification: ?string, calf_sex: ?string, birth_date: string,
     *     father_id: ?int, semen_sire_id: ?int, mother_id: int, mother_identification: ?string,
     *     batch_id: ?int, batch_name: ?string, gestation_id: ?int,
     *     service_order_id: ?int, service_order_code: ?string,
     *     gestation_sires: list<array{type: string, id: ?int, semen_sire_id: ?int, identification: string}>
     * }>
     */
    public function findCalves(int $companyId, ?int $serviceOrderId = null, ?string $search = null, ?array $calfIds = null): array;

    /**
     * The calves still to be born of these mothers, shaped like findCalves (calf_id null): their
     * current gestation, service order and candidate sires, and its confirmed sire as father, so
     * the candidates and the breed of a calf can be proposed before the calving is registered.
     *
     * @param int[] $motherIds
     * @return array<int, array<string, mixed>> mother id => row
     */
    public function findExpectedCalves(int $companyId, array $motherIds, string $birthDate): array;

    /**
     * Stays of every bull in the given orders.
     *
     * @param int[] $serviceOrderIds
     * @return array<int, array<int, array{identification: string, joined_at: ?string, retired_at: ?string}>> order id => bull id => stay
     */
    public function findBullStays(array $serviceOrderIds): array;

    /**
     * Live inseminations of the given orders, keyed by "orderId:femaleCaravanId".
     *
     * @param int[] $serviceOrderIds
     * @return array<string, list<array{inseminated_on: string, semen_sire_id: int, sire_name: string, caravan_id: ?int, caravan_identification: ?string}>>
     */
    public function findInseminationEvents(array $serviceOrderIds): array;

    /**
     * Every tagged male the company holds (outside external farms), with what is needed to judge
     * whether he could sire a calf (see SireEligibility).
     *
     * @return list<SireFacts>
     */
    public function findSireOptions(int $companyId): array;

    /**
     * The same facts for the given males, wherever they are now: to check a sire chosen by id.
     *
     * @param int[] $maleIds
     * @return array<int, SireFacts> male id => facts
     */
    public function findSireFacts(array $maleIds): array;

    /**
     * Writes the sire (caravan bull or external semen sire) on the calf's lineage and marks him as
     * the confirmed sire of the gestation (added when he was not a candidate); the other candidates
     * stay unconfirmed.
     */
    public function confirm(int $calfId, ?int $fatherId, string $method, ?string $notes, ?int $gestationId, ?int $semenSireId = null): void;
}
