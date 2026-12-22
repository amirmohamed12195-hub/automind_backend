<?php

namespace Tests\Unit;

use App\Models\DiagnosticReport;
use App\Models\DiagnosticSession;
use App\Models\MaintenanceServiceDefinition;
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

    public function test_vehicle_list_never_shows_a_stale_stored_score(): void
    {
        $vehicle = Vehicle::factory()->for(User::factory())->create(['health_score' => 100]);
        $this->report($vehicle, 'high', 'towRequired');
        $this->assertSame(100, $vehicle->fresh()->health_score);

        $this->actingAs($vehicle->user, 'sanctum');
        $this->getJson('/api/v1/vehicles')->assertOk()->assertJsonPath('data.0.healthScore', 30);
        $this->getJson("/api/v1/vehicles/{$vehicle->id}")->assertOk()->assertJsonPath('data.healthScore', 30);
    }

    public function test_finishing_one_step_of_a_report_does_not_clear_it(): void
    {
        $vehicle = Vehicle::factory()->for(User::factory())->create();
        $this->report($vehicle, 'high', 'towRequired');
        $service = MaintenanceServiceDefinition::query()->firstOrCreate(['code' => 'diagnostic_follow_up'], ['name_en' => 'Follow-up', 'name_ar' => 'متابعة', 'active' => true]);
        $steps = collect([1, 2])->map(fn () => $vehicle->reminders()->create([
            'service_definition_id' => $service->id, 'source_report_id' => DiagnosticReport::query()->value('id'),
            'due_date' => now()->addDays(7), 'status' => 'pending',
        ]));
        $vehicle->maintenanceRecords()->create(['service_definition_id' => $service->id, 'odometer_km' => 145000, 'service_date' => now()]);
        $health = app(VehicleHealthScore::class);

        $steps[0]->update(['status' => 'completed']);
        $this->assertSame(30, $health->calculate($vehicle));

        $steps[1]->update(['status' => 'snoozed', 'snoozed_until' => now()->addDay()]);
        $this->assertSame(30, $health->calculate($vehicle));

        $steps[1]->update(['status' => 'completed']);
        $this->assertSame(100, $health->calculate($vehicle));
    }
}
