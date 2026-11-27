<?php

declare(strict_types=1);

namespace Tests\Feature\Semen;

use App\Models\Caravan;
use App\Models\CaravanGestation;
use App\Models\CaravanLineage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Insemination\InseminationTestCase;

/**
 * Semen S-C: AI sires flow from live inseminations into gestation_sires, tacto suggestions (P8:
 * ±10 days), calving lineage (semen_sire_id for external bulls, father_id for own bulls via SG1)
 * and pending paternity.
 */
class SemenGenealogyTest extends InseminationTestCase
{
    public function test_single_external_semen_sire_is_confirmed_at_tacto_and_inherited_at_birth(): void
    {
        [$cow] = $this->cows(1);
        $orderId = (int) $this->startAi([$cow], [], now()->subDays(120)->toDateString())->assertStatus(201)->json('id');
        $this->inseminate($orderId, [$this->row($cow, $this->lotA, date: now()->subDays(115)->toDateString())])->assertStatus(201);

        $this->apiAs('POST', "/caravans/{$cow->id}/gestation-diagnosis", [
            'service_order_id' => $orderId,
            'is_pregnant' => true,
            'gestation_months' => 3.5,
            'diagnosis_date' => now()->subDays(5)->toDateString(),
        ])->assertSuccessful();

        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => now()->subDays(5)->toDateString(),
        ])->assertOk();

        $gestation = CaravanGestation::where('caravan_id', $cow->id)->where('is_current', true)->firstOrFail();
        $semenSireId = (int) DB::table('item_semen_details')->where('item_id', $this->semenItem)->value('semen_sire_id');
        $pivot = DB::table('gestation_sires')->where('gestation_id', $gestation->id)->first();
        $this->assertNotNull($pivot);
        $this->assertNull($pivot->sire_id);
        $this->assertSame($semenSireId, (int) $pivot->semen_sire_id);
        $this->assertTrue((bool) $pivot->is_confirmed);

        $birth = $this->apiAs('POST', '/caravans/bulk-birth', [
            'births' => [[
                'calf_identification' => 'IA-CALF-EXT-' . Str::random(4),
                'calf_sex' => 'H',
                'calf_category' => 'ternera',
                'calf_teeth' => 0,
                'calf_weight' => 36.0,
                'birth_date' => now()->toDateString(),
                'batch_id' => $this->rodeo->id,
                'mother_id' => $cow->id,
                'father_id' => null,
                'gestation_id' => $gestation->id,
            ]],
        ])->assertStatus(201)->json();

        $calfId = (int) $birth[0]['id'];
        $lineage = CaravanLineage::where('caravan_id', $calfId)->firstOrFail();
        $this->assertNull($lineage->father_id);
        $this->assertSame($semenSireId, (int) $lineage->semen_sire_id);
        $this->assertSame('operational', $lineage->sire_identification_method);
        $this->assertSame($semenSireId, $birth[0]['lineage']['semen_sire_id']);

        // Not pending paternity because external semen sire is already confirmed.
        $pendingIds = array_column($this->apiAs('GET', '/paternity/pending')->assertOk()->json(), 'calf_id');
        $this->assertNotContains($calfId, $pendingIds);
    }

    public function test_own_bull_semen_resolves_to_caravan_id_sg1(): void
    {
        $ownBull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $ownSemenSireId = (int) $this->apiAs('POST', '/semen/sires', [
            'name' => 'Toro Propio IA',
            'caravan_id' => $ownBull->id,
        ])->assertStatus(201)->json('id');

        $doc = $this->receipt([$this->receiptLine($ownSemenSireId, 'OWN-L1', 10, '500')])->assertStatus(201)->json();
        $ownItemId = (int) $doc['lines'][0]['item']['id'];
        $ownLotId = $this->lotId($ownItemId, 'OWN-L1');

        [$cow] = $this->cows(1);
        $orderId = (int) $this->startAi([$cow], [], now()->subDays(120)->toDateString())->assertStatus(201)->json('id');
        $this->inseminate($orderId, [
            $this->row($cow, $ownLotId, date: now()->subDays(115)->toDateString(), item: $ownItemId),
        ])->assertStatus(201);

        $this->apiAs('POST', "/caravans/{$cow->id}/gestation-diagnosis", [
            'service_order_id' => $orderId,
            'is_pregnant' => true,
            'gestation_months' => 3.5,
            'diagnosis_date' => now()->subDays(5)->toDateString(),
        ])->assertSuccessful();

        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => now()->subDays(5)->toDateString(),
        ])->assertOk();

        $gestation = CaravanGestation::where('caravan_id', $cow->id)->where('is_current', true)->firstOrFail();
        $pivot = DB::table('gestation_sires')->where('gestation_id', $gestation->id)->first();
        $this->assertSame($ownBull->id, (int) $pivot->sire_id);
        $this->assertNull($pivot->semen_sire_id);
        $this->assertTrue((bool) $pivot->is_confirmed);

        $birth = $this->apiAs('POST', '/caravans/bulk-birth', [
            'births' => [[
                'calf_identification' => 'IA-CALF-OWN-' . Str::random(4),
                'calf_sex' => 'M',
                'calf_category' => 'ternero',
                'calf_teeth' => 0,
                'birth_date' => now()->toDateString(),
                'batch_id' => $this->rodeo->id,
                'mother_id' => $cow->id,
                'gestation_id' => $gestation->id,
            ]],
        ])->assertStatus(201)->json();

        $lineage = CaravanLineage::where('caravan_id', (int) $birth[0]['id'])->firstOrFail();
        $this->assertSame($ownBull->id, (int) $lineage->father_id);
        $this->assertNull($lineage->semen_sire_id);
    }

    public function test_two_semen_sires_suggest_by_p8_tolerance_at_tacto_and_confirm_in_pending_paternity(): void
    {
        $sireB = $this->sire('Segundo Toro Externo');
        $docB = $this->receipt([$this->receiptLine($sireB, 'LB-1', 10, '1200')])->assertStatus(201)->json();
        $itemB = (int) $docB['lines'][0]['item']['id'];
        $lotB = $this->lotId($itemB, 'LB-1');
        $sireA = (int) DB::table('item_semen_details')->where('item_id', $this->semenItem)->value('semen_sire_id');

        [$cow] = $this->cows(1);
        $orderId = (int) $this->startAi([$cow], [], now()->subDays(120)->toDateString())->assertStatus(201)->json('id');
        // Two live inseminations 25 days apart: first with sireA (110d ago), repeat with sireB (85d ago).
        $this->inseminate($orderId, [
            $this->row($cow, $this->lotA, date: now()->subDays(110)->toDateString()),
            $this->row($cow, $lotB, date: now()->subDays(85)->toDateString(), item: $itemB),
        ])->assertStatus(201);

        // Tacto 5 days ago with 3.5 months (~107 days) -> conception ~112 days ago (within ±10d of sireA, not sireB).
        $this->apiAs('POST', "/caravans/{$cow->id}/gestation-diagnosis", [
            'service_order_id' => $orderId,
            'is_pregnant' => true,
            'gestation_months' => 3.5,
            'diagnosis_date' => now()->subDays(5)->toDateString(),
        ])->assertSuccessful();

        $diagnosis = $this->apiAs('GET', "/service-orders/{$orderId}/diagnosis")->assertOk()->json();
        $femaleDiag = collect($diagnosis['females'])->firstWhere('female_caravan_id', $cow->id);
        $this->assertCount(2, $femaleDiag['sire_candidates']);
        $this->assertNull($femaleDiag['confirmed_sire_id']);
        $this->assertNull($femaleDiag['confirmed_semen_sire_id']);
        // ST1: suggested, never auto-confirmed.
        $this->assertSame('semen_sire', $femaleDiag['suggested_sire']['type']);
        $this->assertSame($sireA, $femaleDiag['suggested_sire']['semen_sire_id']);

        $this->apiAs('POST', "/service-orders/{$orderId}/close-diagnosis", [
            'closing_date' => now()->subDays(5)->toDateString(),
        ])->assertOk();

        $gestation = CaravanGestation::where('caravan_id', $cow->id)->where('is_current', true)->firstOrFail();
        $this->assertSame(2, DB::table('gestation_sires')->where('gestation_id', $gestation->id)->count());
        $this->assertSame(0, DB::table('gestation_sires')->where('gestation_id', $gestation->id)->where('is_confirmed', true)->count());

        $calfId = (int) $this->apiAs('POST', '/caravans/bulk-birth', [
            'births' => [[
                'calf_identification' => 'IA-PEND-' . Str::random(4),
                'calf_sex' => 'H',
                'calf_category' => 'ternera',
                'calf_teeth' => 0,
                'birth_date' => now()->toDateString(),
                'batch_id' => $this->rodeo->id,
                'mother_id' => $cow->id,
                'gestation_id' => $gestation->id,
            ]],
        ])->assertStatus(201)->json('0.id');

        // Wait in pending paternity with both semen sires as candidates.
        $pending = collect($this->apiAs('GET', '/paternity/pending')->assertOk()->json())->firstWhere('calf_id', $calfId);
        $this->assertNotNull($pending);
        $this->assertEqualsCanonicalizing([$sireA, $sireB], array_column($pending['candidates'], 'semen_sire_id'));

        // Reject 422 if both father_id and semen_sire_id are sent.
        $bull = $this->bullIn('ANTHONY-TORO-TEST-004', $this->bullPaddock);
        $this->apiAs('POST', '/paternity/confirmations', [
            'confirmations' => [[
                'calf_id' => $calfId,
                'father_id' => $bull->id,
                'semen_sire_id' => $sireA,
                'method' => 'operational',
            ]],
        ])->assertStatus(422);

        // Confirm external semen sire A.
        $this->apiAs('POST', '/paternity/confirmations', [
            'confirmations' => [[
                'calf_id' => $calfId,
                'semen_sire_id' => $sireA,
                'method' => 'operational',
                'notes' => 'Fecha de IATF coincide con primera dosis',
            ]],
        ])->assertOk()->assertJson(['confirmed' => 1, 'warnings' => []]);

        $lineage = CaravanLineage::where('caravan_id', $calfId)->firstOrFail();
        $this->assertNull($lineage->father_id);
        $this->assertSame($sireA, (int) $lineage->semen_sire_id);
        $this->assertTrue((bool) DB::table('gestation_sires')->where('gestation_id', $gestation->id)->where('semen_sire_id', $sireA)->value('is_confirmed'));

        $afterPending = collect($this->apiAs('GET', '/paternity/pending')->assertOk()->json())->firstWhere('calf_id', $calfId);
        $this->assertNull($afterPending);
    }
}
