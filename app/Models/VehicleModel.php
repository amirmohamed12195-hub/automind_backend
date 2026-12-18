<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class VehicleModel extends UlidModel
{
    protected $table = 'vehicle_models';

    protected static function booted(): void
    {
        static::created(function (VehicleModel $model): void {
            if (! self::generationCatalogAvailable()) {
                return;
            }

            $model->generations()->create([
                'code' => 'default',
                'name' => $model->name_en,
                'start_year' => $model->start_year,
                'end_year' => $model->end_year,
                'data_source' => 'catalog-range',
            ]);
        });
    }

    /** @return BelongsTo<VehicleMake, $this> */
    public function make(): BelongsTo
    {
        return $this->belongsTo(VehicleMake::class);
    }

    /** @return HasMany<VehicleModelGeneration, $this> */
    public function generations(): HasMany
    {
        return $this->hasMany(VehicleModelGeneration::class, 'model_id');
    }

    public function generationForYear(?int $year): ?VehicleModelGeneration
    {
        if (! $this->relationLoaded('generations') && ! self::generationCatalogAvailable()) {
            return null;
        }

        /** @var Collection<int, VehicleModelGeneration> $generations */
        $generations = $this->relationLoaded('generations')
            ? $this->generations
            : $this->generations()->get();

        if ($year !== null) {
            $generations = $generations->filter(fn (VehicleModelGeneration $generation): bool => $generation->includesYear($year));
        }

        if ($year !== null) {
            $reviewed = $generations->first(fn (VehicleModelGeneration $g) => $g->data_source === VehicleModelGeneration::REVIEWED_PNG && $g->image_path);
            if ($reviewed) {
                return $reviewed;
            }
        } else {
            $generations = $generations->reject(fn (VehicleModelGeneration $g) => $g->data_source === VehicleModelGeneration::REVIEWED_PNG);
        }

        return $generations->sort(function (VehicleModelGeneration $left, VehicleModelGeneration $right): int {
            $imageComparison = ((int) ! $left->image_path) <=> ((int) ! $right->image_path);
            if ($imageComparison !== 0) {
                return $imageComparison;
            }

            $yearComparison = ($right->start_year ?? 0) <=> ($left->start_year ?? 0);

            return $yearComparison !== 0 ? $yearComparison : $left->name <=> $right->name;
        })->first();
    }

    /** A cutout from a year this many years away may stand in when the model has no generation data. */
    public const NEAREST_CUTOUT_YEARS = 3;

    public function displayImage(?int $year = null, ?VehicleMake $make = null): array
    {
        $generation = $this->generationForYear($year);

        // Transparent reviewed cutouts come first. An exact year range wins; otherwise a cutout of the
        // same body generation, so the picture keeps the right shape. The selected generation is kept.
        $cutout = $generation?->data_source === VehicleModelGeneration::REVIEWED_PNG && $generation->image_path
            ? $generation
            : $this->fallbackCutout($year);
        $cutoutUrl = $cutout?->imageUrl();
        if ($cutoutUrl) {
            return [
                'url' => $cutoutUrl,
                'type' => 'model_photo',
                'generation' => $generation,
                'attribution' => $cutout->attribution(),
            ];
        }

        $imageUrl = $generation?->imageUrl();
        if ($imageUrl) {
            return [
                'url' => $imageUrl,
                'type' => 'model_photo',
                'generation' => $generation,
                'attribution' => $generation->attribution(),
            ];
        }

        $make ??= $this->relationLoaded('make') ? $this->make : $this->make()->first();

        return [
            'url' => $make?->logoUrl(),
            'type' => $make?->logoUrl() ? 'brand_logo' : null,
            'generation' => $generation,
            'attribution' => null,
        ];
    }

    /**
     * Without a year: the newest cutout. With a year: a cutout taken inside the catalog generation that
     * covers the year, or, when the model has no generation data, the nearest cutout within a few years.
     */
    private function fallbackCutout(?int $year): ?VehicleModelGeneration
    {
        if (! $this->relationLoaded('generations') && ! self::generationCatalogAvailable()) {
            return null;
        }
        /** @var Collection<int, VehicleModelGeneration> $generations */
        $generations = $this->relationLoaded('generations') ? $this->generations : $this->generations()->get();
        $cutouts = $generations->filter(fn (VehicleModelGeneration $g): bool => $g->data_source === VehicleModelGeneration::REVIEWED_PNG && (bool) $g->image_path);
        if ($cutouts->isEmpty()) {
            return null;
        }
        if ($year === null) {
            return $cutouts->sortByDesc(fn (VehicleModelGeneration $g): int => $g->end_year ?? 9999)->first();
        }

        $distance = fn (VehicleModelGeneration $g): int => $g->includesYear($year)
            ? 0
            : min(abs(($g->start_year ?? $year) - $year), abs(($g->end_year ?? $year) - $year));
        $catalog = $generations->filter(fn (VehicleModelGeneration $g): bool => $g->data_source === VehicleModelGeneration::CATALOG_GENERATIONS && $g->start_year !== null);

        if ($catalog->isNotEmpty()) {
            $containing = $catalog->filter(fn (VehicleModelGeneration $g): bool => $g->includesYear($year));
            $candidates = $cutouts->filter(fn (VehicleModelGeneration $c): bool => $containing->contains(
                fn (VehicleModelGeneration $g): bool => $c->start_year !== null && $c->end_year !== null
                    && $g->includesYear($c->start_year) && $g->includesYear($c->end_year)
            ));
        } else {
            $candidates = $cutouts->filter(fn (VehicleModelGeneration $c): bool => $distance($c) <= self::NEAREST_CUTOUT_YEARS);
        }

        return $candidates
            ->sortBy([fn ($a, $b) => $distance($a) <=> $distance($b), fn ($a, $b) => ($b->end_year ?? 0) <=> ($a->end_year ?? 0)])
            ->first();
    }

    public static function generationCatalogAvailable(): bool
    {
        return Schema::hasTable('vehicle_model_generations');
    }
}
