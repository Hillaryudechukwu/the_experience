<?php

declare(strict_types=1);

namespace App\Domains\Places\Services;

use App\Domains\Shared\ValueObjects\GeoPoint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Indexed radius search.
 *
 * Uses the cube/earthdistance GiST index created in the geospatial migration so
 * the bounding-box step is index-backed rather than a sequential scan. Swap the
 * body for ST_DWithin when PostGIS is available; callers are unaffected.
 */
class GeospatialRepository
{
    /** Restrict a query on a table with lat/lng columns to a radius, ordered by distance. */
    public function withinRadius(Builder $query, string $table, GeoPoint $point, int $metres): Builder
    {
        return $this->orderByDistance($this->constrainToRadius($query, $table, $point, $metres), $table, $point);
    }

    /** Radius predicate without ordering, so a parent query can sort its own rows. */
    public function constrainToRadius(Builder $query, string $table, GeoPoint $point, int $metres): Builder
    {
        if (DB::getDriverName() !== 'pgsql') {
            return $this->withinRadiusPortable($query, $table, $point, $metres);
        }

        return $query
            ->whereRaw(
                "earth_box(ll_to_earth(?, ?), ?) @> ll_to_earth({$table}.lat::float8, {$table}.lng::float8)",
                [$point->lat, $point->lng, $metres],
            )
            ->whereRaw(
                "earth_distance(ll_to_earth(?, ?), ll_to_earth({$table}.lat::float8, {$table}.lng::float8)) <= ?",
                [$point->lat, $point->lng, $metres],
            );
    }

    public function orderByDistance(Builder $query, string $table, GeoPoint $point, bool $nullsLast = false): Builder
    {
        if ($nullsLast) {
            $query->orderByRaw("case when {$table}.id is null then 1 else 0 end");
        }

        if (DB::getDriverName() !== 'pgsql') {
            return $this->orderByDistancePortable($query, $table, $point);
        }

        return $query->orderByRaw(
            "earth_distance(ll_to_earth(?, ?), ll_to_earth({$table}.lat::float8, {$table}.lng::float8)) asc",
            [$point->lat, $point->lng],
        );
    }

    /**
     * Nearest-first without earthdistance, for MariaDB in production.
     *
     * An equirectangular squared distance: longitude is scaled by cos(lat) at
     * the query point, which keeps the order right at city radii. Rows with no
     * coordinates sort after every located row. Plain arithmetic, so it runs
     * the same on MariaDB, MySQL and SQLite.
     */
    private function orderByDistancePortable(Builder $query, string $table, GeoPoint $point): Builder
    {
        $scale = max(0.01, cos(deg2rad($point->lat)));

        return $query
            ->orderByRaw("case when {$table}.lat is null or {$table}.lng is null then 1 else 0 end")
            ->orderByRaw(
                "(({$table}.lat - ?) * ({$table}.lat - ?)) + ((({$table}.lng - ?) * ?) * (({$table}.lng - ?) * ?)) asc",
                [$point->lat, $point->lat, $point->lng, $scale, $point->lng, $scale],
            );
    }

    /** Bounding box fallback for non-PostgreSQL drivers (used by some tests). */
    private function withinRadiusPortable(Builder $query, string $table, GeoPoint $point, int $metres): Builder
    {
        $latDelta = $metres / 111_320;
        $lngDelta = $metres / (111_320 * max(0.01, cos(deg2rad($point->lat))));

        return $query
            ->whereBetween("{$table}.lat", [$point->lat - $latDelta, $point->lat + $latDelta])
            ->whereBetween("{$table}.lng", [$point->lng - $lngDelta, $point->lng + $lngDelta]);
    }
}
