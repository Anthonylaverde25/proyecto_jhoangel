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
 *  - Potrero Este and Corral de engorde: not drawn, so they show as "sin dibujar".
 *  - Corral de toros (no hectares declared): drawn, so it offers "Usar como superficie".
 *  - Potrero Único of the secondary company: measures 144.3 ha against 150, a field of its own, to see
 *    that each company sees only its outlines.
 *
 * Saved through the same use case as the screen, so the measures come from the same calculation. A
 * paddock that already has an outline is left as it is: re-seeding never overwrites a drawing.
 */
class PaddockBoundaryDemoSeeder extends Seeder
{
    /** paddock name => ring [lng, lat], traced over the photo on 19/12/2026 */
    public const MAIN_COMPANY = [
        'Potrero Norte' => [[-58.294042, -37.767862], [-58.28468, -37.76125], [-58.277812, -37.767468], [-58.287339, -37.773685]],
        'Potrero Sur' => [[-58.321959, -37.774999], [-58.310327, -37.767293], [-58.302073, -37.773423], [-58.313706, -37.781128]],
        'Corral de toros' => [[-58.302073, -37.761994], [-58.301242, -37.761469], [-58.300689, -37.761907], [-58.301519, -37.762432]],
    ];

    public const SECONDARY_COMPANY = [
        'Potrero Único' => [[-58.317361, -37.751086], [-58.30584, -37.742983], [-58.298141, -37.750385], [-58.309662, -37.758487]],
    ];

    public function run(DrawPaddockBoundaryUseCase $draw, IPaddockBoundaryRepository $boundaries): void
    {
        $context = app(ICompanyContext::class);
        $previous = $context->getCompanyId();
        $main = Company::query()->orderBy('id')->first();
        $secondary = Company::query()->where('name', SecondaryCompanyLivestockSeeder::COMPANY_NAME)->first();

        foreach ([[$main, self::MAIN_COMPANY], [$secondary, self::SECONDARY_COMPANY]] as [$company, $outlines]) {
            if ($company === null) {
                continue;
            }

            $companyId = (int) $company->id;
            $context->setCompanyId($companyId);

            foreach ($outlines as $name => $corners) {
                // An archived paddock keeps whatever it had: its outline is not redrawn (DI2).
                $paddockId = DB::table('paddocks')->where('company_id', $companyId)->where('name', $name)->where('is_active', true)->value('id');
                if ($paddockId === null) {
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
