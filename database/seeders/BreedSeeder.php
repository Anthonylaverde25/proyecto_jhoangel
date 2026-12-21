<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class BreedSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $breeds = [
            'Angus',
            'Hereford',
            'Brangus',
            'Braford',
            'Holando',
            'Cruza',
            'Shorthorn',
            'Limousin',
            // Needed to form Brangus and Braford (D12).
            'Brahman',
        ];

        foreach ($breeds as $breed) {
            \App\Models\Breed::firstOrCreate(['name' => $breed]);
        }

        // The generic crossbred breed (SENASA GC): a calf that reaches no purity threshold.
        \App\Models\Breed::where('name', 'Cruza')->update(['is_crossbred' => true]);
    }
}
