<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\ValueObjects\MaleServiceAge;

interface IMaleServiceAgeRepository
{
    public function forCompany(int $companyId): MaleServiceAge;

    public function save(int $companyId, MaleServiceAge $age): void;
}
