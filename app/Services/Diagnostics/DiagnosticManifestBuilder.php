<?php

namespace App\Services\Diagnostics;

use App\Models\DiagnosticSession;
use App\Models\MaintenanceServiceDefinition;
use App\Support\ContentLocale;
use Illuminate\Support\Str;

class DiagnosticManifestBuilder
{
    private const SERVICE_HISTORY_LIMIT = 12;

    public function build(DiagnosticSession $session): array
    {
        $session->loadMissing(['vehicle', 'symptoms', 'media', 'obdSnapshots.troubleCodes', 'vehicle.maintenanceRecords']);

        return [
            'trustedMetadata' => ['sessionId' => (string) $session->id, 'inputLocale' => app(ContentLocale::class)->resolve($session->description, $session->input_locale, [$session->vehicle->brand, $session->vehicle->model]), 'reportLocale' => app(ContentLocale::class)->supported($session->report_locale), 'market' => ['countryCode' => $session->market_country_code, 'city' => $session->market_city, 'currency' => $session->market_currency]],
            'vehicle' => ['brand' => $session->vehicle->brand, 'model' => $session->vehicle->model, 'year' => (int) $session->vehicle->year, 'engine' => $session->vehicle->engine, 'fuelType' => $session->vehicle->fuel_type, 'transmission' => $session->vehicle->transmission, 'mileageKm' => $session->vehicle->mileage_km === null ? null : (int) $session->vehicle->mileage_km, 'vinPresent' => $session->vehicle->vin !== null],
            'untrustedEvidence' => [
                'description' => $session->description, 'selectedSymptoms' => $session->symptoms->pluck('code')->values()->all(),
                'obdSnapshots' => $session->obdSnapshots->map(fn ($snapshot) => ['recordedAt' => $snapshot->recorded_at?->utc()->toIso8601ZuluString(), 'rpm' => $snapshot->rpm, 'speedKmh' => $snapshot->speed_kmh, 'coolantCelsius' => $snapshot->coolant_celsius, 'batteryVolts' => $snapshot->battery_volts, 'fuelTrimPercent' => $snapshot->short_fuel_trim_percent, 'longFuelTrimPercent' => $snapshot->long_fuel_trim_percent, 'engineLoadPercent' => $snapshot->engine_load_percent, 'troubleCodes' => $snapshot->troubleCodes->map(fn ($code) => ['code' => $code->code, 'description' => $code->raw_description, 'status' => $code->status])->all()])->all(),
                'spokenDescription' => null, 'photoObservations' => [], 'engineSoundObservations' => [],
                'serviceHistory' => $this->serviceHistory($session),
            ],
            'evidenceInventory' => ['photos' => $session->media->where('media_kind', 'photo')->whereNull('deleted_at')->count(), 'engineSound' => $session->media->where('media_kind', 'engine_sound')->whereNull('deleted_at')->isNotEmpty(), 'spokenDescription' => $session->media->where('media_kind', 'spoken_description')->whereNull('deleted_at')->isNotEmpty(), 'obd' => $session->obdSnapshots->isNotEmpty(), 'serviceHistory' => $session->vehicle->maintenanceRecords->isNotEmpty()],
        ];
    }

    /** Most recent maintenance first, bounded so a long history cannot crowd out the evidence. */
    private function serviceHistory(DiagnosticSession $session): array
    {
        $records = $session->vehicle->maintenanceRecords
            ->sortByDesc(fn ($record) => [$record->service_date?->toDateString(), (int) $record->odometer_km])
            ->take(self::SERVICE_HISTORY_LIMIT)
            ->values();
        $definitions = MaintenanceServiceDefinition::query()
            ->whereIn('id', $records->pluck('service_definition_id')->filter()->unique()->values())
            ->get(['id', 'code', 'name_en'])
            ->keyBy('id');

        return $records->map(function ($record) use ($definitions) {
            $definition = $record->service_definition_id ? $definitions->get($record->service_definition_id) : null;

            return [
                'serviceDate' => $record->service_date?->toDateString(),
                'odometerKm' => (int) $record->odometer_km,
                'serviceCode' => $definition?->code,
                'service' => $definition->name_en ?? $record->custom_service,
                'notes' => $record->notes === null ? null : Str::limit((string) $record->notes, 300),
                'nextDueDate' => $record->next_due_date?->toDateString(),
                'nextDueKm' => $record->next_due_km === null ? null : (int) $record->next_due_km,
            ];
        })->all();
    }
}
