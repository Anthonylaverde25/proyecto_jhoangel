<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\UseCases\Paddocks\DrawPaddockBoundaryUseCase;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Interfaces\IPaddockBoundaryRepository;
use App\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Outlines of the seeded paddocks over real fields next to INTA Balcarce (route 226), so the map has
 * something to show after a refresh (E4). Each one tests a case of the screens:
 *
 *  - Potrero Norte (100 ha declared): measures 98.1 ha, within 5 %: no warning.
 *  - Potrero Sur (120 ha declared): measures 131.8 ha, +9.9 %: warning and "Usar las medidas".
 *  - Potrero Este (80 ha declared): measures 77.8 ha, within 5 %: no warning.
 *  - Corral de toros and Corral de engorde (no hectares declared): drawn, so they offer "Usar como superficie".
 *  - Potrero Oeste, Potrero Chico, Potrero Bajo and La Avena (secondary company), the paddocks of
 *    PaddockCoverDemoSeeder: within 5 % of their 90, 40, 60 and 40 ha.
 *  - The six (TEST) paddocks, when their scenario was seeded: fields around the others, none overlapping.
 *  - Potrero Único of the secondary company: measures 144.3 ha against 150, a field of its own, to see
 *    that each company sees only its outlines.
 *
 * Saved through the same use case as the screen, so the measures come from the same calculation. A
 * paddock that already has an outline is left as it is: re-seeding never overwrites a drawing.
 */
class PaddockBoundaryDemoSeeder extends Seeder
{
    /** paddock name => ring [lng, lat], traced over the photo on 19/12/2026 and 22/12/2026 */
    public const MAIN_COMPANY = [
        'Potrero Norte' => [[-58.294042, -37.767862], [-58.28468, -37.76125], [-58.277812, -37.767468], [-58.287339, -37.773685]],
        'Potrero Sur' => [[-58.321959, -37.774999], [-58.310327, -37.767293], [-58.302073, -37.773423], [-58.313706, -37.781128]],
        'Corral de toros' => [[-58.302073, -37.761994], [-58.301242, -37.761469], [-58.300689, -37.761907], [-58.301519, -37.762432]],
        'Potrero Este' => [[-58.2719, -37.760213], [-58.265791, -37.764458], [-58.267465, -37.766315], [-58.274494, -37.771918], [-58.278636, -37.768934], [-58.277548, -37.767508], [-58.278845, -37.766248]],
        'Corral de engorde' => [[-58.304903, -37.764811], [-58.303855, -37.763916], [-58.303017, -37.76448], [-58.304065, -37.765408]],
        'Potrero Oeste' => [[-58.326868, -37.768705], [-58.319631, -37.762464], [-58.326868, -37.756569], [-58.334545, -37.762868]],
        'Potrero Chico' => [[-58.286731, -37.773502], [-58.279054, -37.768937], [-58.274887, -37.771884], [-58.28271, -37.776565]],
        'Potrero Bajo' => [[-58.293896, -37.779571], [-58.285196, -37.783154], [-58.288486, -37.788644], [-58.297332, -37.784945]],
    ];

    /** Paddocks of GrowingHeifersServiceTestSeeder, drawn only when that scenario was seeded. */
    public const TEST_SCENARIO = [
        'Norte (TEST)' => [[-58.267214, -37.766513], [-58.260938, -37.771023], [-58.268134, -37.777323], [-58.274159, -37.772217]],
        'Loma (TEST)' => [[-58.2942, -37.768304], [-58.284159, -37.776958], [-58.288301, -37.77971], [-58.299304, -37.77414]],
        'Este (TEST)' => [[-58.25985, -37.759285], [-58.254244, -37.763131], [-58.260771, -37.770492], [-58.267005, -37.766348]],
        'Sur (TEST)' => [[-58.27441, -37.772416], [-58.269222, -37.776792], [-58.277757, -37.782927], [-58.284786, -37.781667]],
        'Oeste (TEST)' => [[-58.3193, -37.762579], [-58.311461, -37.767652], [-58.320474, -37.77362], [-58.326594, -37.768978]],
        'Bajo (TEST)' => [[-58.32672, -37.76921], [-58.321103, -37.773455], [-58.329026, -37.780318], [-58.334811, -37.775875]],
    ];

    public const SECONDARY_COMPANY = [
        'Potrero Único' => [[-58.317361, -37.751086], [-58.30584, -37.742983], [-58.298141, -37.750385], [-58.309662, -37.758487]],
        'La Avena' => [[-58.287755, -37.752119], [-58.282783, -37.755239], [-58.288339, -37.759805], [-58.293311, -37.756627]],
    ];

    public function run(DrawPaddockBoundaryUseCase $draw, IPaddockBoundaryRepository $boundaries): void
    {
        $context = app(ICompanyContext::class);
        $previous = $context->getCompanyId();
        $main = Company::query()->orderBy('id')->first();
        $secondary = Company::query()->where('name', SecondaryCompanyLivestockSeeder::COMPANY_NAME)->first();

        foreach ([[$main, self::MAIN_COMPANY + self::TEST_SCENARIO], [$secondary, self::SECONDARY_COMPANY]] as [$company, $outlines]) {
            if ($company === null) {
                continue;
            }

            $companyId = (int) $company->id;
            $context->setCompanyId($companyId);

            foreach ($outlines as $name => $corners) {
                // An archived paddock keeps whatever it had: its outline is not redrawn (DI2).
                $paddockId = DB::table('paddocks')->where('company_id', $companyId)->where('name', $name)->where('is_active', true)->value('id');
                if ($paddockId === null) {
                    if (isset(self::TEST_SCENARIO[$name])) {
                        continue;
                    }
                    $this->command?->warn(sprintf('PaddockBoundaryDemoSeeder: "%s" was not found among the active paddocks. Skipping.', $name));

                    continue;
                }

                if ($boundaries->currentOf((int) $paddockId, $companyId) !== null) {
                    continue;
                }

                $draw((int) $paddockId, $companyId, ['type' => 'Polygon', 'coordinates' => [[...$corners, $corners[0]]]], null);
            }
        }

        // The seeders after this one work on the company that was active before it.
        if ($previous !== null) {
            $context->setCompanyId($previous);
        }
    }
}
