<?php

declare(strict_types=1);

namespace Tests\Unit\Genetics;

use App\Core\Enums\InbreedingRisk;
use App\Core\Enums\VitalStatus;
use App\Core\Services\Genetics\BloodlineAnalyzer;
use App\Core\Services\Genetics\KinshipCalculator;
use App\Core\Services\Genetics\PedigreeCompleteness;
use App\Core\ValueObjects\Genetics\PedigreeGraph;
use App\Core\ValueObjects\Genetics\PedigreeNode;
use PHPUnit\Framework\TestCase;

class KinshipCalculatorTest extends TestCase
{
    private function caravanNode(
        int $id,
        string $sex,
        ?int $fatherId = null,
        ?int $motherId = null,
        ?int $semenSireId = null,
        ?string $breed = 'Angus',
        ?string $ident = null,
    ): PedigreeNode {
        $label = $ident ?? "C-{$id}";

        return new PedigreeNode(
            nodeKey: "caravan:{$id}",
            nodeType: PedigreeNode::TYPE_CARAVAN,
            id: $id,
            semenSireId: null,
            identification: $label,
            label: $label,
            isTagged: true,
            sex: $sex,
            birthDate: null, // Intentionally null to prove topological rank never relies on birth_date.
            breed: $breed,
            category: $sex === 'M' ? 'Toro' : 'Vaca',
            categoryId: null,
            categoryCode: null,
            subcategory: null,
            fatherKey: $fatherId !== null ? "caravan:{$fatherId}" : ($semenSireId !== null ? "sire:{$semenSireId}" : null),
            motherKey: $motherId !== null ? "caravan:{$motherId}" : null,
            gestationId: null,
            serviceOrderId: null,
            serviceOrderCode: null,
            sireIdentificationMethod: null,
            isNursing: false,
            batchId: 1,
            batchName: 'Rodeo 1',
            farmName: null,
            status: VitalStatus::IN_HERD,
            inHerd: true,
            deathDate: null,
            exitDate: null,
            exitOrderCode: null,
            registryCode: null,
            studName: null,
            hasCrossCompanyParent: false,
        );
    }

    private function semenNode(int $id, string $name = 'Ext Semen Sire', ?string $breed = 'Hereford'): PedigreeNode
    {
        return new PedigreeNode(
            nodeKey: "sire:{$id}",
            nodeType: PedigreeNode::TYPE_SEMEN_SIRE,
            id: null,
            semenSireId: $id,
            identification: null,
            label: $name,
            isTagged: false,
            sex: 'M',
            birthDate: null,
            breed: $breed,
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
            registryCode: 'HBA-999',
            studName: 'Cabaña Sur',
            hasCrossCompanyParent: false,
        );
    }

    private function assertInbreedingMatchesCommonAncestors(PedigreeGraph $graph, string $nodeKey, float $expectedF, InbreedingRisk $expectedRisk): void
    {
        $calc = new KinshipCalculator($graph);
        $res = $calc->inbreedingResult($nodeKey);

        $this->assertSame($expectedRisk, $res->risk);
        $this->assertEqualsWithDelta($expectedF, $res->f, 0.0001);

        $sum = array_sum(array_column($res->commonAncestors, 'contribution'));
        $this->assertEqualsWithDelta($expectedF, $sum, 0.0001, 'Sum of commonAncestors contributions must equal exact F_X');
    }

    public function test_seven_textbook_inbreeding_cases_and_common_ancestor_sum(): void
    {
        // Case 1: Sire x Daughter (and Dam x Son) -> 25.0% CRITICAL
        $nodes1 = [
            'caravan:1' => $this->caravanNode(1, 'M'),
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'H', fatherId: 1, motherId: 2),
            'caravan:4' => $this->caravanNode(4, 'H', fatherId: 1, motherId: 3), // Sire x Daughter
            'caravan:5' => $this->caravanNode(5, 'M', fatherId: 1, motherId: 2),
            'caravan:6' => $this->caravanNode(6, 'H', fatherId: 5, motherId: 2), // Son x Dam
        ];
        $g1 = new PedigreeGraph($nodes1);
        $this->assertInbreedingMatchesCommonAncestors($g1, 'caravan:4', 25.0, InbreedingRisk::CRITICAL);
        $this->assertInbreedingMatchesCommonAncestors($g1, 'caravan:6', 25.0, InbreedingRisk::CRITICAL);

