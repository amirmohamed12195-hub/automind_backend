<?php

namespace Database\Seeders;

use App\Models\MaintenanceServiceDefinition;
use App\Models\MechanicSpecialty;
use App\Models\SymptomDefinition;
use App\Models\VehicleMake;
use App\Models\VehicleModel;
use App\Models\VehicleModelGeneration;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->seedSymptoms();
            $this->seedVehicleCatalog();
            $this->seedMaintenanceServices();
            $this->seedMechanicSpecialties();
        });

        $this->call(BillingCatalogSeeder::class);
    }

    private function seedSymptoms(): void
    {
        foreach ([
            ['engine', 'Engine', 'المحرك'],
            ['performance', 'Performance', 'الأداء'],
            ['brakes', 'Brakes', 'الفرامل'],
            ['transmission', 'Transmission', 'ناقل الحركة'],
            ['suspension', 'Suspension and steering', 'نظام التعليق والتوجيه'],
            ['electrical', 'Electrical', 'النظام الكهربائي'],
            ['acHeating', 'A/C and heating', 'التكييف والتدفئة'],
            ['tires', 'Tires and wheels', 'الإطارات والعجلات'],
            ['other', 'Other', 'أخرى'],
        ] as $index => [$code, $english, $arabic]) {
            SymptomDefinition::query()->updateOrCreate(
                ['code' => $code],
                [
                    'label_en' => $english,
                    'label_ar' => $arabic,
                    'active' => true,
                    'sort_order' => $index + 1,
                ],
            );
        }
    }

    private function seedVehicleCatalog(): void
    {
        /** @var array<string, string> $makeLogos */
        $makeLogos = json_decode(
            file_get_contents(database_path('data/vehicle_makes.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach ($makeLogos as $english => $filename) {
            $code = preg_replace('/-logo\.(?:svg|png)$/', '', $filename);
            VehicleMake::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name_en' => $english,
                    'name_ar' => $english,
                    'logo_path' => 'images/vehicle-makes/'.$filename,
                    'active' => true,
                ],
            );
        }

        /** @var array<int, array{code: string, name_en: string, name_ar: string, models: array<int, array{0: string, 1: string, 2: string}>}> $catalog */
        $catalog = require database_path('data/vehicle_catalog.php');

        foreach ($catalog as $makeData) {
            VehicleMake::query()->updateOrCreate(
                ['code' => $makeData['code']],
                [
                    'name_en' => $makeData['name_en'],
                    'name_ar' => $makeData['name_ar'],
                    'active' => true,
                ],
            );
        }

        /** @var array{makes: array<string, array<int, array{code: string, name_en: string, name_ar: string, start_year: int|null, end_year: int|null}>>} $modelCatalog */
        $modelCatalog = json_decode(
            file_get_contents(database_path('data/vehicle_models.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        // Post-2000 nameplates the snapshot misses, plus the makes they need (each with a text logo).
        /** @var array{new_makes: array<string, array{name_en: string, name_ar: string}>, makes: array<string, array<int, array{code: string, name_en: string, name_ar: string, start_year: int|null, end_year: int|null}>>} $additions */
        $additions = json_decode(
            file_get_contents(database_path('data/vehicle_model_additions.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        foreach ($additions['new_makes'] as $code => $make) {
            VehicleMake::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name_en' => $make['name_en'],
                    'name_ar' => $make['name_ar'],
                    'logo_path' => 'images/vehicle-makes/'.$code.'-logo.svg',
                    'active' => true,
                ],
            );
        }
        foreach ($additions['makes'] as $makeCode => $models) {
            $modelCatalog['makes'][$makeCode] = array_merge($modelCatalog['makes'][$makeCode] ?? [], $models);
        }

        // Inferred years for models the catalog leaves undated (tool/infer_vehicle_model_years.py in the app repo).
        $inferredYears = [];
        if (is_file(database_path('data/vehicle_model_years.json'))) {
            $inferredYears = json_decode(file_get_contents(database_path('data/vehicle_model_years.json')), true, flags: JSON_THROW_ON_ERROR)['makes'] ?? [];
        }
        $makeIds = VehicleMake::query()->pluck('id', 'code');
        $timestamp = now();

        foreach ($modelCatalog['makes'] as $makeCode => $models) {
            $models = array_map(function (array $model) use ($inferredYears, $makeCode): array {
                $inferred = $inferredYears[$makeCode][$model['code']] ?? null;

                return $model['start_year'] === null && $inferred
                    ? ['start_year' => $inferred['start_year'], 'end_year' => $inferred['end_year']] + $model
                    : $model;
            }, $models);
            $makeId = $makeIds->get($makeCode);
            if (! $makeId) {
                throw new \RuntimeException("Vehicle model catalog references unknown make [$makeCode].");
            }

            VehicleModel::query()->upsert(
                array_map(fn (array $model): array => [
                    'id' => (string) Str::ulid(),
                    'make_id' => $makeId,
                    'code' => $model['code'],
                    'name_en' => $model['name_en'],
                    'name_ar' => $model['name_ar'],
                    'start_year' => $model['start_year'],
                    'end_year' => $model['end_year'],
                    'active' => true,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ], $models),
                ['make_id', 'code'],
                ['name_en', 'name_ar', 'start_year', 'end_year', 'active', 'updated_at'],
            );
        }

        $this->seedVehicleGenerations();
    }

    private function seedVehicleGenerations(): void
    {
        /** @var array{makes: array<string, array<string, array<int, array{code: string, name: string, start_year: int|null, end_year: int|null, body_type: string|null}>>>} $generationCatalog */
        $generationCatalog = json_decode(
            file_get_contents(database_path('data/vehicle_generations.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $makeIds = VehicleMake::query()->pluck('id', 'code');
        $timestamp = now();

        foreach ($generationCatalog['makes'] as $makeCode => $models) {
            $makeId = $makeIds->get($makeCode);
            if (! $makeId) {
                throw new \RuntimeException("Vehicle generation catalog references unknown make [$makeCode].");
            }

            $modelIds = VehicleModel::query()->where('make_id', $makeId)->pluck('id', 'code');
            foreach ($models as $modelCode => $generations) {
                $modelId = $modelIds->get($modelCode);
                if (! $modelId) {
                    throw new \RuntimeException("Vehicle generation catalog references unknown model [$makeCode/$modelCode].");
                }

                VehicleModelGeneration::query()->upsert(
                    array_map(fn (array $generation): array => [
                        'id' => (string) Str::ulid(),
                        'model_id' => $modelId,
                        'code' => $generation['code'],
                        'name' => $generation['name'],
                        'start_year' => $generation['start_year'],
                        'end_year' => $generation['end_year'],
                        'body_type' => $generation['body_type'],
                        'data_source' => 'vehicle-makes-models',
                        'image_status' => 'pending',
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ], $generations),
                    ['model_id', 'code'],
                    ['name', 'start_year', 'end_year', 'body_type', 'data_source', 'updated_at'],
                );
            }
        }

        // Keep each undated model's placeholder generation in step with the model's years.
        VehicleModelGeneration::query()
            ->where('data_source', 'catalog-range')
            ->where('code', 'default')
            ->with('model')
            ->chunkById(500, function ($generations) use ($timestamp): void {
                foreach ($generations as $generation) {
                    if ($generation->model && ($generation->start_year !== $generation->model->start_year || $generation->end_year !== $generation->model->end_year)) {
                        $generation->forceFill(['start_year' => $generation->model->start_year, 'end_year' => $generation->model->end_year, 'updated_at' => $timestamp])->save();
                    }
                }
            });

        VehicleModel::query()
            ->whereDoesntHave('generations')
            ->chunkById(500, function ($models) use ($timestamp): void {
                VehicleModelGeneration::query()->insert($models->map(fn (VehicleModel $model): array => [
                    'id' => (string) Str::ulid(),
                    'model_id' => $model->id,
                    'code' => 'default',
                    'name' => $model->name_en,
                    'start_year' => $model->start_year,
                    'end_year' => $model->end_year,
                    'body_type' => null,
                    'data_source' => 'catalog-range',
                    'image_status' => 'pending',
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ])->all());
            });
    }

    private function seedMaintenanceServices(): void
    {
        foreach ([
            ['oil_change', 'Engine oil and filter', 'زيت المحرك وفلتر الزيت', 6, 10000],
            ['air_filter', 'Engine air filter', 'فلتر هواء المحرك', 12, 20000],
            ['cabin_filter', 'Cabin air filter', 'فلتر هواء المقصورة', 12, 15000],
            ['brake_inspection', 'Brake inspection', 'فحص الفرامل', 12, 20000],
            ['brake_fluid', 'Brake fluid', 'سائل الفرامل', 24, 40000],
            ['coolant', 'Engine coolant', 'سائل تبريد المحرك', 36, 60000],
            ['transmission_fluid', 'Transmission fluid', 'زيت ناقل الحركة', 48, 60000],
            ['spark_plugs', 'Spark plugs', 'شمعات الإشعال (البوجيهات)', 48, 60000],
            ['tire_rotation', 'Tire rotation', 'تبديل أماكن الإطارات', 6, 10000],
            ['tire_inspection', 'Tire inspection', 'فحص الإطارات', 6, 10000],
            ['wheel_alignment', 'Wheel alignment', 'ضبط زوايا العجلات', 12, 20000],
            ['battery_test', 'Battery and charging test', 'فحص البطارية والشحن', 12, 20000],
            ['ac_inspection', 'A/C inspection', 'فحص التكييف', 12, 20000],
            ['timing_belt', 'Timing belt inspection', 'فحص سير التوقيت', 60, 100000],
            ['general_inspection', 'General safety inspection', 'فحص السلامة العام', 12, 20000],
        ] as [$code, $english, $arabic, $months, $kilometers]) {
            MaintenanceServiceDefinition::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name_en' => $english,
                    'name_ar' => $arabic,
                    'description_en' => $english,
                    'description_ar' => $arabic,
                    'default_month_interval' => $months,
                    'default_km_interval' => $kilometers,
                    'active' => true,
                ],
            );
        }
    }

    private function seedMechanicSpecialties(): void
    {
        foreach ([
            ['general', 'General repair', 'صيانة عامة'],
            ['engine', 'Engine', 'المحرك'],
            ['transmission', 'Transmission', 'ناقل الحركة'],
            ['brakes', 'Brakes', 'الفرامل'],
            ['suspension', 'Suspension and steering', 'نظام التعليق والتوجيه'],
            ['electrical', 'Electrical and diagnostics', 'الكهرباء والتشخيص'],
            ['air-conditioning', 'Air conditioning', 'التكييف'],
            ['tires', 'Tires and alignment', 'الإطارات وضبط الزوايا'],
            ['body', 'Body and paint', 'السمكرة والدهان'],
            ['hybrid-ev', 'Hybrid and electric vehicles', 'السيارات الهجينة والكهربائية'],
        ] as [$code, $english, $arabic]) {
            MechanicSpecialty::query()->updateOrCreate(
                ['code' => $code],
                ['name_en' => $english, 'name_ar' => $arabic],
            );
        }
    }
}
