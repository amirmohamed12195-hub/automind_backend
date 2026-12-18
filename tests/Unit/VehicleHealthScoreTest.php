<?php

namespace Tests\Unit;

use App\Models\DiagnosticReport;
use App\Models\DiagnosticSession;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Vehicles\VehicleHealthScore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehicleHealthScoreTest extends TestCase
{
    use RefreshDatabase;

    private function report(Vehicle $vehicle, string $severity, string $driving, ?\DateTimeInterface $at = null): void
    {
        $session = DiagnosticSession::factory()->create(['user_id' => $vehicle->user_id, 'vehicle_id' => $vehicle->id]);
        DiagnosticReport::query()->create([
            'diagnostic_session_id' => $session->id, 'user_id' => $vehicle->user_id, 'vehicle_id' => $vehicle->id,
            'overall_confidence' => 0.7, 'severity' => $severity, 'driving_recommendation' => $driving, 'evidence_quality' => 'moderate',
            'professional_inspection_required' => true, 'prompt_version' => 'test', 'schema_version' => 'test', 'generated_at' => $at ?? now(), 'disclaimer_version' => 'test',
        ]);
    }

    public function test_score_follows_the_latest_report_until_the_car_is_serviced(): void
    {
        $vehicle = Vehicle::factory()->for(User::factory())->create();
        $health = app(VehicleHealthScore::class);
        $this->assertSame(100, $health->calculate($vehicle));

        $this->report($vehicle, 'high', 'towRequired');
        $this->assertSame(30, $health->refresh($vehicle));
        $this->assertSame(30, $vehicle->fresh()->health_score);

        $vehicle->maintenanceRecords()->create(['custom_service' => 'Brake pads', 'odometer_km' => 145000, 'service_date' => now()]);
        $this->assertSame(100, $health->calculate($vehicle));
    }

    public function test_old_reports_stop_counting_and_mild_reports_count_less(): void
    {
        $vehicle = Vehicle::factory()->for(User::factory())->create();
        $this->report($vehicle, 'critical', 'towRequired', now()->subDays(200));
        $this->assertSame(100, app(VehicleHealthScore::class)->calculate($vehicle));

        $this->report($vehicle, 'low', 'safeToDrive');
        $this->assertSame(85, app(VehicleHealthScore::class)->calculate($vehicle));
    }
}
