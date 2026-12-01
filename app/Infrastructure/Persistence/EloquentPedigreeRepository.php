<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\VitalStatus;
use App\Core\Interfaces\IPedigreeRepository;
use App\Core\ValueObjects\AnimalLabel;
use App\Core\ValueObjects\Genetics\PedigreeGraph;
use App\Core\ValueObjects\Genetics\PedigreeNode;
use App\Core\ValueObjects\TerminalBatchTypes;
use Illuminate\Support\Facades\DB;

/**
 * Loads the complete company-scoped pedigree graph from Eloquent/DB with per-request caching.
 * Never leaks data from other companies on cross-company transfers.
 */
final class EloquentPedigreeRepository implements IPedigreeRepository
{
    /** @var array<int, PedigreeGraph> */
    private array $cache = [];

    public function graphForCompany(int $companyId): PedigreeGraph
    {
        if (isset($this->cache[$companyId])) {
            return $this->cache[$companyId];
        }

        $caravanRows = DB::table('caravans as c')
            ->leftJoin('caravan_lineage as l', 'l.caravan_id', '=', 'c.id')
            ->leftJoin('caravan_gestations as g', 'g.id', '=', 'l.gestation_id')
            ->leftJoin('service_orders as so', 'so.id', '=', 'g.service_order_id')
            ->leftJoin('breeds as br', 'br.id', '=', 'c.breed_id')
            ->leftJoin('animal_categories as ac', 'ac.id', '=', 'c.category_id')
            ->leftJoin('animal_subcategories as asc_sub', 'asc_sub.id', '=', 'c.subcategory_id')
            ->leftJoin('batches as b', 'b.id', '=', 'c.batch_id')
            ->leftJoin('batch_types as bt', 'bt.id', '=', 'b.batch_type_id')
            ->leftJoin('farms as f', 'f.id', '=', 'b.farm_id')
            ->leftJoin('caravan_deaths as cd', 'cd.caravan_id', '=', 'c.id')
            ->leftJoin('exit_order_animals as eoa', static function ($join): void {
                $join->on('eoa.caravan_id', '=', 'c.id')
                    ->where('eoa.status', '=', 'EXITED');
            })
            ->leftJoin('exit_orders as eo', 'eo.id', '=', 'eoa.exit_order_id')
            ->where('c.company_id', $companyId)
            ->select([
                'c.id',
                'c.identification',
                'c.sex',
                'c.batch_id',
                'c.category_id',
                'l.father_id',
                'l.mother_id',
                'l.semen_sire_id',
                'l.gestation_id',
                'l.birth_date',
                'l.is_nursing',
                'l.sire_identification_method',
                'g.service_order_id',
                'so.code as service_order_code',
                'br.name as breed_name',
                'ac.name as category_name',
                'ac.code as category_code',
                'asc_sub.name as subcategory_name',
                'b.name as batch_name',
                'b.farm_id as batch_farm_id',
                'bt.code as batch_type_code',
                'f.name as farm_name',
                'cd.death_date',
                'eoa.exited_at',
                'eo.code as exit_order_code',
            ])
            ->get();

        $caravansById = [];
        foreach ($caravanRows as $row) {
            $caravansById[(int) $row->id] = $row;
        }

        $semenRows = DB::table('semen_sires as ss')
            ->leftJoin('breeds as br', 'br.id', '=', 'ss.breed_id')
            ->where('ss.company_id', $companyId)
            ->select([
                'ss.id',
                'ss.name',
                'ss.registry_code',
                'ss.stud_name',
                'ss.caravan_id',
                'br.name as breed_name',
            ])
            ->get();

        $semenSiresById = [];
        $nodes = [];

        foreach ($semenRows as $ss) {
            $ssId = (int) $ss->id;
            $semenSiresById[$ssId] = $ss;

            // External semen sires (no linked own caravan) are represented as `sire:{id}` founder nodes.
            if ($ss->caravan_id === null) {
                $nodeKey = "sire:{$ssId}";
                $nodes[$nodeKey] = new PedigreeNode(
                    nodeKey: $nodeKey,
                    nodeType: PedigreeNode::TYPE_SEMEN_SIRE,
                    id: null,
                    semenSireId: $ssId,
                    identification: null,
                    label: (string) $ss->name,
                    isTagged: false,
                    sex: 'M',
                    birthDate: null,
                    breed: $ss->breed_name !== null ? (string) $ss->breed_name : null,
                    category: 'Toro (Semen)',
                    categoryId: null,
                    categoryCode: null,
                    subcategory: null,
                    fatherKey: null,
                    motherKey: null,
                    gestationId: null,
                    serviceOrderId: null,
                    serviceOrderCode: null,
                    sireIdentificationMethod: null,
                    isNursing: false,
                    batchId: null,
                    batchName: null,
                    farmName: null,
                    status: VitalStatus::EXTERNAL,
                    inHerd: false,
                    deathDate: null,
                    exitDate: null,
                    exitOrderCode: null,
                    registryCode: $ss->registry_code !== null ? (string) $ss->registry_code : null,
                    studName: $ss->stud_name !== null ? (string) $ss->stud_name : null,
                    hasCrossCompanyParent: false,
                );
            }
        }

        foreach ($caravansById as $caravanId => $row) {
            $hasCrossCompanyParent = false;

            $motherKey = null;
            $motherIdentification = null;
            if ($row->mother_id !== null) {
                $motherId = (int) $row->mother_id;
                if (isset($caravansById[$motherId])) {
                    $motherKey = "caravan:{$motherId}";
                    $motherIdentification = $caravansById[$motherId]->identification !== null
                        ? (string) $caravansById[$motherId]->identification
                        : null;
                } else {
                    $hasCrossCompanyParent = true;
                }
            }

            $fatherKey = null;
            if ($row->father_id !== null) {
                $fatherId = (int) $row->father_id;
                if (isset($caravansById[$fatherId])) {
                    $fatherKey = "caravan:{$fatherId}";
                } else {
                    $hasCrossCompanyParent = true;
                }
            } elseif ($row->semen_sire_id !== null) {
                $semenSireId = (int) $row->semen_sire_id;
                $ss = $semenSiresById[$semenSireId] ?? null;
                if ($ss === null) {
                    $hasCrossCompanyParent = true;
                } elseif ($ss->caravan_id !== null) {
                    $ownBullId = (int) $ss->caravan_id;
                    if (isset($caravansById[$ownBullId])) {
                        // SG1: own-bull semen resolves to the bull's caravan node.
                        $fatherKey = "caravan:{$ownBullId}";
                    } else {
                        $hasCrossCompanyParent = true;
                    }
                } else {
                    $fatherKey = "sire:{$semenSireId}";
                }
            }

            $status = $this->resolveVitalStatus($row);
            $identification = $row->identification !== null ? (string) $row->identification : null;
            $sex = $row->sex !== null ? (string) $row->sex : null;
            $isTagged = $identification !== null && trim($identification) !== '';

            $nodeKey = "caravan:{$caravanId}";
            $nodes[$nodeKey] = new PedigreeNode(
                nodeKey: $nodeKey,
                nodeType: PedigreeNode::TYPE_CARAVAN,
                id: $caravanId,
                semenSireId: null,
                identification: $identification,
                label: AnimalLabel::of($identification, $motherIdentification, $sex),
                isTagged: $isTagged,
                sex: $sex,
                birthDate: $this->formatDate($row->birth_date),
                breed: $row->breed_name !== null ? (string) $row->breed_name : null,
                category: $row->category_name !== null
                    ? (string) $row->category_name
                    : ($row->category_code !== null ? (string) $row->category_code : null),
                categoryId: $row->category_id !== null ? (int) $row->category_id : null,
                categoryCode: $row->category_code !== null ? (string) $row->category_code : null,
                subcategory: $row->subcategory_name !== null ? (string) $row->subcategory_name : null,
                fatherKey: $fatherKey,
                motherKey: $motherKey,
                gestationId: $row->gestation_id !== null ? (int) $row->gestation_id : null,
                serviceOrderId: $row->service_order_id !== null ? (int) $row->service_order_id : null,
                serviceOrderCode: $row->service_order_code !== null ? (string) $row->service_order_code : null,
                sireIdentificationMethod: $row->sire_identification_method !== null ? (string) $row->sire_identification_method : null,
                isNursing: (bool) ($row->is_nursing ?? false),
                batchId: $row->batch_id !== null ? (int) $row->batch_id : null,
                batchName: $row->batch_name !== null ? (string) $row->batch_name : null,
                farmName: $row->farm_name !== null ? (string) $row->farm_name : null,
                status: $status,
                inHerd: $status->isInHerd(),
                deathDate: $this->formatDate($row->death_date),
                exitDate: $this->formatDate($row->exited_at),
                exitOrderCode: $row->exit_order_code !== null ? (string) $row->exit_order_code : null,
                registryCode: null,
                studName: null,
                hasCrossCompanyParent: $hasCrossCompanyParent,
            );
        }

        return $this->cache[$companyId] = new PedigreeGraph($nodes);
    }

    public function flushCache(?int $companyId = null): void
    {
        if ($companyId === null) {
            $this->cache = [];

            return;
        }

        unset($this->cache[$companyId]);
    }

    private function resolveVitalStatus(object $row): VitalStatus
    {
        if ($row->death_date !== null || $row->batch_type_code === TerminalBatchTypes::DEATH) {
            return VitalStatus::DEAD;
        }

        if ($row->exited_at !== null || $row->batch_type_code === TerminalBatchTypes::EXIT) {
            return VitalStatus::EXITED;
        }

        // Strictly batches.farm_id IS NOT NULL (never provider_id).
        if ($row->batch_farm_id !== null) {
            return VitalStatus::EXTERNAL;
        }

        return VitalStatus::IN_HERD;
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $str = (string) $value;

        return $str !== '' ? substr($str, 0, 10) : null;
    }
}