        // Case 2: Full siblings -> 25.0% CRITICAL
        $nodes2 = [
            'caravan:1' => $this->caravanNode(1, 'M'),
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'M', fatherId: 1, motherId: 2),
            'caravan:4' => $this->caravanNode(4, 'H', fatherId: 1, motherId: 2),
            'caravan:5' => $this->caravanNode(5, 'H', fatherId: 3, motherId: 4),
        ];
        $this->assertInbreedingMatchesCommonAncestors(new PedigreeGraph($nodes2), 'caravan:5', 25.0, InbreedingRisk::CRITICAL);

        // Case 3: Half-siblings whose common sire ALSO has registered parents (no double counting!) -> 12.5% HIGH
        $nodes3 = [
            'caravan:10' => $this->caravanNode(10, 'M'), // paternal grandsire of common sire
            'caravan:11' => $this->caravanNode(11, 'H'),
            'caravan:1' => $this->caravanNode(1, 'M', fatherId: 10, motherId: 11), // common sire
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'H'),
            'caravan:4' => $this->caravanNode(4, 'M', fatherId: 1, motherId: 2),
            'caravan:5' => $this->caravanNode(5, 'H', fatherId: 1, motherId: 3),
            'caravan:6' => $this->caravanNode(6, 'H', fatherId: 4, motherId: 5),
        ];
        $this->assertInbreedingMatchesCommonAncestors(new PedigreeGraph($nodes3), 'caravan:6', 12.5, InbreedingRisk::HIGH);

        // Case 4: Grandfather x Granddaughter -> 12.5% HIGH
        $nodes4 = [
            'caravan:1' => $this->caravanNode(1, 'M'),
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'M'),
            'caravan:4' => $this->caravanNode(4, 'H', fatherId: 1, motherId: 2),
            'caravan:5' => $this->caravanNode(5, 'H', fatherId: 3, motherId: 4),
            'caravan:6' => $this->caravanNode(6, 'H', fatherId: 1, motherId: 5),
        ];
        $this->assertInbreedingMatchesCommonAncestors(new PedigreeGraph($nodes4), 'caravan:6', 12.5, InbreedingRisk::HIGH);

        // Case 5: Uncle (half-brother of father) x Niece -> 6.25% MODERATE
        $nodes5 = [
            'caravan:1' => $this->caravanNode(1, 'M'),
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'H'),
            'caravan:4' => $this->caravanNode(4, 'H'),
            'caravan:5' => $this->caravanNode(5, 'M', fatherId: 1, motherId: 2), // Uncle
            'caravan:6' => $this->caravanNode(6, 'M', fatherId: 1, motherId: 3), // Father of niece
            'caravan:7' => $this->caravanNode(7, 'H', fatherId: 6, motherId: 4), // Niece
            'caravan:8' => $this->caravanNode(8, 'H', fatherId: 5, motherId: 7),
        ];
        $this->assertInbreedingMatchesCommonAncestors(new PedigreeGraph($nodes5), 'caravan:8', 6.25, InbreedingRisk::MODERATE);

        // Case 6: First cousins -> 6.25% MODERATE
        $nodes6 = [
            'caravan:1' => $this->caravanNode(1, 'M'),
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'M', fatherId: 1, motherId: 2),
            'caravan:4' => $this->caravanNode(4, 'M', fatherId: 1, motherId: 2),
            'caravan:5' => $this->caravanNode(5, 'H'),
            'caravan:6' => $this->caravanNode(6, 'H'),
            'caravan:7' => $this->caravanNode(7, 'M', fatherId: 3, motherId: 5),
            'caravan:8' => $this->caravanNode(8, 'H', fatherId: 4, motherId: 6),
            'caravan:9' => $this->caravanNode(9, 'H', fatherId: 7, motherId: 8),
        ];
        $this->assertInbreedingMatchesCommonAncestors(new PedigreeGraph($nodes6), 'caravan:9', 6.25, InbreedingRisk::MODERATE);

        // Case 7: Sire x Daughter where Sire is already child of half-siblings (F_A = 12.5%) -> 28.125% CRITICAL
        $nodes7 = [
            'caravan:1' => $this->caravanNode(1, 'M'),
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'H'),
            'caravan:4' => $this->caravanNode(4, 'M', fatherId: 1, motherId: 2),
            'caravan:5' => $this->caravanNode(5, 'H', fatherId: 1, motherId: 3),
            'caravan:6' => $this->caravanNode(6, 'M', fatherId: 4, motherId: 5), // F_6 = 12.5%
            'caravan:7' => $this->caravanNode(7, 'H'), // unrelated dam
            'caravan:8' => $this->caravanNode(8, 'H', fatherId: 6, motherId: 7), // daughter of 6
            'caravan:9' => $this->caravanNode(9, 'H', fatherId: 6, motherId: 8), // 6 x 8 -> 25% * 1.125 = 28.125%
        ];
        $this->assertInbreedingMatchesCommonAncestors(new PedigreeGraph($nodes7), 'caravan:9', 28.125, InbreedingRisk::CRITICAL);
    }

    public function test_external_semen_sire_half_siblings_yield_12_5_percent(): void
    {
        $graph = new PedigreeGraph([
            'sire:50' => $this->semenNode(50, 'CH7H-TORO'),
            'caravan:1' => $this->caravanNode(1, 'H'),
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'M', semenSireId: 50, motherId: 1),
            'caravan:4' => $this->caravanNode(4, 'H', semenSireId: 50, motherId: 2),
            'caravan:5' => $this->caravanNode(5, 'H', fatherId: 3, motherId: 4),
        ]);

        $this->assertInbreedingMatchesCommonAncestors($graph, 'caravan:5', 12.5, InbreedingRisk::HIGH);
    }

    public function test_missing_parent_returns_unknown_and_strict_kinship_semantics(): void
    {
        $graph = new PedigreeGraph([
            'caravan:1' => $this->caravanNode(1, 'M'),
            'caravan:2' => $this->caravanNode(2, 'H'),
            'caravan:3' => $this->caravanNode(3, 'M', fatherId: 1, motherId: 2),
            'caravan:4' => $this->caravanNode(4, 'H'), // G1 == 0
            'caravan:5' => $this->caravanNode(5, 'H', fatherId: 1, motherId: 2), // full sibling of 3
        ]);

        $calc = new KinshipCalculator($graph);

        // Animal 1 (no parents) -> UNKNOWN, f = null
        $res1 = $calc->inbreedingResult('caravan:1');
        $this->assertSame(InbreedingRisk::UNKNOWN, $res1->risk);
        $this->assertNull($res1->f);

        // Animal 3 (G1=2) x Animal 4 (G1=0), phi=0 -> UNKNOWN, f = null (never 0% Exogamia)
        $off = $calc->offspringInbreedingResult('caravan:3', 'caravan:4');
        $this->assertSame(InbreedingRisk::UNKNOWN, $off->risk);
        $this->assertNull($off->f);

        // Animal 1 (G1=0) x Animal 5 (daughter, G1=2), phi=0.25 -> CRITICAL 25.0%
        $fatherDaughter = $calc->offspringInbreedingResult('caravan:1', 'caravan:5');
        $this->assertSame(InbreedingRisk::CRITICAL, $fatherDaughter->risk);
        $this->assertSame(25.0, $fatherDaughter->f);
    }

    public function test_cycle_guard_terminates_safely_and_detects_cycles(): void
    {
        $graph = new PedigreeGraph([
            'caravan:1' => $this->caravanNode(1, 'M', fatherId: 2),
            'caravan:2' => $this->caravanNode(2, 'M', fatherId: 1), // Corrupt cycle in DB
            'caravan:3' => $this->caravanNode(3, 'H', fatherId: 1, motherId: null),
        ]);

        $calc = new KinshipCalculator($graph);
        $phi = $calc->kinship('caravan:1', 'caravan:2');
        $this->assertIsFloat($phi);
        $this->assertGreaterThanOrEqual(0.0, $phi);

        // Assigning descendant (3) as parent of ancestor (1) must be flagged as a cycle
        $this->assertTrue($graph->wouldCreateCycle('caravan:1', 'caravan:3'));
        $this->assertTrue($graph->wouldCreateCycle('caravan:1', 'caravan:1'));
    }

    public function test_bloodline_analyzer_and_completeness_preserve_unknown_gaps(): void
    {
        $graph = new PedigreeGraph([
            'sire:77' => $this->semenNode(77, 'EXT-BULL', 'Angus'),
            'caravan:10' => $this->caravanNode(10, 'H', breed: 'Hereford', ident: 'V-010'),
            'caravan:20' => $this->caravanNode(20, 'H', semenSireId: 77, motherId: 10, breed: 'Cruza', ident: 'V-020'),
            'caravan:30' => $this->caravanNode(30, 'M', breed: 'Angus', ident: 'TR-030'), // sire has no parents
            'caravan:40' => $this->caravanNode(40, 'H', fatherId: 30, motherId: 20, breed: 'Cruza', ident: 'VQ-040'),
        ]);

        // Founders of 40: TR-030 (G1, 50% Angus), sire:77 (G2, 25% Angus), V-010 (G2, 25% Hereford) -> 100% known
        // Wait: remove V-010's mother? Already null. Let's test another calf with missing parent at G2:
        $graphGap = new PedigreeGraph([
            'caravan:1' => $this->caravanNode(1, 'M', breed: 'Angus', ident: 'TR-1'),
            'caravan:2' => $this->caravanNode(2, 'H', breed: 'Hereford', ident: 'V-2'), // father unknown, mother known
            'caravan:3' => $this->caravanNode(3, 'H', fatherId: 1, motherId: 10, breed: 'Cruza', ident: 'VQ-3'),
            'caravan:10' => $this->caravanNode(10, 'H', fatherId: null, motherId: 2, breed: 'Hereford', ident: 'V-10'),
        ]);

        $bloodline = (new BloodlineAnalyzer())->analyze('caravan:3', $graphGap);
        $this->assertSame('CONFIRMED_CARAVAN', $bloodline['sire_status']);
        $this->assertSame(75.0, $bloodline['known_blood_pct']);
        $this->assertSame(25.0, $bloodline['unknown_origin_pct']);
        $this->assertEqualsWithDelta(100.0, $bloodline['known_blood_pct'] + $bloodline['unknown_origin_pct'], 0.01);
        $this->assertSame(75.0, $bloodline['breed_composition']['known_pct']);
        $this->assertSame(25.0, $bloodline['breed_composition']['unknown_pct']);
        $this->assertSame(['TR-1'], $bloodline['paternal_line']['path']);
        $this->assertSame(['V-10', 'V-2'], $bloodline['maternal_line']['path']);

        $completeness = (new PedigreeCompleteness())->analyze('caravan:3', $graphGap, 3);
        $this->assertSame([100.0, 25.0, 0.0], $completeness['by_generation']);
        $this->assertSame([2, 1, 0], $completeness['known_by_generation']);
        $this->assertSame([2, 4, 8], $completeness['possible_by_generation']);
        $this->assertSame(2, $completeness['max_depth_known']);
        $this->assertSame(25.0, $completeness['index_5g']);
    }
}
