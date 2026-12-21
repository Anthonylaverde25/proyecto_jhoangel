<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\PaddockBoundaryEntity;
use App\Core\ValueObjects\PaddockBoundaryView;

/**
 * Versions of paddock outlines. Every query filters by company explicitly. Listings never carry
 * polygons for anything but the map.
 */
interface IPaddockBoundaryRepository
{
    public function currentOf(int $paddockId, int $companyId): ?PaddockBoundaryEntity;

    public function create(PaddockBoundaryEntity $boundary): PaddockBoundaryEntity;

    /** Closes a current version: current_paddock_id NULL, superseded_at set. */
    public function supersede(PaddockBoundaryEntity $boundary): void;

    /** The current outline of one paddock as the map shows it. */
    public function currentView(int $paddockId, int $companyId): ?PaddockBoundaryView;

    /** The current outline of every paddock of the company, active or not (MP9). @return list<PaddockBoundaryView> */
    public function currentViews(int $companyId): array;

    /**
     * Centroids of the other current outlines, read from their stored measures (no polygons).
     *
     * @return list<array{0: float, 1: float}> [lng, lat]
     */
    public function otherCentroids(int $companyId, int $exceptPaddockId): array;
}
